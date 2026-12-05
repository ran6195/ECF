<?php

declare(strict_types=1);

namespace Ecf\Middleware;

use Ecf\Models\ApiKey;
use Ecf\Services\Auditor;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Autentica le rotte /api/v1/* tramite chiave API machine-to-machine.
 * Accetta sia "Authorization: Bearer ecf_..." sia "X-API-Key: ecf_...".
 * Opzionalmente verifica uno scope richiesto (es. "forms:read", "forms:write").
 *
 * Espone il model ApiKey nell'attributo "api_key" della request.
 */
final class ApiKeyMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly ?string $requiredScope = null)
    {
    }

    public function process(Request $request, Handler $handler): ResponseInterface
    {
        $token = $this->extractToken($request);

        if ($token === null) {
            return Response::error(
                new SlimResponse(),
                'Chiave API mancante. Invia "Authorization: Bearer ecf_..." oppure "X-API-Key: ecf_...".',
                401
            );
        }

        if (!str_starts_with($token, ApiKey::PREFIX)) {
            return Response::error(
                new SlimResponse(),
                'Formato chiave API non valido (deve iniziare con "' . ApiKey::PREFIX . '").',
                401
            );
        }

        $apiKey = ApiKey::where('key_hash', ApiKey::hashKey($token))->first();

        if ($apiKey === null || !$apiKey->isActive()) {
            return Response::error(
                new SlimResponse(),
                'Chiave API non valida, revocata o scaduta.',
                401
            );
        }

        if ($this->requiredScope !== null && !$apiKey->hasScope($this->requiredScope)) {
            return Response::error(
                new SlimResponse(),
                "Permesso insufficiente: la chiave API non dispone dello scope '{$this->requiredScope}'.",
                403
            );
        }

        // Aggiorna last_used_at con throttling di 60s per evitare scritture DB ad ogni chiamata ravvicinata.
        $now = time();
        if ($apiKey->last_used_at === null || ($now - $apiKey->last_used_at->getTimestamp()) >= 60) {
            $apiKey->last_used_at = date('Y-m-d H:i:s', $now);
            $apiKey->save();
        }

        Auditor::instance()->setApiKey($apiKey);

        return $handler->handle($request->withAttribute('api_key', $apiKey));
    }

    private function extractToken(Request $request): ?string
    {
        $authHeader = $request->getHeaderLine('Authorization');
        if ($authHeader === '') {
            $server = $request->getServerParams();
            $authHeader = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        }

        if ($authHeader !== '' && preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) {
            $token = trim($m[1]);
            if ($token !== '') {
                return $token;
            }
        }

        $apiKeyHeader = trim($request->getHeaderLine('X-API-Key'));
        if ($apiKeyHeader !== '') {
            return $apiKeyHeader;
        }

        return null;
    }
}
