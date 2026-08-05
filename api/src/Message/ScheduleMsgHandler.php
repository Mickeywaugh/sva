<?php

namespace App\Message;

use App\Service\Logger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: ScheduleMsg::class)]
class ScheduleMsgHandler
{
  /** 统一日志频道 */
  private const CHANNEL = 'schedule';

  public function __construct() {}

  public function __invoke(ScheduleMsg $msg): void
  {
    try {
      match ($msg->getTransport()) {
        "task1" => $this->task1($msg),
        "task2" => $this->task2($msg),
        default => $this->error("ScheduleMsgHandler: unknown transport " . $msg->getTransport())
      };
    } catch (\Exception $e) {
      $this->error(sprintf("invoke transport %s failed with reason: %s", $msg->getTransport(), $e->getMessage()));
    }
  }

  public function task1(ScheduleMsg $msg): void
  {
    $this->info('定时任务 [task1] 开始执行');
  }

  public function task2(ScheduleMsg $msg): void
  {
    $this->info('定时任务 [task2] 开始执行');
  }

  /** info 级别日志，统一 schedule 频道 */
  private function info(string $message, array $context = []): void
  {
    Logger::log($message, $context, self::CHANNEL);
  }

  /** error 级别日志，统一 schedule 频道 */
  private function error(string $message, array $context = []): void
  {
    Logger::error($message, $context, self::CHANNEL);
  }
}
