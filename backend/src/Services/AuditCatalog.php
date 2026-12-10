<?php

declare(strict_types=1);

namespace Ecf\Services;

/**
 * Catalogo centrale dei testi leggibili in italiano per il registro attività.
 * Nel DB si salvano esclusivamente codici stabili; la traduzione avviene solo
 * alla lettura (API + CSV).
 *
 * IMPORTANTE: ogni nuova rotta o azione aggiunta al backend va inserita qui.
 */
final class AuditCatalog
{
    /** @var array<string, string> */
    public const CATEGORIES = [
        'view' => 'Consultazione',
        'action' => 'Azione',
        'change' => 'Modifica dati',
        'access' => 'Accesso',
        'system' => 'Sistema',
        'publish' => 'Pubblicazione',
        'security' => 'Sicurezza / Anti-spam',
    ];

    /** @var array<string, string> */
    public const OUTCOMES = [
        'ok' => 'Riuscito',
        'invalid' => 'Dati non validi',
        'denied' => 'Negato',
        'not_found' => 'Non trovato',
        'expired' => 'Scaduto',
        'throttled' => 'Troppi tentativi',
        'error' => 'Errore',
    ];

    /** @var array<string, string> */
    public const CHANNELS = [
        'web' => 'Pannello web',
        'api' => 'API / Embed',
        'console' => 'Console',
        'job' => 'Processo',
    ];

    /** @var array<string, string> */
    public const ROLES = [
        'super_admin' => 'Super Admin',
        'admin' => 'Admin',
        'editor' => 'Editor',
        'viewer' => 'Viewer',
        'api_key' => 'Chiave API',
    ];

    /** @var array<string, string> */
    public const SUBJECTS = [
        'project' => 'Progetto',
        'form' => 'Form',
        'form_field' => 'Campo form',
        'user' => 'Utente',
        'api_key' => 'Chiave API',
        'submission' => 'Submission',
    ];

