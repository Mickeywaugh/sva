import { useDictSync } from "./useDictSync";
import { useOnlineCount } from "./useOnlineCount";
import { useHeartbeat } from "./useHeartbeat";
import { useSysNotice } from "./useSysNotice";
import { cleanupSse } from "./useSse";

/**
 * 初始化所有 SSE 服务
 */
export function setupSse() {
  const dictSync = useDictSync();
  dictSync.initialize();

  const onlineCount = useOnlineCount();
  onlineCount.initialize();

  const sysNotice = useSysNotice();
  sysNotice.initialize();

  const heartbeat = useHeartbeat();
  heartbeat.start();
}

/**
 * 清理所有 SSE 连接
 */
export function cleanupSseServices() {
  const dictSync = useDictSync();
  dictSync.cleanup();

  const onlineCount = useOnlineCount();
  onlineCount.cleanup();

  const sysNotice = useSysNotice();
  sysNotice.cleanup();

  const heartbeat = useHeartbeat();
  heartbeat.stop();

  cleanupSse();
}

export { useDictSync } from "./useDictSync";
export { useOnlineCount } from "./useOnlineCount";
export { useHeartbeat } from "./useHeartbeat";
export { useSysNotice } from "./useSysNotice";
export { useSse, cleanupSse, SseConnectionState, SseEvents } from "./useSse";
export type { DictMessage, DictChangeMessage, DictChangeCallback } from "./useDictSync";
export type { SysNoticeMessage } from "./useSysNotice";
