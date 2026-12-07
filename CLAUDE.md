# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Panoramica

ECF centralizza la definizione di form in MySQL, li serve a **siti terzi** via uno snippet JS (isolato in Shadow DOM) e ne raccoglie le submission. Tre parti:

| Parte | Stack | Cartella |
|---|---|---|
| API / backend | PHP 8.1+ · Slim 4 · Eloquent (`illuminate/database`) · firebase/php-jwt | `backend/` |
| Loader embed | JS vanilla, zero dipendenze | `backend/public/embed.js` |
| Admin SPA | Vue 3 + Vite (Composition API, `<script setup>`) | `admin/` |

Documentazione estesa già presente: `README.md` (setup e API), `ARCHITETTURA.md` (schema DB e scelte), `deploy/README.md` (procedura di collaudo). `PROMPT_CLAUDE_CODE.md` è il prompt di generazione iniziale, storico.

## Comandi

```bash
# Backend (da backend/)
composer install
composer migrate                  # idempotente; --fresh (php database/migrate.php --fresh) ricrea da zero
composer seed                     # admin + form "Contatti"; stampa l'UUID pubblico del form
composer fresh                    # migrate + seed
composer test                     # PHPUnit
composer audit:prune              # elimina le voci del registro attività più vecchie di 24 mesi
vendor/bin/phpunit --filter testNomeDelMetodo    # singolo test
vendor/bin/phpunit tests/FormValidatorTest.php   # singolo file
php -S localhost:8080 -t public public/index.php # dev server (index.php fa anche da router per i file statici)

# Admin (da admin/)
npm install && npm run dev        # http://localhost:5173, login con le credenziali del seed
npm run build

# Build pacchetto di deploy in locale (dalla radice)
bash deploy/build.sh              # genera deploy/build/release.zip (+ database.sql se c'è backend/.env.production)
( cd backend && composer install )  # ripristina le dipendenze dev dopo il build (--no-dev le rimuove)
```

Il DB locale è `ECFDatabase` su `127.0.0.1`, utente `root` senza password; lo schema deve esistere prima di `migrate`.

## Architettura

**Fonte di verità unica.** `form_fields` definisce sia l'HTML sia le regole di validazione. `FormRenderer` genera il fragment HTML + `<style>` inline; `FormValidator` valida il payload contro gli stessi campi. Il client non costruisce mai la struttura del form e fa solo validazione UX.

Flusso: `embed.js` trova gli elementi `[data-ecf-form]` → `GET /api/embed/{uuid}/render` → inietta HTML+CSS in uno Shadow Root → intercetta il submit → `POST /api/embed/{uuid}/submit` → mostra `success_message` (o fa redirect se il form ha `redirect_url`), oppure renderizza gli errori 422 per campo.

L'anteprima dell'admin **non** riproduce il rendering: `FormPreview.vue` chiama `POST /api/forms/preview`, che costruisce Form e FormField in memoria e usa lo stesso `FormRenderer` della produzione. Non duplicare logica di rendering lato Vue.

Le rotte stanno tutte in `backend/src/bootstrap.php`. Il dettaglio form viaggia come `{ ...form, fields[] }`: il `PUT` manda l'oggetto intero e `FormController::syncFields()` fa il diff (cancella prima i campi rimossi, così le loro `key` si liberano per il vincolo `UNIQUE(form_id, key)`).

