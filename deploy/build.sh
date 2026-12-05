#!/usr/bin/env bash
#
# Costruisce il pacchetto di deploy pronto per https://ecf.edysma.com:
#   - deploy/build/release.zip   → singolo archivio (~1,5 MB, senza app/.env)
#                                  pronto per il deploy automatico via deploy-hook.php
#   - deploy/build/release/      → cartella esplosa (comoda per ispezione o primo upload)
#   - deploy/build/database.sql  → solo in locale se presente backend/.env.production
#
# Uso:
#   bash deploy/build.sh         # build locale (genera anche database.sql se c'è .env.production)
#   bash deploy/build.sh --ci    # build CI/CD (GitHub Actions: usa npm ci, non richiede .env.production)
#
set -euo pipefail

CI_MODE=false
for arg in "$@"; do
  case "$arg" in
    --ci) CI_MODE=true ;;
    *)
      echo "✗ Argomento sconosciuto: $arg" >&2
      exit 1
      ;;
  esac
done

# --- Configurazione (vuoto = root del sottodominio ecf.edysma.com) ---
BASE_PATH="${BASE_PATH:-}"
BASE_PATH="${BASE_PATH#/}"
BASE_PATH="${BASE_PATH%/}"

if [ -z "$BASE_PATH" ]; then
  REWRITE_BASE="/"
  VITE_BASE="/"
  OUT_SUBDIR="release"
else
  REWRITE_BASE="/$BASE_PATH/"
  VITE_BASE="/$BASE_PATH/"
  OUT_SUBDIR="$BASE_PATH"
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BACKEND="$ROOT/backend"
ADMIN="$ROOT/admin"
DEPLOY="$ROOT/deploy"
OUT="$DEPLOY/build/$OUT_SUBDIR"
ZIP_PATH="$DEPLOY/build/release.zip"

echo "▶ ECF · build pacchetto di deploy (base=$VITE_BASE, ci=$CI_MODE)"

# --- 1. Backend: dipendenze di produzione (senza dev) ---
echo "▶ composer install (--no-dev --optimize-autoloader)"
( cd "$BACKEND" && composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist )

# --- 2. Admin: build di produzione ---
echo "▶ build admin (base=$VITE_BASE)"
if [ "$CI_MODE" = true ]; then
  ( cd "$ADMIN" && npm ci --silent && npm run build -- --base="$VITE_BASE" )
else
  ( cd "$ADMIN" && npm install --silent && npm run build -- --base="$VITE_BASE" )
fi

# --- 3. Assemblaggio pacchetto ---
echo "▶ assemblaggio in $OUT"
rm -rf "$OUT" "$ZIP_PATH"
mkdir -p "$OUT/app"

# Admin (index.html + assets/) nella root
cp -R "$ADMIN/dist/." "$OUT/"

# Loader embed servito dalla stessa origine
cp "$BACKEND/public/embed.js" "$OUT/embed.js"

# Front controller di produzione + .htaccess di root
cp "$DEPLOY/templates/index.php" "$OUT/index.php"
sed "s|__REWRITE_BASE__|$REWRITE_BASE|g" "$DEPLOY/templates/htaccess-root" > "$OUT/.htaccess"

# File versione letto dall'admin per rilevare automaticamente un nuovo deploy
# e ricaricare la pagina se la tab era rimasta aperta su chunk obsoleti.
GIT_SHA="$(git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || echo 'local')"
BUILT_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
BUILD_VERSION="${GIT_SHA}-$(date -u +%s)"
printf '{"version":"%s","built_at":"%s"}\n' "$BUILD_VERSION" "$BUILT_AT" > "$OUT/version.json"

# Codice backend (non servito direttamente) in app/
# Nota: database/ (migrazioni CLI) non è incluso in produzione (hosting senza shell).
cp -R "$BACKEND/src" "$OUT/app/src"
cp -R "$BACKEND/vendor" "$OUT/app/vendor"
cp "$DEPLOY/templates/htaccess-app" "$OUT/app/.htaccess"

# --- 4. Snellimento vendor/ (riduce ~1.000 file inutili in produzione) ---
echo "▶ snellimento app/vendor/"

# Carbon porta ~850 file di traduzione lingua; in ECF servono solo it ed en.
CARBON_LANG="$OUT/app/vendor/nesbot/carbon/src/Carbon/Lang"
if [ -d "$CARBON_LANG" ]; then
  find "$CARBON_LANG" -maxdepth 1 -type f ! -name 'en.php' ! -name 'it.php' -delete
fi

# Rimuove cartelle di test/documentazione e metadati non necessari a runtime.
find "$OUT/app/vendor" -type d \( -name 'tests' -o -name 'Tests' -o -name 'test' -o -name 'docs' -o -name 'doc' -o -name '.github' \) -prune -exec rm -rf {} +
find "$OUT/app/vendor" -type f \( -name '*.md' -o -name '*.MD' -o -name 'LICENSE*' -o -name 'CHANGELOG*' -o -name 'phpunit.xml*' -o -name '.editorconfig' -o -name '.gitignore' -o -name '.gitattributes' -o -name '.DS_Store' \) -delete
find "$OUT" -name '.DS_Store' -delete

# --- 5. Creazione archivio singolo release.zip (SEMPRE senza app/.env e senza deploy-hook.php) ---
echo "▶ creazione $ZIP_PATH"
( cd "$OUT" && zip -q -r -9 "$ZIP_PATH" . )

FILE_COUNT="$(find "$OUT" -type f | wc -l | tr -d ' ')"
ZIP_SIZE="$(du -h "$ZIP_PATH" | awk '{print $1}')"

# --- 6. Solo in locale: copia opzionale .env.production nella cartella esplosa + database.sql ---
if [ "$CI_MODE" = false ] && [ -f "$BACKEND/.env.production" ]; then
  cp "$BACKEND/.env.production" "$OUT/app/.env"
  echo "▶ generazione database.sql"
  php "$DEPLOY/export-sql.php" > "$DEPLOY/build/database.sql"
fi

echo ""
echo "✓ Pacchetto pronto ($FILE_COUNT file, zip $ZIP_SIZE):"
echo "  • $ZIP_PATH  → archivio unico per deploy-hook.php (senza app/.env)"
echo "  • $OUT/      → contenuto esploso"
if [ "$CI_MODE" = false ] && [ -f "$DEPLOY/build/database.sql" ]; then
  echo "  • $DEPLOY/build/database.sql → schema + admin (import una tantum via phpMyAdmin)"
fi
if [ "$CI_MODE" = false ]; then
  echo ""
  echo "  Nota: in locale ricorda di ripristinare le dipendenze dev (PHPUnit) con:"
  echo "        ( cd backend && composer install )"
fi
