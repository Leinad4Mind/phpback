#!/bin/sh
set -eu

install -d -o www-data -g www-data writable writable/cache writable/debugbar \
    writable/logs writable/session writable/uploads

exec docker-php-entrypoint "$@"
