#!/usr/bin/env bash
#
# The whole verification suite, in the DDEV web container (`ddev verify`):
# setup from scratch, PHP style and static analysis, PHPUnit, frontend lint
# and typecheck, a production build and the Playwright e2e tests against
# the site serving that build, rendered on the server by its SSR server.

set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT/example"

step() { printf '\n==> %s\n' "$*"; }

if [ -f var/vite-dev-server ]; then
  echo "The Vite dev server is running (var/vite-dev-server). Stop it: verify tests the production build." >&2
  exit 1
fi

if curl --silent --output /dev/null http://127.0.0.1:13714/health; then
  echo "An SSR server is already running on port 13714. Stop it: verify tests the one it builds." >&2
  exit 1
fi

step "Setup"
"$ROOT/Build/Scripts/setup-example.sh"

step "composer validate"
composer validate --no-check-publish --no-interaction
composer validate --no-check-publish --no-interaction "$ROOT/composer.json"

step "composer check (PHP CS Fixer, PHPStan, unit and functional tests)"
composer check

step "Unit test coverage"
composer test:coverage

step "Mutation testing (Infection: middleware, props, services)"
composer test:mutation

step "Inertia parity (Build/Parity/parity.json against the installed @inertiajs/core)"
node --test "$ROOT/Build/Scripts/"
node "$ROOT/Build/Scripts/parity.mjs" local

step "ESLint"
pnpm lint

step "Prettier"
pnpm format:check

step "TypeScript"
pnpm typecheck

step "Production build"
rm -rf public/_assets/vite var/ssr
pnpm build
pnpm build:ssr
vendor/bin/typo3 cache:flush

step "SSR server"
mkdir -p var/log
node var/ssr/ssr.js > var/log/ssr.log 2>&1 &
ssr_pid=$!
trap 'kill "$ssr_pid" 2>/dev/null || true' EXIT
curl --silent --retry 20 --retry-delay 1 --retry-connrefused --fail http://127.0.0.1:13714/health
echo

step "Playwright e2e"
pnpm test:e2e

printf '\n==> All checks passed\n'
