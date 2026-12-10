<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\ApiKey;
use Ecf\Models\User;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;

/**
 * Servizio centrale del registro attività (singleton per richiesta/processo).
 *
 * Tutte le voci vengono accumulate in un buffer in memoria e scritte con un
 * singolo batch INSERT (a blocchi di 100) a fine richiesta/comando, oppure
 * automaticamente se il buffer supera 200 voci.
 *
 * Regola d'oro: nessun errore di preparazione o scrittura deve mai bloccare
 * l'applicazione. Ogni eccezione viene catturata e inviata a error_log().
 */
final class Auditor
{
    public const FLUSH_THRESHOLD = 200;
    public const INSERT_CHUNK_SIZE = 100;

    private static ?self $instance = null;

    /** @var array<int, array<string, mixed>> */
    private array $buffer = [];

    private string $requestId;
    private string $channel = 'web';
    private ?string $ip = null;
    private ?string $userAgent = null;
    private ?User $user = null;
    private ?ApiKey $apiKey = null;
    private ?int $formId = null;

    /** @var string[] Stack di origini (es. nome comando CLI) salvato in properties.source */
    private array $sourceStack = [];

    private int $pauseDepth = 0;

    /** Se true, AuditMiddleware non emette la voce HTTP generica per questa richiesta. */
    private bool $skipHttpLog = false;

    /** Override opzionale dell'esito HTTP (es. errori JSON-RPC su HTTP 200 di MCP). */
    private ?string $httpOutcomeOverride = null;

    /** Metadati extra aggiunti alla voce HTTP del middleware dal controller.
     * @var array<string, mixed>
     */
    private array $httpExtraProperties = [];

    /**
     * Writer personalizzabile (usato nei test PHPUnit per ispezionare i batch
     * scritti o simulare errori DB). Se null scrive su Capsule::table('audit_logs').
     *
     * @var (callable(array<int, array<string, mixed>>): void)|null
     */
    private $writer = null;

