#!/bin/sh
set -e

# Render provides PORT (default 10000); make Apache listen on it
PORT="${PORT:-10000}"
sed -i "s/Listen 80/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/:80>/:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Apache starts up to 150 workers by default. Render's free plan has 512 MB of memory,
# so cap it; the game's polling is light and a few workers handle it.
cat > /etc/apache2/mods-available/mpm_prefork.conf <<CONF
<IfModule mpm_prefork_module>
    StartServers            3
    MinSpareServers         2
    MaxSpareServers         4
    MaxRequestWorkers       ${APACHE_MAX_WORKERS:-8}
    MaxConnectionsPerChild  500
</IfModule>
CONF

php artisan config:cache
php artisan route:cache
php artisan migrate --force

# The commands above run as root and can leave cache or log files that Apache (www-data) could not write to.
chown -R www-data:www-data storage bootstrap/cache

exec apache2-foreground
