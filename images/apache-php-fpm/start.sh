#!/bin/sh
# Starts PHP-FPM and Apache. If one of them stops, the container stops, and systemd starts it again.
set -eu
# The PHP worker limit of the website is the largest number of PHP-FPM processes (php-fpm.conf).
# The agent sets CF_PHP_WORKERS. A value that is not a number from 1 to 256 gives 10.
workers=${CF_PHP_WORKERS:-10}
case $workers in
'' | *[!0-9]* | 0*) workers=10 ;;
esac
if [ "$workers" -gt 256 ]; then
	workers=10
fi
export CF_PHP_WORKERS="$workers"
# Each PHP request holds one Apache thread while PHP-FPM runs it, and the static files need
# threads too (apache.conf). Apache gets the PHP workers and 50 threads, in steps of 25 threads
# (ThreadsPerChild), and not less than its default of 150.
apache=$(((workers + 50 + 24) / 25 * 25))
export CF_APACHE_WORKERS=$((apache < 150 ? 150 : apache))
mkdir -p /tmp/apache
php-fpm --nodaemonize &
fpm=$!
apache2 -DFOREGROUND &
web=$!
stopping=0
sleeper=''
trap 'stopping=1; kill -TERM "$fpm" "$web" 2>/dev/null || true; [ -n "$sleeper" ] && kill "$sleeper" 2>/dev/null || true' TERM INT
while [ "$stopping" -eq 0 ] && kill -0 "$fpm" 2>/dev/null && kill -0 "$web" 2>/dev/null; do
	sleep 2 &
	sleeper=$!
	wait "$sleeper" 2>/dev/null || true
	sleeper=''
done
kill -TERM "$fpm" "$web" 2>/dev/null || true
wait "$fpm" 2>/dev/null || true
wait "$web" 2>/dev/null || true
if [ "$stopping" -eq 1 ]; then
	exit 0
fi
exit 1
