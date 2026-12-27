#!/bin/bash
# 3.18.0: the Apache rules' security headers in a real Apache: mod_php, then PHP-FPM through mod_proxy_fcgi.
# apache.sh <folder of a WordPress that runs on SQLite, with this plugin active>. The folder is copied, not changed.
. "$(dirname "$0")/env.sh"; site=${1:?}; bad=0; A=sl-apache-test; F=sl-apache-fpm
t() { if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 [got: $2 | want: $3]"; bad=1; fi; }
docker rm -f $A $F >/dev/null 2>&1
docker run -d --name $A -v /var/www/html --entrypoint sh wordpress:php8.3-apache -c 'a2enmod -q rewrite headers proxy_fcgi >/dev/null; exec apache2-foreground' >/dev/null
docker run -d --name $F --network container:$A --volumes-from $A --entrypoint php-fpm wordpress:php8.3-fpm >/dev/null
trap 'docker rm -f -v $F $A >/dev/null 2>&1' EXIT
rm -rf "$SL_WORK/apache-copy"; cp -rL "$site" "$SL_WORK/apache-copy" 2>/dev/null; rm -rf "$SL_WORK/apache-copy/wp-content/plugins/scrapelock"; mkdir "$SL_WORK/apache-copy/wp-content/plugins/scrapelock"
(cd "$SL_REPO" && git archive "$(git stash create | grep . || echo HEAD)") | tar x -C "$SL_WORK/apache-copy/wp-content/plugins/scrapelock"
docker cp -q "$SL_WORK/apache-copy/." $A:/var/www/html; rm -rf "$SL_WORK/apache-copy"
docker exec -i $A sh -c 'cat > /tmp/prep.php; mkdir -p lab; echo "<!doctype html><title>cached</title>" > lab/cached.html; echo "p{}" > lab/a.css
echo "<?php header( \"Referrer-Policy: no-referrer\" ); echo \"<!doctype html>\";" > lab/own.php; echo "<?php echo \"<!doctype html>\";" > lab/plain.php; php /tmp/prep.php; chown -R www-data: /var/www/html' <<'P'
<?php // The settings, and the rules above WordPress' own block.
$_SERVER += array( 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '127.0.0.1' );
require '/var/www/html/wp-load.php';
update_option( 'home', 'http://localhost' ); update_option( 'siteurl', 'http://localhost' );
$s = PNCP_Options::stored(); $s['enabled'] = 1; $s['monitor_mode'] = 0; $s['cached_headers'] = 1; update_option( PNCP_OPTION, $s );
update_option( 'pncp_hardening', array( 'points' => array( 'headers' => time() ) ) );
PNCP_Options::flush(); ( function () { self::$state = null; } )->bindTo( null, 'PNCP_Hardening' )();
file_put_contents( '/var/www/html/.htaccess', PNCP_Rules::apache() . "\n# BEGIN WordPress\nRewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n# END WordPress\n" );
P
t "the headers are in the rules" "$(docker exec $A grep -c 'Header onsuccess setifempty' .htaccess)" 3
heads() { docker exec $A curl -s -D - -o /dev/null -A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' -H 'Accept: text/html' -H 'Accept-Language: en' "http://localhost$1" | tr -d '\r' | tr 'A-Z' 'a-z'; }
n() { echo "$1" | grep -c "^$2: "; }
once() { h=$(heads "$2"); t "$1: status, each header once" "$(echo "$h" | sed -n '1s/^[^ ]* \([0-9]*\).*/\1/p') $(n "$h" x-content-type-options) $(n "$h" referrer-policy) $(n "$h" permissions-policy)" "$3 1 1 1"; }
all() {
	once "$1, WordPress page" /test/ 200; once "$1, WordPress 404" /no-such-page/ 404
	once "$1, PHP without headers" /lab/plain.php 200; once "$1, static cached page" /lab/cached.html 200
	once "$1, one header of its own" /lab/own.php 200; t "$1, its own value stays" "$(echo "$h" | grep '^referrer-policy')" "referrer-policy: no-referrer"
	h=$(heads /lab/a.css); t "$1, a stylesheet gets none" "$(n "$h" x-content-type-options) $(n "$h" referrer-policy)" "0 0"
}
sleep 1; all mod_php
docker exec $A sh -c 'printf "<FilesMatch \\.php$>\nSetHandler \"proxy:fcgi://127.0.0.1:9000\"\n</FilesMatch>\n" > /etc/apache2/conf-enabled/zz-fpm.conf; echo "<?php echo PHP_SAPI;" > lab/sapi.php; apache2ctl -t 2>&1 | tail -1; apache2ctl graceful'; sleep 2
t "PHP runs in FPM now" "$(docker exec $A curl -s http://localhost/lab/sapi.php)" fpm-fcgi
all PHP-FPM
exit $bad
