<?php

declare(strict_types=1);

namespace Ecf\Services;

use Ecf\Models\Form;
use Ecf\Models\Submission;
use Ecf\Models\SubmissionFile;
use Ecf\Support\Env;
use Ecf\Support\FileTypes;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Gestione su disco dei file caricati dai campi di tipo "file".
 *
 * - Radice: storage/uploads accanto a src/ (in produzione app/storage/uploads,
 *   protetta da "Require all denied" e non toccata dal deploy hook, che
 *   sostituisce solo assets/, app/src e app/vendor). Sovrascrivibile con UPLOAD_PATH.
 * - Nomi su disco casuali e senza estensione: un file non può mai essere
 *   interpretato/eseguito dal web server anche se la protezione saltasse.
 * - Le immagini vengono sempre ricodificate con GD: elimina EXIF/GPS e
 *   qualsiasi payload "poliglotta" nascosto dopo i dati immagine.
 */
final class FileStorage
{
    /** Durata dei link firmati inviati nelle email di notifica. */
    public const SIGNED_LINK_TTL = 30 * 24 * 3600;

    public static function root(): string
    {
        $custom = trim((string) Env::get('UPLOAD_PATH', ''));

        return rtrim($custom !== '' ? $custom : dirname(__DIR__, 2) . '/storage/uploads', '/');
    }

