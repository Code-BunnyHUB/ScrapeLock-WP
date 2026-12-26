#!/bin/bash
# Β5 and Γ6: the server rules in a real Nginx. nginx.sh [work|3.14.1]
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; bad=0; v=${1:-work}
t() { if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 [got: $2 | want: $3]"; bad=1; fi; }
code() { visit -o /dev/null -w '%{http_code}' "$@"; }
BR=(-A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' -H 'Accept: text/html,application/xhtml+xml' -H 'Accept-Language: el-GR,el;q=0.9' -H 'Accept-Encoding: gzip' -H 'Sec-Fetch-Mode: navigate' -H 'Sec-Fetch-Dest: document' -H 'Sec-Fetch-Site: none' -H 'Sec-CH-UA: "Chromium";v="141"')
ng 'rm -f /etc/nginx/sl/* /tmp/x; nginx -s reload' 2>/dev/null
rules_start; inst() { rules_install s1; }
"$SL_HERE/install.sh" $v s1
setopt() { wps s1 eval "\$s=PNCP_Options::stored(); foreach(json_decode('$1',true) as \$k=>\$v) \$s[\$k]=\$v; update_option(PNCP_OPTION,\$s);" 2>/dev/null; }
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
rules_stop
exit $bad
