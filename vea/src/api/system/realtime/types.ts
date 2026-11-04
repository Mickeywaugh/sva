/**
 * Mercure 订阅配置
 */
export interface RealtimeConfig {
  /** Mercure Hub 地址（浏览器可访问，EventSource 直连） */
  url: string;
  /** 订阅凭证（JWT，仅含 subscribe 权限） */
  token: string;
  /** 允许订阅的 topic 列表 */
  topics: string[];
  /** 事件名映射（SSE event 字段） */
  events: RealtimeEvents;
  /** 凭证剩余有效时间（秒），到期前需重建连接 */
  expiresIn: number;
}

/**
 * SSE 事件名
 */
export interface RealtimeEvents {
  /** 字典变更 */
  dictChange: string;
  /** 在线人数 */
  onlineCount: string;
  /** 系统通知 */
  systemNotification: string;
  /** 用户新通知 */
  userNotice: string;
  /** 用户通知撤回 */
  userNoticeRevoke: string;
}