    private function __construct()
    {
        $this->requestId = AuditCleaner::ulid();
        if (PHP_SAPI === 'cli') {
            $this->channel = 'console';
        }
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /** Ripristina lo stato del singleton (utile tra un test e l'altro o ad inizio richiesta). */
    public static function reset(): self
    {
        self::$instance = new self();

        return self::$instance;
    }

    public function setContext(
        ?string $requestId = null,
        ?string $channel = null,
        ?string $ip = null,
        ?string $userAgent = null
    ): void {
        if ($requestId !== null && $requestId !== '') {
            $this->requestId = $requestId;
        }
        if ($channel !== null && $channel !== '') {
            $this->channel = $channel;
        }
        if ($ip !== null) {
            $this->ip = $ip !== '' ? mb_substr($ip, 0, 45) : null;
        }
        if ($userAgent !== null) {
            $this->userAgent = $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null;
        }
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }

    public function user(): ?User
    {
        return $this->user;
    }

    public function setApiKey(?ApiKey $apiKey): void
    {
        $this->apiKey = $apiKey;
    }

    public function apiKey(): ?ApiKey
    {
        return $this->apiKey;
    }

    public function setFormId(?int $formId): void
    {
        $this->formId = $formId;
    }

    public function enterSource(string $source): void
    {
        $this->sourceStack[] = $source;
    }

    public function leaveSource(): void
    {
        array_pop($this->sourceStack);
    }

    public function currentSource(): ?string
    {
        if ($this->sourceStack === []) {
            return null;
        }

        return $this->sourceStack[count($this->sourceStack) - 1];
    }

    public function isPaused(): bool
    {
        return $this->pauseDepth > 0;
    }

    /** Sopprime la voce HTTP generica del middleware quando un evento specifico la sostituisce (es. honeypot). */
    public function skipHttpLog(): void
    {
        $this->skipHttpLog = true;
    }

    public function isHttpLogSkipped(): bool
    {
        return $this->skipHttpLog;
    }

    /** Imposta un esito esplicito per la voce HTTP (es. errore JSON-RPC su POST /mcp). */
    public function setHttpOutcome(?string $outcome): void
    {
        $this->httpOutcomeOverride = $outcome;
    }

    public function httpOutcome(): ?string
    {
        return $this->httpOutcomeOverride;
    }

    /**
     * Aggiunge metadati strutturati alla voce HTTP generata da AuditMiddleware.
     *
     * @param array<string, mixed> $properties
     */
    public function addHttpProperties(array $properties): void
    {
        $this->httpExtraProperties = array_merge($this->httpExtraProperties, $properties);
    }

    /** @return array<string, mixed> */
    public function httpProperties(): array
    {
        return $this->httpExtraProperties;
    }

    /**
     * Esegue $callback sospendendo temporaneamente la registrazione (seed, import massivi, test).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withoutAuditing(callable $callback): mixed
    {
        $this->pauseDepth++;
        try {
            return $callback();
        } finally {
            $this->pauseDepth = max(0, $this->pauseDepth - 1);
        }
    }

    /**
     * @param (callable(array<int, array<string, mixed>>): void)|null $writer
     */
    public function setWriter(?callable $writer): void
    {
        $this->writer = $writer;
    }

    /** @return array<int, array<string, mixed>> */
    public function pending(): array
    {
        return $this->buffer;
    }

    /**
     * Prepara una voce del registro e la mette nel buffer in memoria.
     * Non esegue mai query DB dirette (salvo raggiungimento soglia FLUSH_THRESHOLD).
     *
     * @param array<string, mixed> $data
     */
    public function record(string $category, string $action, array $data = []): void
    {
        if ($this->isPaused()) {
            return;
        }

        try {
            $actor = $this->resolveActor($data);
            $properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];

            $source = $this->currentSource();
            if ($source !== null && !array_key_exists('source', $properties)) {
                $properties['source'] = $source;
            }
            if ($this->apiKey !== null && !array_key_exists('api_key_id', $properties)) {
                $properties['api_key_id'] = $this->apiKey->id;
            }

            $cleanProps = $properties !== [] ? AuditCleaner::clean($properties, 0) : null;
            $createdAt = isset($data['created_at']) && is_string($data['created_at'])
                ? $data['created_at']
                : AuditCleaner::formatTimestamp();

            $subjectId = $data['subject_id'] ?? null;
            if ($subjectId !== null && !is_int($subjectId)) {
                if (is_numeric($subjectId)) {
                    $subjectId = (int) $subjectId;
                } else {
                    if (!is_array($cleanProps)) {
                        $cleanProps = [];
                    }
                    $cleanProps['key'] = (string) $subjectId;
                    $subjectId = null;
                }
            }

            $entry = [
                'created_at' => $createdAt,
                'request_id' => mb_substr((string) ($data['request_id'] ?? $this->requestId), 0, 36),
                'channel' => mb_substr((string) ($data['channel'] ?? $this->channel), 0, 10),
                'category' => mb_substr($category, 0, 16),
                'action' => mb_substr($action, 0, 100),
                'user_id' => $actor['user_id'],
                'user_name' => $actor['user_name'],
                'user_email' => $actor['user_email'],
                'user_role' => $actor['user_role'],
                'form_id' => isset($data['form_id']) ? (int) $data['form_id'] : $this->formId,
                'subject_type' => isset($data['subject_type']) ? mb_substr((string) $data['subject_type'], 0, 40) : null,
                'subject_id' => $subjectId,
                'subject_label' => isset($data['subject_label']) && $data['subject_label'] !== ''
                    ? mb_substr((string) $data['subject_label'], 0, 190)
                    : null,
                'method' => isset($data['method']) ? mb_substr(strtoupper((string) $data['method']), 0, 10) : null,
                'url' => isset($data['url']) ? mb_substr((string) $data['url'], 0, 500) : null,
                'status' => isset($data['status']) ? (int) $data['status'] : null,
                'outcome' => mb_substr((string) ($data['outcome'] ?? 'ok'), 0, 12),
                'duration_ms' => isset($data['duration_ms']) ? max(0, (int) $data['duration_ms']) : null,
                'ip' => array_key_exists('ip', $data) ? $data['ip'] : $this->ip,
                'user_agent' => array_key_exists('user_agent', $data) ? $data['user_agent'] : $this->userAgent,
                'properties' => $cleanProps !== null ? json_encode($cleanProps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ];

            $this->buffer[] = $entry;

            if (count($this->buffer) >= self::FLUSH_THRESHOLD) {
                $this->flush();
            }
        } catch (\Throwable $e) {
            error_log('[ECF Audit] Errore in record(): ' . $e->getMessage());
        }
    }

    /**
     * Costruisce e bufferizza una voce `change` a partire dalla modifica di un modello Eloquent.
     * Su `updated` confronta `$oldValues` e `$newValues` registrando SOLO i campi cambiati
     * dopo aver applicato le esclusioni del modello.
     *
     * @param array<string, mixed> $oldValues
     * @param array<string, mixed> $newValues
     */
    public function modelChanged(Model $model, string $event, array $oldValues = [], array $newValues = []): void
    {
        if ($this->isPaused()) {
            return;
        }

        try {
            $excluded = array_unique(array_merge(
                ['created_at', 'updated_at'],
                method_exists($model, 'auditExcludedFields') ? $model->auditExcludedFields() : []
            ));

            $props = [];
            if ($event === 'created') {
                $new = array_diff_key($newValues, array_flip($excluded));
                if ($new === []) {
                    return;
                }
                $props['new'] = $new;
            } elseif ($event === 'deleted') {
                $old = array_diff_key($oldValues, array_flip($excluded));
                if ($old === []) {
                    return;
                }
                $props['old'] = $old;
            } elseif ($event === 'updated') {
                $oldDiff = [];
                $newDiff = [];
                foreach ($newValues as $field => $newVal) {
                    if (in_array((string) $field, $excluded, true)) {
                        continue;
                    }
                    $oldVal = $oldValues[$field] ?? null;
                    if ($this->valuesEqual($oldVal, $newVal)) {
                        continue;
                    }
                    $oldDiff[$field] = $oldVal;
                    $newDiff[$field] = $newVal;
                }
                if ($newDiff === []) {
                    return;
                }
                $props['old'] = $oldDiff;
                $props['new'] = $newDiff;
            }

            $type = method_exists($model, 'auditType')
                ? $model->auditType()
                : strtolower((new \ReflectionClass($model))->getShortName());
            $label = method_exists($model, 'auditLabel') ? $model->auditLabel() : null;
            $formId = method_exists($model, 'auditFormId') ? $model->auditFormId() : null;

            $entryData = [
                'subject_type' => $type,
                'subject_id' => $model->getKey(),
                'subject_label' => $label,
                'form_id' => $formId,
                'outcome' => 'ok',
                'properties' => $props,
            ];

            // Dentro una transazione DB la voce va aggiunta solo dopo il commit;
            // se la transazione fallisce/fa rollback, la callback non viene mai eseguita.
            $conn = $model->getConnection();
            if ($conn !== null && $conn->transactionLevel() > 0) {
                $conn->afterCommit(function () use ($type, $event, $entryData): void {
                    $this->record('change', "{$type}.{$event}", $entryData);
                });
                return;
            }

            $this->record('change', "{$type}.{$event}", $entryData);
        } catch (\Throwable $e) {
            error_log('[ECF Audit] Errore in modelChanged(): ' . $e->getMessage());
        }
    }

    /**
     * Scrive tutte le voci nel buffer in un solo INSERT (a blocchi di 100).
     * Non lancia mai eccezioni verso l'esterno.
     */
    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $entries = $this->buffer;
        $this->buffer = [];

        try {
            foreach (array_chunk($entries, self::INSERT_CHUNK_SIZE) as $chunk) {
                if ($this->writer !== null) {
                    ($this->writer)($chunk);
                } else {
                    Capsule::table('audit_logs')->insert($chunk);
                }
            }
        } catch (\Throwable $e) {
            error_log('[ECF Audit] Errore in flush(): ' . $e->getMessage());
        }
    }

