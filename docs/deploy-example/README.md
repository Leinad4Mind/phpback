# Deploy PHPBack with Docker Compose

The example runs Nginx, PHP 8.4 FPM and MariaDB 11.4. Nginx serves the compiled
frontend from `public/` and forwards the front controller to PHP-FPM. Both
images use the same path for `public/index.php`. The build installs the
locked PHP dependencies with Composer and copies `vendor/` into the PHP
runtime image.

Run the following command from the repository root to create the Compose
environment file.

```sh
cp docs/deploy-example/compose.env.example docs/deploy-example/.env
```

Set `PHPBACK_DB_PASSWORD` and `MARIADB_ROOT_PASSWORD` in that file. For a local
installation, the default address is `http://127.0.0.1:8080/`. On a server,
point your HTTPS reverse proxy at the local port and set `PHPBACK_BASE_URL`
to the public HTTPS URL with a trailing slash. When connecting to an
existing schema, set `PHPBACK_DB_PREFIX` to its table prefix.

```sh
docker compose --env-file docs/deploy-example/.env -f docs/deploy-example/compose.yaml up -d --build --wait
```

For a fresh deployment, generate a random token with
`php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` and set `PHPBACK_SETUP_TOKEN`
in the Compose environment. Open `/install` and enter the token to create the schema and the first
administrator. The PHP container reads database settings through the native
CodeIgniter environment variables, including `database_default_hostname`,
`database_default_database`, `database_default_username`,
`database_default_password` and `database_default_DBPrefix`.

PHP-FPM logs application errors through CodeIgniter's `ErrorlogHandler` when
`logger_stderr` is enabled. Compose enables it, so errors are visible in
`docker compose logs php-fpm` and application logs also remain available in
`writable/logs/`.

## Persistent data

MariaDB and `writable/` have separate Docker volumes. PHP-FPM creates its
writable directories on startup and sets their ownership for `www-data`.
The writable volume keeps uploaded files, sessions, cache, application
logs and debugbar data across host reboots and container replacement.
Sessions and cache entries still expire according to their normal settings.
The images are built from the app and public assets, while each deployment
creates its own writable volume. [Docker volumes](https://docs.docker.com/engine/storage/volumes/)

Keep the Compose project name and the volumes when updating the application.
Back up the database and writable volume together. A normal
`docker compose down` preserves both volumes. The `--volumes` option deletes
the volumes and their data. [Docker Compose down](https://docs.docker.com/reference/cli/docker/compose/down/)
