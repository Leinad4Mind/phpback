# Local Docker lab

Run these commands from the repository root with Docker Desktop or Docker
Engine and Compose v2 or newer. The examples use PowerShell. PHP source,
frontend assets and tests are mounted from the checkout, so edits are visible
without rebuilding the images.

## Open the app

```powershell
npm ci
npm run build
$lab = @('--env-file', 'docker/lab/compose.env', '-f', 'docker/lab/compose.yaml')
docker compose @lab up -d --build --wait web
```

Open [the installer](http://127.0.0.1:18084/install) and create an administrator.
Use the development setup token `LAB_SETUP_TOKEN` from `docker/lab/compose.env`.
MariaDB 11.4 is already configured for the lab. Only the web port is published,
and it is bound to the local machine. The web image ships with the production
PHP dependencies and serves the compiled assets in `public/dist/`.

The default image runs PHP 8.4. Set `LAB_PHP_VERSION` to `8.2`, `8.3`, `8.4`
or `8.5` to build another version. To run a second instance alongside the
default one, use a unique project name and port.

```powershell
$env:LAB_PHP_VERSION = '8.2'
$env:LAB_PORT = '18082'
$env:LAB_DB_PREFIX = 'voice_'
docker compose @lab -p phpback-lab-82 up -d --build --wait web
```

This example opens at [port 18082](http://127.0.0.1:18082/install) and uses the
legacy table prefix. Each project gets its own database volume. The same
settings can be passed as environment variables from Bash or other shells.

The web service keeps `writable/` in a Docker volume, including uploads,
sessions, cache, logs and debugbar data. MariaDB keeps ideas, comments and
votes in another volume. To check persistence, upload an attachment,
restart the web service with `docker compose @lab restart web`, and download
the attachment again. The automated test runner has its own temporary
`writable/`.

## Run and write tests

Run PHPUnit after selecting the desired PHP version. The unit and feature
suites use SQLite. The database suite also exercises an upgrade of a legacy
`voice_` schema in its own MariaDB database. The test runner sees changes in
`tests/` immediately.

```powershell
$env:LAB_PHP_VERSION = '8.4'
docker compose @lab run --rm --build tests
docker compose @lab run --rm tests vendor/bin/phpunit --filter IdeaFlowTest
docker compose @lab run --rm frontend
```

Add model tests under `tests/unit/`, request and controller tests under
`tests/feature/`, migration tests under `tests/database/`, and Vue tests
under `resources/js/__tests__/`. Follow `IdeaFlowTest.php` for fixtures that
start each PHP test with a fresh schema. For the frontend build, use
`npm run build` as described in the main README.

The following loop runs the PHP suite across all four versions.

```powershell
foreach ($version in '8.2', '8.3', '8.4', '8.5') {
    $env:LAB_PHP_VERSION = $version
    docker compose @lab run --rm --build tests
    if ($LASTEXITCODE -ne 0) { throw "PHP $version failed" }
}
```

## Exercise a full HTTP scenario

Use a fresh project so the test has an empty MariaDB schema and can create
its own accounts and ideas. It uses the running site over HTTP, including
cookies and CSRF tokens.

```powershell
$env:LAB_PHP_VERSION = '8.4'
$env:LAB_PORT = '18094'
$env:LAB_DB_PREFIX = 'voice_'
docker compose @lab -p phpback-lab-smoke up -d --build --wait web
docker compose @lab -p phpback-lab-smoke run --rm --build tests php tests/http/idea-flow.php
```

The test installs PHPBack, verifies logo and theme uploads and resets, creates
a category, registers a member and submits an idea with an attachment. The
member edits its title and description from the public idea page. The
administrator approves the idea and sets its status
to Planned. The test then adds a comment, casts and withdraws a vote, and
checks that the downloaded attachment matches the uploaded file. You can
exercise the same flow in the browser with separate administrator and member
sessions.

Run `docker compose @lab down` to stop the default lab and keep its volumes.
To repeat the fresh HTTP test, use a new project and port. The command below
clears the disposable smoke project and both of its volumes so you can reuse it.

```powershell
docker compose @lab -p phpback-lab-smoke down --volumes
```

## phpBB sign-in

The overlay adds a phpBB 3.3.19 forum with the extension enabled and OAuth selected.
Set `PHPBB_LAB_VERSION` to `3.3.17` before building to test the minimum supported phpBB version.
The test uses the forum's ordinary password form without needing external OAuth
credentials. The forum database is separate from PHPBack's. Both ports are bound
to loopback. Run it in a separate project for a fresh PHPBack install.

```powershell
$env:LAB_PORT = '18194'
$env:PHPBB_LAB_PORT = '18195'
$sso = @('--env-file', 'docker/lab/compose.env', '-f', 'docker/lab/compose.yaml', '-f', 'docker/lab/compose.phpbb.yaml', '-p', 'phpback-sso-lab')
docker compose @sso up -d --build --wait web forum
docker compose @sso run --rm --build tests php tests/http/phpbb-sso.php
```

The test installs PHPBack, signs in through the real forum, confirms the
test member's email using the public confirmation route, publishes an idea,
and signs back in to the same account. It also checks client authentication,
PKCE, code expiration, repeat use, and blocked or inactive forum accounts.
To run it again, start a fresh disposable project.

To exercise the native OAuth callback with a local test provider, include
`-f docker/lab/compose.phpbb-oauth.yaml` in the Compose arguments above before
building a fresh project. The additional test uses the same forum and PHPBack
account, without external OAuth credentials.

For manual testing, open PHPBack at port 18194 and sign in through the forum
using `ForumAdmin` and `phpbb-lab-test-password`. The forum opens at port 18195.
The test member's email address is reserved for the lab. If you have already
run the smoke test, the member's email is confirmed and the example idea is
visible on their profile.
