#!/bin/bash
# Β5 and Γ6: the server rules in a real Nginx. nginx.sh [work|3.14.1] [new]: "new" = only the part of 3.18.0.
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; bad=0; v=${1:-work}
t() { if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 [got: $2 | want: $3]"; bad=1; fi; }
code() { visit -o /dev/null -w '%{http_code}' "$@"; }
BR=(-A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' -H 'Accept: text/html,application/xhtml+xml' -H 'Accept-Language: el-GR,el;q=0.9' -H 'Accept-Encoding: gzip' -H 'Sec-Fetch-Mode: navigate' -H 'Sec-Fetch-Dest: document' -H 'Sec-Fetch-Site: none' -H 'Sec-CH-UA: "Chromium";v="141"')
ng 'rm -f /etc/nginx/sl/* /tmp/x; nginx -s reload' 2>/dev/null
rules_start; inst() { rules_install s1; }
"$SL_HERE/install.sh" $v s1
setopt() { wps s1 eval "\$s=PNCP_Options::stored(); foreach(json_decode('$1',true) as \$k=>\$v) \$s[\$k]=\$v; update_option(PNCP_OPTION,\$s);" 2>/dev/null; }
part_all() {
out=$(inst); echo "$out" | tail -4; t "rules install passes nginx -t" "$(echo "$out" | grep -c '^Success')" 1; sleep 1
t "status: current" "$(wps s1 scrapelock rules status --format=csv 2>/dev/null | grep -ci 'outdated\|not installed\|missing')" "$(echo 0)"
wps s1 scrapelock rules status 2>/dev/null
echo "-- the same page MISS, HIT, BYPASS: same protection"
for u in /article/ /article/ '/article/?nocache=1'; do
	h=$(visit "${BR[@]}" -D - -o /dev/null http://s1.test$u | tr -d '\r'); echo "browser $u: $(echo "$h" | sed -n '1p;/X-Cache/p' | tr '\n' ' ')"
	t "browser $u" "$(echo "$h" | sed -n '1s/.* \([0-9]*\) .*/\1/p')" 200
	t "GPTBot $u" "$(code -A 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)' http://s1.test$u)" 403
done
echo "-- the bot list changes: outdated"
setopt '{"bot_list":"GPTBot\nTestBot3142"}'; wps s1 scrapelock rules status 2>/dev/null; t "status: out of date" "$(wps s1 scrapelock rules status 2>/dev/null | grep -c out_of_date)" 1
echo "-- a broken file elsewhere: the old files come back"
ng 'cat /etc/nginx/sl/s1-http.conf /etc/nginx/sl/s1-server.conf | md5sum > /tmp/x; echo "broken {" > /etc/nginx/sl/zz-http.conf'
out=$(inst); echo "$out" | tail -2; t "install fails" "$(echo "$out" | grep -c '^Error')" 1
t "files restored" "$(ng 'cat /etc/nginx/sl/s1-http.conf /etc/nginx/sl/s1-server.conf | md5sum')" "$(ng 'cat /tmp/x')"; t "no .new/.old left" "$(ng 'ls /etc/nginx/sl | grep -cE "new$|old$"')" 0; ng 'rm /etc/nginx/sl/zz-http.conf'
echo "-- Only through the CDN, secrets of 16, 47, 100 characters"
for n in 16 47 100; do
	s=$(printf 'aB.dE-9_%.0s' $(seq 20) | cut -c1-$n); setopt "{\"cdn_only\":1,\"edge_only\":1,\"cdn_secret\":\"$s\"}"
	out=$(inst); ok=$(echo "$out" | grep -c '^Success'); t "$n characters: nginx -t passes" "$ok" 1; [ "$ok" = 1 ] || { echo "$out" | grep -i emerg; continue; }
	t "$n: the secret is not printed" "$(echo "$out" | grep -cF -e "$s" -e "${s//./[.]}")" 0; sleep 1
	t "$n: file not readable by all" "$(ng 'stat -c %a /etc/nginx/sl/s1-http.conf | grep -c 0$')" 1
	c() { code "${BR[@]}" -H "X-ScrapeLock-CDN: $1" http://s1.test/wp-includes/css/dashicons.min.css; }
	t "$n: right secret passes Nginx" "$(c "$s")" 200
	t "$n: wrong case refused" "$(c "$(echo "$s" | tr 'aB' 'Ab')")" 403
	t "$n: one more character refused" "$(c "${s}x")" 403
	t "$n: dot is not any character" "$(c "${s//./x}")" 403
	t "$n: no secret refused" "$(code "${BR[@]}" http://s1.test/wp-includes/css/dashicons.min.css)" 403
done
echo "-- 128 characters, by hand"; ng 'sed "s/\"~^aB[^\"]*\"/\"~^'$(printf 'a%.0s' $(seq 128))'\$\"/" /etc/nginx/sl/s1-http.conf > /etc/nginx/sl/y && cat /etc/nginx/sl/y > /etc/nginx/sl/s1-http.conf; rm /etc/nginx/sl/y'
ng 'grep -c "~^a\{128\}" /etc/nginx/sl/s1-http.conf; nginx -t' 2>&1 | tail -2; t "128: nginx -t" "$(ng 'nginx -t >/dev/null 2>&1; echo $?')" 0
}
# 3.18.0: headers on cached pages, "rules renew".
part_3180() {
echo "-- 3.18.0: the security headers on cached pages"
"$SL_HERE/install.sh" $v s1; ng 'rm -rf /tmp/fcgi/*'
dc exec -T php sh -c 'mkdir -p /sites/s1/wp-content/mu-plugins /sites/s1/lab; cat > /sites/s1/wp-content/mu-plugins/sl-lists.php; echo "<!doctype html><title>cached</title>" > /sites/s1/lab/cached.html; echo "p{}" > /sites/s1/lab/a.css
echo "<?php header( \"Cache-Control: max-age=60\" ); echo \"<!doctype html><title>cached</title>\";" > /sites/s1/lab/plain.php
echo "<?php header( \"Referrer-Policy: no-referrer\" ); echo \"<!doctype html><title>own</title>\";" > /sites/s1/lab/own.php' <<'W'
<?php // Test site only: the lists of Google and Bing without the internet; /sites/s1/lists.txt = Google's range, or "down".
add_filter( 'pre_http_request', function ( $p, $a, $u ) {
	if ( ! preg_match( '#^https://[^/]*(google|gstatic|bing)\.com/#', $u, $m ) ) { return $p; }
	$g = is_file( ABSPATH . 'lists.txt' ) ? trim( file_get_contents( ABSPATH . 'lists.txt' ) ) : '66.249.64.0/27';
	if ( 'down' === $g ) { return new WP_Error( 'http_request_failed', 'down' ); }
	return array( 'headers' => array(), 'body' => wp_json_encode( array( 'prefixes' => array( array( 'ipv4Prefix' => 'bing' === $m[1] ? '157.55.39.0/24' : $g ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
W
# The same site on port 8080, whose PHP location has no add_header of its own.
ng 'cat > /etc/nginx/sl/zy-http.conf' <<'W'
server {
    listen 8080; server_name s1.test; root /sites/s1; index index.php;
    include /etc/nginx/sl/s1-server.con[f];
    add_header X-Cache $upstream_cache_status always;
    location / { try_files $uri $uri/ /index.php?$args; }
    location ~ \.php$ { try_files $uri =404; include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_param HTTP_HOST s1.test; fastcgi_param SERVER_PORT 80; fastcgi_pass php:9000; fastcgi_cache WP; fastcgi_cache_key "8080$request_uri"; fastcgi_cache_valid 200 10m; fastcgi_cache_bypass $arg_nocache; fastcgi_no_cache $arg_nocache; }
}
W
wps s1 eval 'PNCP_Ip::refresh_lists( array( "google", "bing" ) ); update_option( "pncp_hardening", array( "points" => array( "headers" => time() ) ) );' 2>/dev/null
setopt '{"block_fake_crawlers":1,"cached_headers":1}'
out=$(inst); t "rules with the headers pass nginx -t" "$(echo "$out" | grep -c '^Success')" 1; [ "$(echo "$out" | grep -c '^Success')" = 1 ] || echo "$out" | tail -8
heads() { visit "${BR[@]}" -D - -o /dev/null "http://s1.test$1" | tr -d '\r' | tr 'A-Z' 'a-z'; }
n() { echo "$1" | grep -c "^$2: "; }
once() { # once <label> <path> <X-Cache wanted>
	h=$(heads "$2"); t "$1: X-Cache" "$(echo "$h" | sed -n 's/^x-cache: //p')" "$3"
	t "$1: each header once" "$(n "$h" x-content-type-options) $(n "$h" referrer-policy) $(n "$h" permissions-policy)" "1 1 1"; }
once "WordPress MISS" :8080/article/ miss; once "WordPress HIT" :8080/article/ hit; once "WordPress BYPASS" ':8080/article/?nocache=1' bypass
once "PHP without headers MISS" :8080/lab/plain.php miss; once "PHP without headers HIT" :8080/lab/plain.php hit; once "PHP without headers BYPASS" ':8080/lab/plain.php?nocache=1' bypass
once "static cached page" :8080/lab/cached.html ""
once "one header of its own MISS" :8080/lab/own.php miss; t "its own value stays" "$(echo "$h" | grep '^referrer-policy')" "referrer-policy: no-referrer"
once "one header of its own HIT" :8080/lab/own.php hit; t "its own value stays (HIT)" "$(echo "$h" | grep '^referrer-policy')" "referrer-policy: no-referrer"
h=$(heads :8080/lab/a.css); t "a stylesheet gets none" "$(n "$h" x-content-type-options) $(n "$h" referrer-policy)" "0 0"
for u in /article/ /article/ '/article/?nocache=1'; do h=$(heads "$u"); t "location with its own add_header, $(echo "$h" | grep '^x-cache')" "$(n "$h" x-content-type-options) $(n "$h" referrer-policy) $(n "$h" permissions-policy)" "1 1 1"; done
t "status: current" "$(wps s1 scrapelock rules status --field=state 2>/dev/null | grep -c . ; wps s1 scrapelock rules status 2>/dev/null | grep -c 'state.*current')" "$(wps s1 scrapelock rules status --field=state 2>/dev/null | grep -c . ; echo 1)"
echo "-- 3.18.0: rules renew"
renew() { dc exec -T php wp --allow-root --path=/sites/s1 scrapelock rules renew --nginx-http=/etc/nginx/sl/s1-http.conf --nginx-server=/etc/nginx/sl/s1-server.conf --test-cmd='ngx test' --reload-cmd='ngx reload' 2>&1; echo "rc=$?"; }
sum() { ng 'cat /etc/nginx/sl/s1-http.conf /etc/nginx/sl/s1-server.conf | md5sum'; }
age() { ng "sed 's/@[0-9]\{8\}\"/@$1\"/' /etc/nginx/sl/s1-http.conf > /etc/nginx/sl/y; cat /etc/nginx/sl/y > /etc/nginx/sl/s1-http.conf; rm /etc/nginx/sl/y"; }
served() { visit "http://s1.test/.well-known/scrapelock-nginx" | grep -o '@[0-9]*'; }
a=$(sum); t "nothing to do: silent, exit 0" "$(renew)" "rc=0"; t "... files as they were" "$(sum)" "$a"
soon=$(date -u -d '+10 days' +%Y%m%d); full=@$(date -u -d '+28 days' +%Y%m%d); age $soon; ng 'nginx -s reload' 2>/dev/null; sleep 1; t "Nginx reports the day" "$(served)" "@$soon"
wps s1 scrapelock rules status >/dev/null 2>&1
wps s1 eval 'PNCP_Rules_State::expiry_check(); $h = PNCP_Rules_State::health_test(); echo $h["status"], " ", PNCP_Rules_State::state()["told"];' 2>/dev/null > /tmp/sl-h; t "10 days left: Site Health and the notice" "$(cat /tmp/sl-h)" "recommended 14"
out=$(renew); echo "$out"; t "10 days left: renewed" "$(echo "$out" | grep -c '^Success\|^rc=0')" 2; sleep 1; t "... Nginx has the new day" "$(served)" "$full"; t "... the same files as before" "$(sum)" "$a"
t "... Site Health is good again" "$(wps s1 eval 'echo PNCP_Rules_State::health_test()["status"], " ", PNCP_Rules_State::state()["told"];' 2>/dev/null)" "good 0"
dc exec -T php sh -c 'echo down > /sites/s1/lists.txt'; age $soon; a=$(sum); out=$(renew); echo "$out"; t "lists cannot be downloaded: exit 1, files kept" "$(echo "$out" | tail -1) $(sum)" "rc=1 $a"
dc exec -T php sh -c 'echo 66.249.66.0/27 > /sites/s1/lists.txt'; ng 'echo "broken {" > /etc/nginx/sl/zz-http.conf'
out=$(renew); t "nginx -t fails: exit 1, files put back" "$(echo "$out" | tail -1) $(sum)" "rc=1 $a"; t "... nothing left over" "$(ng 'ls /etc/nginx/sl | grep -cE "new$|old$"')" 0; ng 'rm /etc/nginx/sl/zz-http.conf'
t "... Nginx still answers" "$(code "${BR[@]}" http://s1.test/article/)" 200
out=$(renew); t "new addresses: renewed" "$(echo "$out" | grep -c '^Success\|^rc=0') $(ng 'grep -c 66.249.66.0/27 /etc/nginx/sl/s1-http.conf')" "2 1"; sleep 1
t "a real Googlebot address list is active: a fake one is refused" "$(code -A 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' http://s1.test:8080/lab/cached.html)" 403
}
[ "$2" = new ] || part_all; [ "$v" = 3.14.1 ] || part_3180
rules_stop
exit $bad
