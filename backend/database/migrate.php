<?php

declare(strict_types=1);

/**
 * Migrazione delle tabelle ECF tramite lo Schema Builder di Eloquent.
 * Idempotente: crea le tabelle solo se non esistono.
 *
 * Uso:  composer migrate     (oppure  php database/migrate.php)
 *       php database/migrate.php --fresh   → elimina e ricrea le tabelle
 */

use Dotenv\Dotenv;
use Ecf\Support\Database;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
if (file_exists($root . '/.env')) {
    Dotenv::createImmutable($root)->safeLoad();
}

Database::boot();

$schema = Capsule::schema();
$fresh = in_array('--fresh', $argv ?? [], true);

if ($fresh) {
    echo "Modalità --fresh: elimino le tabelle esistenti...\n";
    $schema->disableForeignKeyConstraints();
    foreach (['audit_logs', 'password_tokens', 'api_idempotency_keys', 'api_keys', 'brevo_attributes', 'project_user', 'form_user', 'submission_files', 'submissions', 'form_fields', 'forms', 'projects', 'users'] as $table) {
        $schema->dropIfExists($table);
    }
    $schema->enableForeignKeyConstraints();
}

// --- users ---
if (!$schema->hasTable('users')) {
    $schema->create('users', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->string('email', 190)->unique();
        $t->string('name', 190)->nullable();
        $t->string('password_hash', 255);
        $t->enum('role', ['super_admin', 'admin', 'editor', 'viewer'])->default('viewer');
        $t->boolean('is_active')->default(true);
        $t->boolean('can_view_audit_logs')->default(false);
        $t->unsignedBigInteger('parent_id')->nullable();
        $t->unsignedInteger('token_version')->default(1);
        $t->timestamp('last_login_at')->nullable();
        $t->timestamps();

        $t->foreign('parent_id')->references('id')->on('users')->onDelete('set null');
    });
    echo "Creata tabella: users\n";
}

// --- users gerarchia (per installazioni preesistenti) ---
if ($schema->hasTable('users') && !$schema->hasColumn('users', 'role')) {
    $schema->table('users', function (Blueprint $t) {
        $t->string('name', 190)->nullable()->after('email');
        $t->enum('role', ['super_admin', 'admin', 'editor', 'viewer'])->default('viewer')->after('password_hash');
        $t->boolean('is_active')->default(true)->after('role');
        $t->unsignedBigInteger('parent_id')->nullable()->after('is_active');
        $t->unsignedInteger('token_version')->default(1)->after('parent_id');
        $t->timestamp('last_login_at')->nullable()->after('token_version');

        $t->foreign('parent_id')->references('id')->on('users')->onDelete('set null');
    });
    // Promuove automaticamente gli account amministratori preesistenti a super_admin.
    Capsule::table('users')->update(['role' => 'super_admin', 'is_active' => 1, 'token_version' => 1]);
    echo "Aggiunte colonne gerarchia utenti a users (account esistenti promossi a super_admin)\n";
}

// --- users.can_view_audit_logs (delega opzionale Registro attività agli Admin) ---
if ($schema->hasTable('users') && !$schema->hasColumn('users', 'can_view_audit_logs')) {
    $schema->table('users', function (Blueprint $t) {
        $t->boolean('can_view_audit_logs')->default(false)->after('is_active');
    });
    echo "Aggiunta colonna: users.can_view_audit_logs\n";
}

// --- password_tokens ---
// Token monouso (hash SHA-256) per inviti nuovi utenti e recupero password via SMTP.
if (!$schema->hasTable('password_tokens')) {
    $schema->create('password_tokens', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('user_id');
        $t->char('token_hash', 64)->unique();
        $t->enum('purpose', ['invite', 'reset'])->default('reset');
        $t->timestamp('expires_at');
        $t->timestamp('used_at')->nullable();
        $t->timestamp('created_at')->useCurrent();

        $t->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
    });
    echo "Creata tabella: password_tokens\n";
}

