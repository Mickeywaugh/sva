<?php

namespace App\Controller\System;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

use Mickeywaugh\Captcha\CaptchaBuilder;
use App\Controller\BaseController;
use App\Service\AuthService;
use App\Service\RedisService;

#[Route('system/auth', name: "system.auth.")]
class SysAuthController extends BaseController
{
    /** 默认心跳间隔（毫秒），Mercure Hub 每 15s 发送 `:\n` 保持连接 */
    private const DEFAULT_HEARTBEAT = 15000;
    /** 系统级始终订阅的 topic */
    private const SYSTEM_TOPICS = [
        'system.onlineCount',
        'system.notification',
        'dict.change',
    ];

    /** Mercure Hub 内网地址，PHP 直连避免走 Caddy 代理层 */
    private string $mercureHubUrl;
    static string $captchaKeyPrefix = "system:captchaIds:";
    public function __construct(AuthService $_authService)
    {
        parent::__construct($_authService);
        $this->mercureHubUrl = $_ENV['MERCURE_HUB_URL'] ?? 'http://localhost:3000/.well-known/mercure';
    }

    #[Route('/login', name: 'login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $params = $request->toArray();
        extract($params);

        if (!isset($username) || !isset($password) || empty($username) || empty($password)) {
            return $this->error('Invalid username or password');
        }

        if (isset($captchaId) && $captchaId  && isset($captchaCode) && $captchaCode) {
            // 验证码验证
            if (!$captchaId) return $this->error("验证码Key为空");
            if (!$captchaCode) return $this->error("验证码为空");
            $redisCaptcha = RedisService::getInstance()->get(self::$captchaKeyPrefix . $captchaId);
            if ($redisCaptcha == null) {
                return $this->error("验证码已过期" . $captchaId);
            } else {
                if (strtolower($redisCaptcha)  != strtolower($captchaCode)) {
                    return $this->error("验证码错误");
                } else {
                    RedisService::getInstance()->del(self::$captchaKeyPrefix . $captchaId);
                }
            }
        }

