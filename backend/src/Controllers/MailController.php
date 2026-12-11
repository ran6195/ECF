<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\Form;
use Ecf\Services\MailerService;
use Ecf\Services\NotificationService;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Stato della configurazione SMTP globale e invio email di test per-form.
 */
final class MailController
{
    /** GET /api/mail/status → dice all'admin se SMTP è configurato in app/.env. */
    public function status(Request $request, Response7 $response): Response7
    {
        $configured = MailerService::isConfigured();

        return Response::success($response, [
            'configured' => $configured,
            'from_address' => $configured ? MailerService::fromAddress() : null,
            'from_name' => $configured ? MailerService::fromName() : null,
        ]);
    }

    /**
     * POST /api/forms/{id}/mail/test
     * Body: { recipient?: string } (default: email dell'admin autenticato).
     */
    public function test(Request $request, Response7 $response, array $args): Response7
    {
        $form = Form::find((int) $args['id']);
        if ($form === null) {
            return Response::error($response, 'Form non trovato.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $auth = (array) ($request->getAttribute('auth') ?? []);
        $recipient = trim((string) ($body['recipient'] ?? ($auth['email'] ?? '')));

        if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            return Response::validationError($response, [
                'recipient' => ['Inserisci un indirizzo email destinatario valido per il test.'],
            ]);
        }

        try {
            (new NotificationService())->sendTest($form, $recipient);
        } catch (\RuntimeException $e) {
            return Response::error($response, $e->getMessage(), 422);
        }

        return Response::success(
            $response,
            ['recipient' => $recipient],
            "Email di test inviata a {$recipient}."
        );
    }
}
