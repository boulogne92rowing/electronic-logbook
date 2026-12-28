#!/bin/sh
# Le volume de données peut arriver vide ou appartenir à root (notamment avec podman machine
# sur macOS) : on redonne le dossier à Apache avant de démarrer.
set -e
mkdir -p /var/www/html/data
chown -R www-data:www-data /var/www/html/data
exec docker-php-entrypoint "$@"
