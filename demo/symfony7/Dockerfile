# FrankenPHP + PHP 8.4 for the Invoice Kit Bundle demo (Symfony 7)
FROM dunglas/frankenphp:1-php8.4-alpine

RUN apk add --no-cache git unzip bash

# sodium: the kit's secret box (issuer IBAN); gd: Dompdf (ReportKit's PDF runner) for the issuer logo.
RUN install-php-extensions zip intl sodium pdo_mysql gd

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN git config --global --add safe.directory /app && \
	git config --global --add safe.directory /var/invoice-kit-bundle

WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PATH="/app/vendor/bin:${PATH}"
ENV SERVER_NAME=:80

COPY docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/frankenphp/Caddyfile.dev /etc/frankenphp/Caddyfile.dev
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
