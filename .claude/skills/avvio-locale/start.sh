#!/usr/bin/env bash
# Avvia l'ambiente di sviluppo ECF in locale: MySQL, migration, API PHP (8080), admin Vite (5180).
# Porta admin dedicata: la 5173 di default è spesso occupata da altri progetti Vite.
# Idempotente: salta ciò che è già in esecuzione. Log in .claude/skills/avvio-locale/logs/.
# Uso: start.sh [--stop]
set -u

ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
LOGS="$ROOT/.claude/skills/avvio-locale/logs"
mkdir -p "$LOGS"

API_PORT=8080
ADMIN_PORT=5180

port_busy() { lsof -nP -iTCP:"$1" -sTCP:LISTEN >/dev/null 2>&1; }

# Il processo in ascolto sulla porta appartiene a questo progetto? (cwd dentro $ROOT)
port_is_ours() {
  local pid cwd
  for pid in $(lsof -nP -tiTCP:"$1" -sTCP:LISTEN 2>/dev/null); do
    cwd=$(lsof -a -p "$pid" -d cwd -Fn 2>/dev/null | sed -n 's/^n//p')
    case "$cwd" in "$ROOT"*) return 0 ;; esac
  done
  return 1
}

if [ "${1:-}" = "--stop" ]; then
  for p in $API_PORT $ADMIN_PORT; do
    if port_is_ours "$p"; then
      kill $(lsof -nP -tiTCP:"$p" -sTCP:LISTEN) && echo "Fermato servizio ECF sulla porta $p"
    elif port_busy "$p"; then
      echo "Porta $p occupata da un altro progetto: non la tocco"
    else
      echo "Porta $p già libera"
    fi
  done
  exit 0
fi

# 1. MySQL
if ! mysqladmin -uroot -h127.0.0.1 ping >/dev/null 2>&1; then
  echo "▶ Avvio MySQL (brew services)…"
  brew services start mysql >/dev/null
  for _ in $(seq 1 20); do mysqladmin -uroot -h127.0.0.1 ping >/dev/null 2>&1 && break; sleep 1; done
fi
mysqladmin -uroot -h127.0.0.1 ping >/dev/null 2>&1 || { echo "✗ MySQL non raggiungibile"; exit 1; }
mysql -uroot -h127.0.0.1 -e "CREATE DATABASE IF NOT EXISTS ECFDatabase CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
echo "✓ MySQL attivo (ECFDatabase)"

# 2. Dipendenze (solo se mancano)
[ -d "$ROOT/backend/vendor" ] || ( cd "$ROOT/backend" && composer install --quiet )
[ -d "$ROOT/admin/node_modules" ] || ( cd "$ROOT/admin" && npm install --silent )

# 3. Migration (idempotente)
( cd "$ROOT/backend" && php database/migrate.php >"$LOGS/migrate.log" 2>&1 ) \
  && echo "✓ Migration eseguita" || { echo "✗ Migration fallita: vedi $LOGS/migrate.log"; exit 1; }

# 4. API PHP
if port_is_ours $API_PORT; then
  echo "✓ API già in esecuzione su :$API_PORT"
elif port_busy $API_PORT; then
  echo "✗ Porta $API_PORT occupata da un altro progetto (l'admin si aspetta l'API lì)"; exit 1
else
  # Tutti i descrittori staccati (stdin incluso): altrimenti chi legge l'output
  # dello script (es. una pipe) resterebbe appeso finché il server è vivo.
  ( cd "$ROOT/backend" && nohup php -S localhost:$API_PORT -t public public/index.php </dev/null >"$LOGS/api.log" 2>&1 & ) </dev/null >/dev/null 2>&1
fi

# 5. Admin Vite
if port_is_ours $ADMIN_PORT; then
  echo "✓ Admin già in esecuzione su :$ADMIN_PORT"
elif port_busy $ADMIN_PORT; then
  echo "✗ Porta $ADMIN_PORT occupata da un altro progetto: cambia ADMIN_PORT nello script"; exit 1
else
  ( cd "$ROOT/admin" && nohup npm run dev -- --port $ADMIN_PORT --strictPort </dev/null >"$LOGS/admin.log" 2>&1 & ) </dev/null >/dev/null 2>&1
fi

# 6. Verifica
for _ in $(seq 1 20); do
  curl -sf http://localhost:$API_PORT/health >/dev/null && curl -sf http://localhost:$ADMIN_PORT >/dev/null && break
  sleep 1
done
curl -sf http://localhost:$API_PORT/health >/dev/null && echo "✓ API      http://localhost:$API_PORT" || echo "✗ API non risponde: vedi $LOGS/api.log"
curl -sf http://localhost:$ADMIN_PORT >/dev/null && echo "✓ Admin    http://localhost:$ADMIN_PORT" || echo "✗ Admin non risponde: vedi $LOGS/admin.log"
echo "Credenziali admin: ADMIN_EMAIL / ADMIN_PASSWORD in backend/.env"
