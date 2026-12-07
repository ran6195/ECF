<?php

declare(strict_types=1);

namespace Ecf\Middleware;

use Ecf\Models\AuditLog;
use Ecf\Services\AuditCleaner;
use Ecf\Services\FileStorage;
use Ecf\Services\Auditor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Routing\RouteContext;

/**
 * Intercetta le richieste HTTP su Slim e registra una voce `view` (GET) o
 * `action` (POST/PUT/PATCH/DELETE) nel registro attività tramite Auditor.
 *
 * - Registra tutte le richieste autenticate (JWT o API Key).
 * - Per gli anonimi registra solo le richieste che inviano dati (es. login,
 *   reset password, invii pubblici embed).
 * - Esclude HEAD, OPTIONS, /health e /api/audit-logs/latest.
 * - Per gli endpoint automatici ad alta frequenza (/api/submissions/latest,
 *   /api/forms/preview) registra SOLO i fallimenti (status >= 400).
 * - Il flush sul DB avviene in shutdown (dopo l'invio della risposta al client).
 */
final class AuditMiddleware implements MiddlewareInterface
{
    /** Rotte tecniche completamente escluse dal registro. */
    private const IGNORED_PATTERNS = [
        '/health',
        '/api/audit-logs/latest',
    ];

    /** Rotte automatiche/live: registrate solo in caso di errore (status >= 400). */
    private const FAILURE_ONLY_PATTERNS = [
        '/api/submissions/latest',
        '/api/forms/preview',
    ];

    private static bool $shutdownRegistered = false;

    public function __construct(private readonly bool $flushImmediately = false)
    {
    }

    public function process(Request $request, Handler $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if ($method === 'OPTIONS' || $method === 'HEAD') {
            return $handler->handle($request);
        }

        $startedAt = microtime(true);
        $startedTimestamp = AuditCleaner::formatTimestamp($startedAt);

        $uri = $request->getUri();
        $path = $uri->getPath();
        $route = null;
        $routePattern = $path;
        $routeParams = [];

        try {
            $route = RouteContext::fromRequest($request)->getRoute();
            if ($route !== null) {
                $routePattern = $route->getPattern();
                $routeParams = $route->getArguments();
            }
        } catch (\Throwable) {
            // Routing non disponibile (es. 404 prima del routing): usiamo il path grezzo.
        }

        if (in_array($routePattern, self::IGNORED_PATTERNS, true) || in_array($path, self::IGNORED_PATTERNS, true)) {
            return $handler->handle($request);
        }

        $auditor = Auditor::reset();
        $channel = (str_starts_with($path, '/api/v1/') || str_starts_with($path, '/api/embed/') || $path === '/mcp' || str_starts_with($path, '/mcp/'))
            ? 'api'
            : 'web';

        $server = $request->getServerParams();
        $ip = isset($server['REMOTE_ADDR']) ? (string) $server['REMOTE_ADDR'] : null;
        $ua = $request->getHeaderLine('User-Agent') ?: null;

        $auditor->setContext(
            requestId: AuditCleaner::ulid(),
            channel: $channel,
            ip: $ip,
            userAgent: $ua
        );

        // Estrae form_id dai parametri di rotta se siamo sotto /api/forms/{id}...
        $formId = $this->extractFormId($routePattern, $routeParams);
        if ($formId !== null) {
            $auditor->setFormId($formId);
        }

        $this->registerShutdownFlush();

        $userBefore = $auditor->user();
        $response = $handler->handle($request);

        try {
            if ($auditor->isHttpLogSkipped()) {
                return $response;
            }

            $status = $response->getStatusCode();
            $failureOnly = in_array($routePattern, self::FAILURE_ONLY_PATTERNS, true)
                || in_array($path, self::FAILURE_ONLY_PATTERNS, true);

            if ($failureOnly && $status < 400) {
                return $response;
            }

            $userAfter = $auditor->user();
            $effectiveUser = $userAfter ?? $userBefore;
            $hasActor = $effectiveUser !== null || $auditor->apiKey() !== null;

            // Anonimi: registra solo richieste che inviano dati (non le GET pubbliche).
            if (!$hasActor && $method === 'GET') {
                return $response;
            }

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $category = $method === 'GET' ? 'view' : 'action';
            $action = $method . ' ' . $routePattern;
            $outcome = AuditCleaner::outcomeFromStatus($status);

            $properties = [];
            if ($routeParams !== []) {
                $filteredParams = $routeParams;
                if ($formId !== null && isset($filteredParams['id']) && (int) $filteredParams['id'] === $formId) {
                    unset($filteredParams['id']);
                }
                if ($filteredParams !== []) {
                    $properties['params'] = $filteredParams;
                }
            }

            // Input ripulito solo per le azioni (non GET).
            if ($method !== 'GET') {
                $parsed = $request->getParsedBody();
                if (is_array($parsed) && $parsed !== []) {
                    $cleanedInput = AuditCleaner::cleanInput($parsed);
                    if ($cleanedInput !== []) {
                        $properties['input'] = $cleanedInput;
                    }
                }
            }

            // In caso di 422 estrae solo i NOMI dei campi rifiutati (non i messaggi).
            if ($status === 422) {
                $errorFields = $this->extractValidationErrorFields($response);
                if ($errorFields !== []) {
                    $properties['errors'] = $errorFields;
                }
            }

            $recordData = [
                'created_at' => $startedTimestamp,
                'method' => $method,
                'url' => AuditCleaner::cleanUrl($path, $uri->getQuery()),
                'status' => $status,
                'outcome' => $outcome,
                'duration_ms' => $durationMs,
                'properties' => $properties,
            ];
            if ($effectiveUser !== null) {
                $recordData['user'] = $effectiveUser;
            }

            $auditor->record($category, $action, $recordData);
        } catch (\Throwable $e) {
            error_log('[ECF Audit] Errore in AuditMiddleware: ' . $e->getMessage());
        } finally {
            if ($this->flushImmediately) {
                $auditor->flush();
            }
        }

        return $response;
    }

