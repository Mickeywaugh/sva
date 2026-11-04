import { AuthStorage } from "@/utils/auth";
import RealtimeAPI from "@/api/system/realtime";
import type { RealtimeConfig } from "@/api/system/realtime";

export interface UseSseOptions {
  debug?: boolean; // 是否在控制台打印调试日志
  /** 重连间隔基数，实际间隔 = min(基数 × 2^n, 最大间隔) */
  reconnectInterval?: number;
  maxReconnectInterval?: number; // 重连间隔上限(ms)
  maxReconnectAttempts?: number; // 最大重试次数，0 表示不限制
}

/**
 * SSE 事件名
 *
 * 与后端 App\Service\MercureService 的 EVENT_* 常量保持一致；
 * topic 是用户维度的（后端签发凭证时下发），事件名则是全局固定的。
 */
export const SseEvents = {
  /** 字典变更 */
  DICT_CHANGE: "dict.change",
  /** 在线人数 */
  ONLINE_COUNT: "system.onlineCount",
  /** 系统通知 */
  SYSTEM_NOTIFICATION: "system.notification",
  /** 用户新通知 */
  USER_NOTICE: "user.notice",
  /** 用户通知撤回 */
  USER_NOTICE_REVOKE: "user.noticeRevoke",
} as const;

const ALL_EVENT_NAMES: string[] = Object.values(SseEvents);

type EventHandler = (data: unknown) => void;

export enum SseConnectionState {
  DISCONNECTED = "DISCONNECTED", // 未连接
  CONNECTING = "CONNECTING", // 连接中
  CONNECTED = "CONNECTED", // 已连接
}

let globalInstance: ReturnType<typeof createSseConnection> | null = null;

/**
 * 基于 EventSource 直连 Mercure Hub 的连接管理
 *
 * 鉴权流程：后端 /api/v1/system/realtime/config 下发 url + token + topics，
 * 前端拼接 ?topic=...&authorization=<jwt> 后建立连接，私有的 Update 只有
 * 持有对应 topic 订阅权限的 JWT 才能收到。
 */
