# Deploy produzione — ecf.edysma.com (Aruba senza SSH)

Il deploy è automatizzato con **GitHub Actions** (`.github/workflows/deploy.yml`):
ad ogni `push` su `main` (o avvio manuale da *Actions → Run workflow*) GitHub:

1. esegue i test PHPUnit (`composer test`); se un test fallisce, blocca il deploy;
2. compila l'admin Vue e installa le dipendenze PHP di produzione (`--no-dev --optimize-autoloader`), snellendo `app/vendor/` (~1.000 file inutili rimossi);
3. crea un **singolo archivio `release.zip`** (~1,5 MB, senza `app/.env`);
4. lo invia via **HTTPS POST** con firma **HMAC-SHA256** e timestamp anti-replay allo script `deploy-hook.php` sul server Aruba, che estrae lo zip e sostituisce in modo atomico `assets/`, `app/src/`, `app/vendor/` e i file di root preservando sempre `app/.env`;
5. verifica `GET https://ecf.edysma.com/health`.

Admin e backend convivono sulla root del sottodominio `ecf.edysma.com`:

```
https://ecf.edysma.com/            → pannello admin (SPA)
https://ecf.edysma.com/embed.js    → loader per i siti terzi
https://ecf.edysma.com/api/...     → API (gestite da Slim)
https://ecf.edysma.com/health      → healthcheck
```

## Struttura sul server Aruba

```
/ (document root di ecf.edysma.com)
├─ .htaccess             serve i file statici; instrada il resto a index.php
├─ index.html            admin SPA (build Vite)
├─ assets/               JS/CSS dell'admin
├─ embed.js              loader
├─ index.php             front controller Slim
├─ deploy-hook.php       ricevitore del deploy (caricato una tantum, mai sovrascritto)
└─ app/                  codice backend NON servito (protetto da app/.htaccess)
   ├─ src/  vendor/
   ├─ .env               configurazione di produzione (caricato una tantum, mai sovrascritto)
   └─ .htaccess          "Require all denied"
```

---

## Setup iniziale (una tantum)

> **Importante:** se in precedenza avevi collegato il repository GitHub dal pannello
> Aruba sulla stessa cartella di `ecf.edysma.com`, **scollegalo** prima di procedere,
> altrimenti un pull dal pannello Aruba sovrascriverebbe i file buildati coi sorgenti grezzi.

### 1. Genera un segreto di deploy
In locale esegui:
```bash
openssl rand -hex 32
```
Conserva la stringa generata (64 caratteri esadecimali): va copiata sia in `app/.env` su Aruba sia su GitHub Secrets.

### 2. Prepara e carica i 3 file iniziali su Aruba (via FTP / File Manager)
Nella document root di `ecf.edysma.com` carica una sola volta:

1. `deploy-hook.php` ← da `deploy/templates/deploy-hook.php`
2. `app/.htaccess` ← da `deploy/templates/htaccess-app`
3. `app/.env` ← compilato a partire da `backend/.env.production.example` con:
   - credenziali DB Aruba (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`)
   - `APP_URL=https://ecf.edysma.com` e `APP_BASE_PATH=` (vuoto)
   - `JWT_SECRET` casuale e lungo
   - `DEPLOY_SECRET` = la stringa generata al punto 1
   - `MAIL_*` = credenziali SMTP Aruba Business con mittente su dominio con SPF/DMARC valido (es. `MAIL_FROM_ADDRESS=ecf@edysma.com` / `noreply@edysma.com`; **evitare** domini tecnici tipo `@vu000816.arubabiz.net` privi di SPF/DMARC perché Gmail li blocca)

### 3. Configura GitHub Secrets
Nel repository GitHub (`ran6195/ECF`), apri **Settings → Secrets and variables → Actions → New repository secret**:

- **`DEPLOY_SECRET`** *(obbligatorio)*: la stessa stringa inserita in `app/.env` su Aruba.
- **`DEPLOY_URL`** *(opzionale)*: di default è `https://ecf.edysma.com/deploy-hook.php` (impostalo solo se cambi nome allo script o dominio).

### 4. Inizializza il database (una tantum, se il DB è vuoto)
In locale, con `backend/.env.production` compilato (gitignorato):
```bash
php deploy/export-sql.php > deploy/build/database.sql
```
Apri **phpMyAdmin** su Aruba e importa `deploy/build/database.sql`. Crea le tabelle e l'utente admin.

### 5. Lancia il primo deploy
Fai `git push` su `main` oppure vai su GitHub → **Actions → Deploy produzione (ecf.edysma.com) → Run workflow**.
Al termine verifica:
- `https://ecf.edysma.com/health` → `{"success":true,"service":"ecf"}`
- `https://ecf.edysma.com/` → login admin

---

## Aggiornamenti successivi

- **Codice (backend / admin / `embed.js`):** basta fare `push` su `main` (o lanciare manualmente il workflow su GitHub Actions).
- **Build locale manuale (opzionale):**
  ```bash
  bash deploy/build.sh
  ( cd backend && composer install )   # ripristina PHPUnit in locale dopo --no-dev
  ```

### Migrazioni schema su DB esistente
Le variazioni di schema per DB già popolati stanno in `deploy/migrations/`. Da
applicare **una volta** via phpMyAdmin, in ordine:

- `2026-06-18-add-forms-style.sql` — aggiunge `forms.style` (stile/tema per form).
- `2026-08-02-add-redirect-privacy-recaptcha.sql` — aggiunge `forms.redirect_url`,
  `forms.recaptcha_enabled/site_key/secret_key` e il tipo campo `privacy_consent`.
- `2026-08-11-add-time-slot-field-type.sql` — aggiunge il tipo campo `time_slot`
  (fascia oraria configurabile: ora inizio, ora fine, step in minuti).
- `2026-09-28-add-brevo-integration.sql` — aggiunge `forms.brevo_*`,
  `submissions.brevo_*` e la tabella `brevo_attributes`.
- `2026-12-05-add-email-notifications.sql` — aggiunge `forms.notify_*`,
  `forms.autoresponder_*` e le colonne di esito invio su `submissions`.
- `2026-12-05-add-api-v1-keys.sql` — aggiunge `api_keys` e `api_idempotency_keys`
  per l'API RESTful v1 (`/api/v1/*`, chiavi API con scope e idempotenza).
- `2026-12-05-add-users-hierarchy.sql` — estende `users` con gerarchia a 4 ruoli
  (`super_admin`, `admin`, `editor`, `viewer`), `is_active`, `parent_id`, `token_version`
  (promuovendo gli account esistenti a `super_admin`) e crea `password_tokens`.
- `2026-12-05-add-audit-logs.sql` — crea la tabella `audit_logs` per il Registro attività
  (immutabile, visibile solo ai `super_admin`, conservazione 24 mesi).
- `2026-12-06-add-spam-alert-config.sql` — aggiunge su `forms` le colonne `spam_alert_*`
  per la configurazione per-form degli avvisi anti-spam (default: attivo, 5 tentativi in 60 minuti, cooldown 60 minuti).
- `2026-12-06-add-submissions-is-imported.sql` — aggiunge `submissions.is_imported`
  per filtrare i dati storici importati da CSV/JSON rispetto ai nuovi invii ECF.
