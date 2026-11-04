import { useSse, SseEvents } from "./useSse";

export interface SysNoticeMessage {
  /** 通知标题 */
  title: string;
  /** 通知内容 */
  message: string;
  /** 通知类型 info | success | warning | error */
  type?: string;
}

let singleton: ReturnType<typeof createSysNoticeComposable> | null = null;

function createSysNoticeComposable() {
  const topic = SseEvents.SYSTEM_NOTIFICATION;
  const sse = useSse();

  let unsubscribe: (() => void) | null = null;

  const typeMap: Record<string, "info" | "success" | "warning" | "error"> = {
    info: "info",
    success: "success",
    warning: "warning",
    error: "error",
    danger: "error",
  };

  const handleNotification = (data: SysNoticeMessage) => {
    const { title, message, type = "info" } = data ?? {};

    if (!title && !message) {
      console.warn("[SysNotice] 收到空通知消息");
      return;
    }

    const msgType = typeMap[type] ?? "info";

    ElMessageBox.alert(message || "", title || "系统通知", {
      type: msgType,
      confirmButtonText: "确定",
      customClass: "sys-notice-dialog",
      dangerouslyUseHTMLString: true,
    }).catch(() => {
      // 用户关闭弹窗，正常行为，不需要额外处理
    });
  };

  const initialize = () => {
    sse.connect();
    unsubscribe = sse.on<SysNoticeMessage>(topic, handleNotification);
  };

  const cleanup = () => {
    if (unsubscribe) {
      unsubscribe();
      unsubscribe = null;
    }
  };

  return {
    isConnected: sse.isConnected,
    connectionState: sse.connectionState,
    initialize,
    cleanup,
  };
}

/**
 * 系统通知组合式函数（单例模式）
 * 订阅 system.notification SSE 事件，收到后弹出 ElMessageBox 显示
 */
export function useSysNotice() {
  if (!singleton) {
    singleton = createSysNoticeComposable();
  }
  return singleton;
}
