#!/usr/bin/env bash
# Deploy of the monitor-service on its own server, run there as the app user (e.g. monitor@dd.controleonline.com).
#
#   ssh monitor@host 'bash -s -- <sha|tag>' < scripts/deploy.sh
#
# Env: APP_DIR (default ~/c3po), DEPLOY_BRANCH (local branch that points at the release, default master).
#
# The app dir is a git clone of this repo. Code changes by a single "git checkout" of the release: never a
# copy over the old tree. Untouched: .env.local (secrets) and var/ (state, disk cache, locks): both are
# git-ignored, so checkout does not see them. If composer fails, the previous release is checked out again.
# Migrations are forward-only: once they ran, a failure stops here and the code stays on the new release.
set -euo pipefail

REF="${1:?usage: deploy.sh <sha|tag>}"
APP_DIR="${APP_DIR:-$HOME/c3po}"
DEPLOY_BRANCH="${DEPLOY_BRANCH:-master}"
export APP_ENV=prod APP_DEBUG=0 COMPOSER_NO_INTERACTION=1

cd "$APP_DIR"
test -f .env.local || { echo "deploy: $APP_DIR/.env.local is missing (create it once by hand)" >&2; exit 1; }

git fetch --quiet --prune --tags origin '+refs/heads/*:refs/remotes/origin/*'
# A branch name means the remote branch (the local one may be stale); otherwise a sha or tag.
target="$(git rev-parse --verify --quiet "origin/$REF^{commit}" || git rev-parse --verify "$REF^{commit}")"
previous="$(git rev-parse HEAD)"
echo "deploy: $previous -> $target"

# Called under "if": set -e is off inside, hence the explicit &&.
install() {
    git checkout --quiet --force -B "$DEPLOY_BRANCH" "$1" &&
    composer install --no-dev --optimize-autoloader --no-progress --no-interaction
}

if ! install "$target"; then
    echo "deploy: install failed, back to $previous" >&2
    install "$previous" || true
    exit 1
fi

php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
php bin/console cache:clear --no-warmup
php bin/console cache:warmup

echo "deploy: $(git rev-parse --short HEAD) $(tr -d '[:space:]' < VERSION) live in $APP_DIR"