// --- projects ---
// Contenitori per raggruppare i form per cliente/sito con default opzionali
// (domini CORS e destinatari notifica) e assegnazione permessi a Viewer/Editor.
if (!$schema->hasTable('projects')) {
    $schema->create('projects', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->string('name', 190);
        $t->text('description')->nullable();
        $t->json('default_allowed_origins')->nullable();
        $t->json('default_notify_recipients')->nullable();
        $t->json('default_notify_cc')->nullable();
        $t->json('default_notify_bcc')->nullable();
        $t->string('default_notify_from_name', 190)->nullable();
        $t->string('default_notify_from_email', 190)->nullable();
        $t->string('default_autoresponder_from_name', 190)->nullable();
        $t->string('default_autoresponder_from_email', 190)->nullable();
        $t->string('default_autoresponder_reply_to', 190)->nullable();
        $t->timestamps();
    });
    echo "Creata tabella: projects\n";
}

// --- projects.default_notify_cc/bcc/from / default_autoresponder_* (per installazioni preesistenti) ---
if ($schema->hasTable('projects') && !$schema->hasColumn('projects', 'default_notify_cc')) {
    $schema->table('projects', function (Blueprint $t) {
        $t->json('default_notify_cc')->nullable()->after('default_notify_recipients');
        $t->json('default_notify_bcc')->nullable()->after('default_notify_cc');
        $t->string('default_notify_from_name', 190)->nullable()->after('default_notify_bcc');
        $t->string('default_notify_from_email', 190)->nullable()->after('default_notify_from_name');
        $t->string('default_autoresponder_from_name', 190)->nullable()->after('default_notify_from_email');
        $t->string('default_autoresponder_from_email', 190)->nullable()->after('default_autoresponder_from_name');
        $t->string('default_autoresponder_reply_to', 190)->nullable()->after('default_autoresponder_from_email');
    });
    echo "Aggiunte colonne email default (CC/BCC/From/Reply-To) a projects\n";
}

// --- forms ---
if (!$schema->hasTable('forms')) {
    $schema->create('forms', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('project_id')->nullable();
        $t->char('uuid', 36)->unique();
        $t->string('name', 190);
        $t->text('description')->nullable();
        $t->string('success_message', 255)->nullable();
        $t->string('redirect_url', 500)->nullable();
        $t->json('allowed_origins')->nullable();
        $t->json('style')->nullable();
        $t->boolean('recaptcha_enabled')->default(false);
        $t->string('recaptcha_site_key', 190)->nullable();
        $t->string('recaptcha_secret_key', 190)->nullable();
        $t->boolean('brevo_enabled')->default(false);
        $t->string('brevo_api_key', 190)->nullable();
        $t->unsignedInteger('brevo_list_id')->nullable();
        $t->json('brevo_field_mapping')->nullable();
        $t->boolean('notify_enabled')->default(false);
        $t->json('notify_recipients')->nullable();
        $t->json('notify_cc')->nullable();
        $t->json('notify_bcc')->nullable();
        $t->string('notify_from_name', 190)->nullable();
        $t->string('notify_from_email', 190)->nullable();
        $t->string('notify_subject', 190)->nullable();
        $t->string('notify_reply_to_field', 100)->nullable();
        $t->text('notify_body')->nullable();
        $t->boolean('autoresponder_enabled')->default(false);
        $t->string('autoresponder_email_field', 100)->nullable();
        $t->string('autoresponder_from_name', 190)->nullable();
        $t->string('autoresponder_from_email', 190)->nullable();
        $t->string('autoresponder_reply_to', 190)->nullable();
        $t->string('autoresponder_subject', 190)->nullable();
        $t->text('autoresponder_body')->nullable();
        $t->boolean('spam_alert_enabled')->default(true);
        $t->unsignedSmallInteger('spam_alert_threshold')->default(5);
        $t->unsignedSmallInteger('spam_alert_window_minutes')->default(60);
        $t->unsignedSmallInteger('spam_alert_cooldown_minutes')->default(60);
        $t->json('spam_alert_recipients')->nullable();
        $t->unsignedSmallInteger('file_retention_months')->nullable();
        $t->enum('status', ['draft', 'active', 'disabled'])->default('draft');
        $t->timestamps();

        $t->index('project_id', 'forms_project_id_index');
        $t->foreign('project_id')->references('id')->on('projects')->onDelete('set null');
    });
    echo "Creata tabella: forms\n";
}

// --- forms.project_id (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'project_id')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->unsignedBigInteger('project_id')->nullable()->after('id');
        $t->index('project_id', 'forms_project_id_index');
        $t->foreign('project_id')->references('id')->on('projects')->onDelete('set null');
    });
    echo "Aggiunta colonna: forms.project_id\n";
}

