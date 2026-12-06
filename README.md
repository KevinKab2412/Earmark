# Earmark

A self-hosted household finance app for two adults: an envelope budget, a transaction register, and a net worth plan in one shared view. It is built Canada-first, with support for TFSA, RRSP, FHSA and RESP accounts.

Your data stays on the server you run. You enter transactions yourself or import statement files.

## Features

### Budget

- Envelope budgeting by month, with categories organised into groups.
- Per-category rollover, and moving funds between categories when plans change.
- A detail view for each category, and a CSV export of the monthly plan.
- Savings goals you can order and track.

### Transactions

- A register across all household accounts, with split transactions and transfers between accounts.
- Statement import from CSV, OFX/QFX and QIF files. Imported rows are staged for review, checked for duplicates and matched against likely transfers before they reach the register.
- Payee rules that categorise transactions automatically. Rules are ordered, can be previewed before saving, and can be applied to existing transactions.
- Recurring schedules and account reconciliation.

### Net worth and planning

- Financial positions for everything the household owns or owes, each with dated valuations.
- Investment holdings and Canadian registered accounts.
- A household plan that projects investable assets and total net worth toward a target, using contribution phases and editable assumptions.
- Scenarios for comparing alternative plans.
- Reports you can save and export, and a dashboard with configurable cards.

Projections are deterministic illustrations of the assumptions you enter. They are planning estimates and should not be read as financial advice.

### Household and access

- At most two user accounts, sharing one household. The second member joins by invite link.
- A read-only advisor role that can view every household page and change nothing.
- An email allowlist for sign-up and sign-in, plus two-factor authentication and passkeys.
- A portable JSON backup you can export, restore or delete from within the app.
- Installable as a progressive web app, with an offline page.

## Stack

- Laravel 13 on PHP 8.4
- Inertia v3 and Svelte 5 with TypeScript
- Tailwind CSS 4
- SQLite
- Pest 5, including browser tests

Money is stored as integer cents, all authoritative financial math runs on the server, and every read and write is scoped to a household.

## Getting started

You need PHP 8.4, Composer and Node 22.

```bash
git clone https://github.com/KevinKab2412/Earmark.git
cd Earmark
composer setup
```

`composer setup` installs PHP and Node dependencies, copies `.env.example` to `.env`, generates the app key, runs migrations and builds the front-end assets.

Add the emails that may use the app to `.env`. **An empty allowlist blocks everyone**, so set this before signing in:

```dotenv
AUTH_ALLOWLIST=you@example.com,partner@example.com
```

Create the first user and start the app:

```bash
php artisan earmark:create-first-user \
    --email=you@example.com \
    --name="Your Name"
composer run dev
```

The command prompts for a password without echoing it. To supply one non-interactively, set `EARMARK_FIRST_USER_PASSWORD` in `.env`, then remove the variable after setup. Passwords are hashed before storage.

Open [http://localhost:8000](http://localhost:8000) and sign in. The second member joins from Household settings through an invite URL (`/register?invite=<code>`).

## Tests and checks

```bash
composer test          # Pint, PHPStan and the Pest suite
composer ci:check      # the above plus front-end lint and type checks
```

Browser tests need built Vite assets and Playwright Chromium:

```bash
npm run build
npx playwright install chromium
php artisan test tests/Browser/Household
```

## Privacy

Earmark is self-hosted. Your household's financial data stays on the server you run it on. By default it is not sent to Earmark's maintainers or to any third-party service: there is no telemetry, no hosted account and no bank-sync provider in the core product.

## Self-hosting

[docs/self-hosting.md](docs/self-hosting.md) covers install, upgrade, backup, restore, deletion and recovery, with no proprietary dependency.

## Documentation

- [CONTEXT.md](CONTEXT.md): the household language used across the app
- [docs/architecture-svelte.md](docs/architecture-svelte.md): how Laravel, Inertia and Svelte are layered
- [docs/adr](docs/adr): decision records for the household-owned balance sheet and server-owned projection math

## Contributing and security

- [CONTRIBUTING.md](CONTRIBUTING.md): setup, workflow and support boundaries
- [SECURITY.md](SECURITY.md): how to report a vulnerability privately

## Licence

Earmark is open source under the [MIT Licence](LICENSE).
