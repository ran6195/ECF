<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Submission;
use Ecf\Models\SubmissionFile;
use Ecf\Models\User;
use Ecf\Services\FileStorage;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

/**
 * Download dei file caricati dai campi di tipo "file".
 *
 * - Pannello admin (JWT): singolo file o zip di tutti i file di una submission.
 * - Link firmati a scadenza (email di notifica, API v1): nessuna autenticazione,
 *   la firma HMAC su id+scadenza fa da credenziale.
 *
 * Tutti i download escono con nosniff e, tranne le anteprime immagine
 * richieste esplicitamente dal pannello, come attachment: un file caricato da
 * un utente anonimo non deve mai essere interpretato dal browser come pagina.
 */
final class FileController
{
    /** GET /api/forms/{id}/submissions/{sid}/files/{fid}[?inline=1] */
    public function download(Request $request, Response7 $response, array $args): Response7
    {
        $submission = $this->findSubmission($request, (int) $args['id'], (int) $args['sid']);
        if ($submission === null) {
            return Response::error($response, 'Submission non trovata.', 404);
        }

        $file = $submission->files()->where('id', (int) $args['fid'])->first();
        if ($file === null) {
            return Response::error($response, 'File non trovato o non più disponibile.', 404);
        }

        $inline = ($request->getQueryParams()['inline'] ?? '') === '1' && $file->isImage();

        return $this->stream($response, $file, $inline);
    }

    /** GET /api/forms/{id}/submissions/{sid}/files/zip */
    public function zip(Request $request, Response7 $response, array $args): Response7
    {
        $submission = $this->findSubmission($request, (int) $args['id'], (int) $args['sid']);
        if ($submission === null) {
            return Response::error($response, 'Submission non trovata.', 404);
        }

        $files = $submission->files()->get();
        if ($files->isEmpty()) {
            return Response::error($response, 'Nessun file disponibile per questa submission.', 404);
        }
        if (!class_exists(\ZipArchive::class)) {
            return Response::error($response, 'Creazione archivi zip non disponibile sul server.', 500);
        }

        $storage = new FileStorage();
        $tmp = tempnam(sys_get_temp_dir(), 'ecf_zip_');
        $zip = new \ZipArchive();
        if ($tmp === false || $zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            return Response::error($response, 'Impossibile creare l\'archivio.', 500);
        }

        $used = [];
        foreach ($files as $file) {
            $path = $storage->absolutePath($file->stored_path);
            if (!is_file($path)) {
                continue;
            }
            // Cartella per campo + nome univoco: due foto "IMG_0001.jpg" in campi
            // diversi (o nello stesso) non si sovrascrivono nell'archivio.
            $entry = $file->field_key . '/' . $file->original_name;
            $n = 2;
            while (isset($used[$entry])) {
                $ext = pathinfo($file->original_name, PATHINFO_EXTENSION);
                $base = pathinfo($file->original_name, PATHINFO_FILENAME);
                $entry = $file->field_key . '/' . $base . " ({$n})" . ($ext !== '' ? ".{$ext}" : '');
                $n++;
            }
            $used[$entry] = true;
            $zip->addFile($path, $entry);
        }
        $zip->close();

        $handle = fopen($tmp, 'rb');
        // Il file temporaneo viene rimosso a fine richiesta, dopo l'invio.
        register_shutdown_function(static fn () => @unlink($tmp));

        return $response
            ->withBody(new Stream($handle))
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', $this->disposition('attachment', "submission-{$submission->id}-file.zip"))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** GET /api/files/{id}/download?expires=&sig= (link firmato, pubblico) */
    public function signedDownload(Request $request, Response7 $response, array $args): Response7
    {
        $query = $request->getQueryParams();
        $id = (int) $args['id'];
        $expires = (int) ($query['expires'] ?? 0);
        $sig = (string) ($query['sig'] ?? '');

        if (!FileStorage::verifySignature($id, $expires, $sig)) {
            return Response::error($response, 'Link non valido o scaduto. Il file resta consultabile dal pannello ECF.', 403);
        }

        $file = SubmissionFile::find($id);
        if ($file === null) {
            return Response::error($response, 'File non più disponibile.', 404);
        }

        return $this->stream($response, $file, false);
    }

    private function findSubmission(Request $request, int $formId, int $submissionId): ?Submission
    {
        $query = Submission::query()->where('form_id', $formId)->where('id', $submissionId);

        // Le submission archiviate restano visibili (con i loro file) solo a
        // chi può gestire il cestino, come nelle liste.
        $user = $request->getAttribute('user');
        if ($user instanceof User && $user->canDeleteSubmissions()) {
            $query->withTrashed();
        }

        return $query->first();
    }

    private function stream(Response7 $response, SubmissionFile $file, bool $inline): Response7
    {
        $path = (new FileStorage())->absolutePath($file->stored_path);
        if (!is_file($path)) {
            return Response::error($response, 'File non più disponibile.', 404);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return Response::error($response, 'File non leggibile.', 500);
        }

        return $response
            ->withBody(new Stream($handle))
            ->withHeader('Content-Type', $file->mime)
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('Content-Disposition', $this->disposition($inline ? 'inline' : 'attachment', $file->original_name))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox")
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** Content-Disposition con fallback ASCII e nome UTF-8 (RFC 6266/5987). */
    private function disposition(string $type, string $name): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '_', $name);
        $ascii = str_replace(['"', '\\'], '_', $ascii);

        return sprintf('%s; filename="%s"; filename*=UTF-8\'\'%s', $type, $ascii, rawurlencode($name));
    }
}
