import request from "@/utils/request";
import type { RealtimeConfig } from "./types";

const REALTIME_BASE_URL = "/api/v1/system/realtime";

const RealtimeAPI = {
  /**
   * 获取 Mercure 订阅配置
   *
   * 后端签发仅含 subscribe 权限的 JWT，前端用 EventSource 直连 Hub
   */
  getConfig() {
    return request<unknown, RealtimeConfig>({
      url: `${REALTIME_BASE_URL}/config`,
      method: "get",
    });
  },
};

export default RealtimeAPI;

export * from "./types";
