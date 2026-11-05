import request from "@/utils/request";
import type { LoginRequest, LoginResponse, CaptchaInfo } from "./types";

const AUTH_BASE_URL = "/api/v1/system/auth";

const AuthAPI = {
  /** 登录接口*/
  login(data: LoginRequest) {
    const payload: Pick<
      LoginRequest,
      "username" | "password" | "captchaId" | "captchaCode" | "tenantId"
    > = {
      username: data.username,
      password: data.password,
      captchaId: data.captchaId,
      captchaCode: data.captchaCode,
    };

    // tenantId 可选，仅在提供时包含（多租户功能）
    if (typeof data.tenantId !== "undefined") {
      payload.tenantId = data.tenantId;
    }

    return request<unknown, LoginResponse>({
      url: `${AUTH_BASE_URL}/login`,
      method: "post",
      data: payload,
    });
  },

  /** 切换租户(平台用户) - 返回新的 token */
  switchTenant(tenantId: number) {
    return request<unknown, LoginResponse>({
      url: `${AUTH_BASE_URL}/switch-tenant`,
      method: "post",
      params: { tenantId },
    });
  },

  /** 刷新 token 接口*/
  refreshToken(refreshToken: string) {
    return request<unknown, LoginResponse>({
      url: `${AUTH_BASE_URL}/refresh-token`,
      method: "post",
      params: { refreshToken },
      headers: {
        Authorization: "no-auth",
      },
    });
  },

  /** 退出登录接口 */
  logout() {
    return request({
      url: `${AUTH_BASE_URL}/logout`,
      method: "delete",
    });
  },

  /** 获取验证码接口*/
  getCaptcha() {
    return request<unknown, CaptchaInfo>({
      url: `${AUTH_BASE_URL}/captcha`,
      method: "get",
    });
  },

  heartbeat() {
    return request<unknown, any>({
      url: `${AUTH_BASE_URL}/heartbeat`,
      method: "get",
    });
  },

  /**
   * 获取 SSE 订阅凭证：前端拿到后直连 Mercure Hub，不再经过 PHP 代理。
   *
   * 返回 token（Mercure 1.0 访问令牌，含 authorization_details）与 topics 列表，
   * 前端拼 `{hub}?match=...` 并以 `Authorization: Bearer <token>` 建立事件流。
   */
  getSseToken() {
    return request<unknown, SseCredential>({
      url: `${AUTH_BASE_URL}/sseToken`,
      method: "get",
    });
  }
};

/** SSE 订阅凭证 */
export interface SseCredential {
  /** Mercure 订阅 JWT */
  token: string;
  /** 允许且需要订阅的 topic 列表 */
  topics: string[];
  /** 有效秒数 */
  expiresIn: number;
}

export default AuthAPI;

// 重导出类型
export * from "./types";
