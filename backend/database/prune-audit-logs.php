<?php

declare(strict_types=1);

/**
 * Pulizia pianificata del registro attività: elimina le voci più vecchie del
 * periodo di conservazione (default: 24 mesi) e registra una voce `system`
 * (`audit.pruned`) con il numero di righe eliminate.
 *
 * Uso:  composer audit:prune
 *       php database/prune-audit-logs.php --months=24
 */

use Dotenv\Dotenv;
use Ecf\Models\AuditLog;
use Ecf\Services\AuditCleaner;
use Ecf\Services\Auditor;
use Ecf\Support\Database;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
if (file_exists($root . '/.env')) {
    Dotenv::createImmutable($root)->safeLoad();
}

Database::boot();

$startedAt = microtime(true);
$months = AuditLog::RETENTION_MONTHS;
foreach ($argv ?? [] as $arg) {
    if (preg_match('/^--months=(\d+)$/', (string) $arg, $m)) {
        $months = max(1, (int) $m[1]);
    }
}

$auditor = Auditor::reset();
$auditor->setContext(channel: 'console');
$auditor->enterSource('console:audit:prune');

$exitCode = 0;
try {
    $deleted = AuditLog::pruneOlderThan($months);
    $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

    $auditor->record('system', 'audit.pruned', [
        'created_at' => AuditCleaner::formatTimestamp($startedAt),
        'outcome' => 'ok',
        'duration_ms' => $durationMs,
        'properties' => [
            'deleted_rows' => $deleted,
            'retention_months' => $months,
            'cutoff' => AuditLog::retentionCutoff($months),
        ],
    ]);

    echo "Pulizia completata: eliminate {$deleted} voci precedenti a {$months} mesi.\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    $auditor->record('system', 'command', [
        'created_at' => AuditCleaner::formatTimestamp($startedAt),
        'outcome' => 'error',
        'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        'properties' => [
            'command' => 'audit:prune',
            'exit_code' => 1,
            'error' => $e->getMessage(),
        ],
    ]);
    fwrite(STDERR, 'Errore pulizia registro attività: ' . $e->getMessage() . "\n");
} finally {
    $auditor->leaveSource();
    $auditor->flush();
}

exit($exitCode);
