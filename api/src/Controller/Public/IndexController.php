<?php

namespace App\Controller\Public;

use App\Controller\BaseController;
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

    public function __construct() {}

    #[Route('index', name: 'index')]
    public function index(): JsonResponse
    {
        return $this->success([]);
    }

    /**
     * SSE 代理端点 — 连接 Mercure Hub 并透传事件流到前端。
     *
     * 前端通过 Query 参数指定订阅：
     *   GET /api/v1/public/sseConnect?topic=system.onlineCount&topic=dict.change&heartbeat=30000
     *
     * PHP 直连 Mercure Hub（:3000），将 SSE 流原样转发给前端。
     */
    #[Route('sseConnect', name: 'sseConnect', methods: ['GET'])]
    public function sseConnect(Request $request): StreamedResponse
    {
        $topics = $request->query->all('topic');
        $heartbeat = $request->query->get('heartbeat', '30000');

        // 构建 Mercure Hub 订阅 URL，topic 参数需逐个拼接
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
