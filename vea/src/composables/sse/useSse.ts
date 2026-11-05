import AuthAPI from "@/api/auth";
import type { SseCredential } from "@/api/auth";
import { AuthStorage } from "@/utils/auth";

export interface UseSseOptions {
  /** Mercure Hub 地址覆盖（默认取 VITE_MERCURE_URL） */
  url?: string;
  debug?: boolean; // 是否在控制台打印调试日志
  connectionTimeout?: number; // 连接超时时间(ms)
  /** 重连间隔基数，实际间隔 = min(基数 × 2^n, 最大间隔) */
  reconnectInterval?: number;
  maxReconnectInterval?: number; // 重连间隔上限(ms)
  maxReconnectAttempts?: number; // 最大重试次数，超过后停止重连
}

type EventHandler = (data: unknown) => void;

type SseParseState = {
  currentEvent: string;
  currentData: string;
  buffer: string;
};

export enum SseConnectionState {
  DISCONNECTED = "DISCONNECTED", // 未连接
  CONNECTING = "CONNECTING", // 连接中
  CONNECTED = "CONNECTED", // 已连接
}

/** Mercure Hub 的标准订阅路径（MERCURE_PUBLIC_URL 与 VITE_MERCURE_URL 都指向它） */
const MERCURE_HUB_PATH = "/.well-known/mercure";

let globalInstance: ReturnType<typeof createSseConnection> | null = null;

/**
 * 把 VITE_MERCURE_URL 归一化成完整订阅地址：
 * - 只配了主机/端口（如 http://10.2.1.159:3000）→ 补 /.well-known/mercure
 * - 配了完整路径 → 原样使用
 * - 没配 → 同源 /.well-known/mercure（由网关反代到 hub）
 */
function resolveHubUrl(override?: string): string {
  const configured = (override || (import.meta.env.VITE_MERCURE_URL as string) || "").trim();
  if (configured === "") {
    return `${window.location.origin}${MERCURE_HUB_PATH}`;
  }

  const base = configured.replace(/\/+$/, "");
  return base.endsWith(MERCURE_HUB_PATH) ? base : `${base}${MERCURE_HUB_PATH}`;
}

