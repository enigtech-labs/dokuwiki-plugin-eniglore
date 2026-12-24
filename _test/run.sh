#!/bin/sh
# Run the tests of this plugin inside a fresh DokuWiki. Needs git, composer and PHP 8.2+
# with the sqlite3 and pdo_sqlite extensions.
#
#   sh _test/run.sh [phpunit options]
#
# TEST_WIKI: folder to keep and reuse the downloads. Default: a temporary folder.
set -eu

plugin=$(cd "$(dirname "$0")/.." && pwd)
if [ -n "${TEST_WIKI:-}" ]; then
    wiki=$TEST_WIKI
    mkdir -p "$wiki"
else
    wiki=$(mktemp -d)
    trap 'rm -rf "$wiki"' EXIT
fi

# get FOLDER REPOSITORY REVISION
get() {
    [ -e "$1/.git" ] && return
    git init -q "$1"
    git -C "$1" fetch -q --depth 1 "https://github.com/$2" "$3"
    git -C "$1" -c advice.detachedHead=false checkout -q FETCH_HEAD
}
get "$wiki" dokuwiki/dokuwiki release-2026-07-14d
(cd "$wiki/_test" && { [ -d vendor ] || composer install -q --no-interaction; }) &
get "$wiki/lib/plugins/mcp" cosmocode/dokuwiki-plugin-mcp HEAD &
get "$wiki/lib/plugins/aichat" cosmocode/dokuwiki-plugin-aichat HEAD &
get "$wiki/lib/plugins/sqlite" cosmocode/sqlite HEAD &
wait

rm -rf "$wiki/lib/plugins/eniglore"
mkdir "$wiki/lib/plugins/eniglore"
cp -R "$plugin"/* "$wiki/lib/plugins/eniglore/"

cd "$wiki/_test"
vendor/bin/phpunit --stderr --group plugin_eniglore "$@"
