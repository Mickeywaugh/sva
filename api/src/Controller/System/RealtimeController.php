<?php

namespace App\Controller\System;

use App\Controller\BaseController;
use App\Service\AuthService;
use App\Service\MercureService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * 实时订阅配置
 *
 * 前端拿到 url + token + topics 后，用 EventSource 直连 Mercure Hub，
 * 不再经由 PHP 转发 SSE 流（FrankenPHP 常驻 worker 下长连接代价高）。
 */
#[Route('system/realtime', name: 'system.realtime.')]
class RealtimeController extends BaseController
{
  /** 订阅凭证有效期（秒），需小于 Hub 端 jwt 生命周期 */
  private const TOKEN_TTL = 3600;
  /** 提前刷新的余量（秒），前端在到期前重建连接 */
  private const REFRESH_AHEAD = 60;

  private MercureService $mercureService;

  public function __construct(MercureService $_mercureService, AuthService $_authService)
  {
    parent::__construct($_authService);
    $this->mercureService = $_mercureService;
  }

  /**
   * 下发订阅配置：Hub 地址、订阅凭证、可订阅 topic 与事件名
   */
  #[Route('/config', name: 'config', methods: ['GET'])]
  public function config(): JsonResponse
  {
    $user = $this->getCurrUser();
    if (!$user) {
      return $this->error("未登录或登录状态已失效");
    }

    $topics = $this->mercureService->subscriptionTopics($user);

    try {
      $token = $this->mercureService->createSubscriberToken($topics);
    } catch (\Exception $e) {
      return $this->critical("订阅凭证签发失败:" . $e->getMessage());
    }

    return $this->success([
      'url' => $this->mercureService->getBrowserUrl(),
      'token' => $token,
      'topics' => $topics,
      'events' => [
        'dictChange' => MercureService::EVENT_DICT_CHANGE,
        'onlineCount' => MercureService::EVENT_ONLINE_COUNT,
        'systemNotification' => MercureService::EVENT_SYSTEM_NOTIFICATION,
        'userNotice' => MercureService::EVENT_USER_NOTICE,
        'userNoticeRevoke' => MercureService::EVENT_USER_NOTICE_REVOKE,
      ],
      'expiresIn' => self::TOKEN_TTL - self::REFRESH_AHEAD,
    ]);
  }
}
