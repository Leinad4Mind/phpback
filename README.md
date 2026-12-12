![PHPBack](http://www.phpback.org/images/logo_300.png)


## About
PHPBack is an open source feedback system you can use for your website. It gives your customers a way to communicate their ideas to improve your products.

This repository has been **migrated from the legacy CodeIgniter 2 codebase to CodeIgniter 4**, with a full security pass (CSRF protection, output escaping, modern password hashing, hardened file uploads) and the tags / attachments / status-filter features rebuilt to actually work on the new framework.

The frontend was rebuilt with **Tailwind CSS v4 + Vue 3 islands** (shadcn-vue components) replacing the old Bootstrap 3 / jQuery stack, with dark mode, the 12 interface languages from 1.3.x, and native integration for modern CAPTCHA providers (reCAPTCHA v2/v3 and Cloudflare Turnstile).

Users can also **Sign in with Google** (OAuth2 + PKCE, no extra dependencies): set the Client ID and Client Secret in Admin Panel → System Settings, and register the redirect URI shown there (`https://your-domain/auth/google/callback`) in the [Google Cloud Console](https://console.cloud.google.com/apis/credentials). Existing accounts are linked automatically by their verified Google email; unknown emails get a new account.

Please, visit the project website for more information: [http://www.phpback.org/](http://www.phpback.org/)

## Requirements

* PHP 8.2+ (PHP 8.4 recommended) with `ctype`, `fileinfo`, `intl`, `mbstring` and `session`.
* MySQL 8.0+ or MariaDB 11.4+ with the `mysqli` PHP extension. For development, PostgreSQL uses `pgsql` and SQLite uses `sqlite3`.
* Enable `curl` for Google sign-in or Cloudflare Turnstile. Google reCAPTCHA uses `openssl` and `allow_url_fopen`. Encrypted SMTP uses `openssl`.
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
4. Open `https://your-domain/install` in a browser and follow the installer. It
   creates the database schema, seeds defaults and lets you create the first
   administrator.

Alternatively, from the command line:
```
php spark migrate
php spark db:seed SettingsSeeder
php spark db:seed RolesPermissionsSeeder
```

## Building from source

Run `composer install` in a Git checkout to set up a development copy with
the test dependencies. For the deployment build, run the following command
in a Git checkout with PowerShell 7.4+, PHP and Composer 2.

```sh
pwsh -File scripts/build-release.ps1
```

The script packages the current commit into `build/phpback.zip` and installs
the production dependencies from `composer.lock` in a staging directory.
GitHub Actions also builds the ZIP and attaches it to published releases.
GitHub's automatically generated `Source code (zip)` and
`Source code (tar.gz)` downloads contain the tracked repository files.

## Local Docker lab

Run PHPBack on PHP 8.2–8.5 with MariaDB, open the installer in a browser,
and run the PHP, Vue and HTTP tests. [Local Docker lab guide](docker/lab/README.md)
## Container deployment
Run PHPBack in a PHP-FPM container behind a web server such as Nginx. Nginx
serves files from `public/` and forwards application requests to PHP-FPM; the
PHP container contains the full application. Keep `public/index.php` at the
same absolute path in both containers so the script path sent by Nginx resolves
inside PHP-FPM. Set the PHP container's `app_baseURL` environment variable to
the public site URL, including the trailing slash (for example,
`https://your-domain/`). PHP uses this value to generate absolute URLs.
Changing it does not require rebuilding `public/dist`.

Configure Nginx to use the application's `public/` directory as its document
root, serve static assets directly, and route application paths to
`/index.php` while preserving the query string. Forward only `/index.php` to
PHP-FPM and return 404 for other `.php` paths. The example uses
`127.0.0.1:9000` when Nginx and PHP-FPM share a network namespace; otherwise,
use the PHP-FPM container's reachable service address. Both containers must
use the same application path so PHP-FPM can resolve the script path sent by
Nginx.

Pass database connection settings to the PHP container at runtime using
`DB_HOST`, `DB_USER`, `DB_PASSWORD`, and `DB_NAME`. Optional settings include
`DB_DRIVER`, `DB_PREFIX`, `DB_PCONNECT`, `DB_DEBUG`, `DB_CHAR_SET`, `DB_COLLAT`,
`DB_SWAP_PRE`, `DB_STRICTON`, and `DB_PORT`. Keep credentials in runtime
configuration rather than baking them into the image. `DB_HOST` must be
reachable from the PHP container; use the database service's hostname rather
than `localhost` when the database runs in another container, since `localhost`
can make MySQLi try a local socket.

Ensure the PHP-FPM worker can write to `writable/` (including its cache,
session, log, and upload directories). In the standard PHP image the worker
runs as `www-data`, so the directory must be owned or writable by that user.

Example configuration files are provided for [Nginx](docs/deploy-example/default.conf),
[PHP-FPM](docs/deploy-example/www.conf), and
[`php.ini`](docs/deploy-example/php.ini), along with separate
[Nginx](docs/deploy-example/Dockerfile.nginx) and
[PHP](docs/deploy-example/Dockerfile.php) image definitions. Build both images
from the project root:

```
docker build -f docs/deploy-example/Dockerfile.php -t phpback-php .
docker build -f docs/deploy-example/Dockerfile.nginx -t phpback-nginx .
```

The PHP image uses the moving `php:fpm` tag (the current PHP-FPM image); the
Nginx image uses `nginx:latest`. The examples place the app under
`/var/www/html` in both images and expect PHP-FPM to be reachable as
`php-fpm:9000`. Adjust the path and address for your container network, and
tune the PHP-FPM worker counts to the memory and traffic limits of your
container.

## Frontend development
Deploys do **not** need Node: the compiled assets are committed in `public/dist`.
Node (20+) is only required when working on the frontend sources in
`resources/`:

```
npm ci
npm run dev        # Vite dev server with HMR (set VITE_DEV_SERVER = true in .env)
npm test           # Vitest component tests
npm run typecheck  # vue-tsc
npm run build      # rebuild public/dist — commit the result
```

After changing anything under `resources/`, run `npm run build` and commit the
updated `public/dist` together with your change — CI fails if the committed
build is stale. The UI language can be changed in Admin → System Settings;
language packs live in `app/Language/phpback/`.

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
