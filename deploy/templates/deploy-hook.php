<?php

declare(strict_types=1);

/**
 * Endpoint di deploy automatico per hosting gestito senza SSH (es. Aruba).
 *
 * Va caricato UNA SOLA VOLTA nella root del dominio (es. https://ecf.edysma.com/deploy-hook.php)
 * insieme ad app/.env (contenente DEPLOY_SECRET) e app/.htaccess.
 *
 * Riceve release.zip nel body binario (POST) da GitHub Actions, verifica:
 *  - finestra temporale anti-replay (X-Deploy-Timestamp, ±300s)
 *  - firma HMAC-SHA256 di "{timestamp}.{sha256(zip)}" (X-Deploy-Signature)
 * poi estrae lo zip in una directory temporanea e sostituisce in modo pulito
 * assets/, app/src/, app/vendor/ e i file di root, preservando sempre app/.env
 * e questo stesso script.
 *
 * Zero dipendenze da app/vendor/: funziona anche al primo deploy su cartella
 * vuota o in recovery se un rilascio precedente avesse rotto vendor/.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$startedAt = microtime(true);

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Legge una singola chiave da un file .env senza caricare phpdotenv/vendor.
 */
function readEnvKey(string $path, string $targetKey): ?string
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }

    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return null;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        if ($key !== $targetKey) {
            continue;
        }
        $val = trim(substr($line, $pos + 1));
        if (
            strlen($val) >= 2
            && (($val[0] === '"' && $val[-1] === '"') || ($val[0] === "'" && $val[-1] === "'"))
        ) {
            $val = substr($val, 1, -1);
        }

        return $val;
    }

    return null;
}

function getRequestHeader(string $name): string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$serverKey]) && is_string($_SERVER[$serverKey])) {
        return trim($_SERVER[$serverKey]);
    }

    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0 && is_string($v)) {
                return trim($v);
            }
        }
    }

    return '';
}

