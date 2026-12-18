#!/bin/sh
set -eu

cd /var/www/html
mkdir -p /var/phpbb-lab
chown www-data:www-data /var/phpbb-lab

if [ -s /var/phpbb-lab/config.php ]; then
    install -o www-data -g www-data -m 0640 /var/phpbb-lab/config.php config.php
else
    case "${PHPBB_LAB_PORT:-}" in
        ''|*[!0-9]*) echo 'PHPBB_LAB_PORT must be a port number.' >&2; exit 1 ;;
    esac

    cat > /tmp/phpbb-lab.yml <<EOF
installer:
  admin:
    name: ForumAdmin
    password: phpbb-lab-test-password
    email: forum-admin@example.invalid
  board:
    lang: en
    name: PHPBack forum lab
    description: Local sign-in test
  database:
    dbms: sqlite3
    dbhost: /var/phpbb-lab/forum.sqlite3
    dbport: ~
    dbuser: ~
    dbpasswd: ~
    dbname: ~
    table_prefix: phpbb_
  email:
    enabled: false
    smtp_delivery: ~
    smtp_host: ~
    smtp_port: ~
    smtp_auth: ~
    smtp_user: ~
    smtp_pass: ~
  server:
    cookie_secure: false
    server_protocol: http://
    force_server_vars: true
    server_name: 127.0.0.1
    server_port: ${PHPBB_LAB_PORT}
    script_path: /
  extensions: []
EOF
    su -s /bin/sh www-data -c 'php install/phpbbcli.php install /tmp/phpbb-lab.yml --no-interaction'
    grep -q PHPBB_INSTALLED config.php
    install -o www-data -g www-data -m 0640 config.php /var/phpbb-lab/config.php
    rm /tmp/phpbb-lab.yml
fi

if [ ! -f /var/phpbb-lab/phpback-extension-enabled ]; then
    su -s /bin/sh www-data -c 'php bin/phpbbcli.php extension:enable leinad4mind/phpbacksso --no-interaction'
    su -s /bin/sh www-data -c 'php bin/phpbbcli.php config:set auth_method oauth --no-interaction'
    touch /var/phpbb-lab/phpback-extension-enabled
fi

if [ -d install ]; then
    mv install /var/phpbb-installer
fi
if [ "${PHPBB_LAB_LOCAL_OAUTH:-0}" = "1" ]; then
    su -s /bin/sh www-data -c 'php bin/phpbbcli.php config:set auth_oauth_google_key phpback-lab-client --no-interaction'
    su -s /bin/sh www-data -c 'php bin/phpbbcli.php config:set auth_oauth_google_secret phpback-lab-secret --no-interaction'
fi
su -s /bin/sh www-data -c 'php bin/phpbbcli.php cache:purge --no-interaction'

exec docker-php-entrypoint apache2-foreground
