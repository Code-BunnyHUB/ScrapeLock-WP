#!/bin/bash
# The bot trap, seen by people and by programs, on an https site: trap.sh [s1] [people|programs]. Needs $SL_WORK/crawl (see README).
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; s=${1:-s1}; W="$SL_WORK/crawl"; N="$W/node_modules"
ng 'test -f /etc/nginx/tls.key || openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=s1.test -keyout /etc/nginx/tls.key -out /etc/nginx/tls.crt 2>/dev/null; sed -n "/^server {/,\$p" /etc/nginx/conf.d/default.conf | sed "s#listen 80;#listen 443 ssl; ssl_certificate /etc/nginx/tls.crt; ssl_certificate_key /etc/nginx/tls.key; access_log /var/log/nginx/sl.log main;#" > /tmp/tls.conf; cp /tmp/tls.conf /etc/nginx/conf.d/tls.conf 2>/dev/null || cp /tmp/tls.conf /etc/nginx/sl/tls-http.conf; nginx -s reload' 2>/dev/null
dc exec -T $(phpc $s) sh -c "mkdir -p /sites/$s/wp-content/mu-plugins /sites/$s/lab; cat > /sites/$s/wp-content/mu-plugins/trap-lab.php; echo '[hidden],a[hidden]{display:block!important}' > /sites/$s/lab/hidden.css" < "$SL_HERE/trap-lab.php"
for j in instant:instant.page/instantpage.js flying:flying-pages/flying-pages.js; do dc exec -T $(phpc $s) sh -c "cat > /sites/$s/lab/${j%%:*}.js" < "$N/${j#*:}"; done
wps $s option update home https://$s.test >/dev/null 2>&1; wps $s option update siteurl https://$s.test >/dev/null 2>&1
wps $s eval '$s=PNCP_Options::stored(); foreach(array("trap_enabled"=>1,"block_bots"=>0,"block_empty_ua"=>0,"block_headless"=>0,"require_browser_headers"=>0,"block_http_libs"=>0,"rate_limit"=>0,"rate_limit_strict"=>0,"rate_limit_rest"=>0,"rate_limit_search"=>0,"rate_limit_404"=>0,"rate_limit_unverified"=>0,"rate_limit_datacenter"=>0,"human_check"=>0,"probe_ban"=>0,"reputation"=>0,"block_selection"=>0,"challenge"=>0) as $k=>$v) if(array_key_exists($k,$s)) $s[$k]=$v; update_option(PNCP_OPTION,$s); PNCP_Precheck::sync(); if(method_exists("PNCP_Trap","learn")) PNCP_Trap::learn();' >/dev/null 2>&1
ng ": > /var/log/nginx/sl.log"; db $s 'DELETE FROM wp_pncp_log; DELETE FROM wp_pncp_bans; DELETE FROM wp_pncp_kv; DELETE FROM wp_options WHERE option_name LIKE "%transient%pncp%"'
[ "$2" != programs ] && { cp "$SL_HERE/trap.mjs" "$W/"; docker run --rm --network scrapelock-test_net --ip ${PIP:-45.90.10.60} --ipc host -v "$SL_HERE:/src:ro" -v "$SL_WORK/pw:/pw/node_modules:ro" -v "$SL_WORK/shots:/shots" -e SITE=$s mcr.microsoft.com/playwright:v1.63.0-noble sh -c 'mkdir /w && cd /w && ln -s /pw/node_modules node_modules && cp /src/trap.mjs . && node trap.mjs'; }
[ "$2" = people ] && exit
# Real crawlers, each from an address of its own. The host's /usr is used, so nothing is downloaded.
U='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36'; H="https://$s.test/"; i=70
go() { local n=$1; shift; i=$((i+1)); names[$i]=$n; docker run --rm --name sl-crawl-$i --network scrapelock-test_net --ip 45.90.10.$i -v /usr:/usr:ro -v "$W:$W:ro" -v /opt/node22:/opt/node22:ro -v "$SL_HERE:/src:ro" --tmpfs /work:exec -e HOME=/work -e "U=$U" -e "H=$H" -e NODE_TLS_REJECT_UNAUTHORIZED=0 -e PYTHONWARNINGS=ignore -w /work mcr.microsoft.com/playwright:v1.63.0-noble timeout 60 sh -c "$*" > "$SL_WORK/crawl-$n.txt" 2>&1 & }
P="$W/v/bin/python3 /src/trap-crawl.py"
go wget         'wget -q -r -l2 --no-check-certificate -e robots=off "$H"'
go wget-chrome  'wget -q -r -l2 --no-check-certificate -e robots=off -U "$U" "$H"'
go wget-polite  'wget -q -r -l2 --no-check-certificate "$H"'
go httrack      'httrack "$H" -O /work/m -r3 -s0 -q'
go scrapy       "$P scrapy"
go scrapy-chrome "$P scrapy-chrome"
go scrapy-polite "$P scrapy-polite"
go soup         "$P soup"
go soup-chrome  "$P soup-chrome"
go soup-full    "$P soup-full"
go soup-careful "$P soup-careful"
go regex        "$P regex"
go linkinator   "/opt/node22/bin/node $W/node_modules/linkinator/build/src/cli.js \"\$H\" --recurse --silent --timeout 8000"
E=(--network scrapelock-test_net --ipc host -v "$SL_HERE:/src:ro" -v "$SL_WORK/pw:/pw/node_modules:ro" -e SITE=$s)
for m in all visible; do i=$((i+1)); names[$i]=chrome-$m; docker run --rm --ip 45.90.10.$i "${E[@]}" -e BOT=$m mcr.microsoft.com/playwright:v1.63.0-noble sh -c 'mkdir /w && cd /w && ln -s /pw/node_modules node_modules && cp /src/trap.mjs . && node trap.mjs' > "$SL_WORK/crawl-chrome-$m.txt" 2>&1 & done
wait
for k in "${!names[@]}"; do printf '%-15s pages %-4s trap %-3s banned %s\n' "${names[$k]}" "$(dc exec -T nginx sh -c "grep -c '^45.90.10.$k ' /var/log/nginx/sl.log 2>/dev/null" )" "$(db $s "SELECT COALESCE(SUM(hits),0) FROM wp_pncp_log WHERE reason='trap' AND ip='45.90.10.$k'")" "$(db $s "SELECT COUNT(*) FROM wp_pncp_bans WHERE ip='45.90.10.$k'")"; done
