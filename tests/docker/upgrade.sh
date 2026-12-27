#!/bin/bash
# Γ1: upgrade.sh <site> <from version> <to: work|3.14.0|…> <way: cli|admin|cron|visitor|half> — one upgrade, checked.
# Prints PASS/FAIL lines; exit 1 on a FAIL.
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"
s=$1 from=$2 to=$3 way=$4; bad=0; id="$s $from>$to $way"
t() { if [ "$2" = "$3" ]; then echo "PASS $id: $1"; else echo "FAIL $id: $1 [got: $2 | want: $3]"; bad=1; fi; }
restore $s
wps $s plugin install /cache/scrapelock.$from.zip --activate >/dev/null 2>&1
wps $s eval '$s=PNCP_Options::stored(); $s["enabled"]=1; $s["precheck"]=1; update_option(PNCP_OPTION,$s); PNCP_Precheck::sync();' >/dev/null 2>&1
visit -o /dev/null http://$s.test/ ; sleep 1
wps $s scrapelock settings export 2>/dev/null > /tmp/$s-before.json
want=$(dc exec -T $(phpc $s) php -r "\$z=new ZipArchive; \$z->open('/cache/scrapelock.$to.zip'); preg_match('/Version:\s+(\S+)/',\$z->getFromName('scrapelock/scrapelock.php'),\$m); echo \$m[1];")
run() { # the first request after the new files are in place
	case $1 in
	cli) wps $s eval 'echo 1;' >/dev/null 2>&1; wps $s eval 'echo 1;' >/dev/null 2>&1 ;;
	admin) dc exec -T visitor sh -c "rm -f /tmp/$s.jar; curl -s -c /tmp/$s.jar -b 'wordpress_test_cookie=WP%20Cookie%20check' -d 'log=admin&pwd=admin&testcookie=1' http://$s.test/wp-login.php -o /dev/null; curl -s -b /tmp/$s.jar -L -o /dev/null -w '%{http_code}' http://$s.test/wp-admin/plugins.php; curl -s -b /tmp/$s.jar -o /dev/null http://$s.test/wp-admin/index.php" ;;
	cron) visit -o /dev/null "http://$s.test/wp-cron.php?doing_wp_cron"; sleep 1; visit -o /dev/null "http://$s.test/wp-cron.php?doing_wp_cron" ;;
	visitor) for i in 1 2; do visit -A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' -H 'Accept: text/html' -H 'Accept-Language: el' -H 'Accept-Encoding: identity' -H 'Sec-Fetch-Mode: navigate' -o /dev/null "http://$s.test/article/?nocache=$RANDOM" & done; wait ;; # two at once: the lock
	esac
}
if [ $way = half ]; then # the state the bug left behind: 3.14.0 crashed in its file step
	crash=3.14.0; [ $from = 3.14.0 ] && crash=3.14.1
	swap_files $s $crash; run cli; echo "INFO $id: after the crash: version $(opt $s pncp_version), lock $(opt $s pncp_upgrade_lock), fatals $(fatals $s)"
	dc exec -T php rm -f /sites/$s-debug.log; sleep 61; swap_files $s $to; way=cli # The dead request's lock lasts 60 seconds.
else
	dc exec -T php rm -f /sites/$s-debug.log; swap_files $s $to
fi
code=$(run $way)
for i in $(seq 1 45); do [ -z "$(opt $s pncp_upgrade_files)" ] && [ "$(opt $s pncp_version)" = "$want" ] && break; sleep 2; visit -o /dev/null http://$s.test/?nocache=$i; done; echo "INFO $id: complete after ~$((i*2-2)) s"
[ $way = admin ] && t "wp-admin answers" "$code" 200
t "no fatal error" "$(fatals $s)" 0
[ "$(fatals $s)" != 0 ] && dc exec -T php sh -c "grep -m2 'PHP Fatal' /sites/$s-debug.log" | cut -c1-230
t "pncp_version" "$(opt $s pncp_version)" "$want"
t "pncp_upgrade_lock is free" "$(opt $s pncp_upgrade_lock)" 0
t "no pending pncp_upgrade_files" "$(opt $s pncp_upgrade_files)" ""
conf=$(wps $s eval 'echo PNCP_Precheck::config_file();' 2>/dev/null | tail -1)
if [ $s = s2 ]; then
	t "pre-cache check knows cart, checkout, account" "$(dc exec -T php php -r '$c=json_decode(file_get_contents($argv[1]),true); $j=json_encode($c,JSON_UNESCAPED_SLASHES); foreach(["/cart","/checkout","/my-account"] as $p) echo (int)(false!==strpos($j,"\"$p\""));' "$conf")" 111
fi
t "pre-cache check in place" "$(wps $s eval 'if(PNCP_Precheck::active()){echo 1;return;} $a=(array)json_decode((string)@file_get_contents(PNCP_Precheck::config_file()),true); $x=array("in_config ".(int)PNCP_Precheck::in_config()); foreach((array)json_decode(PNCP_Precheck::config_json(),true) as $k=>$v) if(!isset($a[$k])||$a[$k]!==$v) $x[]=$k." ".substr(wp_json_encode($a[$k]??null),0,120)." / ".substr(wp_json_encode($v),0,120); echo implode("; ",$x);' 2>/dev/null | tail -1)" 1
wps $s scrapelock settings export 2>/dev/null > /tmp/$s-after.json
t "settings kept" "$(python3 - /tmp/$s-before.json /tmp/$s-after.json <<'P'
import json,sys
a,b=[json.load(open(f)).get('settings',{}) for f in sys.argv[1:3]]
print(','.join(sorted(k for k in a if a[k]!=b.get(k)))or'same')
P
)" same
t "notices of ScrapeLock in debug.log" "$(dc exec -T php sh -c "grep -E 'PHP (Warning|Notice|Deprecated)' /sites/$s-debug.log 2>/dev/null | grep -c 'plugins/scrapelock' || true")" 0
exit $bad
