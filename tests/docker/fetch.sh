#!/bin/bash
# Downloads everything the test sites need into $SL_CACHE (once). Needs wordpress.org and GitHub.
set -e; . "$(dirname "$0")/env.sh"; cd "$SL_CACHE"
get() { [ -s "$1" ] || curl -sSLf -o "$1" "$2"; }
get wp-cli.phar https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
get phpredis.tgz https://codeload.github.com/phpredis/phpredis/tar.gz/refs/tags/6.1.0
for v in 7.2 6.2; do get wordpress-$v.zip https://downloads.wordpress.org/release/wordpress-$v.zip; done
get core-el.zip https://downloads.wordpress.org/translation/core/7.2/el.zip
get storefront.zip https://downloads.wordpress.org/theme/storefront.latest-stable.zip
for p in woocommerce.11.3.2 woocommerce.11.4.1 wordfence.9.2.1 seo-by-rank-math.1.0.285 redis-cache.3.1.2 plugin-check.2.2.0 scrapelock.3.13.0 scrapelock.3.14.0; do
	get $p.zip https://downloads.wordpress.org/plugin/$p.zip
done
