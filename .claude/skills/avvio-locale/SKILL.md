---
name: avvio-locale
description: Avvia l'ambiente di sviluppo locale di ECF — MySQL, migration, API PHP su :8080 e admin Vite su :5180 — senza passaggi manuali. Usalo quando l'utente chiede di avviare, provare o testare ECF in locale o aprire il pannello admin. Per fermare i server usa la skill stop-locale.
---

# Avvio ambiente locale ECF

Esegui lo script con il Bash tool (impiega pochi secondi, i server restano in background):

```bash
bash ".claude/skills/avvio-locale/start.sh"
```

Lo script, in ordine:
1. avvia MySQL con `brew services` se non risponde e crea `ECFDatabase` se manca;
2. installa le dipendenze solo se mancano `backend/vendor` o `admin/node_modules`;
3. esegue `php database/migrate.php` (idempotente, solo DB locale);
4. avvia l'API PHP su `http://localhost:8080` e l'admin su `http://localhost:5180`, saltando ciò che è già in esecuzione per questo progetto (le porte occupate da altri progetti non vengono mai toccate);
5. verifica `/health` e la home dell'admin e stampa l'esito.

Per fermare i server: `bash ".claude/skills/avvio-locale/start.sh" --stop` (MySQL resta attivo).

Log: `.claude/skills/avvio-locale/logs/` (`api.log`, `admin.log`, `migrate.log`) — leggili se un servizio risulta non attivo.

Regole:
- Non stampare in chat le credenziali: indica che stanno in `backend/.env` (`ADMIN_EMAIL`, `ADMIN_PASSWORD`).
- Non lanciare `composer seed` o `migrate --fresh` senza conferma dell'utente (creano/azzerano dati).
- Agisce solo sul DB locale `127.0.0.1`; mai su altri ambienti.
