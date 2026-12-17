#!/usr/bin/env bash
# Собирает сайт и готовит папку для загрузки на российский хостинг.
set -euo pipefail
cd "$(dirname "$0")/.."

npm run build

rm -rf ru-hosting/public_html
mkdir -p ru-hosting/public_html/api
cp -r dist/. ru-hosting/public_html/
cp ru-hosting/.htaccess ru-hosting/public_html/.htaccess
cp ru-hosting/api/lead.php ru-hosting/public_html/api/lead.php
cp ru-hosting/api/bitrix-event.php ru-hosting/public_html/api/bitrix-event.php
cp ru-hosting/api/order.php ru-hosting/public_html/api/order.php
cp ru-hosting/api/telegram.php ru-hosting/public_html/api/telegram.php
rm -f ru-hosting/public_html/_worker.js

echo "Готово: ru-hosting/public_html — загрузите её содержимое на хостинг."
