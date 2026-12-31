# Wavelog with the DxQSO Sync add-on: the official Wavelog image plus this repository's files.
#
#   docker build -t wavelog-dxqso-sync .
#   docker build --build-arg WAVELOG_VERSION=3.2.8 --build-arg DXQSO_VENDOR_TOKEN=... -t wavelog-dxqso-sync .
ARG WAVELOG_VERSION=3.2.8
FROM ghcr.io/wavelog/wavelog:${WAVELOG_VERSION}

LABEL org.opencontainers.image.source=https://github.com/sberry999/wavelog-dxqso-sync
LABEL org.opencontainers.image.description="Wavelog with the DxQSO two-way sync add-on"
LABEL org.opencontainers.image.licenses=MIT

# The vendor token names this app to the DxQSO API. It is not a secret: access to an operator's
# QSOs rests on their own station token or account key, pasted into Wavelog.
ARG DXQSO_VENDOR_TOKEN=""

COPY install.sh /tmp/dxqso/install.sh
COPY docker/dxqso-entrypoint.sh /usr/local/bin/dxqso-entrypoint.sh
COPY src /tmp/dxqso/src

RUN sh /tmp/dxqso/install.sh /var/www/html \
	&& if [ -n "$DXQSO_VENDOR_TOKEN" ]; then \
		sed -i "s|const BUILT_IN_VENDOR_TOKEN = '';|const BUILT_IN_VENDOR_TOKEN = '${DXQSO_VENDOR_TOKEN}';|" \
			/var/www/html/application/models/Dxqso_model.php \
		&& grep -q "BUILT_IN_VENDOR_TOKEN = 'ey" /var/www/html/application/models/Dxqso_model.php; \
	fi \
	&& rm -rf /tmp/dxqso

# Wavelog plus the DxQSO MQTT listener (see docker/dxqso-entrypoint.sh).
ENTRYPOINT ["/usr/local/bin/dxqso-entrypoint.sh"]
CMD ["apache2-foreground"]
