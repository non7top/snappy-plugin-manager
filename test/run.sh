#!/usr/bin/env bash
# End-to-end test against SnappyMail 3.3.3; installs a real release from GitHub. Needs "make vendor".
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
export WORK=${WORK:-/tmp/snappy-plugin-manager-test}
DOCKER_UID=$(id -u) DOCKER_GID=$(id -g)
export DOCKER_UID DOCKER_GID
compose() { docker compose -f "$here/compose.yml" "$@"; }
cleanup() { compose down -v >/dev/null 2>&1 || true; rm -rf "$WORK/snappymail" "$WORK/tls"; }
trap cleanup EXIT

mkdir -p "$WORK/snappymail" "$WORK/shots" "$WORK/tls"
curl -sSfLo "$WORK/sm.tgz" https://github.com/the-djmaze/snappymail/releases/download/v3.3.3/snappymail-3.3.3.tar.gz
echo "fc94480050e3d8a4dea4911561444a09ca881f17a46e527fa75ff830217ab88d  $WORK/sm.tgz" | sha256sum -c --quiet
tar xzf "$WORK/sm.tgz" -C "$WORK/snappymail"
rm "$WORK/sm.tgz"

compose up -d web
sleep 3
# the first requests create the data folder and the admin password
compose exec -T web curl -s -o /dev/null http://127.0.0.1:8000/
compose exec -T web curl -s -o /dev/null 'http://127.0.0.1:8000/?admin/AdminAppData/0/0/'
D="$WORK/snappymail/data/_data_/_default_"
mkdir -p "$D/plugins/yandex-smartcaptcha"
# install what a release would ship
bash "$here/../scripts/package.sh" 0.0.0
tar xzf "$here/../dist/snappy-plugin-manager-0.0.0.tgz" -C "$D/plugins"
cp "$here/../dist/snappy-plugin-manager-0.0.0.tgz" "$WORK/snappymail/self.tgz"
# a plugin installed by hand, which the manager must leave alone
printf '<?php\nclass YandexSmartcaptchaPlugin extends \\RainLoop\\Plugins\\AbstractPlugin { const NAME = "By hand", VERSION = "0.0.1"; }\n' \
    > "$D/plugins/yandex-smartcaptcha/index.php"
cat > "$D/configs/plugin-snappy-plugin-manager.json" <<'EOF'
{"plugin":{"repos":"https://github.com/non7top/snappymail-cache-browser\nhttps://github.com/non7top/snappymail-yandex-smartcaptcha"}}
EOF
sed -i '/^\[plugins\]/,/^\[/{s/^enable = .*/enable = On/;s/^enabled_list = .*/enabled_list = "snappy-plugin-manager"/}' "$D/configs/application.ini"

password=$(cat "$D/admin_password.txt")
run_browser() { timeout 300 docker compose -f "$here/compose.yml" run --rm -T browser "$password" "$@"; }
run_browser install
test -f "$D/plugins/cache-browser/cache-browser.js"
# pretend an older release is installed
sed -i 's/"version":"[^"]*"/"version":"0.0.1"/' "$D/plugins/cache-browser/.snappy-plugin-manager.json"
run_browser update
test ! -e "$D/plugins/cache-browser"
grep -q 'By hand' "$D/plugins/yandex-smartcaptcha/index.php"
# one installed by hand that has releases, for "Take over"
mkdir "$D/plugins/cache-browser"
printf '<?php\nclass CacheBrowserPlugin extends \\RainLoop\\Plugins\\AbstractPlugin { const NAME = "By hand", VERSION = "0.0.1"; }\n' \
    > "$D/plugins/cache-browser/index.php"
run_browser takeover
test ! -e "$D/plugins/cache-browser"

run_browser token
# stored encrypted
test "$(grep -c ghp_endtoend "$D/configs/plugin-snappy-plugin-manager.json")" = 0
# SnappyMail's exception handler exits 0, so the last line is required too
compose exec -T -e PHP_INI_SCAN_DIR=:/tmp web php /test/verify.php | tee "$WORK/verify.log"
grep -qx DONE "$WORK/verify.log"
