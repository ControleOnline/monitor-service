#!/usr/bin/env bash
# Incremental FTP deploy of the monitor-service (shared hosting, no SSH, no Composer on the server).
#
#   scripts/ftp-deploy.sh build    composer install --no-dev into vendor/ (run on the CI runner)
#   scripts/ftp-deploy.sh deploy   send only the files whose sha1 changed since the last deploy
#
# Env: FTP_HOST, FTP_USER, FTP_PASSWORD, FTP_DIR (app folder on the FTP, e.g. /public_html/c3po),
#      FTP_PORT (optional, 21), DRY_RUN=true to only list what would be sent.
#
# Rules: never deletes app files and never touches .env.local, config/clients/* (real client files),
# var/ (state, cache on disk, locks) except var/cache/prod, which is removed so the container is rebuilt.
# The server keeps a manifest (.deploy-manifest) with the sha1 of every deployed file.
# Credentials only go to lftp through its stdin script; never echo them and never use "set -x" here.
set -euo pipefail

cd "$(dirname "$0")/.."
BUILD=build/deploy
MANIFEST_NAME=.deploy-manifest

build() {
    composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts \
        --optimize-autoloader --classmap-authoritative
}

# Files that go to the server: versioned files minus development-only ones, plus vendor/.
file_list() {
    {
        git ls-files
        find vendor -type f
    } | grep -vE '^(\.github/|\.release/|docs/|tests/|scripts/|var/)' \
      | grep -vE '^(\.gitignore|\.gitattributes|\.gitmodules|\.scrutinizer\.yml|\.env\.test|\.env\.local.*|\.env\.dev|\.editorconfig|bin/phpunit|phpunit\.dist\.xml|AGENTS\.md|FUNDING\.yml|compose.*\.yaml)$' \
      | grep -vE '^config/clients/' \
      | LC_ALL=C sort -u
}

lftp_run() {
    : "${FTP_HOST:?FTP_HOST missing}" "${FTP_USER:?FTP_USER missing}" "${FTP_PASSWORD:?FTP_PASSWORD missing}"
    # Password through LFTP_PASSWORD (--env-password): never on the command line or in a file.
    # TLS when the server offers it; shared hosts often present a certificate for another name, so it is not verified.
    {
        echo "set net:max-retries 3; set net:timeout 30; set net:reconnect-interval-base 5"
        echo "set ftp:ssl-allow true; set ssl:verify-certificate no; set ftp:passive-mode true"
        cat
    } | LFTP_PASSWORD="$FTP_PASSWORD" lftp -u "$FTP_USER" --env-password -p "${FTP_PORT:-21}" "$FTP_HOST"
}

deploy() {
    : "${FTP_DIR:?FTP_DIR missing}"
    local dir="${FTP_DIR%/}"
    rm -rf "$BUILD" && mkdir -p "$BUILD"

    file_list > "$BUILD/files.txt"
    test -s "$BUILD/files.txt"
    test -f vendor/autoload_runtime.php || { echo "::error::vendor/ is missing: run 'build' first"; exit 1; }
    tr '\n' '\0' < "$BUILD/files.txt" | xargs -0 sha1sum | LC_ALL=C sort > "$BUILD/manifest.txt"

    # Manifest of the previous deploy (missing on the first one: everything is sent).
    if ! printf 'get "%s/%s" -o "%s/remote.txt"\n' "$dir" "$MANIFEST_NAME" "$BUILD" | lftp_run >/dev/null 2>&1; then
        : > "$BUILD/remote.txt"
    fi
    LC_ALL=C sort "$BUILD/remote.txt" -o "$BUILD/remote.txt"
    LC_ALL=C comm -23 "$BUILD/manifest.txt" "$BUILD/remote.txt" | cut -c43- > "$BUILD/changed.txt"

    local total changed
    total=$(wc -l < "$BUILD/files.txt")
    changed=$(wc -l < "$BUILD/changed.txt")
    echo "Files: $total, to send: $changed"
    if grep -q '^src/Migrations/' "$BUILD/changed.txt"; then
        echo "::warning::This deploy has new migrations: run them at /setup (temporary MONITOR_SETUP_TOKEN in .env.local)."
    fi
    if [ "${DRY_RUN:-false}" = "true" ]; then
        head -n 200 "$BUILD/changed.txt"
        echo "Dry run: nothing sent."
        return
    fi

    {
        sed -n 's#/[^/]*$##p' "$BUILD/changed.txt" | LC_ALL=C sort -u | while read -r d; do
            printf 'mkdir -p -f "%s/%s"\n' "$dir" "$d"
        done
        while IFS= read -r f; do
            printf 'put "%s" -o "%s/%s"\n' "$f" "$dir" "$f"
        done < "$BUILD/changed.txt"
        # Old compiled container must go; it is rebuilt on the next request.
        printf 'rm -r -f "%s/var/cache/prod"\n' "$dir"
        # Manifest last: an interrupted deploy is resent in full next time.
        printf 'put "%s/manifest.txt" -o "%s/%s"\n' "$BUILD" "$dir" "$MANIFEST_NAME"
    } > "$BUILD/commands.lftp"

    if [ "$changed" -gt 0 ]; then
        lftp_run < "$BUILD/commands.lftp"
    fi
    echo "Deploy done: $changed file(s) sent."
}

case "${1:-}" in
    build) build ;;
    deploy) deploy ;;
    list) file_list ;;
    *) echo "usage: $0 build|deploy|list" >&2; exit 2 ;;
esac