// --- forms.style (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'style')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->json('style')->nullable()->after('allowed_origins');
    });
    echo "Aggiunta colonna: forms.style\n";
}

// --- forms.redirect_url (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'redirect_url')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->string('redirect_url', 500)->nullable()->after('success_message');
    });
    echo "Aggiunta colonna: forms.redirect_url\n";
}

// --- forms.recaptcha_* (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'recaptcha_enabled')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->boolean('recaptcha_enabled')->default(false)->after('style');
        $t->string('recaptcha_site_key', 190)->nullable()->after('recaptcha_enabled');
        $t->string('recaptcha_secret_key', 190)->nullable()->after('recaptcha_site_key');
    });
    echo "Aggiunte colonne: forms.recaptcha_enabled, recaptcha_site_key, recaptcha_secret_key\n";
}

// --- forms.brevo_* (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'brevo_enabled')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->boolean('brevo_enabled')->default(false)->after('recaptcha_secret_key');
        $t->string('brevo_api_key', 190)->nullable()->after('brevo_enabled');
        $t->unsignedInteger('brevo_list_id')->nullable()->after('brevo_api_key');
        $t->json('brevo_field_mapping')->nullable()->after('brevo_list_id');
    });
    echo "Aggiunte colonne: forms.brevo_enabled, brevo_api_key, brevo_list_id, brevo_field_mapping\n";
}

// --- forms.notify_* / autoresponder_* (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'notify_enabled')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->boolean('notify_enabled')->default(false)->after('brevo_field_mapping');
        $t->json('notify_recipients')->nullable()->after('notify_enabled');
        $t->string('notify_subject', 190)->nullable()->after('notify_recipients');
        $t->string('notify_reply_to_field', 100)->nullable()->after('notify_subject');
        $t->boolean('autoresponder_enabled')->default(false)->after('notify_reply_to_field');
        $t->string('autoresponder_email_field', 100)->nullable()->after('autoresponder_enabled');
        $t->string('autoresponder_subject', 190)->nullable()->after('autoresponder_email_field');
        $t->text('autoresponder_body')->nullable()->after('autoresponder_subject');
    });
    echo "Aggiunte colonne: forms.notify_*, autoresponder_*\n";
}

// --- forms.notify_body (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'notify_body')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->text('notify_body')->nullable()->after('notify_reply_to_field');
    });
    echo "Aggiunta colonna: forms.notify_body\n";
}

// --- forms.notify_cc/bcc/from / autoresponder_from/reply_to (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'notify_cc')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->json('notify_cc')->nullable()->after('notify_recipients');
        $t->json('notify_bcc')->nullable()->after('notify_cc');
        $t->string('notify_from_name', 190)->nullable()->after('notify_bcc');
        $t->string('notify_from_email', 190)->nullable()->after('notify_from_name');
        $t->string('autoresponder_from_name', 190)->nullable()->after('autoresponder_email_field');
        $t->string('autoresponder_from_email', 190)->nullable()->after('autoresponder_from_name');
        $t->string('autoresponder_reply_to', 190)->nullable()->after('autoresponder_from_email');
    });
    echo "Aggiunte colonne mittente/CC/BCC/Reply-To a forms\n";
}

// --- forms.spam_alert_* (per installazioni preesistenti) ---
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'spam_alert_enabled')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->boolean('spam_alert_enabled')->default(true)->after('autoresponder_body');
        $t->unsignedSmallInteger('spam_alert_threshold')->default(5)->after('spam_alert_enabled');
        $t->unsignedSmallInteger('spam_alert_window_minutes')->default(60)->after('spam_alert_threshold');
        $t->unsignedSmallInteger('spam_alert_cooldown_minutes')->default(60)->after('spam_alert_window_minutes');
        $t->json('spam_alert_recipients')->nullable()->after('spam_alert_cooldown_minutes');
    });
    echo "Aggiunte colonne: forms.spam_alert_*\n";
}

// --- forms.file_retention_months (per installazioni preesistenti) ---
// NULL = i file caricati restano finché esiste la submission/il form.
if ($schema->hasTable('forms') && !$schema->hasColumn('forms', 'file_retention_months')) {
    $schema->table('forms', function (Blueprint $t) {
        $t->unsignedSmallInteger('file_retention_months')->nullable()->after('spam_alert_recipients');
    });
    echo "Aggiunta colonna: forms.file_retention_months\n";
}

