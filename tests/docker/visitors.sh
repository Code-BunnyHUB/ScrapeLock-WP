#!/bin/bash
# Γ2: who passes. Real requests from another container, with the cache cold (nocache) and warm. visitors.sh [site]
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; s=${1:-s2}; bad=0; H=http://$s.test
t() { if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 [got: $2 | want: $3]"; bad=1; fi; }
# Google's own lists; for Bing one of its ranges (bing.com is not reachable from the build machine).
for f in googlebot special-crawlers user-triggered-fetchers-google; do [ -s "$SL_CACHE/g-$f.json" ] || curl -sSLf -o "$SL_CACHE/g-$f.json" "https://developers.google.com/static/search/apis/ipranges/$f.json"; done
wps $s eval '$r=array(); foreach(glob("/cache/g-*.json") as $f) foreach(json_decode(file_get_contents($f),true)["prefixes"] as $p) $r[]=reset($p); update_option(PNCP_Ip::LISTS_OPTION."_google",$r); update_option(PNCP_Ip::LISTS_OPTION."_bing",array("157.55.39.0/24")); update_option(PNCP_Ip::LISTS_OPTION."_updated",array("google"=>time(),"bing"=>time())); echo count($r)," Google ranges\n";' 2>/dev/null
wps $s eval 'global $wpdb; PNCP_Precheck::sync(); $wpdb->query("DELETE FROM {$wpdb->prefix}pncp_attacks");' >/dev/null 2>&1
[ "$2" = norules ] || { rules_start; rules_install $s | tail -3; }
code() { visit -o /dev/null -w '%{http_code}' "$@"; }
browser() { # name, UA, extra…
	local n=$1 ua=$2; shift 2
	for u in "/article/?nocache=$RANDOM" /article/ /article/; do t "$n ${u%%=*}" "$(code -A "$ua" -H 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8' -H 'Accept-Language: el-GR,el;q=0.9,en;q=0.8' -H 'Accept-Encoding: gzip, deflate' "$@" $H$u)" 200; done
}
bot() { local n=$1 want=$2 ua=$3; for u in "/post-1/?nocache=$RANDOM" /article/; do t "$n ${u%%=*}" "$(code -A "$ua" $H$u)" $want; done; }
SF=(-H 'Sec-Fetch-Mode: navigate' -H 'Sec-Fetch-Dest: document' -H 'Sec-Fetch-Site: none' -H 'Upgrade-Insecure-Requests: 1')
echo "-- a person who reads: 20 pages in 2 minutes, then too many"
wps $s scrapelock unblock --all >/dev/null 2>&1; dc exec -T redis redis-cli -n ${s#s} ping >/dev/null
UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36'
rd() { code -A "$UA" -H 'Accept: text/html' -H 'Accept-Language: el' -H 'Accept-Encoding: gzip' "${SF[@]}" "$@"; }
n=0; for i in $(seq 1 20); do [ "$(rd $H/post-$i/)" = 200 ] && n=$((n+1)); sleep 6; done; t "20 pages in 2 minutes" $n 20
r=''; for i in $(seq 1 80); do r="$r $(rd "$H/post-$((i%22+1))/?nocache=$i")"; done; t "above the limit: 429" "$(echo $r | grep -c 429)" 1; echo "first refusal at page $(echo $r | tr ' ' '\n' | grep -n 429 | head -1 | cut -d: -f1)"
sleep 65; t "one minute later: passes again" "$(rd "$H/article/?nocache=z")" 200
browser "Chrome desktop" 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' "${SF[@]}"
browser "Safari iPhone" 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Mobile/15E148 Safari/604.1' "${SF[@]}"
browser "Chrome Android" 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Mobile Safari/537.36' "${SF[@]}"
bot "facebookexternalhit" 200 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'
bot "WhatsApp" 200 'WhatsApp/2.24.1.0 A'
bot "Viber" 200 'Viber/13.3.1.22'
bot "GPTBot" 403 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)'
bot "SemrushBot" 403 'Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)'
bot "MJ12bot" 403 'Mozilla/5.0 (compatible; MJ12bot/v1.4.8; http://mj12bot.com/)'
bot "AhrefsBot" 403 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)'
bot "empty User-Agent" 403 ''
bot "Googlebot from another address" 403 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
db $s "DELETE FROM wp_options WHERE option_name LIKE '%pncp_ban%'"; wps $s scrapelock unblock --all >/dev/null 2>&1
G='Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'; B='Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)'
echo "-- scrapelock check"
for x in "66.249.66.1|$G" "157.55.39.1|$B" "45.90.10.50|$G"; do echo "${x%%|*}: $(wps $s scrapelock check --ip="${x%%|*}" --ua="${x#*|}" 2>/dev/null | tr '\n' ' ' | cut -c1-330)"; done
echo "-- probes"
for p in /.env /wp-config.php.bak /backup.sql.gz; do c=$(code -A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/141.0.0.0' $H$p); t "$p blocked ($c)" "$([ $c = 403 ] || [ $c = 404 ] && echo yes)" yes; done
sleep 1; wps $s eval 'do_action("shutdown");' >/dev/null 2>&1; visit -o /dev/null "$H/wp-cron.php"; sleep 1; wps $s scrapelock attacks --top=paths 2>/dev/null | head -8
rules_stop
exit $bad
