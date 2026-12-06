<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\ApiKey;
use Ecf\Services\McpServerService;
use Ecf\Support\Env;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Controller HTTP per il server MCP (Model Context Protocol) stateless
 * su trasporto Streamable HTTP (`/mcp`, JSON-RPC 2.0).
 *
 * - `POST /mcp`: riceve un singolo messaggio JSON-RPC 2.0 o un batch di messaggi.
 *   Risponde 200 JSON per le richieste con `id`, 202 vuoto per le sole notifiche,
 *   400 con errore JSON-RPC `-32700`/`-32600` per payload malformati.
 * - `GET /mcp`: 405 Method Not Allowed (server stateless, nessuno stream SSE standalone).
 * - `DELETE /mcp`: 204 No Content (nessuna sessione server-side da chiudere).
 */
final class McpController
{
    public function handlePost(Request $request, Response7 $response): Response7
    {
        $apiKey = $request->getAttribute('api_key');
        if (!$apiKey instanceof ApiKey) {
            return $this->jsonRpcHttpResponse($response, [
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32001,
                    'message' => 'Chiave API mancante o non valida.',
                ],
            ], 401);
        }

        $raw = trim((string) $request->getBody());
        if ($raw === '') {
            return $this->jsonRpcHttpResponse($response, [
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32700,
                    'message' => 'Corpo della richiesta vuoto: atteso un messaggio JSON-RPC 2.0.',
                ],
            ], 400);
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return $this->jsonRpcHttpResponse($response, [
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32700,
                    'message' => 'JSON non valido nel payload MCP.',
                ],
            ], 400);
        }

        $service = new McpServerService();
        $appUrl = $this->appUrl($request);

        // Batch JSON-RPC (array indicizzato 0..n-1) oppure batch vuoto `[]`.
        if (array_is_list($decoded)) {
            if ($decoded === []) {
                return $this->jsonRpcHttpResponse($response, [
                    'jsonrpc' => '2.0',
                    'id' => null,
                    'error' => [
                        'code' => -32600,
                        'message' => 'Batch JSON-RPC vuoto non consentito.',
                    ],
                ], 400);
            }

            $responses = [];
            foreach ($decoded as $item) {
                if (!is_array($item)) {
                    $responses[] = [
                        'jsonrpc' => '2.0',
                        'id' => null,
                        'error' => [
                            'code' => -32600,
                            'message' => 'Elemento non valido nel batch JSON-RPC.',
                        ],
                    ];
                    continue;
                }

                $result = $service->handleMessage($item, $apiKey, $appUrl);
                if ($result !== null) {
                    $responses[] = $result;
                }
            }

            if ($responses === []) {
                return $this->withNoCacheHeaders($response)->withStatus(202);
            }

            return $this->jsonRpcHttpResponse($response, $responses, 200);
        }

        // Singolo messaggio JSON-RPC 2.0.
        $result = $service->handleMessage($decoded, $apiKey, $appUrl);
        if ($result === null) {
            return $this->withNoCacheHeaders($response)->withStatus(202);
        }

        return $this->jsonRpcHttpResponse($response, $result, 200);
    }

    /**
     * GET /mcp: in modalità Streamable HTTP stateless non viene aperto alcuno stream SSE.
     * Come previsto dalla specifica MCP, rispondiamo 405 Method Not Allowed.
     */
    public function handleGet(Request $request, Response7 $response): Response7
    {
        return $this->jsonRpcHttpResponse(
            $response->withHeader('Allow', 'POST, DELETE, OPTIONS'),
            [
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32000,
                    'message' => 'Questo server MCP opera in modalità Streamable HTTP stateless: usa POST /mcp con payload JSON-RPC 2.0.',
                ],
            ],
            405
        );
    }

    /** DELETE /mcp: chiusura sessione (no-op in modalità stateless). */
    public function handleDelete(Request $request, Response7 $response): Response7
    {
        return $this->withNoCacheHeaders($response)->withStatus(204);
    }

    /**
     * @param array<int|string, mixed> $payload
     */
    private function jsonRpcHttpResponse(Response7 $response, array $payload, int $status): Response7
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->getBody()->write($json);

        return $this->withNoCacheHeaders($response)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($status);
    }

    private function withNoCacheHeaders(Response7 $response): Response7
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Accel-Expires', '0');
    }

    private function appUrl(Request $request): string
    {
        $configured = trim((string) Env::get('APP_URL', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $uri = $request->getUri();
        $scheme = $uri->getScheme() ?: 'https';
        $authority = $uri->getAuthority();

        return $authority !== '' ? "{$scheme}://{$authority}" : 'http://localhost:8080';
    }
}
