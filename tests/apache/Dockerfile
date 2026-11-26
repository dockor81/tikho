# Apache с PHP для проверки отдельного приёмника: как на обычном хостинге — .htaccess работают.
FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql \
 && sed -ri 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf
