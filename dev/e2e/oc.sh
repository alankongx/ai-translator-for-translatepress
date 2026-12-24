#!/bin/bash
# oc.sh on|off|state [container]: the persistent object cache of the test bench (object-cache.php).
# Not together with the scenario group "litespeed": the real plugin has classes of the same name.
# The container is one with wp-content in it, e.g. aitp-e2e-wordpress-1 (default) or that of a copy of the bench.
cd "$(dirname "$0")" || exit 1
C=${2:-aitp-e2e-wordpress-1}
W=/var/www/html/wp-content
case "$1" in
	on)
		docker exec "$C" sh -c "rm -rf $W/aitp-e2e-oc" && docker cp -q object-cache.php "$C:$W/object-cache.php" && docker exec "$C" chown www-data:www-data "$W/object-cache.php"
		;;
	off)
		docker exec "$C" sh -c "rm -rf $W/object-cache.php $W/aitp-e2e-oc"
		;;
esac
docker exec "$C" sh -c "[ -f $W/object-cache.php ] && echo \"on, \$(ls $W/aitp-e2e-oc 2>/dev/null | wc -l) entries\" || echo off"
