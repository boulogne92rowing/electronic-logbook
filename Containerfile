# Image de test du registre de sorties (PHP 8.3 + Apache).
# Construire :  podman build -t aviron .
# Lancer     :  podman run -d --name aviron -p 8080:80 -v aviron-data:/var/www/html/data aviron
FROM docker.io/library/php:8.3-apache

# pdo_sqlite et mbstring sont déjà fournis par l'image ; on ajoute pdo_mysql pour tester MariaDB/MySQL.
RUN docker-php-ext-install pdo_mysql \
 && cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# Configuration Apache : interdit l'accès direct aux dossiers internes
COPY container/apache-aviron.conf /etc/apache2/conf-available/aviron.conf
COPY container/php-aviron.ini "$PHP_INI_DIR/conf.d/aviron.ini"
COPY container/entrypoint.sh /usr/local/bin/aviron-entrypoint
RUN a2enconf aviron && chmod +x /usr/local/bin/aviron-entrypoint

COPY --chown=www-data:www-data . /var/www/html/
RUN rm -rf /var/www/html/container /var/www/html/Containerfile /var/www/html/.containerignore \
 && mkdir -p /var/www/html/data && chown www-data:www-data /var/www/html/data

VOLUME /var/www/html/data
EXPOSE 80
ENTRYPOINT ["aviron-entrypoint"]
CMD ["apache2-foreground"]
