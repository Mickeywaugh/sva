<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

class MercureService
{
  private HubInterface $hub;
  private LoggerInterface $logger;

  public function __construct(HubInterface $mercureHub, LoggerInterface $logger)
  {
    $this->hub = $mercureHub;
    $this->logger = $logger;
  }

  /**
   * 推送消息到 Mercure Hub
   *
   * @param string|string[] $topics 订阅主题，如 "dict.change" 或 ["dict.change", "system.onlineCount"]
   * @param mixed           $data   要推送的数据（自动 json_encode）
   * @param bool            $private 是否为私有消息
   * @param string|null     $id     消息唯一 ID
   * @param int|null        $retry  重连建议间隔（毫秒）
   */
  public function publish(
    array|string $topics,
    mixed $data,
    bool $private = false,
    ?string $id = null,
    ?int $retry = null,
  ): string {
    //json_encode 碰到非法 UTF-8 会返回 false，而 Update::$data 声明的是 string，会直接 TypeError；
    //用 JSON_INVALID_UTF8_SUBSTITUTE 把坏字节换成 U+FFFD，再兜一层空对象
    $jsonData = is_string($data)
      ? $data
      : (json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}');

    $topicArray = array_values((array) $topics);
    //type 就是订阅端收到的 SSE `event:` 名（Mercure 1.0 原样透传，不必等于是 topic）。
    //"mercure" 是 hub 自身订阅事件的保留值，发布时带它会被 1.0 hub 以 400 拒绝，这里剔除
    $type = $topicArray[0] ?? null;
    if ($type === 'mercure') $type = null;

    $update = new Update(
      topics: $topics,
      data: $jsonData,
      private: $private,
      id: $id,
      type: $type,
      retry: $retry,
    );

    try {
      return $this->hub->publish($update);
    } catch (\Throwable $e) {
      // SSE 只是通知通道：Hub 不可达或令牌被拒（401/403/404）时不能连累登录、心跳、字典保存等业务请求
      // 底层原因（HTTP 状态、Hub 返回的 invalid_token 说明）在 previous 里，记录下来便于排查
      $this->logger->error('Mercure publish failed: {message}', [
        'message' => $e->getMessage(),
        'reason' => $e->getPrevious()?->getMessage(),
        'topics' => $topicArray,
        'exception' => $e,
      ]);

      return '';
    }
  }

  /**
   * 推送字典变更通知
   */
  public function dictChange(string $dictCode): string
  {
    return $this->publish(
      topics: "dict.change",
      data: [
        "timestamp" => time(),
        "dictCode" => $dictCode,
      ]
    );
  }

  /**
   * 推送在线人数更新
   */
  public function onlineCount(int $count): string
  {
    return $this->publish(
      topics: "system.onlineCount",
      data: ["count" => $count],
    );
  }

  /**
   * 推送系统通知
   */
  public function systemNotification(string $title, string $message, string $type = "info"): string
  {
    return $this->publish(
      topics: "system.notification",
      data: [
        "title" => $title,
        "message" => $message,
        "type" => $type,
        "timestamp" => time(),
      ],
    );
  }

  /**
   * 推送用户通知
   *
   * @param int|string $userId 用户 ID
   */
  public function userNotice(int|string $userId, array $noticeData): string
  {
    return $this->publish(
      topics: "user.{$userId}.notices",
      data: $noticeData,
    );
  }

  /**
   * 推送通知撤回
   *
   * @param int|string $userId 用户 ID
   * @param int        $noticeId 要撤回的通知 ID
   */
  public function noticeRevoke(int|string $userId, int $noticeId): string
  {
    return $this->publish(
      topics: "user.{$userId}.noticeRevoke",
      data: ["id" => $noticeId],
    );
  }

  /**
   * 广播通知撤回（全站）
   *
   * 固定 topic `system.noticeRevoke`：一次发布即可覆盖所有在线用户，
   * 客户端按 id 从通知列表移除，列表里没有该 id 的直接忽略。
   * 相比按接收人逐个定向，避免了全员公告产生 N 次 hub 发布。
   */
  public function systemNoticeRevoke(int $noticeId): string
  {
    return $this->publish(
      topics: "system.noticeRevoke",
      data: ["id" => $noticeId],
    );
  }
}
