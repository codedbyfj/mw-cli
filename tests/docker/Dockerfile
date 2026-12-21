# Test wiki for the Behat suite. mw is on the PATH (the repo is mounted at /mw-cli), sshd serves
# the @ssh scenarios, and setup installs the wiki on first start (SQLite or MariaDB).
ARG MW=1.43
FROM mediawiki:${MW}

# Set to a branch (e.g. master) to replace the release with a git checkout of MediaWiki core.
ARG MW_BRANCH=
ARG SMW=0

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update \
	&& apt-get install -y --no-install-recommends openssh-server unzip git mariadb-client $PHPIZE_DEPS \
	&& pecl install pcov && docker-php-ext-enable pcov && echo 'pcov.enabled=0' > /usr/local/etc/php/conf.d/zz-pcov.ini \
	&& docker-php-ext-install pcntl \
	&& apt-get purge -y $PHPIZE_DEPS && apt-get autoremove -y && rm -rf /var/lib/apt/lists/* \
	&& mkdir -p /run/sshd /root/.ssh \
	&& ssh-keygen -q -t ed25519 -N '' -f /root/.ssh/id_ed25519 \
	&& cp /root/.ssh/id_ed25519.pub /root/.ssh/authorized_keys \
	&& printf 'Host remotecmd\n  HostName localhost\n  RemoteCommand echo RemoteCommand ran\nHost *\n  StrictHostKeyChecking no\n  UserKnownHostsFile /dev/null\n  LogLevel ERROR\n' > /root/.ssh/config \
	&& ln -s /mw-cli/bin/mw /usr/local/bin/mw

ENV COMPOSER_ALLOW_SUPERUSER=1
# MediaWiki's sources come from Wikimedia's GitHub mirrors, which have the same branches, to
# spare Wikimedia's Gerrit the CI load and because GitHub is reached more reliably.
# A git clone of core has no skins; the release tarballs bring Vector and others.
RUN if [ -n "$MW_BRANCH" ]; then \
		cd / && rm -rf /var/www/html \
		&& git clone --depth 1 -b "$MW_BRANCH" https://github.com/wikimedia/mediawiki.git /var/www/html \
		&& composer install -d /var/www/html --no-dev --no-interaction --no-progress \
		&& git clone --depth 1 https://github.com/wikimedia/mediawiki-skins-Vector.git \
			/var/www/html/skins/Vector; \
	fi

# The 1.47.1 release bundles Guzzle 7.18.0 but its composer.json pins 7.17.0, so update.php
# refuses to run (T449139). Pin what is bundled. Remove once the image ships 1.47.2.
RUN if grep -q "MW_VERSION', '1.47.1'" /var/www/html/includes/Defines.php; then \
		sed -i 's|"guzzlehttp/guzzle": "7.17.0"|"guzzlehttp/guzzle": "7.18.0"|' /var/www/html/composer.json; \
	fi

# UserMerge for `mw user delete --reassign`, AbuseFilter for `mw abusefilter`, OATHAuth for
# `mw user 2fa` and Cargo for `mw cargo`, in the branch that matches MediaWiki. Release images
# bundle AbuseFilter and OATHAuth; the master build doesn't.
ARG MW
RUN branch=master; if [ -z "$MW_BRANCH" ]; then branch="REL$(echo "$MW" | tr . _)"; fi \
	&& git clone --depth 1 -b "$branch" https://github.com/wikimedia/mediawiki-extensions-UserMerge.git \
		/var/www/html/extensions/UserMerge \
	&& ([ -d /var/www/html/extensions/AbuseFilter ] || git clone --depth 1 -b "$branch" https://github.com/wikimedia/mediawiki-extensions-AbuseFilter.git \
		/var/www/html/extensions/AbuseFilter) \
	&& ([ -d /var/www/html/extensions/OATHAuth ] || git clone --depth 1 -b "$branch" https://github.com/wikimedia/mediawiki-extensions-OATHAuth.git \
		/var/www/html/extensions/OATHAuth) \
	&& git clone --depth 1 -b "$branch" https://github.com/wikimedia/mediawiki-extensions-Cargo.git \
		/var/www/html/extensions/Cargo

# AbuseFilter needs wikimedia/equivset and OATHAuth's requirements come from the cloned branch via
# composer.local.json. Release images ship them in vendor/, but a composer update for Semantic
# MediaWiki would remove them, and the master build lacks them.
RUN if [ "$SMW" = 1 ]; then \
		printf '%s\n' '{"extra":{"merge-plugin":{"include":["extensions/OATHAuth/composer.json"]}}}' > /var/www/html/composer.local.json \
		&& COMPOSER=composer.local.json composer require --no-update mediawiki/semantic-media-wiki:~7.4 wikimedia/equivset:^1.7 \
		&& composer update --no-dev --no-interaction --no-progress; \
	elif [ ! -d /var/www/html/vendor/wikimedia/equivset ] || [ ! -d /var/www/html/vendor/jakobo/hotp-php ]; then \
		printf '%s\n' '{"extra":{"merge-plugin":{"include":["extensions/OATHAuth/composer.json"]}}}' > /var/www/html/composer.local.json \
		&& COMPOSER=composer.local.json composer require --no-update wikimedia/equivset:^1.7 \
		&& composer update --no-dev --no-interaction --no-progress; \
	fi

COPY setup reset-wiki /usr/local/bin/
CMD ["setup"]
