#!/bin/sh
# SnappyMail's server, additionally trusting the certificate of the fake api.github.com
cat /etc/ssl/certs/ca-certificates.crt /tls/ca.crt > /tmp/ca.pem
printf 'openssl.cafile=/tmp/ca.pem\ncurl.cainfo=/tmp/ca.pem\n' > /tmp/ca.ini
export PHP_INI_SCAN_DIR=":/tmp"
exec php -S 0.0.0.0:8000 -t /app