// --- form_fields ---
if (!$schema->hasTable('form_fields')) {
    $schema->create('form_fields', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('form_id');
        $t->string('key', 100);
        $t->string('label', 190);
        $t->enum('type', ['text', 'email', 'textarea', 'number', 'select', 'radio', 'checkbox', 'date', 'hidden', 'privacy_consent', 'time_slot', 'file', 'section', 'tel']);
        $t->boolean('required')->default(false);
        $t->string('placeholder', 190)->nullable();
        $t->json('options')->nullable();
        $t->json('validation')->nullable();
        $t->text('content')->nullable();
        $t->string('help', 500)->nullable();
        $t->integer('sort_order')->default(0);
        $t->timestamps();

        $t->unique(['form_id', 'key']);
        $t->foreign('form_id')->references('id')->on('forms')->onDelete('cascade');
    });
    echo "Creata tabella: form_fields\n";
}

// --- form_fields.type: mantiene l'ENUM sincronizzato con FormController::FIELD_TYPES (per installazioni preesistenti) ---
// MODIFY COLUMN con lo stesso set di valori è rieseguibile senza errori: nessun guard aggiuntivo necessario.
if ($schema->hasTable('form_fields')) {
    Capsule::statement(
        "ALTER TABLE form_fields MODIFY COLUMN type "
        . "ENUM('text','email','textarea','number','select','radio','checkbox','date','hidden','privacy_consent','time_slot','file','section','tel') NOT NULL"
    );
}

// --- form_fields.content: testo dei blocchi "section" (mini-markdown) ---
if ($schema->hasTable('form_fields') && !$schema->hasColumn('form_fields', 'content')) {
    $schema->table('form_fields', function (Blueprint $t) {
        $t->text('content')->nullable()->after('validation');
    });
    echo "Aggiunta colonna: form_fields.content\n";
}

// --- form_fields.help: testo di aiuto mostrato sotto il controllo (testo semplice) ---
if ($schema->hasTable('form_fields') && !$schema->hasColumn('form_fields', 'help')) {
    $schema->table('form_fields', function (Blueprint $t) {
        $t->string('help', 500)->nullable()->after('content');
    });
    echo "Aggiunta colonna: form_fields.help\n";
}

// --- submissions ---
if (!$schema->hasTable('submissions')) {
    $schema->create('submissions', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('form_id');
        $t->json('payload');
        $t->string('source_url', 500)->nullable();
        $t->string('ip', 45)->nullable();
        $t->string('user_agent', 255)->nullable();
        $t->timestamp('brevo_synced_at')->nullable();
        $t->string('brevo_sync_error', 500)->nullable();
        $t->timestamp('notify_sent_at')->nullable();
        $t->string('notify_error', 500)->nullable();
        $t->timestamp('autoresponder_sent_at')->nullable();
        $t->string('autoresponder_error', 500)->nullable();
        $t->boolean('is_imported')->default(false);
        $t->timestamp('created_at')->useCurrent();
        $t->timestamp('deleted_at')->nullable();
        $t->unsignedBigInteger('deleted_by')->nullable();

        $t->index(['form_id', 'is_imported'], 'submissions_form_imported_index');
        $t->index(['form_id', 'deleted_at'], 'submissions_form_deleted_index');
        $t->foreign('form_id')->references('id')->on('forms')->onDelete('cascade');
        $t->foreign('deleted_by')->references('id')->on('users')->onDelete('set null');
    });
    echo "Creata tabella: submissions\n";
}

// --- submissions.brevo_* (per installazioni preesistenti) ---
if ($schema->hasTable('submissions') && !$schema->hasColumn('submissions', 'brevo_synced_at')) {
    $schema->table('submissions', function (Blueprint $t) {
        $t->timestamp('brevo_synced_at')->nullable()->after('user_agent');
        $t->string('brevo_sync_error', 500)->nullable()->after('brevo_synced_at');
    });
    echo "Aggiunte colonne: submissions.brevo_synced_at, brevo_sync_error\n";
}

// --- submissions.notify_* / autoresponder_* (per installazioni preesistenti) ---
if ($schema->hasTable('submissions') && !$schema->hasColumn('submissions', 'notify_sent_at')) {
    $schema->table('submissions', function (Blueprint $t) {
        $t->timestamp('notify_sent_at')->nullable()->after('brevo_sync_error');
        $t->string('notify_error', 500)->nullable()->after('notify_sent_at');
        $t->timestamp('autoresponder_sent_at')->nullable()->after('notify_error');
        $t->string('autoresponder_error', 500)->nullable()->after('autoresponder_sent_at');
    });
    echo "Aggiunte colonne: submissions.notify_*, autoresponder_*\n";
}

