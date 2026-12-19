#!/bin/sh
set -eu
case "${PORT:-8080}" in *[!0-9]*) exit 1 ;; esac
sed -i "s/^Listen 80$/Listen ${PORT:-8080}/" /etc/apache2/ports.conf
sed -i "s/VirtualHost \*:80>/VirtualHost *:${PORT:-8080}>/" /etc/apache2/sites-available/000-default.conf
php tools/setup.php
while sleep 900; do php tools/cron.php || echo 'HPOS scheduled task failed' >&2; done &
exec apache2-foreground