    /**
     * Prepara un file validato in un file temporaneo pronto da salvare:
     * ricodifica le immagini, copia gli altri formati così come sono.
     *
     * @return array{tmp: string, mime: string, size: int, sha256: string}
     * @throws \RuntimeException se il file non è leggibile o l'immagine non è decodificabile
     */
    public function prepare(UploadedFileInterface $file, string $token): array
    {
        $source = (string) $file->getStream()->getMetadata('uri');
        if ($source === '' || !is_file($source)) {
            throw new \RuntimeException('File non leggibile.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'ecf_up_');
        if ($tmp === false) {
            throw new \RuntimeException('Impossibile creare un file temporaneo.');
        }

        if (FileTypes::isImage($token)) {
            $this->reencodeImage($source, $tmp, $token);
        } elseif (!copy($source, $tmp)) {
            @unlink($tmp);
            throw new \RuntimeException('Impossibile leggere il file caricato.');
        }

        $size = (int) filesize($tmp);

        return [
            'tmp' => $tmp,
            'mime' => FileTypes::canonicalMime($token),
            'size' => $size,
            'sha256' => (string) hash_file('sha256', $tmp),
        ];
    }

    /**
     * Sposta i file preparati nello storage definitivo e crea i record.
     * In caso di errore rimuove quanto già scritto e rilancia.
     *
     * @param array<int, array{field_key: string, name: string, tmp: string, mime: string, size: int, sha256: string}> $prepared
     * @return SubmissionFile[]
     */
    public function persist(Submission $submission, array $prepared): array
    {
        $written = [];
        $records = [];

        try {
            foreach ($prepared as $p) {
                $relative = sprintf('%d/%s/%s', (int) $submission->form_id, date('Y/m'), bin2hex(random_bytes(16)));
                $absolute = $this->absolutePath($relative);
                $this->ensureDirectory(dirname($absolute));

                // rename può fallire tra partizioni diverse (tmp vs storage): ripiego su copy.
                if (!@rename($p['tmp'], $absolute)) {
                    if (!@copy($p['tmp'], $absolute)) {
                        throw new \RuntimeException('Impossibile salvare il file caricato.');
                    }
                    @unlink($p['tmp']);
                }
                @chmod($absolute, 0640);
                $written[] = $absolute;

                $records[] = SubmissionFile::create([
                    'submission_id' => $submission->id,
                    'form_id' => $submission->form_id,
                    'field_key' => $p['field_key'],
                    'original_name' => mb_substr($p['name'], 0, 190),
                    'stored_path' => $relative,
                    'mime' => $p['mime'],
                    'size' => $p['size'],
                    'sha256' => $p['sha256'],
                ]);
            }
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                @unlink($path);
            }
            foreach ($records as $record) {
                $record->delete();
            }
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
        }

        return $records;
    }

    /** @param array<int, array{tmp: string}> $prepared */
    public function discardPrepared(array $prepared): void
    {
        foreach ($prepared as $p) {
            if (isset($p['tmp']) && is_file($p['tmp'])) {
                @unlink($p['tmp']);
            }
        }
    }

    public function absolutePath(string $relative): string
    {
        // Difesa in profondità: stored_path è generato da noi, ma non si
        // accettano mai segmenti che risalgano fuori dalla radice.
        if (str_contains($relative, '..') || str_starts_with($relative, '/') || str_contains($relative, "\0")) {
            throw new \RuntimeException('Percorso file non valido.');
        }

        return self::root() . '/' . $relative;
    }

    public function deleteFile(SubmissionFile $file): void
    {
        try {
            $path = $this->absolutePath($file->stored_path);
            if (is_file($path)) {
                @unlink($path);
            }
        } catch (\Throwable) {
            // Percorso non valido: nulla da rimuovere su disco.
        }
    }

    /**
     * Rimuove dal disco tutti i file di un form. Da chiamare DOPO $form->delete():
     * i record submission_files spariscono già con il CASCADE del DB, ma il
     * CASCADE non tocca il filesystem (ed Eloquent qui non ha event dispatcher).
     */
    public function deleteFormFiles(int $formId): void
    {
        if ($formId <= 0) {
            return;
        }
        $dir = self::root() . '/' . $formId;
        if (is_dir($dir)) {
            $this->removeTree($dir);
        }
    }

    /**
     * Elimina i file più vecchi del periodo di conservazione per i form che lo
     * hanno impostato. Le submission restano: nel payload rimangono i nomi.
     *
     * @return int numero di file eliminati
     */
    public function pruneExpired(?\DateTimeInterface $now = null): int
    {
        $now = $now ? \DateTimeImmutable::createFromInterface($now) : new \DateTimeImmutable();
        $deleted = 0;

        $forms = Form::query()->whereNotNull('file_retention_months')->where('file_retention_months', '>', 0)->get(['id', 'file_retention_months']);
        foreach ($forms as $form) {
            $cutoff = $now->modify('-' . (int) $form->file_retention_months . ' months')->format('Y-m-d H:i:s');
            SubmissionFile::query()
                ->where('form_id', $form->id)
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->chunkById(200, function ($chunk) use (&$deleted) {
                    foreach ($chunk as $file) {
                        $this->deleteFile($file);
                        $file->delete();
                        $deleted++;
                    }
                });
        }

        return $deleted;
    }

    // --- Link firmati (email di notifica, API v1) -------------------------

    /**
     * Elenco file di una submission per API v1 e MCP, con link firmato di
     * download (stessa scadenza delle email).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function apiFiles(Submission $submission): array
    {
        return $submission->files
            ->map(static fn (SubmissionFile $f) => $f->toPublicArray() + ['download_url' => self::signedUrl($f)])
            ->values()
            ->all();
    }

    public static function signedUrl(SubmissionFile $file, ?int $expires = null): string
    {
        $expires ??= time() + self::SIGNED_LINK_TTL;
        $base = rtrim((string) Env::get('APP_URL', ''), '/');

        return sprintf(
            '%s/api/files/%d/download?expires=%d&sig=%s',
            $base,
            $file->id,
            $expires,
            self::signature($file->id, $expires)
        );
    }

    public static function verifySignature(int $fileId, int $expires, string $signature): bool
    {
        if ($expires < time()) {
            return false;
        }

        return hash_equals(self::signature($fileId, $expires), $signature);
    }

    private static function signature(int $fileId, int $expires): string
    {
        // Chiave derivata dal segreto JWT: nessuna nuova variabile da configurare
        // in produzione. Ruotare JWT_SECRET invalida anche i link già inviati.
        $key = hash_hmac('sha256', 'ecf-file-link-v1', (string) Env::get('JWT_SECRET', ''));

        return hash_hmac('sha256', $fileId . '|' . $expires, $key);
    }

    // --- Interni ---------------------------------------------------------

    private function reencodeImage(string $source, string $target, string $token): void
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('Elaborazione immagini non disponibile sul server.');
        }

        $data = @file_get_contents($source);
        $img = $data !== false ? @imagecreatefromstring($data) : false;
        unset($data);
        if ($img === false) {
            throw new \RuntimeException('Immagine non valida o danneggiata.');
        }

        if ($token === 'jpg') {
            $img = $this->applyExifOrientation($img, $source);
        }

        $img = $this->limitSize($img, $token);

        $ok = match ($token) {
            'jpg' => imagejpeg($img, $target, 85),
            'png' => imagepng($img, $target, 6),
            'gif' => imagegif($img, $target),
            'webp' => function_exists('imagewebp') ? imagewebp($img, $target, 85) : false,
            default => false,
        };
        imagedestroy($img);

        if (!$ok) {
            throw new \RuntimeException('Impossibile elaborare l\'immagine.');
        }
    }

    /**
     * La ricodifica scarta l'EXIF, compreso il tag di orientamento: senza questa
     * rotazione le foto scattate in verticale da smartphone uscirebbero ruotate.
     */
    private function applyExifOrientation(\GdImage $img, string $source): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($source);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $rotated = match ($orientation) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => null,
        };
        if ($rotated instanceof \GdImage) {
            imagedestroy($img);

            return $rotated;
        }

        return $img;
    }

    private function limitSize(\GdImage $img, string $token): \GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $max = FileTypes::IMAGE_MAX_SIDE;
        if ($w <= $max && $h <= $max) {
            if (in_array($token, ['png', 'webp'], true)) {
                imagesavealpha($img, true);
            }

            return $img;
        }

        $ratio = min($max / $w, $max / $h);
        $nw = max(1, (int) round($w * $ratio));
        $nh = max(1, (int) round($h * $ratio));
        $dst = imagecreatetruecolor($nw, $nh);
        if (in_array($token, ['png', 'webp', 'gif'], true)) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
        }
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img);

        return $dst;
    }

    private function ensureDirectory(string $dir): void
    {
        $root = self::root();
        if (!is_dir($root)) {
            if (!@mkdir($root, 0750, true) && !is_dir($root)) {
                throw new \RuntimeException('Cartella di storage non scrivibile.');
            }
        }
        // Protezione aggiuntiva nel caso la cartella finisse sotto la webroot.
        $htaccess = dirname($root) . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n");
        }
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cartella di storage non scrivibile.');
        }
    }

    private function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
