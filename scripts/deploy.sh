#!/usr/bin/env bash
set -euo pipefail

APP_DIR="${DEPLOY_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
BRANCH="${1:-main}"

if [ -f "${APP_DIR}/composer.phar" ]; then
    COMPOSER=(php "${APP_DIR}/composer.phar")
else
    COMPOSER=(composer)
fi

echo "⚔️ [Daggerheart Campaign Book] Deploy del branch '${BRANCH}' in ${APP_DIR}"

cd "${APP_DIR}"

echo "==> Attivazione modalità manutenzione"
php artisan down || true

# Finché il codice non è cambiato l'app può tornare online. Dopo, codice, dipendenze
# e database potrebbero non corrispondere: meglio restare in manutenzione.
CODE_UPDATED=0
on_error() {
    if [ "${CODE_UPDATED}" -eq 0 ]; then
        echo "==> Errore prima dell'aggiornamento: disattivazione modalità manutenzione" >&2
        php artisan up || true
    else
        echo "==> Errore a deploy iniziato: l'app RESTA in manutenzione." >&2
        echo "    Risolvi il problema e rilancia lo script; per riaprirla a mano: php artisan up" >&2
    fi
}
trap on_error ERR

echo "==> Aggiornamento del codice"
git fetch origin
CODE_UPDATED=1
git reset --hard "origin/${BRANCH}"

echo "==> Dipendenze PHP di produzione"
"${COMPOSER[@]}" install --no-dev --no-interaction --prefer-dist --optimize-autoloader

echo "==> Dipendenze Node"
npm ci --omit=dev

echo "==> Compilazione degli asset"
npm run build

echo "==> Migrazione del database"
php artisan migrate --force --no-interaction

echo "==> Pulizia e rigenerazione delle cache"
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan optimize

echo "==> Disattivazione modalità manutenzione"
php artisan up

echo "✨ Deploy completato con successo! Il Grimorio è online."
