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
     *   2. PHP → Mercure：chunk 超时 30s（允许 Miss 一次 Mercure 心跳），超时自动重连
     *   3. PHP → 前端：60s 内未收 Mercure 数据则发送 `: proxy-ping\n\n`，防止 Caddy/Nginx 反代超时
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

        // chunk 超时 = Mercure 心跳间隔 × 2 + 余量，允许 Miss 一次心跳后立即触发重连
        $chunkTimeout = 30;
        // PHP 侧心跳间隔：需 < Caddy/Nginx 反代超时（通常 60s+），这里用 60s
        $proxyHeartbeatInterval = 60;

        $response = new StreamedResponse();
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Connection', 'keep-alive');

        $response->setCallback(function () use ($mercureUrl, $chunkTimeout, $proxyHeartbeatInterval): void {
            // 解除 PHP 超时限制
            ignore_user_abort(true);
            set_time_limit(0);

            // 彻底禁用输出缓冲（逐层清空 + 禁止自动启用 + 关闭压缩）
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', 'Off');
            @ini_set('implicit_flush', 'On');
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            // 立即发送 SSE 初始帧 + 2KB 空白填充
            // 2KB 填充用于撑过 Caddy/Nginx 反向代理的最小响应缓冲阈值，
            // 确保响应头和初始数据立即下发到前端
            echo ":ok\n\n";
            echo str_pad('', 2048, ' ') . "\n";
            flush();

            // 创建 HTTP 客户端，chunk 超时 30s，总时长 24h
            $client = HttpClient::create([
                'timeout'     => $chunkTimeout,
                'max_duration' => 86400,
            ]);

            $lastFlushTime = time();  // 追踪上次向前端刷新数据的时间

            // 外层循环：Mercure 流断开后自动重连
            while (!connection_aborted()) {
                try {
                    $mercureResponse = $client->request('GET', $mercureUrl, [
                        'buffer' => false,
                    ]);

                    // 内层循环：逐 chunk 读取 Mercure 响应
                    foreach ($client->stream($mercureResponse) as $chunk) {
                        echo $chunk->getContent();
                        flush();
                        $lastFlushTime = time();
                    }
                } catch (ExceptionInterface) {
                    // 30s 内未收到 Mercure 数据（超时）或 Mercure 不可达
                    if (connection_aborted()) {
                        break;
                    }

                    // 向前端发送 PHP 代理心跳，防止 Caddy/Nginx 反代因空闲而关闭连接
                    if (time() - $lastFlushTime >= $proxyHeartbeatInterval) {
                        echo ": proxy-ping\n\n";
                        flush();
                        $lastFlushTime = time();
                    }
                }
            }
        });

        return $response;
    }
}
