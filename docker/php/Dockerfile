# GigTrack — PHP 8.3 + Apache para homologação (o mais próximo da hospedagem da Hostinger:
# Apache/LiteSpeed lendo o mesmo .htaccess, PHP 8, extensão pdo_mysql).
FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers expires deflate \
 && mkdir -p /var/www/gigtrack-arquivos \
 && chown www-data:www-data /var/www/gigtrack-arquivos

COPY docker/php/apache-gigtrack.conf /etc/apache2/conf-available/gigtrack.conf
COPY docker/php/php-gigtrack.ini /usr/local/etc/php/conf.d/gigtrack.ini
COPY docker/php/entrypoint.sh /usr/local/bin/gigtrack-entrypoint
# no Windows o Git pode trocar as quebras de linha; o script precisa de LF
RUN sed -i 's/\r$//' /usr/local/bin/gigtrack-entrypoint /etc/apache2/conf-available/gigtrack.conf \
 && chmod +x /usr/local/bin/gigtrack-entrypoint \
 && a2enconf gigtrack

ENTRYPOINT ["gigtrack-entrypoint"]
CMD ["apache2-foreground"]