    /**
     * @param array<string, string> $params
     */
    private function extractFormId(string $pattern, array $params): ?int
    {
        if (str_starts_with($pattern, '/api/forms/{id') && isset($params['id']) && ctype_digit($params['id'])) {
            return (int) $params['id'];
        }
        if (str_starts_with($pattern, '/api/v1/forms/{identifier}') && isset($params['identifier']) && ctype_digit($params['identifier'])) {
            return (int) $params['identifier'];
        }

        return null;
    }

    /** @return string[] */
    private function extractValidationErrorFields(ResponseInterface $response): array
    {
        try {
            $body = (string) $response->getBody();
            if ($body === '') {
                return [];
            }
            $decoded = json_decode($body, true);
            if (!is_array($decoded) || !is_array($decoded['errors'] ?? null)) {
                return [];
            }

            return array_values(array_map('strval', array_keys($decoded['errors'])));
        } catch (\Throwable) {
            return [];
        }
    }

    private function registerShutdownFlush(): void
    {
        if ($this->flushImmediately || self::$shutdownRegistered || PHP_SAPI === 'cli') {
            return;
        }

        self::$shutdownRegistered = true;

        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            Auditor::instance()->flush();
            self::runDailyRetentionCheck();
            self::runDailyFileRetentionCheck();
        });
    }

    /**
     * Eliminazione opportunistica giornaliera dei file caricati oltre il
     * periodo di conservazione impostato sul form (forms.file_retention_months),
     * con lo stesso schema a marker della retention del registro.
     */
    private static function runDailyFileRetentionCheck(): void
    {
        try {
            $marker = rtrim(sys_get_temp_dir(), '/\\') . '/ecf_files_prune_day.txt';
            $today = date('Y-m-d');
            if (is_file($marker) && trim((string) @file_get_contents($marker)) === $today) {
                return;
            }
            @file_put_contents($marker, $today);

            $deleted = (new FileStorage())->pruneExpired();
            if ($deleted > 0) {
                $auditor = Auditor::reset();
                $auditor->setContext(channel: 'console');
                $auditor->record('system', 'files.pruned', [
                    'outcome' => 'ok',
                    'properties' => ['deleted_files' => $deleted, 'source' => 'daily_retention'],
                ]);
                $auditor->flush();
            }
        } catch (\Throwable $e) {
            error_log('[ECF] Errore pulizia file scaduti: ' . $e->getMessage());
        }
    }

    /**
     * Pulizia opportunistica giornaliera delle voci > 24 mesi su hosting gestito
     * senza daemon cron (Aruba): usa un file marker in tmp per girare al massimo
     * una volta al giorno dopo la chiusura della risposta.
     */
    private static function runDailyRetentionCheck(): void
    {
        try {
            $marker = rtrim(sys_get_temp_dir(), '/\\') . '/ecf_audit_prune_day.txt';
            $today = date('Y-m-d');
            if (is_file($marker) && trim((string) @file_get_contents($marker)) === $today) {
                return;
            }
            @file_put_contents($marker, $today);

            $deleted = AuditLog::pruneOlderThan(AuditLog::RETENTION_MONTHS);
            if ($deleted > 0) {
                $auditor = Auditor::reset();
                $auditor->setContext(channel: 'console');
                $auditor->record('system', 'audit.pruned', [
                    'outcome' => 'ok',
                    'properties' => [
                        'deleted_rows' => $deleted,
                        'retention_months' => AuditLog::RETENTION_MONTHS,
                        'source' => 'daily_retention',
                    ],
                ]);
                $auditor->flush();
            }
        } catch (\Throwable $e) {
            error_log('[ECF Audit] Errore pulizia retention giornaliera: ' . $e->getMessage());
        }
    }
}