    /** @var array<string, string> Codici azione (nomi rotta, eventi modelli, accessi, dominio, sistema) */
    public const ACTIONS = [
        // --- Accessi (category: access) ---
        'login' => 'Accesso con password',
        'login_failed' => 'Tentativo di accesso fallito',
        'logout' => 'Uscita dall\'account',
        'password_changed' => 'Cambio password personale',
        'password_reset_requested' => 'Richiesta recupero password',
        'password_reset' => 'Impostazione nuova password via link',
        'user.invited' => 'Invio email di invito utente',
        'user.forms_assigned' => 'Modifica form assegnati all\'utente',
        'user.projects_assigned' => 'Modifica progetti assegnati all\'utente',
        'api_key.created' => 'Creazione chiave API',
        'api_key.revoked' => 'Revoca chiave API',
        'api_key.deleted' => 'Eliminazione chiave API',

        // --- Eventi di dominio (category: publish / action) ---
        'form.published' => 'Pubblicazione form (stato attivo)',
        'form.unpublished' => 'Cambio stato form (bozza/disabilitato)',
        'form.duplicated' => 'Duplicazione form',
        'submissions.imported' => 'Importazione storica submission',
        'submission.archived' => 'Archiviazione submission (cestino)',
        'submission.restored' => 'Ripristino submission dal cestino',

        // --- Modifiche modelli (category: change) ---
        'project.created' => 'Creazione progetto',
        'project.updated' => 'Modifica progetto',
        'project.deleted' => 'Eliminazione progetto',
        'form.created' => 'Creazione form',
        'form.updated' => 'Modifica form',
        'form.deleted' => 'Eliminazione form',
        'form_field.created' => 'Aggiunta campo form',
        'form_field.updated' => 'Modifica campo form',
        'form_field.deleted' => 'Rimozione campo form',
        'user.created' => 'Creazione utente',
        'user.updated' => 'Modifica utente',
        'user.deleted' => 'Eliminazione utente',
        'api_key.updated' => 'Aggiornamento chiave API',

        // --- Sicurezza / Anti-spam (category: security) ---
        'submission.spam_honeypot' => 'Tentativo spam bloccato (honeypot)',
        'spam.alert_sent' => 'Invio avviso spam ai Super Admin',

        // --- Sistema / console (category: system) ---
        'command' => 'Esecuzione comando console',
        'audit.pruned' => 'Pulizia periodica registro attività',

        // --- Rotte Auth ---
        'POST /api/auth/login' => 'Invio credenziali di accesso',
        'POST /api/auth/logout' => 'Disconnessione utente',
        'GET /api/auth/me' => 'Verifica profilo utente',
        'POST /api/auth/change-password' => 'Richiesta cambio password',
        'POST /api/auth/forgot-password' => 'Richiesta email recupero password',
        'POST /api/auth/reset-password' => 'Conferma nuova password da link',

        // --- Rotte Admin Progetti ---
        'GET /api/projects' => 'Elenco progetti',
        'GET /api/projects/{id:[0-9]+}' => 'Dettaglio progetto',
        'POST /api/projects' => 'Creazione nuovo progetto',
        'PUT /api/projects/{id:[0-9]+}' => 'Modifica progetto',
        'DELETE /api/projects/{id:[0-9]+}' => 'Eliminazione progetto',

        // --- Rotte Admin Form ---
        'GET /api/forms' => 'Elenco form',
        'POST /api/forms' => 'Creazione nuovo form',
        'POST /api/forms/preview' => 'Anteprima live form',
        'GET /api/forms/{id:[0-9]+}' => 'Apertura dettaglio form',
        'PUT /api/forms/{id:[0-9]+}' => 'Salvataggio modifiche form',
        'PATCH /api/forms/{id:[0-9]+}/status' => 'Cambio stato form',
        'PATCH /api/forms/{id:[0-9]+}/project' => 'Spostamento form in progetto',
        'DELETE /api/forms/{id:[0-9]+}' => 'Eliminazione form',
        'POST /api/forms/{id:[0-9]+}/duplicate' => 'Duplicazione form',
        'GET /api/forms/{id:[0-9]+}/submissions' => 'Consultazione submission del form',
        'GET /api/forms/{id:[0-9]+}/submissions/export' => 'Export CSV submission del form',
        'GET /api/forms/{id:[0-9]+}/submissions/{sid:[0-9]+}/files/{fid:[0-9]+}' => 'Download file allegato a una submission',
        'GET /api/forms/{id:[0-9]+}/submissions/{sid:[0-9]+}/files/zip' => 'Download zip dei file di una submission',
        'POST /api/forms/{id:[0-9]+}/submissions/import' => 'Importazione storica submission del form',
        'POST /api/forms/{id:[0-9]+}/brevo/test-connection' => 'Test connessione Brevo',
        'GET /api/forms/{id:[0-9]+}/brevo/attributes' => 'Lettura attributi Brevo',
        'POST /api/forms/{id:[0-9]+}/mail/test' => 'Invio email di test SMTP',
        'GET /api/mail/status' => 'Verifica stato SMTP globale',

        // --- Rotte Admin Submission globali ---
        'GET /api/submissions' => 'Consultazione tutte le submission',
        'GET /api/submissions/latest' => 'Polling live submission',
        'GET /api/submissions/export' => 'Export CSV di tutte le submission',
        'DELETE /api/submissions/{id:[0-9]+}' => 'Archiviazione submission (cestino)',
        'POST /api/submissions/{id:[0-9]+}/restore' => 'Ripristino submission dal cestino',
        'POST /api/submissions/bulk-delete' => 'Archiviazione multipla submission',
        'POST /api/submissions/bulk-restore' => 'Ripristino multiplo submission',

        // --- Rotte Admin Utenti ---
        'GET /api/users' => 'Elenco utenti',
        'POST /api/users' => 'Creazione utente',
        'PUT /api/users/{id:[0-9]+}' => 'Modifica utente',
        'POST /api/users/{id:[0-9]+}/invite' => 'Reinvio invito email utente',
        'DELETE /api/users/{id:[0-9]+}' => 'Eliminazione utente',

        // --- Rotte Admin Chiavi API ---
        'GET /api/api-keys' => 'Elenco chiavi API',
        'POST /api/api-keys' => 'Generazione chiave API',
        'PATCH /api/api-keys/{id:[0-9]+}' => 'Modifica permessi chiave API',
        'DELETE /api/api-keys/{id:[0-9]+}' => 'Revoca/eliminazione chiave API',

        // --- Rotte Registro Attività ---
        'GET /api/audit-logs' => 'Consultazione registro attività',
        'GET /api/audit-logs/export' => 'Export CSV registro attività',
        'POST /api/audit-logs/prune' => 'Avvio manuale pulizia registro',

        // --- Rotte API v1 (machine-to-machine / AI) ---
        'GET /api/v1/schema' => 'API v1 · Lettura schema',
        'GET /api/v1/openapi.json' => 'API v1 · Lettura OpenAPI',
        'GET /api/v1/projects' => 'API v1 · Elenco progetti',
        'POST /api/v1/projects' => 'API v1 · Creazione progetto',
        'GET /api/v1/projects/{id:[0-9]+}' => 'API v1 · Dettaglio progetto',
        'PATCH /api/v1/projects/{id:[0-9]+}' => 'API v1 · Modifica parziale progetto',
        'DELETE /api/v1/projects/{id:[0-9]+}' => 'API v1 · Eliminazione progetto',
        'GET /api/v1/forms' => 'API v1 · Elenco form',
        'POST /api/v1/forms' => 'API v1 · Creazione form',
        'POST /api/v1/forms/preview' => 'API v1 · Anteprima/validazione form',
        'GET /api/v1/forms/{identifier}' => 'API v1 · Dettaglio form',
        'PATCH /api/v1/forms/{identifier}' => 'API v1 · Modifica parziale form',
        'DELETE /api/v1/forms/{identifier}' => 'API v1 · Eliminazione form',
        'POST /api/v1/forms/{identifier}/duplicate' => 'API v1 · Duplicazione form',
        'GET /api/v1/forms/{identifier}/submissions' => 'API v1 · Lettura submission',

        // --- Server MCP (Streamable HTTP) ---
        'POST /mcp' => 'MCP · Chiamata JSON-RPC',
        'GET /mcp' => 'MCP · Richiesta GET non supportata',
        'DELETE /mcp' => 'MCP · Chiusura sessione',

        // --- Rotte Embed pubbliche ---
        'POST /api/embed/{uuid}/submit' => 'Invio pubblico form (embed)',
        'GET /api/files/{id:[0-9]+}/download' => 'Download file tramite link firmato (email)',
        'files.pruned' => 'Eliminazione file scaduti (conservazione)',
    ];

    public static function categoryLabel(string $code): string
    {
        return self::CATEGORIES[$code] ?? $code;
    }

    public static function outcomeLabel(string $code): string
    {
        return self::OUTCOMES[$code] ?? $code;
    }

    public static function channelLabel(string $code): string
    {
        return self::CHANNELS[$code] ?? $code;
    }

    public static function roleLabel(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return self::ROLES[$code] ?? $code;
    }

    public static function subjectLabel(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return self::SUBJECTS[$code] ?? $code;
    }

    public static function actionLabel(string $code): string
    {
        return self::ACTIONS[$code] ?? $code;
    }
}
