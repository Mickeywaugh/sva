<?php

namespace App\Controller\Public;

use App\Controller\BaseController;
use App\Service\AuthService;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

#[Route('public/', name: 'public.')]
class IndexController extends BaseController
{
    /** Mercure Hub 内网地址，PHP 直连避免走 Caddy 代理层 */
    private const MERCURE_HUB_URL = 'http://localhost:3000/.well-known/mercure';
    /** 默认心跳间隔（毫秒），Mercure Hub 每 15s 发送 `:\n` 保持连接 */
    private const DEFAULT_HEARTBEAT = 15000;
    /** 系统级始终订阅的 topic */
    private const SYSTEM_TOPICS = [
        'system.onlineCount',
        'dict.change',
        'system.notification',
    ];

    private AuthService $authService;

    public function __construct(AuthService $authService)
    {
        $this->authService = $authService;
    }

    #[Route('index', name: 'index')]
    public function index(): JsonResponse
    {
        return $this->success([]);
    }

    /**
     * SSE 代理端点 — 连接 Mercure Hub 并透传事件流到前端。
     *
     * 订阅主题构成（始终生效）：
     *   1. 系统级 topic（system.onlineCount、dict.change、system.notification）
     *   2. Query 参数 topic（前端显式传入，保留扩展性）
     *   3. Authorization header 中 JWT 解析的用户专属 topic（SysUser::getTopics()）
     *
     * PHP 直连 Mercure Hub（:3000），将 SSE 流原样转发给前端。
     */
    #[Route('sseConnect', name: 'sseConnect', methods: ['GET'])]
    public function sseConnect(Request $request): StreamedResponse
    {
        // 1. 系统级 topic（始终订阅）
        $topics = self::SYSTEM_TOPICS;

        // 2. 前端 Query 参数传入的额外 topic
        $queryTopics = $request->query->all('topic');
        $topics = array_values(array_unique([...$topics, ...$queryTopics]));

        // 3. 从 JWT 解析当前用户，获取用户专属订阅主题
        $user = $this->authService->getCurrentUser();
        if ($user) {
            $userTopics = $user->getTopics();
            $topics = array_values(array_unique([...$topics, ...$userTopics]));
        }

        $heartbeat = $request->query->get('heartbeat', (string) self::DEFAULT_HEARTBEAT);

        // 构建 Mercure Hub 订阅 URL（topic 参数需逐个手动拼接）
        $queryParts = [];
        foreach ($topics as $topic) {
            $queryParts[] = 'topic=' . urlencode((string) $topic);
        }
        $queryParts[] = 'heartbeat=' . urlencode((string) $heartbeat);

        $mercureUrl = self::MERCURE_HUB_URL . '?' . implode('&', $queryParts);

        $response = new StreamedResponse();
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Connection', 'keep-alive');

        $response->setCallback(function () use ($mercureUrl): void {
            // 解除 PHP 超时限制
            ignore_user_abort(true);
            set_time_limit(0);

            $client = HttpClient::create([
                'timeout' => 86400,        // 24h，SSE 长连接不设短超时
                'max_duration' => 86400,
            ]);

            try {
                $mercureResponse = $client->request('GET', $mercureUrl, [
                    'buffer' => false,      // 禁用响应缓冲，逐块读取
                ]);

                foreach ($client->stream($mercureResponse) as $chunk) {
                    if (connection_aborted()) {
                        break;
                    }
                    echo $chunk->getContent();

                    if (ob_get_level()) {
                        ob_flush();
                    }
                    flush();
                }
            } catch (ExceptionInterface) {
                // Mercure Hub 不可达时，发送 error 事件通知前端
                echo "event: error\n";
                echo "data: " . json_encode(['message' => 'Mercure Hub unreachable']) . "\n\n";
                ob_flush();
                flush();
            }
        });

        return $response;
    }
}
