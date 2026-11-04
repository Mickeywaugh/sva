<?php

namespace App\Service;

use App\Entity\System\SysUser;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Mercure 推送服务
 *
 * 前端通过 EventSource 直连 Mercure Hub，凭证由 {@see createSubscriberToken()} 签发。
 * 所有消息均以 private 方式推送，订阅方必须持有包含对应 topic 的 JWT。
 */
class MercureService
{
  /** 字典变更事件（topic 与 event 同名） */
  public const EVENT_DICT_CHANGE = 'dict.change';
  /** 在线人数事件 */
  public const EVENT_ONLINE_COUNT = 'system.onlineCount';
  /** 系统通知事件 */
  public const EVENT_SYSTEM_NOTIFICATION = 'system.notification';
  /** 用户新通知事件：一条消息可对应多个用户 topic，靠 topic 隔离可见范围 */
  public const EVENT_USER_NOTICE = 'user.notice';
  /** 用户通知撤回事件 */
  public const EVENT_USER_NOTICE_REVOKE = 'user.noticeRevoke';

  /** 用户专属 topic 后缀 */
  private const USER_TOPIC_NOTICES = 'notices';
  private const USER_TOPIC_NOTICE_REVOKE = 'noticeRevoke';

  private HubInterface $hub;

  public function __construct(HubInterface $mercureHub)
  {
    $this->hub = $mercureHub;
  }

  /**
   * 推送消息到 Mercure Hub
   *
   * @param string|string[] $topics  订阅主题，如 "dict.change" 或 ["user.1.notices"]
   * @param mixed           $data    要推送的数据（自动 json_encode）
   * @param bool            $private 是否为私有消息（默认 true，订阅需 JWT）
   * @param string|null     $id      消息唯一 ID
   * @param int|null        $retry   重连建议间隔（毫秒）
   * @param string|null     $type    SSE event 名称，默认取第一个 topic
   */
  public function publish(
    array|string $topics,
    mixed $data,
    bool $private = true,
    ?string $id = null,
    ?int $retry = null,
    ?string $type = null,
  ): string {
    $jsonData = is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE);

    $topicArray = array_values(array_filter((array) $topics, fn($topic) => $topic !== ''));
    if (!$topicArray) {
      // 没有有效 topic 时不调用 Hub，避免产生无效 Update
      return '';
    }

    $update = new Update(
      topics: $topicArray,
      data: $jsonData,
      private: $private,
      id: $id,
      type: $type ?? ($topicArray[0] ?? null),
      retry: $retry,
    );

    return $this->hub->publish($update);
  }

  /**
   * 推送字典变更通知
   */
  public function dictChange(string $dictCode): string
  {
    return $this->publish(
      topics: self::EVENT_DICT_CHANGE,
      data: [
        "timestamp" => time(),
        "dictCode" => $dictCode,
      ],
      type: self::EVENT_DICT_CHANGE,
    );
  }

  /**
   * 推送在线人数更新
   */
  public function onlineCount(int $count): string
  {
    return $this->publish(
      topics: self::EVENT_ONLINE_COUNT,
      data: ["count" => $count],
      type: self::EVENT_ONLINE_COUNT,
    );
  }

  /**
   * 推送系统通知
   */
  public function systemNotification(string $title, string $message, string $type = "info"): string
  {
    return $this->publish(
      topics: self::EVENT_SYSTEM_NOTIFICATION,
      data: [
        "title" => $title,
        "message" => $message,
        "type" => $type,
        "timestamp" => time(),
      ],
      type: self::EVENT_SYSTEM_NOTIFICATION,
    );
  }

  /**
   * 推送用户新通知
   *
   * @param int|string|array $userIds 收件人 ID（可批量，一次 Update 携带多个 topic）
   */
  public function userNotice(int|string|array $userIds, array $noticeData): string
  {
    return $this->publish(
      topics: $this->userTopics($userIds, self::USER_TOPIC_NOTICES),
      data: $noticeData,
      type: self::EVENT_USER_NOTICE,
    );
  }

  /**
   * 推送通知撤回
   *
   * @param int|string|array $userIds  收件人 ID（可批量）
   * @param int              $noticeId 被撤回的通知 ID
   */
  public function noticeRevoke(int|string|array $userIds, int $noticeId): string
  {
    return $this->publish(
      topics: $this->userTopics($userIds, self::USER_TOPIC_NOTICE_REVOKE),
      data: [
        "id" => $noticeId,
        "timestamp" => time(),
      ],
      type: self::EVENT_USER_NOTICE_REVOKE,
    );
  }

  /**
   * 当前用户可订阅的 topic 列表（系统级 + 用户专属）
   */
  public function subscriptionTopics(SysUser $user): array
  {
    return array_values(array_unique([
      self::EVENT_DICT_CHANGE,
      self::EVENT_ONLINE_COUNT,
      self::EVENT_SYSTEM_NOTIFICATION,
      ...$this->userTopics($user->getId(), self::USER_TOPIC_NOTICES),
      ...$this->userTopics($user->getId(), self::USER_TOPIC_NOTICE_REVOKE),
    ]));
  }

  /**
   * 签发 Mercure 订阅凭证（仅含 subscribe 权限）
   *
   * @param string[] $topics 允许订阅的 topic
   */
  public function createSubscriberToken(array $topics): string
  {
    $factory = $this->hub->getFactory();
    if (!$factory) {
      throw new \RuntimeException('Mercure Hub 未配置 JWT 工厂，无法签发订阅凭证');
    }

    return $factory->create(array_values($topics), []);
  }

  /**
   * 浏览器直连 Hub 的地址（前端 EventSource 使用）
   */
  public function getBrowserUrl(): string
  {
    return $_ENV['MERCURE_BROWSER_URL']
      ?? $_SERVER['MERCURE_BROWSER_URL']
      ?? $_ENV['MERCURE_HUB_URL']
      ?? $this->hub->getPublicUrl();
  }

  /**
   * 组装用户专属 topic
   *
   * @return string[]
   */
  private function userTopics(int|string|array $userIds, string $suffix): array
  {
    $ids = array_filter(array_map('strval', (array) $userIds), fn($id) => $id !== '');

    return array_map(fn($id) => "user.{$id}.{$suffix}", array_values($ids));
  }
}
