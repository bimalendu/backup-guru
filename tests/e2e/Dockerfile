# Test image: official WordPress image (or plain php:7.4-apache) plus the bz2
# and ftp (with FTPS) extensions, WP-CLI and the MySQL client.
ARG BASE=wordpress:7.1-php8.3-apache
FROM wordpress:cli-php8.3 AS cli
FROM ${BASE}
# php:7.4 images are based on Debian bullseye, whose packages moved to archive.debian.org.
RUN if grep -qE 'bullseye|buster' /etc/os-release; then \
		sed -i -e 's|deb.debian.org|archive.debian.org|g' -e 's|security.debian.org|archive.debian.org|g' -e '/-updates/d' /etc/apt/sources.list; \
	fi
RUN apt-get update \
	&& apt-get install -y --no-install-recommends libbz2-dev libzip-dev libssl-dev default-mysql-client unzip \
	# FTPS (ftp_ssl_connect) needs ext/ftp built against OpenSSL. The flag is
	# --with-openssl-dir up to PHP 8.3 and --with-ftp-ssl from 8.4.
	&& if php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);'; then ftp_ssl=--with-ftp-ssl; else ftp_ssl=--with-openssl-dir=/usr; fi \
	&& docker-php-ext-configure ftp "$ftp_ssl" \
	&& docker-php-ext-install bz2 ftp mysqli zip \
	&& php -r 'exit(function_exists("ftp_ssl_connect") ? 0 : 1);' \
	&& rm -rf /var/lib/apt/lists/*
COPY --from=cli /usr/local/bin/wp /usr/local/bin/wp
RUN { echo 'memory_limit=256M'; echo 'upload_max_filesize=16M'; echo 'post_max_size=20M'; echo 'max_execution_time=60'; } > /usr/local/etc/php/conf.d/bguru-test.ini
