# Earmark

Household envelope budget and net worth for two adults. Money is stored as integer cents. Registration is invite-only.

## Stack

- Laravel 13 on PHP 8.4
- Inertia v3 and Svelte 5
- Tailwind CSS 4
- SQLite
- Pest 5, including browser tests

## Getting started

```bash
composer setup
php artisan earmark:create-first-user \
    --email=you@example.com \
    --name="Your Name"
composer run dev
```

Set `EARMARK_FIRST_USER_PASSWORD` in `.env` to provide the first password, or leave it unset and the command will prompt without echoing it. Remove the variable after setup. Earmark allows at most two user accounts; each account password is hashed before storage.

`composer setup` installs PHP and Node dependencies, copies `.env`, generates the app key, runs migrations, and builds front-end assets.

Open [http://localhost:8000](http://localhost:8000) and sign in. Later members join from Household settings via an invite URL (`/register?invite=<code>`).

## Tests

```bash
php artisan test
```

Browser tests need built Vite assets and Playwright Chromium:

```bash
npm run build
npx playwright install chromium
php artisan test tests/Browser/Household
```

## Privacy

Earmark is self-hosted. Your household's financial data stays on the server you
run it on. By default it is **not** sent to Earmark's maintainers or to any
third-party service — there is no telemetry, no hosted account, and no bank-sync
provider in the core product.

## Documentation

- [CONTEXT.md](CONTEXT.md) — household language
- [Frontend architecture](docs/frontend-architecture.md) — frontend choices, forms, and Laravel boundaries
- [docs/adr](docs/adr) — household-owned balance sheet; server-owned projection math

## Self-hosting

- [docs/self-hosting.md](docs/self-hosting.md) — install, upgrade, backup, restore, deletion, and recovery, with no proprietary dependency

## Contributing and security

- [CONTRIBUTING.md](CONTRIBUTING.md) — setup, workflow, and support boundaries
- [SECURITY.md](SECURITY.md) — how to report a vulnerability privately

## Licence

Earmark is open source under the [MIT Licence](LICENSE).