function removeTree(string $path): void
{
    if (!file_exists($path) && !is_link($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($path);
}

// --- 1. Metodo HTTP ---
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    respond(405, ['success' => false, 'message' => 'Metodo non consentito.']);
}

// --- 2. Segreto di deploy (da app/.env, fail-closed se mancante o debole) ---
$rootDir = __DIR__;
$secret = readEnvKey($rootDir . '/app/.env', 'DEPLOY_SECRET');
if ($secret === null || strlen($secret) < 32) {
    respond(503, ['success' => false, 'message' => 'Deploy non configurato (DEPLOY_SECRET mancante o troppo corto in app/.env).']);
}

// --- 3. Controllo timestamp anti-replay ---
$timestamp = getRequestHeader('X-Deploy-Timestamp');
$signature = strtolower(getRequestHeader('X-Deploy-Signature'));

if ($timestamp === '' || !ctype_digit($timestamp) || $signature === '') {
    respond(401, ['success' => false, 'message' => 'Header di autenticazione mancanti.']);
}

if (abs(time() - (int) $timestamp) > 300) {
    respond(401, ['success' => false, 'message' => 'Richiesta scaduta (verifica orologio/timestamp).']);
}

if (!class_exists('ZipArchive')) {
    respond(500, ['success' => false, 'message' => 'Estensione PHP ZipArchive non disponibile sul server.']);
}

final class DeployHttpError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

// --- 4. Lettura zip nel filesystem locale (stessa partizione per rename atomico e rispetto open_basedir) ---
$runId = bin2hex(random_bytes(6));
$tmpZip = $rootDir . '/._deploy_zip_' . $runId . '.zip';
$tmpDir = $rootDir . '/._deploy_tmp_' . $runId;
$maxBytes = 25 * 1024 * 1024; // 25 MB limite di sicurezza

$swappedBackups = [];
$responseStatus = 200;
$responsePayload = [];

try {
    $in = fopen('php://input', 'rb');
    $out = fopen($tmpZip, 'wb');
    if ($in === false || $out === false) {
        throw new RuntimeException('Impossibile preparare il file temporaneo per lo zip.');
    }

    $written = 0;
    while (!feof($in)) {
        $chunk = fread($in, 65536);
        if ($chunk === false) {
            break;
        }
        $written += strlen($chunk);
        if ($written > $maxBytes) {
            fclose($in);
            fclose($out);
            throw new DeployHttpError(413, 'Archivio troppo grande.');
        }
        fwrite($out, $chunk);
    }
    fclose($in);
    fclose($out);

    if ($written === 0) {
        throw new DeployHttpError(400, 'Body vuoto: nessuno zip ricevuto.');
    }

    // --- 5. Verifica firma HMAC-SHA256 sul contenuto esatto ricevuto ---
    $zipSha256 = hash_file('sha256', $tmpZip);
    if ($zipSha256 === false) {
        throw new RuntimeException('Impossibile calcolare l\'hash dello zip.');
    }

    $expectedSignature = hash_hmac('sha256', $timestamp . '.' . $zipSha256, $secret);
    if (!hash_equals($expectedSignature, $signature)) {
        throw new DeployHttpError(401, 'Firma non valida.');
    }

    // Autenticato: estende il timeout per estrazione + pulizia vecchia vendor/.
    @set_time_limit(120);

    // --- 6. Validazione rigorosa delle entry nello zip (anti path-traversal + protezione segreti) ---
    $zip = new ZipArchive();
    $openCode = $zip->open($tmpZip);
    if ($openCode !== true) {
        throw new DeployHttpError(400, "Archivio zip non valido (codice {$openCode}).");
    }

    $protected = [
        '.env',
        'app/.env',
        'deploy-hook.php',
    ];

    $fileCount = $zip->numFiles;
    if ($fileCount === 0) {
        $zip->close();
        throw new DeployHttpError(400, 'Archivio zip vuoto.');
    }

    for ($i = 0; $i < $fileCount; $i++) {
        $entry = $zip->getNameIndex($i);
        if (!is_string($entry) || $entry === '' || str_contains($entry, "\0") || str_contains($entry, '\\')) {
            $zip->close();
            throw new DeployHttpError(400, 'Entry non valida nello zip.');
        }
        if (str_starts_with($entry, '/')) {
            $zip->close();
            throw new DeployHttpError(400, "Percorso assoluto vietato nello zip: {$entry}");
        }
        $segments = explode('/', rtrim($entry, '/'));
        if (in_array('..', $segments, true)) {
            $zip->close();
            throw new DeployHttpError(400, "Path traversal vietato nello zip: {$entry}");
        }
        $normalized = strtolower(ltrim($entry, './'));
        if (in_array($normalized, $protected, true)) {
            $zip->close();
            throw new DeployHttpError(400, "File protetto non sovrascrivibile dal deploy: {$entry}");
        }
    }

    // --- 7. Estrazione in cartella temporanea isolata ---
    if (!mkdir($tmpDir, 0755, true)) {
        $zip->close();
        throw new RuntimeException('Impossibile creare la cartella temporanea di estrazione.');
    }

    if (!$zip->extractTo($tmpDir)) {
        $zip->close();
        throw new RuntimeException('Errore durante l\'estrazione dello zip.');
    }
    $zip->close();

    // Verifica minima di sanità: l'archivio deve contenere index.php e app/src.
    if (!is_file($tmpDir . '/index.php') || !is_dir($tmpDir . '/app/src')) {
        throw new DeployHttpError(400, 'Archivio incompleto: mancano index.php o app/src/.');
    }

    if (!is_dir($rootDir . '/app') && !mkdir($rootDir . '/app', 0755, true)) {
        throw new RuntimeException('Impossibile creare la cartella app/.');
    }

    // --- 8. Swap atomico delle directory gestite (assets, app/src, app/vendor) ---
    // Rinominare directory sulla stessa partizione è istantaneo: niente finestra
    // in cui il sito ha metà file nuovi e metà vecchi, e niente vecchi asset orfani.
    $managedDirs = ['assets', 'app/src', 'app/vendor'];
    foreach ($managedDirs as $relDir) {
        $src = $tmpDir . '/' . $relDir;
        if (!is_dir($src)) {
            continue;
        }
        $dst = $rootDir . '/' . $relDir;
        $backup = $dst . '._old_' . $runId;

        if (is_dir($dst)) {
            if (!rename($dst, $backup)) {
                throw new RuntimeException("Impossibile spostare la directory esistente: {$relDir}");
            }
            $swappedBackups[$dst] = $backup;
        }

        if (!rename($src, $dst)) {
            // Rollback immediato della directory corrente
            if (isset($swappedBackups[$dst])) {
                @rename($swappedBackups[$dst], $dst);
                unset($swappedBackups[$dst]);
            }
            throw new RuntimeException("Impossibile attivare la nuova directory: {$relDir}");
        }
    }

    // --- 9. Sostituzione dei file singoli di root e di app/.htaccess ---
    $rootEntries = scandir($tmpDir);
    if (is_array($rootEntries)) {
        foreach ($rootEntries as $name) {
            if ($name === '.' || $name === '..' || $name === 'deploy-hook.php' || str_starts_with($name, '.env')) {
                continue;
            }
            $src = $tmpDir . '/' . $name;
            if (!is_file($src)) {
                continue;
            }
            if (!rename($src, $rootDir . '/' . $name)) {
                throw new RuntimeException("Impossibile aggiornare il file: {$name}");
            }
        }
    }

    if (is_file($tmpDir . '/app/.htaccess')) {
        if (!rename($tmpDir . '/app/.htaccess', $rootDir . '/app/.htaccess')) {
            throw new RuntimeException('Impossibile aggiornare app/.htaccess.');
        }
    }

    // --- 10. Rimozione dei backup vecchi e reset OPcache ---
    foreach ($swappedBackups as $backupDir) {
        removeTree($backupDir);
    }

    clearstatcache(true);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }

    $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

    $responseStatus = 200;
    $responsePayload = [
        'success' => true,
        'message' => 'Deploy completato.',
        'files' => $fileCount,
        'sha256' => $zipSha256,
        'elapsed_ms' => $elapsedMs,
    ];
} catch (DeployHttpError $e) {
    $responseStatus = $e->status;
    $responsePayload = ['success' => false, 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $responseStatus = 500;
    $responsePayload = ['success' => false, 'message' => 'Errore durante il deploy: ' . $e->getMessage()];
} finally {
    if (is_file($tmpZip)) {
        @unlink($tmpZip);
    }
    if (is_dir($tmpDir)) {
        removeTree($tmpDir);
    }
}

respond($responseStatus, $responsePayload);