    /**
     * Risolve l'autore dell'evento (esplicito in $data > User corrente > ApiKey corrente > anonimo/sistema).
     *
     * @param array<string, mixed> $data
     * @return array{user_id: int|null, user_name: string|null, user_email: string|null, user_role: string|null}
     */
    private function resolveActor(array $data): array
    {
        if (array_key_exists('user', $data)) {
            $u = $data['user'];
            if ($u instanceof User) {
                return [
                    'user_id' => $u->id !== null ? (int) $u->id : null,
                    'user_name' => $u->name ?: null,
                    'user_email' => $u->email ?: null,
                    'user_role' => $u->normalizedRole(),
                ];
            }
            if ($u === null) {
                return ['user_id' => null, 'user_name' => null, 'user_email' => null, 'user_role' => null];
            }
        }

        if (isset($data['user_id']) || isset($data['user_email']) || isset($data['user_role'])) {
            return [
                'user_id' => isset($data['user_id']) ? (int) $data['user_id'] : null,
                'user_name' => isset($data['user_name']) ? mb_substr((string) $data['user_name'], 0, 190) : null,
                'user_email' => isset($data['user_email']) ? mb_substr((string) $data['user_email'], 0, 190) : null,
                'user_role' => isset($data['user_role']) ? mb_substr((string) $data['user_role'], 0, 32) : null,
            ];
        }

        if ($this->user !== null) {
            return [
                'user_id' => $this->user->id !== null ? (int) $this->user->id : null,
                'user_name' => $this->user->name ?: null,
                'user_email' => $this->user->email ?: null,
                'user_role' => $this->user->normalizedRole(),
            ];
        }

        if ($this->apiKey !== null) {
            return [
                'user_id' => null,
                'user_name' => 'API: ' . $this->apiKey->name,
                'user_email' => $this->apiKey->key_prefix . '…',
                'user_role' => 'api_key',
            ];
        }

        return ['user_id' => null, 'user_name' => null, 'user_email' => null, 'user_role' => null];
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (string) $a === (string) $b;
        }
        if (is_array($a) && is_array($b)) {
            return json_encode($this->canonicalizeForComparison($a)) === json_encode($this->canonicalizeForComparison($b));
        }

        return false;
    }

    /**
     * Ordina ricorsivamente le chiavi degli array associativi (preservando l'ordine
     * delle liste) così il riordino canonico delle colonne JSON di MySQL non genera
     * falsi diff (es. `forms.style` identico ma con chiavi in ordine diverso).
     */
    private function canonicalizeForComparison(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->canonicalizeForComparison(...), $value);
        }

        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = $this->canonicalizeForComparison($v);
        }
        ksort($out, SORT_STRING);

        return $out;
    }
}
