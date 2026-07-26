<?php

namespace App\Command;

use App\Service\AuthService;
use App\Service\MercureService;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:sse', description: 'SSE 定时推送守护进程，每10分钟推送 system.onlineCount')]
class SseCommand extends BaseCommand
{
  /** 推送间隔（秒） */
  private const PUSH_INTERVAL = 300;

  protected string $pidFile = 'var/run/sse.pid';
  protected string $channelName = 'sse';

  private AuthService $authService;
  private MercureService $mercureService;

  public function __construct(AuthService $authService, MercureService $mercureService)
  {
    parent::__construct();
    $this->authService = $authService;
    $this->mercureService = $mercureService;
  }

  protected function process(array $options = []): void
  {
    $this->note('SSE daemon started, pushing system.onlineCount every ' . self::PUSH_INTERVAL . 's');

    while (true) {
      $startTime = time();

      try {
        // 1. 清理超过 TTL 的过期在线用户 + 获取当前人数
        //    cleanStaleOnlineUsers 本身在人数变化时会推送，此处再显式推送一次确保每 10 分钟必达
        $count = $this->authService->cleanStaleOnlineUsers();

        // 2. 推送到 Mercure Hub（确保每个周期都推送，即使人数未变化）
        $this->mercureService->onlineCount($count);
        $this->info("Pushed system.onlineCount: {$count}");
      } catch (\Throwable $e) {
        $this->error('Failed to push online count: ' . $e->getMessage());
      }

      // 3. 等待下一个推送周期
      $elapsed = time() - $startTime;
      $sleepTime = max(1, self::PUSH_INTERVAL - $elapsed);
      sleep($sleepTime);
    }
  }
}
