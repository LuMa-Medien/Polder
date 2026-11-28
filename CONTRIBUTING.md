# Contributing

Thanks for helping. Polder is early software; small, focused changes are easiest to review. Open an issue first for
anything larger.

## Tests

Run the tests of the part you touched; CI runs all of them.

- Server (PHP 8.3+, PostgreSQL): `cd server && composer install && vendor/bin/phpunit`
- Web: `node --test web/tests/*.test.mjs`
- Agent: `cd client && gofmt -l . && go vet ./... && go test ./...` (two tests need a recent restic binary)
- Desktop app: see the `desktop-test` job in `.github/workflows/client.yml`
- Android: `cd android && ./gradlew testDebugUnitTest assembleDebug`
- Shell scripts: `bash -n` and `shellcheck` (see `.github/workflows/server.yml`)
- Before publishing anything: `scripts/check-public.sh` (no secrets, addresses or instance-specific names)
- Dependencies changed (composer.lock, go.mod, Android libraries, restic version, web/vendor): regenerate the third-party notices with `python3 scripts/third-party-notices/generate.py` and commit the changed files

## Style

- Follow the code around you: PHP strict types and PSR-12-like layout, `gofmt`, plain ES modules without a build step in `web/`.
- Rights, limits and module switches are enforced on the server; the UI only hides what is not allowed. Add a server test
  for every new right or limit, and keep the web catalog (`web/js/access.js`) in sync (a test checks it).
- No secrets, keys, real domains or personal data in code, tests, docs or commit messages.

## Language

Commit messages, code comments, UI texts and the docs under `docs/` are written in German; README, CHANGELOG, SECURITY and
CONTRIBUTING are in English. Keep commit messages short and factual (what changed and why).