function createSseConnection(options: UseSseOptions = {}) {
  const config = {
    debug: options.debug ?? false,
    connectionTimeout: options.connectionTimeout ?? 10000, // 连接超时 10s
    reconnectInterval: options.reconnectInterval ?? 5000, // 首次重连等 5s，之后翻倍
    maxReconnectInterval: options.maxReconnectInterval ?? 120000, // 重连间隔最大 2min
    maxReconnectAttempts: options.maxReconnectAttempts ?? 10, // 最多重试 10 次
  };

  /** Hub 地址（可由调用方覆盖，否则读 VITE_MERCURE_URL） */
  const hubUrl = resolveHubUrl(options.url);

  const connectionState = ref<SseConnectionState>(SseConnectionState.DISCONNECTED);
  const isConnected = computed(() => connectionState.value === SseConnectionState.CONNECTED);

  let abortController: AbortController | null = null;
  let connectionTimeoutTimer: ReturnType<typeof setTimeout> | null = null;
  let reader: ReadableStreamDefaultReader<Uint8Array> | null = null;
  let isManualDisconnect = false; // 主动断开则不重连
  let reconnectTimer: ReturnType<typeof setTimeout> | null = null;
  let reconnectAttempts = 0;
  let currentReconnectInterval = config.reconnectInterval;
  // Mercure 1.0 续传游标：最后一次收到的事件 id（SSE 的 id: 字段）。
  // 重连时作为 last_event_id 回传，hub 从该游标续发，避免断线期间的事件空洞。
  // 语义是 at-least-once：断线重连可能重复派发同一事件，处理器需幂等。
  let lastEventId: string | null = null;

  const eventHandlers = new Map<string, Set<EventHandler>>();

  const log = (...args: unknown[]) => {
    if (config.debug) {
      console.debug("[SSE]", ...args);
    }
  };
  const logError = (...args: unknown[]) => console.error("[SSE]", ...args);
  const logWarn = (...args: unknown[]) => console.warn("[SSE]", ...args);

  const clearTimer = (timer: typeof connectionTimeoutTimer) => {
    if (timer) {
      clearTimeout(timer);
      return null;
    }
    return timer;
  };

  /**
   * 释放当前读流。
   * cancel() 在流已出错时会 reject（未处理会产生 unhandledrejection 报错），这里统一吞掉；
   * 也必须把 reader / abortController 置空，否则下次 connect 会拿到失效的读端。
   */
  const releaseStream = () => {
    const currentReader = reader;
    reader = null;
    currentReader?.cancel().catch(() => { });
    abortController = null;
  };

  const resetReconnectState = () => {
    reconnectAttempts = 0;
    currentReconnectInterval = config.reconnectInterval;
  };

  const advanceReconnectState = () => {
    currentReconnectInterval = Math.min(currentReconnectInterval * 2, config.maxReconnectInterval);
  };

  // 分发一条完整的 SSE 事件
  const flushSseEvent = (eventName: string, data: string) => {
    if (!data) return;
    const handlers = eventHandlers.get(eventName);
    if (handlers) {
      try {
        const parsed = JSON.parse(data);
        handlers.forEach((handler) => handler(parsed));
      } catch {
        handlers.forEach((handler) => handler(data));
      }
    }
    log(`收到事件[${eventName}]:`, data);
  };

  // 解析单行 SSE 文本并更新当前事件状态
  const handleSseLine = (line: string, state: SseParseState) => {
    if (line.startsWith(":")) return;
    if (line.startsWith("event:")) {
      state.currentEvent = line.slice(6).trim() || "message";
      return;
    }
    // 记录事件 id 作为续传游标（Mercure 1.0 的 id: 字段）
    if (line.startsWith("id:")) {
      const id = line.slice(3).trim();
      if (id) lastEventId = id;
      return;
    }
    if (line.startsWith("data:")) {
      const dataLine = line.slice(5).trim();
      state.currentData = state.currentData ? `${state.currentData}\n${dataLine}` : dataLine;
      return;
    }
    if (line === "") {
      flushSseEvent(state.currentEvent, state.currentData);
      state.currentEvent = "message";
      state.currentData = "";
    }
  };

  // 持续读取 SSE 流并按行解析
  const consumeSseStream = async (streamReader: ReadableStreamDefaultReader<Uint8Array>) => {
    const decoder = new TextDecoder();
    const state: SseParseState = { currentEvent: "message", currentData: "", buffer: "" };

    while (true) {
      const { done, value } = await streamReader.read();
      if (done) {
        log("SSE 连接已关闭");
        return;
      }

      state.buffer += decoder.decode(value, { stream: true });
      const lines = state.buffer.split("\n");
      state.buffer = lines.pop() || "";

      for (const line of lines) {
        handleSseLine(line, state);
      }
    }
  };

  // 指数退避重连
  const scheduleReconnect = () => {
    if (isManualDisconnect) return;
    if (config.maxReconnectAttempts > 0 && reconnectAttempts >= config.maxReconnectAttempts) {
      log(`已达到最大重试次数 ${config.maxReconnectAttempts}，停止重连`);
      return;
    }

    reconnectAttempts++;
    log(`将在 ${currentReconnectInterval}ms 后重试（${reconnectAttempts}）`);

    reconnectTimer = setTimeout(() => {
      connect();
      advanceReconnectState();
    }, currentReconnectInterval);
  };

  /**
   * 拼订阅地址：match 是 Mercure 1.0 的精确匹配参数（可重复）。
   * 1.0 禁止把访问令牌放在 URL 里，令牌由 fetch 的 Authorization 头携带。
   */
  const buildSubscribeUrl = (credential: SseCredential) => {
    const params = credential.topics.map((topic) => `match=${encodeURIComponent(topic)}`);
    // 续传游标：hub 支持 last_event_id 查询参数，与 SSE 的 Last-Event-ID 头等价
    if (lastEventId) {
      params.push(`last_event_id=${encodeURIComponent(lastEventId)}`);
    }

    return `${hubUrl}?${params.join("&")}`;
  };

  /**
   * 网络恢复 / 用户切回页面时的自愈：断线久了重试次数可能已用尽（maxReconnectAttempts），
   * 这里归零并立即重连一次，避免用户离开一会儿后通知/字典同步永久收不到。
   */
  const resume = () => {
    if (isManualDisconnect || document.hidden) return;
    if (connectionState.value === SseConnectionState.CONNECTED) return;
    resetReconnectState();
    connect();
  };
  const handleVisibilityChange = () => {
    if (!document.hidden) resume();
  };
  window.addEventListener("online", resume);
  document.addEventListener("visibilitychange", handleVisibilityChange);

  // 建立 SSE 连接：先向后端领订阅凭证，再直连 hub
  const connect = async () => {
    isManualDisconnect = false;

    if (connectionState.value !== SseConnectionState.DISCONNECTED) {
      log(
        connectionState.value === SseConnectionState.CONNECTED
          ? "SSE 已连接，跳过重复连接"
          : "SSE 正在连接中，跳过重复连接"
      );
      return;
    }

    if (!AuthStorage.getAccessToken()) {
      log("未检测到有效令牌，跳过 SSE 连接");
      return;
    }

    connectionState.value = SseConnectionState.CONNECTING;

    // 领凭证 + 建流共用同一个超时，避免请求悬挂
    connectionTimeoutTimer = setTimeout(() => {
      if (connectionState.value === SseConnectionState.CONNECTING) {
        log("SSE 连接超时");
        disconnect();
      }
    }, config.connectionTimeout);

    try {
      const credential = await AuthAPI.getSseToken();
      if (isManualDisconnect) return;
      if (!credential?.token || !Array.isArray(credential.topics)) {
        throw new Error("订阅凭证无效");
      }

      abortController = new AbortController();

      //https 页面直连 http hub 会被浏览器按混合内容拦截，表现为 "Failed to fetch"
      if (window.location.protocol === "https:" && hubUrl.startsWith("http://")) {
        console.warn("[SSE] 页面是 https 而 hub 是 http，浏览器会拦截该请求：", hubUrl);
      }

      log("正在连接 Mercure Hub...", lastEventId ? `从事件 ${lastEventId} 续订` : "无游标（首次连接）");

      const response = await fetch(buildSubscribeUrl(credential), {
        method: "GET",
        headers: {
          Accept: "text/event-stream",
          // Mercure 1.0：访问令牌通过 Authorization 头传递（禁止放 URL）
          Authorization: `Bearer ${credential.token}`,
        },
        signal: abortController.signal,
        // 令牌走请求头，不依赖 Cookie；跨域时 hub 需允许 Authorization 头的预检
        credentials: "omit",
      });

      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }

      connectionTimeoutTimer = clearTimer(connectionTimeoutTimer);
      connectionState.value = SseConnectionState.CONNECTED;
      resetReconnectState();
      log("SSE 连接已建立", hubUrl);

      const streamReader = response.body?.getReader();
      if (!streamReader) return;
      reader = streamReader;
      await consumeSseStream(streamReader);

      // 事件流被 hub 关闭（token 过期、网络中断等）：进入重连，重新领凭证
      if (!isManualDisconnect) {
        connectionState.value = SseConnectionState.DISCONNECTED;
        scheduleReconnect();
      }
    } catch (err: unknown) {
      connectionTimeoutTimer = clearTimer(connectionTimeoutTimer);
      //主动断开（登出 / 清理 / 连接超时）：abort 正在读取的流会让 read() 抛
      //TypeError('Error in input stream')，这是预期路径，不打错误日志也不重连
      if (isManualDisconnect) {
        log("SSE 连接已主动断开");
        return;
      }
      connectionState.value = SseConnectionState.DISCONNECTED;
      //读流被 Hub / 网关掐断（TypeError: Error in input stream）是长连接的常态，
      //客户端会自动重连，降级成 warn，避免每次断线都在控制台报错；建连本身失败才用 error
      if (err instanceof TypeError) {
        logWarn("SSE 事件流中断，将自动重连：", err.message);
      } else if (err instanceof Error && err.name === "AbortError") {
        log("SSE 连接已中断（abort）");
      } else {
        logError("SSE 连接错误:", err);
      }
      scheduleReconnect();
    } finally {
      //流已结束或出错：释放读端，避免残留失效 reader 影响下次连接
      releaseStream();
    }
  };

  // 订阅事件，返回取消函数
  const on = <T = unknown>(eventName: string, handler: (data: T) => void): (() => void) => {
    if (!eventHandlers.has(eventName)) {
      eventHandlers.set(eventName, new Set());
    }
    const wrappedHandler: EventHandler = (data) => handler(data as T);
    eventHandlers.get(eventName)!.add(wrappedHandler);
    log(`已订阅事件: ${eventName}`);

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

  // 主动断开，不会触发重连
  const disconnect = () => {
    isManualDisconnect = true;
    connectionTimeoutTimer = clearTimer(connectionTimeoutTimer);
    reconnectTimer = clearTimer(reconnectTimer);
    //先 abort 让悬挂的 read() 结束，再释放读端（cancel 的 rejection 在 releaseStream 里吞掉）
    abortController?.abort();
    releaseStream();
    connectionState.value = SseConnectionState.DISCONNECTED;
    log("SSE 连接已断开");
  };

  // 登出时调用，断开并释放所有资源
  const cleanup = () => {
    disconnect();
    window.removeEventListener("online", resume);
    document.removeEventListener("visibilitychange", handleVisibilityChange);
    eventHandlers.clear();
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

export function cleanupSse() {
  if (globalInstance) {
    globalInstance.cleanup();
    globalInstance = null;
  }
}
