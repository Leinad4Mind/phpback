![PHPBack](public/img/phpback.svg)


## About
PHPBack is an open source feedback system you can use for your website. It gives your customers a way to communicate their ideas to improve your products.

This repository has been **migrated from the legacy CodeIgniter 2 codebase to CodeIgniter 4**, with a full security pass (CSRF protection, output escaping, modern password hashing, hardened file uploads) and the tags / attachments / status-filter features rebuilt to actually work on the new framework.

The frontend was rebuilt with **Tailwind CSS v4 + Vue 3 islands** (shadcn-vue components) replacing the old Bootstrap 3 / jQuery stack, with dark mode, the 12 interface languages from 1.3.x, and native integration for modern CAPTCHA providers (reCAPTCHA v2/v3 and Cloudflare Turnstile).

Users can also **Sign in with Google** (OAuth2 + PKCE, no extra dependencies): set the Client ID and Client Secret in Admin Panel → System Settings, and register the redirect URI shown there (`https://your-domain/auth/google/callback`) in the [Google Cloud Console](https://console.cloud.google.com/apis/credentials). Existing accounts are linked automatically by their verified Google email; unknown emails get a new account.

Please, visit the project website for more information: [leinad4mind.github.io/phpback](https://leinad4mind.github.io/phpback/)

## Requirements

* PHP 8.2+ (PHP 8.4 recommended) with `ctype`, `fileinfo`, `intl`, `mbstring` and `session`.
* MySQL 8.0+ or MariaDB 11.4+ with the `mysqli` PHP extension. For development, PostgreSQL uses `pgsql` and SQLite uses `sqlite3`.
* Enable `curl` for Google sign-in or Cloudflare Turnstile. Google reCAPTCHA uses `openssl` and `allow_url_fopen`. Encrypted SMTP uses `openssl`.
* Enable `dom` to upload SVG logos.
* A web server serving `public/` and write access for PHP to the `writable/` directory.

## Installation

1. Download `phpback.zip` from the Assets section of GitHub Releases and extract
   it. The deployment ZIP includes the PHP libraries in `vendor/` and the
   compiled frontend in `public/dist/`. You can install it on the server
   without Composer or Node.js. [GitHub Releases](https://github.com/Leinad4Mind/phpback/releases)
2. Copy `env` to `.env` and set at least:
   ```
   CI_ENVIRONMENT = production
   app.baseURL = 'https://your-domain/'
   database.default.hostname = localhost
   database.default.port = 3306
   database.default.database = phpback
   database.default.username = your_db_user
   database.default.password = your_db_password
   database.default.DBDriver = MySQLi
   # Table prefix — existing 1.3.x installs use `voice_`; leave empty for none.
   database.default.DBPrefix =
   ```
3. Point your web server's document root at the `public/` directory. (On shared
   hosting the included root `.htaccess` forwards requests into `public/`.)
4. Generate a setup token with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`
   and set it as `PHPBACK_SETUP_TOKEN` in `.env`. Open
   `https://your-domain/install` and enter the token in the installer. It
   creates the database schema, seeds defaults and lets you create the first
   administrator.

Alternatively, from the command line:
```
php spark migrate
php spark db:seed SettingsSeeder
php spark db:seed RolesPermissionsSeeder
```

The admin System Settings page shows when a newer release is out. The server asks the GitHub API for the latest release at most every six hours and sends no data about the site. To turn this off, set `updatecheck.enabled = false` in `.env`, or the environment variable `updatecheck_enabled=false` in a container.

## Building from source

Run `composer install` in a Git checkout to set up a development copy with
the test dependencies. For the deployment build, run the following command
in a Git checkout with PowerShell 7.4+, PHP and Composer 2.

```sh
npm ci
npm run build
pwsh -File scripts/build-release.ps1
```

The script packages the current commit into `build/phpback.zip`, adds the frontend
build and installs the production dependencies from `composer.lock` in a staging
directory. GitHub Actions publishes the compiled frontend as the versioned
`@leinad4mind/phpback-assets` package in GitHub Packages. The deployment ZIP and
container image include those assets.
GitHub's automatically generated `Source code (zip)` and
`Source code (tar.gz)` downloads contain the tracked repository files.

## Kubernetes

For Kubernetes, use the [PHPBack Helm chart](helm/phpback/README.md) with the matching release image and an existing database Secret. Each release publishes the chart to GHCR as an OCI artifact:

```sh
helm upgrade --install uservoice oci://ghcr.io/leinad4mind/charts/phpback \
  --version 2.3.6 --namespace uservoice --create-namespace --values values.yaml
```

To use it as a dependency of another chart, add it to that chart's `Chart.yaml` and run `helm dependency update`:

```yaml
dependencies:
  - name: phpback
    version: 2.3.6
    repository: oci://ghcr.io/leinad4mind/charts
```

The [chart guide](helm/phpback/README.md) covers the values, private registry login and upgrades from an existing Uservoice deployment.

The [phpBB integration](integrations/phpbb/README.md) lets members use their forum account to sign in to PHPBack.

## Local Docker lab

Run PHPBack on PHP 8.2–8.5 with MariaDB, open the installer in a browser,
and run the PHP, Vue and HTTP tests. [Local Docker lab guide](docker/lab/README.md)
## Container deployment

Run PHPBack with Nginx, PHP-FPM and MariaDB using the production example.
[Docker deployment guide](docs/deploy-example/README.md)

## Frontend development
Use Node 22 to build the frontend from `resources/`:

```
npm ci
npm run dev        # Vite dev server with HMR (set VITE_DEV_SERVER = true in .env)
npm test           # Vitest component tests
npm run typecheck  # vue-tsc
npm run build      # generate public/dist locally
```

`public/dist` is generated and ignored by Git. The UI language can be changed in
Admin → System Settings. Language packs live in `app/Language/phpback/`.

## Upgrading from 1.3.x
Point `.env` at your **existing** database — including the table prefix your
install uses (e.g. `database.default.DBPrefix = voice_`) — and open `/install`
(or run `php spark migrate`). The migrations are idempotent: your existing
tables and data are left untouched and only the new tables/columns are added.
Existing users keep their passwords (legacy bcrypt hashes are verified and
transparently re-hashed on the next login).

## License
PHPBack is licensed under GPLv3 (see `LICENSE.TXT`). Built with the CodeIgniter 4 framework.

`Ivan Diaz <ivan@phpback.org> © 2014-2017 / Leinad4Mind © 2026-present`
