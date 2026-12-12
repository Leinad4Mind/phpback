#!/bin/sh
set -eu

mkdir -p writable/cache writable/debugbar writable/logs writable/session writable/uploads
exec "$@"
