<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Form;
use Ecf\Models\Submission;
use Ecf\Services\Auditor;
use Ecf\Services\BrevoService;
use Ecf\Services\FileStorage;
use Ecf\Services\FormRenderer;
use Ecf\Services\FormValidator;
use Ecf\Services\NotificationService;
use Ecf\Services\RecaptchaVerifier;
use Ecf\Services\SpamAlertService;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Endpoint pubblici consumati da embed.js: render dell'HTML e submit.
 */
final class EmbedController
{
    /**
     * GET /api/embed/{uuid}/render → fragment HTML (text/html).
     * 404 se il form non esiste o non è "active".
     *
     * Le risposte (sia 200 sia 404) sono marcate esplicitamente no-store/no-cache
     * (+ X-Accel-Expires: 0 per il reverse proxy nginx su Aruba) così modifiche,
     * attivazioni o cambi stato del form sono visibili subito sui siti ospiti
     * senza dover svuotare la cache del browser o del proxy.
     */
    public function render(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::with('fields')->where('uuid', $args['uuid'])->first();

        if ($form === null || !$form->isActive()) {
            $response->getBody()->write('<!-- ECF: form non trovato o non attivo -->');
            return $this->withNoCache($response)
                ->withHeader('Content-Type', 'text/html; charset=utf-8')
                ->withStatus(404);
        }

        $html = (new FormRenderer())->render($form);
        $response->getBody()->write($html);

        return $this->withNoCache($response)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withStatus(200);
    }

