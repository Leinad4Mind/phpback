# Local Docker lab

Run these commands from the repository root with Docker Desktop or Docker
Engine and Compose v2 or newer. The examples use PowerShell. PHP source,
frontend assets and tests are mounted from the checkout, so edits are visible
without rebuilding the images.

## Open the app

```powershell
$lab = @('--env-file', 'docker/lab/compose.env', '-f', 'docker/lab/compose.yaml')
docker compose @lab up -d --build --wait web
```

Open [the installer](http://127.0.0.1:18084/install) and create an administrator.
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

The lab creates `writable/` in a temporary filesystem at startup. Restarting
the web container clears cache, logs, sessions and uploaded files. MariaDB
keeps ideas, comments and votes in its own volume. Test the restart behavior
by uploading and downloading an attachment, restarting the web service with
`docker compose @lab restart web`, and reopening the idea. It should still
exist. The old attachment should return 404, and you may need to sign in again.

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

The test installs PHPBack, creates a category, registers a member, submits
an idea with an attachment, approves it, sets its status to Planned, adds a
comment, casts a vote and withdraws it. It also checks that the downloaded
attachment matches the uploaded file. The same flow can be exercised in the
browser with separate administrator and member sessions. The existing idea
controls support status changes. Editing the title or description of an
existing idea has no route or form in this version.

Run `docker compose @lab down` to stop the default lab and keep its database.
To repeat the fresh HTTP test, use a new project and port. The command below
clears the disposable smoke project and its database so you can reuse it.

```powershell
docker compose @lab -p phpback-lab-smoke down --volumes
```
