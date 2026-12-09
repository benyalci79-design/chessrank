FROM php:8.3-fpm-alpine

RUN apk add --no-cache nginx supervisor curl \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql \
    && mkdir -p /run/nginx /var/log/supervisor /var/log/nginx \
    && rm -f /etc/nginx/http.d/default.conf \
    && printf '[www]\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zz-chessrank-env.conf

WORKDIR /var/www/html

COPY . .
COPY nginx.conf /etc/nginx/http.d/chessrank.conf
COPY supervisord.conf /etc/supervisord.conf

RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html/public

EXPOSE 8080

CMD ["supervisord", "-c", "/etc/supervisord.conf"]
