#!/bin/sh
set -eu

# The original Uservoice chart supplies DB_* keys through a Kubernetes Secret.
# Explicit CodeIgniter environment variables take precedence.
db_default() {
    if ! printenv "$1" >/dev/null && ! printenv "$2" >/dev/null; then
        export "$1=$3"
    fi
}

if [ "${DB_HOST+x}" ]; then db_default database_default_hostname database.default.hostname "$DB_HOST"; fi
if [ "${DB_PORT+x}" ]; then db_default database_default_port database.default.port "$DB_PORT"; fi
if [ "${DB_NAME+x}" ]; then db_default database_default_database database.default.database "$DB_NAME"; fi
if [ "${DB_USER+x}" ]; then db_default database_default_username database.default.username "$DB_USER"; fi
if [ "${DB_PASSWORD+x}" ]; then db_default database_default_password database.default.password "$DB_PASSWORD"; fi
if [ "${DB_PREFIX+x}" ]; then db_default database_default_DBPrefix database.default.DBPrefix "$DB_PREFIX"; fi
if [ "${DB_PCONNECT+x}" ]; then db_default database_default_pConnect database.default.pConnect "$DB_PCONNECT"; fi
if [ "${DB_DEBUG+x}" ]; then db_default database_default_DBDebug database.default.DBDebug "$DB_DEBUG"; fi
if [ "${DB_CHAR_SET+x}" ]; then db_default database_default_charset database.default.charset "$DB_CHAR_SET"; fi
if [ "${DB_COLLAT+x}" ]; then db_default database_default_DBCollat database.default.DBCollat "$DB_COLLAT"; fi
if [ "${DB_SWAP_PRE+x}" ]; then db_default database_default_swapPre database.default.swapPre "$DB_SWAP_PRE"; fi
if [ "${DB_STRICTON+x}" ]; then db_default database_default_strictOn database.default.strictOn "$DB_STRICTON"; fi
if [ "${DB_DRIVER+x}" ]; then
    case "$DB_DRIVER" in
        [Mm][Yy][Ss][Qq][Ll][Ii]) DB_DRIVER=MySQLi ;;
    esac
    db_default database_default_DBDriver database.default.DBDriver "$DB_DRIVER"
fi

install -d -o www-data -g www-data writable writable/cache writable/debugbar \
    writable/logs writable/session writable/uploads

exec docker-php-entrypoint "$@"