// --- submissions.is_imported (per installazioni preesistenti) ---
if ($schema->hasTable('submissions') && !$schema->hasColumn('submissions', 'is_imported')) {
    $schema->table('submissions', function (Blueprint $t) {
        $t->boolean('is_imported')->default(false)->after('autoresponder_error');
        $t->index(['form_id', 'is_imported'], 'submissions_form_imported_index');
    });
    echo "Aggiunta colonna: submissions.is_imported\n";
}

// --- submissions.deleted_at / deleted_by (archiviazione / soft-delete solo Super Admin) ---
if ($schema->hasTable('submissions') && !$schema->hasColumn('submissions', 'deleted_at')) {
    $schema->table('submissions', function (Blueprint $t) {
        $t->timestamp('deleted_at')->nullable()->after('created_at');
        $t->unsignedBigInteger('deleted_by')->nullable()->after('deleted_at');
        $t->index(['form_id', 'deleted_at'], 'submissions_form_deleted_index');
        $t->foreign('deleted_by')->references('id')->on('users')->onDelete('set null');
    });
    echo "Aggiunte colonne: submissions.deleted_at, deleted_by\n";
}

// --- submission_files: file caricati dai campi di tipo "file" ---
// Il binario sta su disco (storage/uploads, fuori dalla webroot); qui solo i
// metadati. form_id è denormalizzato per la pulizia per-form (retention,
// cancellazione form) senza join sulle submission.
if (!$schema->hasTable('submission_files')) {
    $schema->create('submission_files', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('submission_id');
        $t->unsignedBigInteger('form_id');
        $t->string('field_key', 100);
        $t->string('original_name', 190);
        $t->string('stored_path', 255);
        $t->string('mime', 100);
        $t->unsignedInteger('size');
        $t->char('sha256', 64);
        $t->timestamp('created_at')->useCurrent();

        $t->index(['form_id', 'created_at'], 'submission_files_form_created_index');
        $t->foreign('submission_id')->references('id')->on('submissions')->onDelete('cascade');
        $t->foreign('form_id')->references('id')->on('forms')->onDelete('cascade');
    });
    echo "Creata tabella: submission_files\n";
}

// --- form_user ---
// Form assegnati a Viewer/Editor: se un utente ha almeno una riga qui vede e
// gestisce solo quei form e i loro invii; senza righe resta l'accesso completo
// (retrocompatibile). Ignorata per Admin e Super Admin.
if (!$schema->hasTable('form_user')) {
    $schema->create('form_user', function (Blueprint $t) {
        $t->unsignedBigInteger('user_id');
        $t->unsignedBigInteger('form_id');
        $t->timestamp('created_at')->useCurrent();

        $t->primary(['user_id', 'form_id']);
        $t->index('form_id');
        $t->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        $t->foreign('form_id')->references('id')->on('forms')->onDelete('cascade');
    });
    echo "Creata tabella: form_user\n";
}

// --- project_user ---
// Progetti assegnati a Viewer/Editor: consente di abilitare un utente su tutti
// i form (attuali e futuri) di un progetto, combinato in unione con form_user.
if (!$schema->hasTable('project_user')) {
    $schema->create('project_user', function (Blueprint $t) {
        $t->unsignedBigInteger('user_id');
        $t->unsignedBigInteger('project_id');
        $t->timestamp('created_at')->useCurrent();

        $t->primary(['user_id', 'project_id']);
        $t->index('project_id');
        $t->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        $t->foreign('project_id')->references('id')->on('projects')->onDelete('cascade');
    });
    echo "Creata tabella: project_user\n";
}

// --- brevo_attributes ---
// Cache per-form degli attributi contatto Brevo (category "normal"), aggiornata
// ad ogni test di connessione riuscito dalla modale di configurazione admin.
if (!$schema->hasTable('brevo_attributes')) {
    $schema->create('brevo_attributes', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('form_id');
        $t->string('name', 190);
        $t->string('type', 50)->nullable();
        $t->timestamps();

        $t->unique(['form_id', 'name']);
        $t->foreign('form_id')->references('id')->on('forms')->onDelete('cascade');
    });
    echo "Creata tabella: brevo_attributes\n";
}

