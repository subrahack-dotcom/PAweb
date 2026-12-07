#!/bin/sh
set -eu

PORT_VALUE="${PORT:-8080}"
# Railway may assign a port dynamically. Keep Apache and its vhost in sync.
sed -i "s/Listen 8080/Listen ${PORT_VALUE}/" /etc/apache2/ports.conf
sed -i "s/*:8080/*:${PORT_VALUE}/g" /etc/apache2/sites-available/000-default.conf

# Railway Volume should be mounted at /data. Keep user uploads and editable
# JSON settings persistent across deploys/restarts without hiding PHP config.
mkdir -p /data/config /data/uploads
chown -R www-data:www-data /data

if [ -d /var/www/html/uploads ] && [ ! -L /var/www/html/uploads ]; then
    cp -a /var/www/html/uploads/. /data/uploads/ 2>/dev/null || true
    rm -rf /var/www/html/uploads
fi
ln -sfn /data/uploads /var/www/html/uploads

for file in payment.json reseller.json reseller_provider.json settings.json upi.json top_resellers.json install.lock; do
    source_file="/var/www/html/config/${file}"
    data_file="/data/config/${file}"
    if [ -f "$source_file" ] && [ ! -e "$data_file" ]; then
        cp -p "$source_file" "$data_file"
    fi
    if [ -e "$data_file" ] || [ -L "$source_file" ]; then
        rm -f "$source_file"
        ln -sfn "$data_file" "$source_file"
    fi
done

chown -R www-data:www-data /data
exec apache2-foreground
