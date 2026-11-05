<?php

namespace App\Controller\System;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Routing\Attribute\Route;

use Mickeywaugh\Captcha\CaptchaBuilder;
use App\Controller\BaseController;
use App\Entity\System\SysUser;
use App\Service\AuthService;
use App\Service\RedisService;

#[Route('system/auth', name: "system.auth.")]
class SysAuthController extends BaseController
{
    /** 系统级始终订阅的 topic */
    private const SYSTEM_TOPICS = [
        'system.onlineCount',
        'system.notification',
        'system.noticeRevoke',
        'dict.change',
    ];

    /** 订阅凭证有效期（秒）：前端每小时重新领一次 */
    private const SSE_TOKEN_TTL = 3600;

    static string $captchaKeyPrefix = "system:captchaIds:";
    private HubInterface $mercureHub;
    private string $mercureUrl;
    private string $mercurePublicUrl;

    /**
     * @param HubInterface $_mercureHub       默认 Mercure Hub；订阅凭证复用其 1.0 版 JWT 工厂
     * @param string       $_mercureUrl       Hub 发布端点，用于填充订阅令牌的 aud
     * @param string       $_mercurePublicUrl Hub 公开端点，用于填充订阅令牌的 aud
     */
    public function __construct(
        AuthService $_authService,
        HubInterface $_mercureHub,
        #[Autowire('%env(MERCURE_URL)%')] string $_mercureUrl,
        #[Autowire('%env(MERCURE_PUBLIC_URL)%')] string $_mercurePublicUrl,
    ) {
        parent::__construct($_authService);
        $this->mercureHub = $_mercureHub;
        $this->mercureUrl = $_mercureUrl;
        $this->mercurePublicUrl = $_mercurePublicUrl;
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
        // getUser() 返回 JWT 轻量用户实例（免 DB 查询），仅用于取 username
        $user = $this->getUser();
        if (!$user) {
            return $this->error('未登录');
        }
        $count = $this->authService->markOnline($user->getUserIdentifier());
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
     * 实时订阅凭证 — 前端拿到后**直连 Mercure Hub**，不再经过 PHP 代理。
     *
     * 返回：
     * - token：Mercure 1.0 访问令牌（RFC 9068 + RFC 9396 `authorization_details`），SSE_TOKEN_TTL 有效；
     * - topics：本次应订阅的 topic 列表（系统级 + Query 传入 + 用户专属）；
     * - expiresIn：有效秒数，前端据此提前换取新凭证。
     *
     * 前端订阅地址由 VITE_MERCURE_URL 拼出：
     *   {hub}?match={topic}&match={topic}
     * 1.0 禁止把令牌放在 URL 里，前端通过 `Authorization: Bearer <token>` 头传递。
     *
     * 令牌的 iss/aud/sub/client_id 由 mercure.yaml 的 jwt.claims 与 public_url 提供，
     * 因此 hub 侧必须信任同一个 issuer，且 resource identifier 与 public_url 一致。
     */
    #[Route('/sseToken', name: 'sseToken', methods: ['GET'])]
    public function sseToken(Request $request): JsonResponse
    {
        $user = $this->getCurrUser();
        if (!$user) {
            return $this->error('请先登录。', 401);
        }

        //系统级 topic + 前端显式传入 + 用户专属（user.{id}.notices / user.{id}.noticeRevoke）
        $topics = array_values(array_unique([
            ...self::SYSTEM_TOPICS,
            ...array_map('strval', $request->query->all('topic')),
            ...$user->getTopics(),
        ]));

        $token = $this->buildSubscriberToken($topics, $request);
        if ($token === null) {
            return $this->error('实时通道未配置订阅凭证（缺少 Mercure JWT 工厂）。', 500);
        }

        return $this->success([
            'token' => $token,
            'topics' => $topics,
            'expiresIn' => self::SSE_TOKEN_TTL,
        ]);
    }

    /**
     * 生成 Mercure 1.0 订阅令牌。
     *
     * 复用 bundle 按 mercure.yaml 装配的 JWT 工厂：它已内置 protocol_version=1.0、
     * 以及 iss/sub/client_id 等 RFC 9068 必需声明，并把 Grant 转为 authorization_details。
     *
     * aud 需要额外覆盖：Hub 未配置 resource_identifier 时会按请求地址推导，
     * 因此把「发布端点 / 公开端点 / 当前请求的同源地址」都放进 aud——
     * 浏览器直连 hub，或经网关以同源路径反代（如 http://192.168.2.162:8101/.well-known/mercure），
     * 两种访问方式都能通过校验。
     *
     * @param string[] $topics
     */
    private function buildSubscriberToken(array $topics, Request $request): ?string
    {
        $factory = $this->mercureHub->getFactory();
        if (null === $factory) {
            return null;
        }

        $audience = array_values(array_unique(array_filter([
            $this->mercureUrl,
            $this->mercurePublicUrl,
            $request->getSchemeAndHttpHost() . '/.well-known/mercure',
        ])));

        return $factory->create(
            [new Grant([Grant::ACTION_SUBSCRIBE], $topics)],
            [
                'exp' => new \DateTimeImmutable(sprintf('+%d seconds', self::SSE_TOKEN_TTL)),
                'aud' => $audience,
            ],
        );
    }
}