// --- api_keys ---
// Chiavi API machine-to-machine (es. agenti AI, integrazioni esterne) per /api/v1/*.
// Il token in chiaro è mostrato una sola volta alla creazione; qui si salva solo SHA-256.
if (!$schema->hasTable('api_keys')) {
    $schema->create('api_keys', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('user_id')->nullable();
        $t->string('name', 190);
        $t->string('key_prefix', 20);
        $t->char('key_hash', 64)->unique();
        $t->json('scopes');
        $t->timestamp('expires_at')->nullable();
        $t->timestamp('last_used_at')->nullable();
        $t->timestamp('revoked_at')->nullable();
        $t->timestamps();

        $t->index('user_id', 'api_keys_user_id_index');
        $t->foreign('user_id')->references('id')->on('users')->onDelete('set null');
    });
    echo "Creata tabella: api_keys\n";
}

// --- api_keys.user_id (proprietario della chiave per isolamento Admin) ---
if ($schema->hasTable('api_keys') && !$schema->hasColumn('api_keys', 'user_id')) {
    $schema->table('api_keys', function (Blueprint $t) {
        $t->unsignedBigInteger('user_id')->nullable()->after('id');
        $t->index('user_id', 'api_keys_user_id_index');
        $t->foreign('user_id')->references('id')->on('users')->onDelete('set null');
    });
    echo "Aggiunta colonna: api_keys.user_id\n";
}

// --- api_idempotency_keys ---
// Evita la creazione di form duplicati su retry di POST /api/v1/forms con Idempotency-Key.
if (!$schema->hasTable('api_idempotency_keys')) {
    $schema->create('api_idempotency_keys', function (Blueprint $t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('api_key_id');
        $t->string('idempotency_key', 128);
        $t->char('request_hash', 64);
        $t->unsignedBigInteger('form_id')->nullable();
        $t->timestamp('created_at')->useCurrent();

        $t->unique(['api_key_id', 'idempotency_key']);
        $t->foreign('api_key_id')->references('id')->on('api_keys')->onDelete('cascade');
        $t->foreign('form_id')->references('id')->on('forms')->onDelete('set null');
    });
    echo "Creata tabella: api_idempotency_keys\n";
}

// --- audit_logs ---
// Registro attività interno immutabile. Nessuna FK: le voci devono sopravvivere
// all'eliminazione di utenti, form e chiavi API.
if (!$schema->hasTable('audit_logs')) {
    Capsule::statement(<<<'SQL'
        CREATE TABLE `audit_logs` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `created_at` DATETIME(3) NOT NULL,
          `request_id` VARCHAR(36) NOT NULL,
          `channel` VARCHAR(10) NOT NULL,
          `category` VARCHAR(16) NOT NULL,
          `action` VARCHAR(100) NOT NULL,
          `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
          `user_name` VARCHAR(190) NULL DEFAULT NULL,
          `user_email` VARCHAR(190) NULL DEFAULT NULL,
          `user_role` VARCHAR(32) NULL DEFAULT NULL,
          `form_id` BIGINT UNSIGNED NULL DEFAULT NULL,
          `subject_type` VARCHAR(40) NULL DEFAULT NULL,
          `subject_id` BIGINT UNSIGNED NULL DEFAULT NULL,
          `subject_label` VARCHAR(190) NULL DEFAULT NULL,
          `method` VARCHAR(10) NULL DEFAULT NULL,
          `url` VARCHAR(500) NULL DEFAULT NULL,
          `status` SMALLINT UNSIGNED NULL DEFAULT NULL,
          `outcome` VARCHAR(12) NOT NULL DEFAULT 'ok',
          `duration_ms` INT UNSIGNED NULL DEFAULT NULL,
          `ip` VARCHAR(45) NULL DEFAULT NULL,
          `user_agent` VARCHAR(255) NULL DEFAULT NULL,
          `properties` JSON NULL DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `audit_logs_created_at_index` (`created_at`),
          KEY `audit_logs_user_created_index` (`user_id`, `created_at`),
          KEY `audit_logs_form_created_index` (`form_id`, `created_at`),
          KEY `audit_logs_category_created_index` (`category`, `created_at`),
          KEY `audit_logs_request_id_index` (`request_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);
    echo "Creata tabella: audit_logs\n";
}

echo "Migrazione completata.\n";
