ARG BASE=wordpress:php8.3-fpm
FROM ${BASE}
COPY phpredis.tgz /tmp/phpredis.tgz
COPY wp-cli.phar /usr/local/bin/wp-cli.phar
RUN mkdir /tmp/r && tar xzf /tmp/phpredis.tgz -C /tmp/r --strip-components=1 && cd /tmp/r && phpize >/dev/null && ./configure >/dev/null && make -j4 >/dev/null 2>&1 && make install >/dev/null && docker-php-ext-enable redis && rm -rf /tmp/r /tmp/phpredis.tgz
RUN printf '#!/bin/sh\nexec php -d memory_limit=512M /usr/local/bin/wp-cli.phar "$@"\n' > /usr/local/bin/wp && chmod +x /usr/local/bin/wp
RUN printf 'opcache.revalidate_freq=0\nmemory_limit=256M\nupload_max_filesize=64M\npost_max_size=64M\n' > /usr/local/etc/php/conf.d/zz-test.ini
RUN printf '[www]\npm=static\npm.max_children=12\ncatch_workers_output=yes\n' > /usr/local/etc/php-fpm.d/zz-test.conf
ENTRYPOINT []
CMD ["php-fpm"]