    private function withNoCache(Response7 $response): Response7
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Expires', '0')
            ->withHeader('X-Accel-Expires', '0');
    }

    /**
     * POST /api/embed/{uuid}/submit → valida e salva la submission.
     */
    public function submit(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::with('fields')->where('uuid', $args['uuid'])->first();

        if ($form === null || !$form->isActive()) {
            return Response::error($response, 'Form non trovato o non attivo.', 404);
        }

        Auditor::instance()->setFormId($form->id);

        // Se il corpo multipart supera post_max_size PHP scarta in silenzio sia
        // $_POST sia $_FILES: senza questo controllo l'utente vedrebbe errori
        // "campo obbligatorio" su tutto il form invece del vero motivo.
        if ($this->exceedsPostMaxSize($request)) {
            return Response::error($response, 'I file allegati superano la dimensione massima consentita. Riduci il numero o la dimensione dei file e riprova.', 413);
        }

        $input = (array) ($request->getParsedBody() ?? []);
        $files = $request->getUploadedFiles();

        // Honeypot valorizzato → silent drop: rispondo ok senza salvare, ma
        // registro il tentativo nel Registro attività (categoria security) e
        // avviso i Super Admin via email se la soglia oraria viene superata.
        $honeypot = $input[FormRenderer::HONEYPOT_KEY] ?? '';
        if (is_string($honeypot) && trim($honeypot) !== '') {
            (new SpamAlertService())->handleHoneypotBlocked(
                $form,
                $this->clientIp($request),
                $this->str($input['source_url'] ?? null, 500),
                $honeypot,
                $input,
                $request->getUri()->getPath()
            );

            return Response::success(
                $response,
                ['redirect_url' => $form->redirect_url ?: null],
                $form->success_message ?: 'Grazie!'
            );
        }

        if ($form->recaptchaActive()) {
            $token = (string) ($input['g-recaptcha-response'] ?? '');
            $ok = (new RecaptchaVerifier())->verify($form->recaptcha_secret_key, $token, $this->clientIp($request));
            if (!$ok) {
                return Response::validationError(
                    $response,
                    ['recaptcha' => ['Verifica non superata.']],
                    'Verifica reCAPTCHA non superata. Riprova.'
                );
            }
        }

        $validator = new FormValidator();
        if (!$validator->validate($form, $input, $files)) {
            return Response::validationError($response, $validator->errors());
        }

        // Elaborazione dei file (ricodifica immagini) PRIMA di salvare la
        // submission: un'immagine non decodificabile diventa un normale 422.
        $storage = new FileStorage();
        $prepared = [];
        foreach ($validator->acceptedFiles() as $fieldKey => $items) {
            foreach ($items as $item) {
                try {
                    $prepared[] = ['field_key' => (string) $fieldKey, 'name' => $item['name']]
                        + $storage->prepare($item['file'], $item['type']);
                } catch (\RuntimeException $e) {
                    $storage->discardPrepared($prepared);
                    return Response::validationError($response, [
                        (string) $fieldKey => [sprintf('"%s": %s', $item['name'], $e->getMessage())],
                    ]);
                }
            }
        }

        $submission = new Submission([
            'form_id' => $form->id,
            'payload' => $validator->clean(),
            'source_url' => $this->str($input['source_url'] ?? null, 500),
            'ip' => $this->clientIp($request),
            'user_agent' => $this->str($request->getHeaderLine('User-Agent'), 255),
        ]);
        $submission->save();

        if ($prepared !== []) {
            try {
                $storage->persist($submission, $prepared);
            } catch (\Throwable $e) {
                // Niente submission "a metà" (dati senza i file dichiarati nel payload).
                $storage->discardPrepared($prepared);
                $submission->forceDelete();
                error_log('[ECF] Salvataggio file fallito: ' . $e->getMessage());

                return Response::error($response, 'Non è stato possibile salvare i file allegati. Riprova più tardi.', 500);
            }
        }

        // Integrazioni post-salvataggio (Brevo, notifica email, autoresponder):
        // mai bloccanti per la risposta all'utente. La submission è già salvata
        // sopra; eventuali fallimenti restano visibili come errori in admin e
        // ciascun canale è isolato nel proprio try/catch.
        $dirty = false;

        if ($form->brevoActive()) {
            try {
                (new BrevoService())->syncContact($form, $validator->clean());
                // "now()" non esiste in questo progetto (solo componenti Illuminate,
                // senza illuminate/foundation): una stringa data va bene comunque,
                // il cast 'datetime' del model la normalizza al salvataggio.
                $submission->brevo_synced_at = date('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                $submission->brevo_sync_error = mb_substr($e->getMessage(), 0, 500);
            }
            $dirty = true;
        }

        if ($form->notifyActive() || $form->autoresponderActive()) {
            $notifications = new NotificationService();

            if ($form->notifyActive()) {
                try {
                    $notifications->sendNotification($form, $submission);
                    $submission->notify_sent_at = date('Y-m-d H:i:s');
                } catch (\Throwable $e) {
                    $submission->notify_error = mb_substr($e->getMessage(), 0, 500);
                }
                $dirty = true;
            }

            if ($form->autoresponderActive()) {
                try {
                    $notifications->sendAutoresponder($form, $submission);
                    $submission->autoresponder_sent_at = date('Y-m-d H:i:s');
                } catch (\Throwable $e) {
                    $submission->autoresponder_error = mb_substr($e->getMessage(), 0, 500);
                }
                $dirty = true;
            }
        }

        if ($dirty) {
            $submission->save();
        }

        return Response::success(
            $response,
            ['id' => $submission->id, 'redirect_url' => $form->redirect_url ?: null],
            $form->success_message ?: 'Grazie! Il modulo è stato inviato.'
        );
    }

    private function exceedsPostMaxSize(Request $request): bool
    {
        $length = (int) $request->getHeaderLine('Content-Length');
        $limit = $this->iniBytes((string) ini_get('post_max_size'));

        return $limit > 0 && $length > $limit;
    }

    private function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $num = (int) $value;

        return match ($unit) {
            'g' => $num * 1024 ** 3,
            'm' => $num * 1024 ** 2,
            'k' => $num * 1024,
            default => (int) $value,
        };
    }

    private function str(?string $value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    private function clientIp(Request $request): ?string
    {
        $server = $request->getServerParams();
        $ip = $server['REMOTE_ADDR'] ?? null;

        return $ip ? mb_substr((string) $ip, 0, 45) : null;
    }
}
