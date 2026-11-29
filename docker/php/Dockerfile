# 手元の PHP（本番のロリポップと同じ PHP 8.5）。Sail の代わりの軽い形。
# Web サーバーは持たない。`php artisan serve` で画面を見る。
# 軽くするため Alpine（musl）にしている。本番は glibc の Linux（未確認）なので、
# 文字コードや intl の細かい差が出たら Debian の元（php:8.5-cli-trixie）に替える。
FROM php:8.5-cli-alpine

# 拡張: 設計書 §9-2 C-2 のうち、公式イメージに入っていないものだけ足す。
# （mbstring・openssl・curl・fileinfo・ctype・tokenizer・xml・dom・sodium は最初から入っている）
# 組み立てにだけ要る包み（.build-deps）は、入れた後に消す。
RUN set -eux; \
    apk add --no-cache git unzip icu-libs libjpeg-turbo libpng; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libjpeg-turbo-dev libpng-dev; \
    docker-php-ext-configure gd --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql intl gd; \
    apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-hirutasu.ini

# 手元のユーザーと同じ uid で動かす（作ったファイルが root の物にならないように）
ARG UID=1000
ARG GID=1000
RUN addgroup -g "${GID}" app && adduser -D -u "${UID}" -G app app
USER app
WORKDIR /app