Per automazioni e agenti AI sono esposte due interfacce autenticate dalle stesse API Key con scope granulari (`ApiKeyMiddleware`, gestite dall'admin in `/api/api-keys`, inclusi `forms:*`, `submissions:read` e `audit:read`):
- **RESTful v1** sotto `/api/v1/*` (`ApiV1Controller`, `FormDefinitionService`, `ApiSchemaService`): validazione **strict** (nessuno scarto silenzioso), `PATCH` parziale, `Idempotency-Key`, segreti sempre mascherati in lettura e discovery dinamica su `GET /api/v1/schema` e `GET /api/v1/openapi.json`.
- **Server MCP nativo** su `/mcp` (`McpController`, `McpServerService`): trasporto Streamable HTTP stateless (JSON-RPC 2.0 su `POST /mcp`, compatibile con hosting Aruba senza daemon esterni), con filtro automatico di tool e risorse (`ecf://schema`, `ecf://forms`) in base agli scope della chiave API.

Il pannello admin implementa una gerarchia utenti a 4 ruoli (`super_admin > admin > editor > viewer`, Opzione A — team interno) in `User` + `UserController` + `AuthMiddleware`: `AuthMiddleware` verifica live su DB `is_active` e `token_version` (revoca immediata su cambio ruolo/password/disattivazione) e applica le capability per rotta; `UserController` garantisce non-escalation e protezione dell'ultimo `super_admin` attivo. Anche gli `admin` possono gestire le proprie chiavi API/MCP personali (`api_keys.user_id`), senza lo scope `audit:read` di default; un `super_admin` vede e gestisce tutte le chiavi e può concedere l'accesso ai log sia a un singolo `admin` (`users.can_view_audit_logs`, lasciando `prune` esclusivo al `super_admin`) sia a una singola chiave API esistente (`PATCH /api/api-keys/{id}`).

**Registro attività (Audit Log).** La tabella immutabile `audit_logs` (visibile solo ai `super_admin` via `/api/audit-logs`, capability `view_audit_logs`) registra:
- richieste HTTP (`AuditMiddleware`: `view` su GET autenticate, `action` su mutazioni/invii pubblici; esclude `/health`, `/api/audit-logs/latest` e registra solo errori su `/api/submissions/latest` e `/api/forms/preview`);
- eventi di accesso e dominio (`login`, `login_failed`, `logout`, `password_changed`, `password_reset*`, `user.invited`, `api_key.*`, `form.published/unpublished/duplicated`);
- modifiche ai modelli core tramite il trait `Ecf\Models\Concerns\Auditable` applicato a `Form`, `FormField`, `User`, `ApiKey` (usando `DatabaseTransactionsManager::afterCommit()` per non loggare transazioni annullate).

Tutte le voci di una stessa richiesta condividono lo stesso `request_id` (ULID) e vengono accumulate nel buffer di `Auditor` per essere scritte con un solo batch `INSERT` a fine risposta (`register_shutdown_function`). Il modello `AuditLog` blocca `save()` su record esistenti, `update()` e `delete()` con `LogicException`. Conservazione: **24 mesi**, con pulizia giornaliera opportunistica in shutdown (per Aruba senza cron), comando CLI `composer audit:prune` e pulsante manuale nella pagina admin.

Attenzione: query di aggiornamento/cancellazione di massa (`Model::where(...)->update()`/`delete()`) saltano gli hook di `Auditable` — per cancellazioni di modelli auditati iterare con `->get()->each->delete()` (vedi `syncFields()`). Per sospendere la registrazione in seed o import usare `Auditor::instance()->withoutAuditing(fn () => ...)`.

## Modifiche che toccano più file

**Aggiungere un tipo di campo** — vanno allineati tutti:
1. `FormDefinitionService::FIELD_TYPES` (riutilizzato da `FormController`) e `ApiSchemaService::schema()` (descrizione per `/api/v1/schema`)
2. `FormRenderer::renderField()` (match sul tipo) e, se serve, `FormValidator::validateField()`
3. `backend/database/migrate.php` — sia l'ENUM nella `create()` sia l'`ALTER TABLE ... MODIFY COLUMN type ENUM(...)` in coda, che tiene allineate le installazioni esistenti
4. `deploy/export-sql.php` (ENUM nello schema esportato) + un nuovo file in `deploy/migrations/AAAA-MM-GG-*.sql` per i DB già popolati
5. `admin/src/components/FieldEditor.vue` (lista tipi + editor delle proprietà specifiche)

Logica condivisa tra render e validazione va in un service dedicato (vedi `TimeSlotGenerator`, usato da entrambi per generare lo stesso insieme di slot).

**Aggiungere un token di tema:** `Form::THEME_DEFAULTS` + whitelist in `FormController::normalizeStyle()` + `admin/src/theme.js` (`DEFAULT_THEME`, che deve combaciare) + `StyleEditor.vue`. `submitBg` è volutamente fuori da `THEME_DEFAULTS`: senza valore esplicito segue `primary`.

**Cambiare schema DB:** `migrate.php` deve restare idempotente (guard `hasTable`/`hasColumn`) e la stessa variazione va replicata in `deploy/export-sql.php` e in `deploy/migrations/`, perché in collaudo non c'è shell e si importa via phpMyAdmin.

**Aggiungere una rotta o un modello al Registro attività:**
- Ogni nuova rotta o azione di dominio va aggiunta a `Ecf\Services\AuditCatalog::ACTIONS` con la relativa etichetta italiana (così la pagina Registro attività e l'export CSV la mostrano tradotta anziché con il codice grezzo).
- Per auditare un nuovo modello Eloquent, usare il trait `Ecf\Models\Concerns\Auditable` e implementare `auditType()`, `auditLabel()` e (se necessario) `auditExcludedFields()` e `auditFormId()`.

## Vincoli da non rompere

- **Escape**: ogni valore dinamico nel render passa da `FormRenderer::e()`. Il CSS custom per form è ripulito dai caratteri che spezzerebbero lo stile.
- **Validazione server autoritativa**; `privacy_consent` è forzato `required` lato server, mai sulla parola del client.
- **reCAPTCHA v2 non può vivere nello Shadow DOM** (SecurityError sulle iframe di Google): il sitekey viaggia come attributo `data-recaptcha-sitekey` sul `<form>`, `embed.js` crea il widget nel DOM principale e lo proietta via `<slot name="ecf-recaptcha">`. Il token è monouso → `grecaptcha.reset()` dopo ogni tentativo. La verifica server è **fail-closed**. Attivare reCAPTCHA rende `allowed_origins` obbligatorio (la site key è legata al dominio).
- **Honeypot** `_ecf_hp`: se valorizzato la submission è scartata in silenzio (rispondendo 200 al bot senza salvare in `submissions`), ma `SpamAlertService::handleHoneypotBlocked()` registra l'evento nel Registro attività (`category = security`, `action = submission.spam_honeypot`, `outcome = denied`) sopprimendo la voce HTTP generica `ok`, e invia un avviso email configurabile per-form (tab *Anti-spam*, colonne `forms.spam_alert_*`; default: attivo, 5 tentativi in 60 minuti, cooldown 60 minuti, destinatari tutti i Super Admin attivi o lista personalizzata).
- **Due middleware CORS distinti**: `CorsOriginMiddleware` (per-form, legge `allowed_origins`; vuoto/NULL = modalità aperta di test) sulle rotte embed, `AdminCorsMiddleware` (permissivo, riflette l'Origin, consente `Authorization`) sulle rotte admin. Non unificarli.
- **JWT su Apache**: l'header `Authorization` è inoltrato a PHP dal `.htaccess` (`SetEnvIf` + `RewriteRule E=HTTP_AUTHORIZATION`). Toccando il rewrite, verificare che l'admin resti autenticato in produzione.
- **Fuso orario**: `Database::boot()` fissa `Europe/Rome` per PHP e passa a MySQL un offset numerico (non il nome della zona, che richiederebbe le tabelle di fuso caricate).
- **`embed.js` è servito statico con cache lunga** (1 giorno): modificandolo, lo snippet va versionato con `?v=`.
- Il `uuid` del form è pubblico, non è un segreto; la `recaptcha_secret_key` non esce mai dagli endpoint pubblici.

## Deploy

Produzione su sottodominio dedicato `https://ecf.edysma.com` (Aruba gestito senza SSH; collaudo in locale). Il deploy è automatizzato da `.github/workflows/deploy.yml` (push su `main` + `workflow_dispatch`): esegue `composer test`, lancia `bash deploy/build.sh --ci` (che snellisce `app/vendor/` e produce il singolo archivio `deploy/build/release.zip` senza `app/.env`), lo invia via HTTPS POST con firma HMAC-SHA256 a `deploy-hook.php` sul server (caricato una tantum da `deploy/templates/deploy-hook.php`) e verifica `/health`. Admin e API convivono nella root del sottodominio (`APP_BASE_PATH` vuoto, same-origin); il codice backend sta in `app/` protetto da `Require all denied`, e `app/.env` (con `DEPLOY_SECRET`) resta fisso sul server e non viene mai sovrascritto. `deploy/build/` è generato e gitignorato — non modificarlo a mano.

## Convenzioni

- Commenti in italiano, orientati al *perché* (soprattutto dove una scelta non ovvia evita un bug noto); messaggi di commit in italiano all'imperativo.
- PHP: `declare(strict_types=1)`, PSR-4 namespace `Ecf\`, classi `final` dove non estese, risposte JSON uniformi via `Ecf\Support\Response` (`{ success, data?, errors?, message? }`).
- Nessun container DI oltre a quello minimale di Slim: i service sono istanziati nei controller.
- I test (`backend/tests/`) girano **senza DB**: `Tests\Support::makeForm()` costruisce Form e FormField in memoria con `setRelation('fields', ...)`.
