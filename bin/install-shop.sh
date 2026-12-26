#!/bin/sh
# Installs OpenCart for the tests: bin/install-shop.sh <opencart version>
# The variables DB_HOST, DB_PORT, DB_USER, DB_PASSWORD and DB_NAME choose the database, which the script empties.
set -eu
version=$1
cd "$(dirname "$0")/.."

rm -rf .cache/shop
mkdir -p .cache/shop
curl -sfL "https://github.com/opencart/opencart/archive/refs/tags/$version.tar.gz" | tar -xz -C .cache/shop --strip-components=1
shop=.cache/shop/upload
cp "$shop/config-dist.php" "$shop/config.php"
cp "$shop/admin/config-dist.php" "$shop/admin/config.php"

php -r '
	$db = new mysqli(getenv("DB_HOST") ?: "127.0.0.1", getenv("DB_USER") ?: "root", getenv("DB_PASSWORD") ?: "root", "", (int) (getenv("DB_PORT") ?: 3306));
	$name = getenv("DB_NAME") ?: "opencart_test";
	$db->query("DROP DATABASE IF EXISTS `$name`");
	$db->query("CREATE DATABASE `$name`");
'
php "$shop/install/cli_install.php" install --username admin --password test-password --email admin@example.com \
	--http_server http://127.0.0.1:18080/ --db_hostname "${DB_HOST:-127.0.0.1}" --db_port "${DB_PORT:-3306}" \
	--db_username "${DB_USER:-root}" --db_password "${DB_PASSWORD:-root}" --db_database "${DB_NAME:-opencart_test}"
rm -r "$shop/install"

# Shiplico accepts an address in https only.
sed -i.bak "s#'HTTP_CATALOG', 'http:#'HTTP_CATALOG', 'https:#" "$shop/admin/config.php"
for config in "$shop/config.php" "$shop/admin/config.php"; do
	echo "define('SHIPLICO_API_URL', 'http://127.0.0.1:18081');" >> "$config"
done

# The tests run their code in the shop, in place of its scheduled tasks.
# OpenCart 4.1.0.4 forgets its libraries there: https://github.com/opencart/opencart/issues/15846
sed -e "s#^// require_once(DIR_SYSTEM . 'vendor.php');#require_once(DIR_STORAGE . 'vendor/autoload.php');#" -e "s#\$loader->controller('cron/cron');#require getenv('SHIPLICO_TEST');#" "$shop/cron.php" > "$shop/test.php"
