<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\ApiKey;
use Ecf\Services\Auditor;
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
    /**
     * Metodi MCP tecnici di handshake/discovery/keepalive esclusi dal Registro attività
     * quando vanno a buon fine (o, per il probe non standard `server/discover`, quando
     * rispondono con l'atteso -32601), evitando che invadano il log delle operazioni reali.
     */
    private const SILENT_METHODS = [
        'initialize',
        'ping',
        'tools/list',
        'resources/list',
        'resources/templates/list',
        'server/discover',
    ];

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
            $evaluated = [];
            foreach ($decoded as $item) {
                if (!is_array($item)) {
                    $err = [
                        'jsonrpc' => '2.0',
                        'id' => null,
                        'error' => [
                            'code' => -32600,
                            'message' => 'Elemento non valido nel batch JSON-RPC.',
                        ],
                    ];
                    $responses[] = $err;
                    $evaluated[] = ['method' => null, 'result' => $err];
                    continue;
                }

                $result = $service->handleMessage($item, $apiKey, $appUrl);
                $evaluated[] = [
                    'method' => is_string($item['method'] ?? null) ? $item['method'] : null,
                    'result' => $result,
                ];
                if ($result !== null) {
                    $responses[] = $result;
                }
            }

            $this->applyMcpAuditPolicy($evaluated);

            if ($responses === []) {
                return $this->withNoCacheHeaders($response)->withStatus(202);
            }

            return $this->jsonRpcHttpResponse($response, $responses, 200);
        }

        // Singolo messaggio JSON-RPC 2.0.
        $result = $service->handleMessage($decoded, $apiKey, $appUrl);
        $this->applyMcpAuditPolicy([[
            'method' => is_string($decoded['method'] ?? null) ? $decoded['method'] : null,
            'result' => $result,
        ]]);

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

    /**
     * Allinea il Registro attività al vero esito JSON-RPC di MCP:
     * - sopprime il log HTTP per handshake, discovery e notifiche senza errori imprevisti;
     * - imposta l'esito reale (`denied`, `not_found`, `invalid`, `error`) quando
     *   JSON-RPC torna un `error` o un tool ritorna `isError: true` su HTTP 200.
     *
     * @param array<int, array{method: string|null, result: array<string, mixed>|null}> $evaluated
     */
    private function applyMcpAuditPolicy(array $evaluated): void
    {
        $auditor = Auditor::instance();
        if ($evaluated === []) {
            return;
        }

        $allSilent = true;
        $firstErrorOutcome = null;
        $firstErrorMeta = null;

        foreach ($evaluated as $item) {
            $method = $item['method'];
            $res = $item['result'];

            $isSilentMethod = $method !== null && (
                in_array($method, self::SILENT_METHODS, true)
                || str_starts_with($method, 'notifications/')
            );

            $rpcError = is_array($res['error'] ?? null) ? $res['error'] : null;
            $isToolError = is_array($res['result'] ?? null) && !empty($res['result']['isError']);

            // `server/discover` è un probe opzionale dei client MCP che riceve normalmente -32601:
            // non va segnalato come errore né registrato nel log.
            $isExpectedDiscoverProbe = $method === 'server/discover'
                && $rpcError !== null
                && (int) ($rpcError['code'] ?? 0) === -32601;

            if (!$isSilentMethod) {
                $allSilent = false;
            } elseif (($rpcError !== null && !$isExpectedDiscoverProbe) || $isToolError) {
                $allSilent = false;
            }

            if ($firstErrorOutcome === null && $rpcError !== null && !$isExpectedDiscoverProbe) {
                $code = (int) ($rpcError['code'] ?? -32603);
                $message = is_string($rpcError['message'] ?? null) ? $rpcError['message'] : '';
                $firstErrorOutcome = $this->mapJsonRpcErrorOutcome($code, $message);
                $firstErrorMeta = [
                    'code' => $code,
                    'message' => mb_substr($message, 0, 300),
                ];
            } elseif ($firstErrorOutcome === null && $isToolError) {
                $message = is_string($res['result']['content'][0]['text'] ?? null)
                    ? $res['result']['content'][0]['text']
                    : 'Errore esecuzione tool MCP.';
                $firstErrorOutcome = $this->mapToolErrorOutcome($message);
                $firstErrorMeta = [
                    'message' => mb_substr($message, 0, 300),
                ];
            }
        }

        if ($allSilent) {
            $auditor->skipHttpLog();
            return;
        }

        if ($firstErrorOutcome !== null) {
            $auditor->setHttpOutcome($firstErrorOutcome);
        }
        if ($firstErrorMeta !== null) {
            $auditor->addHttpProperties(['mcp_error' => $firstErrorMeta]);
        }
    }

    private function mapJsonRpcErrorOutcome(int $code, string $message): string
    {
        $lower = mb_strtolower($message);
        if ($code === -32001 || str_contains($lower, 'permesso insufficiente') || str_contains($lower, 'non autorizzat')) {
            return 'denied';
        }
        if ($code === -32002 || str_contains($lower, 'non trovat')) {
            return 'not_found';
        }
        if (in_array($code, [-32700, -32600, -32601, -32602], true)) {
            return 'invalid';
        }

        return 'error';
    }

    private function mapToolErrorOutcome(string $message): string
    {
        $lower = mb_strtolower($message);
        if (str_contains($lower, 'permesso insufficiente') || str_contains($lower, 'scope')) {
            return 'denied';
        }
        if (str_contains($lower, 'non trovat')) {
            return 'not_found';
        }

        return 'invalid';
    }
}