        $token = $this->authService->checkLogin($username, $password);
        if (!$token) {
            return $this->error("用户名或密码错误");
        } else {
            // 登录成功后标记在线，通过 Mercure SSE 推送在线人数变化
            $this->authService->markOnline($username);

            return $this->success(
                [
                    "accessToken" => $token,
                    "tokenType" => "bearer",
                    "refreshToken" => "",
                    "expires" => 3600 * 24 * 7
                ],
                "登录成功"
            );
        }
    }

    #[Route('/logout', name: 'logout', methods: ['DELETE'])]
    public function logout(): JsonResponse
    {
        // 从 Redis 在线集合中移除用户，并通过 Mercure SSE 推送人数变化
        try {
            $this->authService->logout();
            return $this->success([]);
        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    #[Route('/heartbeat', name: 'heartbeat', methods: ['GET'])]
    public function heartbeat(): JsonResponse
    {
        $user = $this->authService->getCurrentUser();
        if (!$user) {
            return $this->error('未登录');
        }
        $count = $this->authService->markOnline($user->getUsername());
        return $this->success(['onlineCount' => $count]);
    }

    #[Route('/captcha', name: 'captcha', methods: ['GET'])]
    public function captcha(): JsonResponse
    {
        $builder = new CaptchaBuilder();
        $base64 = $builder->setBackgroundColor(0, 0, 0, 127)->build(120, 30)->inline();
        $captchaPhrase = $builder->getPhrase(); //验证码
        // 生成验证码id
        $captchaId = md5(uniqid() . microtime());
        if ($captchaPhrase) {
            // 保存验证码至redis
            $redis = RedisService::getInstance();
            $redis->setex(self::$captchaKeyPrefix . $captchaId, 60 * 5, $captchaPhrase);
            return $this->success(
                ["captchaBase64" => $base64, "captchaId" => $captchaId],
                "获取验证码码成功"
            );
        } else {
            return $this->error("获取验证码码失败");
        }
    }

    /**
     * SSE 代理端点 — 连接 Mercure Hub 并透传事件流到前端。
     *
     * 订阅主题构成（始终生效）：
     *   1. 系统级 topic（system.onlineCount、dict.change、system.notification）
     *   2. Query 参数 topic（前端显式传入，保留扩展性）
     *   3. Authorization header 中 JWT 解析的用户专属 topic（SysUser::getTopics()）
     *
     * PHP 直连 Mercure Hub（:3000），将 SSE 流原样转发给前端。
     *
     * 三层保活策略：
     *   1. Mercure Hub 每 15s 发送 SSE comment `:\n` 心跳
     *   2. PHP → Mercure：chunk 超时 30s（允许 Miss 1 次心跳），超时自动重连 Mercure
     *   3. PHP → 前端：每次 Mercure 重连间隙（~30s）发送 `: proxy-ping\n\n`，防止 Caddy/Nginx 反代空闲超时
     *   4. PHP 执行计时器：每 60s 调用 set_time_limit() 刷新，防止 Webman/SAPI 隐式重置计时器
     *   5. 输出缓冲：每次 flush 前清空所有 ob_* 层级 + 关闭压缩，确保数据零延迟推送
     *
     * 输出缓冲：彻底关闭所有 ob_* 层级 + 禁用 zlib 压缩，确保数据即时推送。
     * Caddy/Nginx 兼容：发送 2KB 初始填充，撑过反向代理最小响应缓冲阈值。
     */
    #[Route('/sseConnect', name: 'sseConnect', methods: ['GET'])]
    public function sseConnect(Request $request): StreamedResponse
    {
        // 1. 系统级 topic（始终订阅）
        $topics = self::SYSTEM_TOPICS;

        // 2. 前端 Query 参数传入的额外 topic
        $queryTopics = $request->query->all('topic');
        $topics = array_values(array_unique([...$topics, ...$queryTopics]));

        // 3. 从 JWT 解析当前用户，获取用户专属订阅主题
        $user = $this->authService->getCurrentUser();
        if ($user) {
            $userTopics = $user->getTopics();
            $topics = array_values(array_unique([...$topics, ...$userTopics]));
        }

        $heartbeat = $request->query->get('heartbeat', (string) self::DEFAULT_HEARTBEAT);

        // 构建 Mercure Hub 订阅 URL（topic 参数需逐个手动拼接）
        $queryParts = [];
        foreach ($topics as $topic) {
            $queryParts[] = 'topic=' . urlencode((string) $topic);
        }
        $queryParts[] = 'heartbeat=' . urlencode((string) $heartbeat);

        $mercureUrl = $this->mercureHubUrl . '?' . implode('&', $queryParts);

        // chunk 超时 = Mercure 心跳间隔 × 2，允许 Miss 1 次心跳后触发重连
        // 重连间隙自动发送 proxy-ping（~每 30s 一次），持续维持 Caddy/Nginx 反代活性
        $chunkTimeout = 30;

        $response = new StreamedResponse();
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Connection', 'keep-alive');

        $response->setCallback(function () use ($mercureUrl, $chunkTimeout): void {
            // 解除 PHP 超时限制
            ignore_user_abort(true);
            set_time_limit(0);
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', 'Off');

            // 立即发送 SSE 初始帧 + 2KB 空白填充
            echo ":ok\n\n";
            echo str_pad('', 2048, ' ') . "\n";
            $this->safeFlush();

            $client = HttpClient::create([
                'timeout'      => $chunkTimeout,
                'max_duration' => 86400,
            ]);

            $lastSetTimeLimit = time();

            // 外层循环：Mercure 流断开后自动重连
            while (!connection_aborted()) {
                try {
                    $mercureResponse = $client->request('GET', $mercureUrl, [
                        'buffer' => false,
                    ]);

                    // 内层循环：逐 chunk 读取 Mercure 响应
                    foreach ($client->stream($mercureResponse) as $chunk) {
                        echo $chunk->getContent();
                        $this->safeFlush();

                        // 定期重置 PHP 执行时间计数器
                        $this->resetExecutionTimer($lastSetTimeLimit);
                    }
                } catch (ExceptionInterface) {
                    // Mercure stream 超时或断连
                    if (connection_aborted()) {
                        break;
                    }
                    if (isset($chunk)) echo $chunk->getContent();
                    // 每次 Mercure 断连都向前端发送代理心跳（约 30s 一次），
                    // 确保 Caddy/Nginx 反代层感知到持续数据流动，不触发空闲超时
                    echo ": proxy-ping\n\n";
                    $this->safeFlush();

                    // 断连期间也定期重置执行计时器
                    $this->resetExecutionTimer($lastSetTimeLimit);
                }
                flush();
            }
        });

        return $response;
    }

    /**
     * 定期重置 PHP 执行时间计数器。
     * 
     * 某些运行环境（如 Webman 事件循环）可能会隐式重置 max_execution_time，
     * 导致 set_time_limit(0) 失效。每 60 秒显式调用 set_time_limit(60) 来刷新计时器。
     */
    private function resetExecutionTimer(int &$lastSetTimeLimit): void
    {
        $now = time();
        if ($now - $lastSetTimeLimit >= 60) {
            set_time_limit(60);
            $lastSetTimeLimit = $now;
        }
    }

    /**
     * 安全 flush，清除可能被框架/SAPI 重新创建的输出缓冲层。
     */
    private function safeFlush(): void
    {
        @ini_set('output_buffering', 'off');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
}