function createSseConnection(options: UseSseOptions = {}) {
  const config = {
    debug: options.debug ?? false,
    reconnectInterval: options.reconnectInterval ?? 5000, // 首次重连等 5s，之后翻倍
    maxReconnectInterval: options.maxReconnectInterval ?? 120000, // 重连间隔最大 2min
    maxReconnectAttempts: options.maxReconnectAttempts ?? 0, // 默认不限制
  };

  const connectionState = ref<SseConnectionState>(SseConnectionState.DISCONNECTED);
  const isConnected = computed(() => connectionState.value === SseConnectionState.CONNECTED);

  let eventSource: EventSource | null = null;
  let refreshTimer: ReturnType<typeof setTimeout> | null = null;
  let reconnectTimer: ReturnType<typeof setTimeout> | null = null;
  let isManualDisconnect = false; // 主动断开则不重连
  let reconnectAttempts = 0;
  let currentReconnectInterval = config.reconnectInterval;

  const eventHandlers = new Map<string, Set<EventHandler>>();

  const log = (...args: unknown[]) => {
    if (config.debug) {
      console.debug("[SSE]", ...args);
    }
  };
  const logError = (...args: unknown[]) => console.error("[SSE]", ...args);

  const clearTimer = (timer: ReturnType<typeof setTimeout> | null) => {
    if (timer) clearTimeout(timer);
    return null;
  };

  const resetReconnectState = () => {
    reconnectAttempts = 0;
    currentReconnectInterval = config.reconnectInterval;
  };

  const advanceReconnectState = () => {
    currentReconnectInterval = Math.min(currentReconnectInterval * 2, config.maxReconnectInterval);
  };

  /** 校验后端下发的事件名与前端常量是否一致（仅提示，不阻断连接） */
  const assertEventNames = (remote: RealtimeConfig) => {
    const remoteNames = Object.values(remote.events ?? {});
    const localNames: string[] = ALL_EVENT_NAMES;
    const mismatch = remoteNames.filter((name) => !localNames.includes(name));
    if (mismatch.length) {
      console.warn("[SSE] 后端事件名与前端常量不一致，可能导致部分事件丢失:", mismatch);
    }
  };

  const dispatch = (eventName: string, raw: string) => {
    if (!raw) return;
    let payload: unknown = raw;
    try {
      payload = JSON.parse(raw);
    } catch {
      // 非 JSON 数据按原始文本透传
    }

    const handlers = eventHandlers.get(eventName);
    handlers?.forEach((handler) => {
      try {
        handler(payload);
      } catch (error) {
        logError(`事件[${eventName}]处理失败:`, error);
      }
    });

    log(`收到事件[${eventName}]:`, payload);
  };

  /** 拼接 Hub 订阅地址：topic 逐个传入，authorization 使用后端签发的 JWT */
  const buildUrl = (remote: RealtimeConfig) => {
    const params = remote.topics.map((topic) => `topic=${encodeURIComponent(topic)}`);
    params.push(`authorization=${encodeURIComponent(remote.token)}`);
    const separator = remote.url.includes("?") ? "&" : "?";
    return `${remote.url}${separator}${params.join("&")}`;
  };

  const closeEventSource = () => {
    if (eventSource) {
      eventSource.close();
      eventSource = null;
    }
  };

  const scheduleTokenRefresh = (expiresIn: number) => {
    refreshTimer = clearTimer(refreshTimer);
    // 凭证到期前主动用新凭证重建连接，避免 Hub 返回 401 后静默失败
    const delay = Math.max(expiresIn, 60) * 1000;
    refreshTimer = setTimeout(() => {
      log("订阅凭证即将过期，重建连接");
      closeEventSource();
      connectionState.value = SseConnectionState.DISCONNECTED;
      connect();
    }, delay);
  };

  const openEventSource = (remote: RealtimeConfig) => {
    closeEventSource();

    const es = new EventSource(buildUrl(remote));
    eventSource = es;

    es.onopen = () => {
      connectionState.value = SseConnectionState.CONNECTED;
      resetReconnectState();
      scheduleTokenRefresh(remote.expiresIn);
      log("已连接 Mercure Hub:", remote.url);
    };

    es.onerror = () => {
      // EventSource 自身会按 retry 重试；只有 CLOSED 才需要带新凭证手动重连
      if (es.readyState === EventSource.CLOSED) {
        log("SSE 连接被关闭（可能是凭证失效或 Hub 不可达）");
        closeEventSource();
        connectionState.value = SseConnectionState.DISCONNECTED;
        scheduleReconnect();
      } else {
        connectionState.value = SseConnectionState.CONNECTING;
      }
    };

    ALL_EVENT_NAMES.forEach((eventName) => {
      es.addEventListener(eventName, (event) => dispatch(eventName, (event as MessageEvent).data));
    });
    es.onmessage = (event) => dispatch("message", event.data);
  };

  const scheduleReconnect = () => {
    if (isManualDisconnect) return;
    if (config.maxReconnectAttempts > 0 && reconnectAttempts >= config.maxReconnectAttempts) {
      log(`已达到最大重试次数 ${config.maxReconnectAttempts}，停止重连`);
      return;
    }

    reconnectAttempts++;
    log(`将在 ${currentReconnectInterval}ms 后重试（${reconnectAttempts}）`);

    reconnectTimer = clearTimer(reconnectTimer);
    reconnectTimer = setTimeout(() => {
      connect();
      advanceReconnectState();
    }, currentReconnectInterval);
  };

  /** 连接 Mercure Hub：先取订阅配置，再建立 EventSource */
  const connect = async () => {
    isManualDisconnect = false;

    if (connectionState.value !== SseConnectionState.DISCONNECTED) {
      log("SSE 已连接或正在连接，跳过重复连接");
      return;
    }

    if (!AuthStorage.getAccessToken()) {
      log("未检测到有效令牌，跳过 SSE 连接");
      return;
    }

    connectionState.value = SseConnectionState.CONNECTING;
    try {
      const remote = await RealtimeAPI.getConfig();
      // 主动断开可能在等待配置期间发生，避免重新建立连接
      if (isManualDisconnect) {
        connectionState.value = SseConnectionState.DISCONNECTED;
        return;
      }
      assertEventNames(remote);
      openEventSource(remote);
    } catch (error) {
      logError("获取订阅凭证失败:", error);
      connectionState.value = SseConnectionState.DISCONNECTED;
      scheduleReconnect();
    }
  };

  /** 订阅事件，返回取消函数 */
  const on = <T = unknown>(eventName: string, handler: (data: T) => void): (() => void) => {
    if (!eventHandlers.has(eventName)) {
      eventHandlers.set(eventName, new Set());
    }
    const wrappedHandler: EventHandler = (data) => handler(data as T);
    eventHandlers.get(eventName)!.add(wrappedHandler);

    return () => {
      const handlers = eventHandlers.get(eventName);
      if (handlers) {
        handlers.delete(wrappedHandler);
        if (handlers.size === 0) {
          eventHandlers.delete(eventName);
        }
      }
    };
  };

  /** 主动断开，不会触发重连 */
  const disconnect = () => {
    isManualDisconnect = true;
    refreshTimer = clearTimer(refreshTimer);
    reconnectTimer = clearTimer(reconnectTimer);
    closeEventSource();
    connectionState.value = SseConnectionState.DISCONNECTED;
    log("SSE 连接已断开");
  };

  /** 登出时调用，断开并释放所有资源 */
  const cleanup = () => {
    disconnect();
    eventHandlers.clear();
    resetReconnectState();
    log("SSE 资源已清理");
  };

  return {
    connectionState: readonly(connectionState),
    isConnected,
    connect,
    disconnect,
    cleanup,
    on,
  };
}

export function useSse(options: UseSseOptions = {}) {
  if (!globalInstance) {
    globalInstance = createSseConnection(options);
  }
  return globalInstance;
}

/**
 * 登出时清理连接
 *
 * 注意：保留单例引用，避免各 composable 持有旧实例导致重新登录后订阅失效
 */
export function cleanupSse() {
  globalInstance?.cleanup();
}
