<?php

declare(strict_types=1);

namespace Ecf\Controllers;

use Ecf\Models\PasswordToken;
use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Services\MailerService;
use Ecf\Services\PasswordTokenService;
use Ecf\Support\Env;
use Ecf\Support\Jwt;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface as Response7;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AuthController
{
    public const MIN_PASSWORD_LENGTH = 8;

    /**
     * POST /api/auth/login → { token, user }
     */
    public function login(Request $request, Response7 $response): Response7
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');

        if ($email === '' || $password === '') {
            return Response::error($response, 'Email e password sono obbligatorie.', 422);
        }

        $user = User::where('email', $email)->first();

        // Messaggio generico: non rivela se l'email esiste.
        if ($user === null || !$user->verifyPassword($password)) {
            Auditor::instance()->record('access', 'login_failed', [
                'user' => null,
                'outcome' => 'denied',
                'properties' => [
                    'email' => $email,
                    'user_exists' => $user !== null,
                ],
            ]);
            return Response::error($response, 'Credenziali non valide.', 401);
        }

        if (!$user->is_active) {
            Auditor::instance()->record('access', 'login_failed', [
                'user' => $user,
                'outcome' => 'denied',
                'properties' => [
                    'email' => $email,
                    'reason' => 'account_disabled',
                ],
            ]);
            return Response::error($response, 'Account disattivato. Contatta un amministratore.', 403);
        }

        $user->last_login_at = date('Y-m-d H:i:s');
        $user->save();

        Auditor::instance()->setUser($user);
        Auditor::instance()->record('access', 'login', [
            'user' => $user,
            'outcome' => 'ok',
            'properties' => [
                'remember' => !empty($body['remember']),
            ],
        ]);

        return Response::success($response, [
            'token' => $this->issueToken($user),
            'user' => $user->toPublicArray(true),
        ]);
    }

    /**
     * POST /api/auth/logout → registra l'uscita esplicita nel registro attività.
     */
    public function logout(Request $request, Response7 $response): Response7
    {
        /** @var User $user */
        $user = $request->getAttribute('user');

        Auditor::instance()->record('access', 'logout', [
            'user' => $user,
            'outcome' => 'ok',
        ]);

        return Response::success($response, null, 'Disconnessione registrata.');
    }

    /**
     * GET /api/auth/me → profilo aggiornato dell'utente autenticato + capabilities.
     */
    public function me(Request $request, Response7 $response): Response7
    {
        /** @var User $user */
        $user = $request->getAttribute('user');

        return Response::success($response, $user->toPublicArray(true));
    }

    /**
     * POST /api/auth/change-password → cambio password autonomo dal proprio profilo.
     * Incrementa token_version (revoca altre sessioni) e restituisce un nuovo JWT.
     */
    public function changePassword(Request $request, Response7 $response): Response7
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $body = (array) ($request->getParsedBody() ?? []);

        $current = (string) ($body['current_password'] ?? '');
        $next = (string) ($body['new_password'] ?? '');
        $errors = [];

        if ($current === '' || !$user->verifyPassword($current)) {
            $errors['current_password'][] = 'La password attuale non è corretta.';
        }
        if (mb_strlen($next) < self::MIN_PASSWORD_LENGTH) {
            $errors['new_password'][] = 'La nuova password deve avere almeno ' . self::MIN_PASSWORD_LENGTH . ' caratteri.';
        }

        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $user->password_hash = password_hash($next, PASSWORD_DEFAULT);
        $user->token_version = ((int) $user->token_version) + 1;
        $user->save();

        Auditor::instance()->record('access', 'password_changed', [
            'user' => $user,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'subject_label' => $user->auditLabel(),
            'outcome' => 'ok',
        ]);

        return Response::success($response, [
            'token' => $this->issueToken($user),
            'user' => $user->toPublicArray(true),
        ], 'Password aggiornata correttamente.');
    }

    /**
     * POST /api/auth/forgot-password → invia link di recupero password via SMTP.
     * Risponde sempre 200 con messaggio generico per evitare enumerazione degli account.
     */
    public function forgotPassword(Request $request, Response7 $response): Response7
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $email = strtolower(trim((string) ($body['email'] ?? '')));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return Response::validationError($response, ['email' => ['Inserisci un indirizzo email valido.']]);
        }

        if (!MailerService::isConfigured()) {
            return Response::error(
                $response,
                'Recupero password via email non disponibile sul server: contatta un amministratore.',
                503
            );
        }

        $user = User::where('email', $email)->first();
        if ($user !== null && $user->is_active) {
            try {
                (new PasswordTokenService())->sendLink($user, PasswordToken::PURPOSE_RESET, $this->appUrl($request));
                Auditor::instance()->record('access', 'password_reset_requested', [
                    'user' => null,
                    'subject_type' => 'user',
                    'subject_id' => $user->id,
                    'subject_label' => $user->auditLabel(),
                    'outcome' => 'ok',
                    'properties' => ['email' => $email],
                ]);
            } catch (\Throwable) {
                // Non esponiamo dettagli interni SMTP su un endpoint pubblico.
            }
        }

        return Response::success(
            $response,
            null,
            'Se l\'indirizzo è associato a un account attivo, riceverai un\'email con le istruzioni per reimpostare la password.'
        );
    }

    /**
     * POST /api/auth/reset-password → completa l'impostazione password da link invito o recupero.
     */
    public function resetPassword(Request $request, Response7 $response): Response7
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $plainToken = trim((string) ($body['token'] ?? ''));
        $newPassword = (string) ($body['new_password'] ?? '');

        $errors = [];
        if ($plainToken === '') {
            $errors['token'][] = 'Token mancante o non valido.';
        }
        if (mb_strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
            $errors['new_password'][] = 'La password deve avere almeno ' . self::MIN_PASSWORD_LENGTH . ' caratteri.';
        }
        if ($errors !== []) {
            return Response::validationError($response, $errors);
        }

        $record = PasswordToken::with('user')
            ->where('token_hash', PasswordToken::hashToken($plainToken))
            ->first();

        if ($record === null || !$record->isValid() || $record->user === null || !$record->user->is_active) {
            return Response::error($response, 'Link scaduto o già utilizzato. Richiedi un nuovo link.', 400);
        }

        $user = $record->user;
        $user->password_hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $user->token_version = ((int) $user->token_version) + 1;
        $user->save();

        $record->used_at = date('Y-m-d H:i:s');
        $record->save();

        Auditor::instance()->record('access', 'password_reset', [
            'user' => $user,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'subject_label' => $user->auditLabel(),
            'outcome' => 'ok',
            'properties' => ['purpose' => $record->purpose],
        ]);

        return Response::success($response, null, 'Password impostata correttamente. Ora puoi accedere.');
    }

    private function issueToken(User $user): string
    {
        return Jwt::issue([
            'sub' => $user->id,
            'email' => $user->email,
            'role' => $user->normalizedRole(),
            'tv' => (int) $user->token_version,
        ]);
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

        return $authority !== '' ? "{$scheme}://{$authority}" : 'http://localhost:5173';
    }
}
