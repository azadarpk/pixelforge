#!/bin/sh
# Prepares the single Render container, then hands over to supervisord.
# Here, unlike the Compose setup, migrations run on boot: Render's free plan has no
# pre-deploy command or one-off jobs, and there is only ever one instance.
set -e

cd /var/www/html

sed "s/\${PORT}/${PORT:-10000}/" /etc/nginx/pixelforge.conf.template > /etc/nginx/http.d/default.conf

# Caches are built from the real environment Render injects (there is no .env file).
php artisan config:cache
php artisan route:cache
php artisan view:cache

# A free Render Postgres can still be starting when the service boots; retry briefly.
i=0
until php artisan migrate --force; do
    i=$((i + 1))
    [ "$i" -ge 10 ] && exit 1
    sleep 3
done

# The seeder only creates missing accounts, so running it on every boot is safe.
if [ "${SEED_ON_BOOT:-false}" = "true" ]; then
    php artisan db:seed --force
fi

# Caches above were written as root; the app runs as www-data.
chown -R www-data:www-data storage bootstrap/cache

exec "$@"
