# DASOL PRISM SMART ERP

Laravel version of the SMART COMPANY ERP workflow.

This repository contains the converted application code only. Local runtime files such as `.env`, `vendor`, `node_modules`, `tools`, SQLite databases, logs, and caches are intentionally not committed.

## Stack

- Laravel 13
- Livewire 4 (현장앱)
- PHP 8.3 or newer
- PostgreSQL for local development and deployment
- Node.js and npm for frontend build tasks

## Local Setup

Clone the repository, then run:

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
```

This project is now configured for PostgreSQL local development.

Default local database settings:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=nahshon_smart_erp
DB_USERNAME=postgres
DB_PASSWORD=postgres
```

On this workstation the portable PostgreSQL binaries are expected at:

```text
C:\tmp\postgresql-17.5
```

Start local PostgreSQL and create the development database:

```powershell
.\scripts\start-local-postgres.ps1
```

Then migrate and seed business reference data. This does not create a login account by default:

```bash
php artisan migrate --seed
npm run build
php artisan serve
```

Open:

```text
http://127.0.0.1:8000/
```

관리 화면(현장·직원·계정·임금·메신저 등)은 ERP 안에 있다. 별도 관리자 패널은 없다 —
`/admin` 은 홈으로 넘어간다.

## Initial Administrator

See [initial administrator and diagnostics security](docs/security-bootstrap-diagnostics.md) for access boundaries, deployment impact, and rollback review.

There is no default administrator email or password. Ordinary migrations and seeds do not create an administrator in production or staging, even if local fixture settings were copied there. Re-running a seed never changes an existing account's password, role, access scope, or active status.

For an approved first setup of a new deployment:

1. Configure Google OAuth below and choose a verified Google email controlled by the deployment owner. Review the target application/environment before running any command. The `.test` address in this example is synthetic and must be replaced.
2. Review the proposed company and initial account without writing:

```bash
php artisan org:provision --admin=owner@example.test --dry-run
```

3. After the deployment owner approves that target, run the same command without `--dry-run`. `ORG_ADMIN_EMAIL` may supply the email when the explicit setup command is invoked; no deployment script invokes it automatically.
4. Sign in with that verified Google account. The initial account has an undisclosed random password hash and no enabled password login. After Google sign-in, use the existing `/auth/password/setup` screen to choose a password if needed. Never send passwords in chat, command arguments, source code, or logs.

The command creates only the first administrator. An existing email is preserved, including a suspended or lower-privilege account; a different existing administrator blocks additional creation. Use the existing reviewed account-access/recovery process for those cases. This command is not an account promotion, reactivation, or password-reset command.

For an isolated local/test database only, a developer may explicitly enable a synthetic seed account by setting all of these in a private local environment:

```env
SMART_COMPANY_SEED_ADMIN=false
SMART_COMPANY_ADMIN_NAME=
SMART_COMPANY_ADMIN_EMAIL=
SMART_COMPANY_ADMIN_PASSWORD=
```

Change the flag to `true` only for that isolated database, use a synthetic `.test` email, and supply a unique password of at least 16 characters and at most 72 bytes. An enabled fixture with missing or invalid settings fails validation. After local creation, set the flag back to `false` and remove the local password setting. Keep the flag off in every deployed environment. The automated security tests supply their own synthetic settings; no global test account is required.

## Google Sign-in

`DOTS_ALLOWED_EMAILS` is empty by default. If the Dots shortcut is needed, explicitly configure only the approved account email addresses. An empty list grants nobody access; the existing active super-administrator and strong-login requirements still apply.

Configure the existing Google sign-in flow in `.env` or Laravel Cloud environment variables before using the Google-only initial administrator:

```env
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
GOOGLE_REDIRECT_URI=http://127.0.0.1:8000/auth/google/callback
GOOGLE_AUTH_PROMPT=
```

Google OAuth setup:

1. In Google Cloud Console, open APIs & Services, then configure the OAuth consent screen.
2. Create an OAuth client ID with application type `Web application`.
3. Add the exact callback URLs under Authorized redirect URIs:

```text
http://127.0.0.1:8000/auth/google/callback
https://nahshon-smart-erp-staging-main-tj7e94.laravel.cloud/auth/google/callback
https://your-production-domain.com/auth/google/callback
```

4. In Laravel Cloud, set the staging environment variables:

```env
GOOGLE_CLIENT_ID=<Google OAuth web client ID>
GOOGLE_CLIENT_SECRET=<Google OAuth web client secret>
GOOGLE_REDIRECT_URI=https://nahshon-smart-erp-staging-main-tj7e94.laravel.cloud/auth/google/callback
GOOGLE_AUTH_PROMPT=select_account
```

5. Redeploy or restart the Laravel Cloud environment after saving variables.
6. The Google account email must already exist as an active ERP user. On the first successful login, the app links Google's `sub` ID into `users.google_id`.

If Google shows `redirect_uri_mismatch`, the `GOOGLE_REDIRECT_URI` value and the Google Cloud Authorized redirect URI are not identical.

Employee badge photo analysis uses Gemini. Configure the API key in `.env` or Laravel Cloud environment variables:

```env
GEMINI_API_KEY=
GEMINI_MODEL=gemini-3.5-flash
GEMINI_API_ENDPOINT=https://generativelanguage.googleapis.com
GEMINI_TIMEOUT=30
```

## Development Notes

Do not commit these files or folders:

- `.env`
- `vendor/`
- `node_modules/`
- `tools/`
- `database/database.sqlite`
- `storage/logs/`
- cache files

For another device, clone the GitHub repository and run the setup commands again. Do not copy `vendor`, `node_modules`, or `.env` between machines unless you know exactly why.

## Useful Commands

```bash
php artisan test
npm run build
php artisan migrate:fresh --seed
php artisan serve
```

## Deployment

See `SMART_COMPANY_LARAVEL_DEPLOYMENT.md` for deployment notes.
See `DEPLOYMENT_ENVIRONMENTS.md` for the production, staging, and retired Laravel Cloud app map.
