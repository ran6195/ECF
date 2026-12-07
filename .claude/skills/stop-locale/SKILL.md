---
name: stop-locale
description: Ferma i server di sviluppo locali di ECF (API PHP su :8080 e admin Vite su :5180), senza toccare processi di altri progetti né MySQL. Usalo quando l'utente chiede di fermare, spegnere o interrompere ECF in locale o i suoi server di sviluppo.
---

# Arresto ambiente locale ECF

Esegui con il Bash tool:

```bash
bash ".claude/skills/avvio-locale/start.sh" --stop
```

Lo script ferma solo i processi in ascolto su :8080 e :5180 la cui cartella di lavoro è dentro questo progetto; se una porta è occupata da un altro progetto lo segnala e non la tocca. MySQL resta attivo (è condiviso con altri progetti): fermalo solo se l'utente lo chiede esplicitamente, con `brew services stop mysql`.

Riporta all'utente l'esito riga per riga come stampato dallo script.
