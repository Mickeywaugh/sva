<?php

namespace App\Controller\System;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

use Mickeywaugh\Captcha\CaptchaBuilder;
use App\Controller\BaseController;
use App\Service\AuthService;
use App\Service\RedisService;

#[Route('system/auth', name: "system.auth.")]
class SysAuthController extends BaseController
{
    static string $captchaKeyPrefix = "system:captchaIds:";
    public function __construct(AuthService $_authService)
    {
        parent::__construct($_authService);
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
}
