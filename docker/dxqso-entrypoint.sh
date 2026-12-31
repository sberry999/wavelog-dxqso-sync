#!/bin/sh
# Starts the DxQSO MQTT listener next to Wavelog, then hands over to Wavelog's own entrypoint.
# The listener only does anything once $config['mqtt_server'] is set; DXQSO_LISTENER=false
# turns it off. It runs as the owner of Wavelog's files and is restarted if it stops.
if [ "${DXQSO_LISTENER:-true}" != "false" ]; then
	RUNAS="$(stat -c '%U' /var/www/html/application/logs 2>/dev/null || echo www-data)"
	(
		sleep 5
		while true; do
			su -p -s /bin/sh "$RUNAS" -c 'cd /var/www/html && php index.php dxqso listen'
			sleep 10
		done
	) &
fi
exec /usr/local/bin/entrypoint.sh "$@"
