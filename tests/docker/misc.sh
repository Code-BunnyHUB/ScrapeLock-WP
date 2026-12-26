#!/bin/bash
# Β3, Β4, Β8, Γ1 (removal), Γ5 (export/import, Site Health), Γ7 (Plugin Check, php -l). misc.sh [work|version]
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; v=${1:-work}; bad=0; "$SL_HERE/install.sh" $v s1 s2 s4 >/dev/null
t() { if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 [got: $2 | want: $3]"; bad=1; fi; }
UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36'
pg() { visit -A "$UA" -H 'Accept: text/html' -H 'Accept-Language: el' -H 'Accept-Encoding: identity' -H 'Sec-Fetch-Mode: navigate' "$@"; }
mu() { dc exec -T $(phpc $1) sh -c "mkdir -p /sites/$1/wp-content/mu-plugins && cat > /sites/$1/wp-content/mu-plugins/$2"; }
echo "-- B3: WP Rocket's Remove Unused CSS, simulated (no licence): every <style> goes unless its tag holds an excluded value"
mu s1 rocket-sim.php <<'P'
<?php add_action( 'template_redirect', function () { ob_start( function ( $h ) { $keep = (array) apply_filters( 'rocket_rucss_inline_atts_exclusions', array() );
return preg_replace_callback( '#<style([^>]*)>.*?</style>#s', function ( $m ) use ( $keep ) { foreach ( $keep as $k ) { if ( false !== strpos( $m[1], $k ) ) { return $m[0]; } } return ''; }, $h ); } ); }, 0 );
P
wps s1 eval '$s=PNCP_Options::stored(); $s["block_selection"]=1; update_option(PNCP_OPTION,$s);' 2>/dev/null
h=$(pg "http://s1.test/article/?nocache=r"); t "both <style> survive" "$(echo "$h" | grep -oE "id=['\"]pncp-(protect|trap)-inline-css" | sort -u | wc -l)" 2
dc exec -T php rm /sites/s1/wp-content/mu-plugins/rocket-sim.php
echo "-- B4: a plugin loaded after ScrapeLock changes a setting while the plugins load"
dc exec -T -u www-data php sh -c 'cat > /sites/s2/wp-content/plugins/zz-late.php' <<'P'
<?php /* Plugin Name: ZZ late */
if ( get_option( 'zz_go' ) ) { delete_option( 'zz_go' ); $s = get_option( 'pncp_settings' ); $s['rate_limit'] = 61 + (int) $s['rate_limit'] % 2; $s['early_mode'] = 0; $s['private_paths'] = '/feed-x.xml'; $s['message'] = 'm' . time(); update_option( 'pncp_settings', $s ); }
P
wps s2 plugin activate zz-late >/dev/null 2>&1; dc exec -T php rm -f /sites/s2-debug.log
wps s2 option add zz_go 1 >/dev/null; r=$(pg -o /dev/null -w '%{http_code}' "http://s2.test/post-1/?nocache=b4"); t "front end: no fatal" "$r $(fatals s2)" "200 0"
wps s2 option add zz_go 1 >/dev/null 2>&1; wps s2 eval 'echo 1;' >/dev/null 2>&1; wps s2 eval 'echo 1;' >/dev/null 2>&1; t "WP-CLI: no fatal" "$(fatals s2)" 0
t "the pre-cache check has the new setting and stays in place" "$(wps s2 eval 'echo (int)PNCP_Precheck::active();' 2>/dev/null)" 1
[ "$(fatals s2)" = 0 ] || dc exec -T php sh -c "grep -h 'PHP Fatal' /sites/s2-debug.log | cut -c1-260 | sort | uniq -c"
wps s2 plugin deactivate zz-late >/dev/null 2>&1
echo "-- B8: Nginx refuses wp-login.php"
dc exec -T nginx sh -c 'echo "location = /wp-login.php { return 403; }" > /etc/nginx/sl/s2-server.conf; nginx -s reload' 2>/dev/null; sleep 1
wps s2 eval '$s=PNCP_Options::stored(); $s["login_limit"]=0; $s["login_generic_errors"]=0; update_option(PNCP_OPTION,$s); delete_transient("pncp_harden_live"); global $wpdb; $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE \"%transient%pncp_hard%\"");' 2>/dev/null
t "Vulnerable points: login is on" "$(wps s2 eval '$r=PNCP_Hardening::status("login"); echo $r["state"];' 2>/dev/null)" on
dc exec -T nginx sh -c 'rm /etc/nginx/sl/s2-server.conf; nginx -s reload' 2>/dev/null
echo "-- export and import between two sites"
wps s1 eval '$s=PNCP_Options::stored(); $s["cdn_secret"]="SeCret-value-123456"; $s["rate_limit"]=77; $s["block_devtools"]=1; $s["crowdsec_key"]="CrowdKey-123456"; update_option(PNCP_OPTION,$s);' 2>/dev/null
wps s1 scrapelock settings export 2>/dev/null > "$SL_WORK/x.json"; t "no secrets in the export" "$(grep -cE 'SeCret-value|CrowdKey-' "$SL_WORK/x.json")" 0
dc exec -T php sh -c 'cat > /sites/x.json' < "$SL_WORK/x.json"; wps s2 scrapelock settings import /sites/x.json --yes 2>/dev/null | tail -1
t "import: the values arrive" "$(wps s2 eval '$s=PNCP_Options::stored(); echo $s["rate_limit"],$s["block_devtools"];' 2>/dev/null)" 771
echo "-- Site Health"; wps s1 eval 'require_once ABSPATH."wp-admin/includes/admin.php"; foreach(apply_filters("site_status_tests",array("direct"=>array(),"async"=>array()))["direct"] as $k=>$x){ if(is_callable($x["test"])){ $r=call_user_func($x["test"]); if("good"!==$r["status"]) echo "  ",$r["status"],": ",wp_strip_all_tags($r["label"]),"\n"; } }' 2>/dev/null
echo "-- deactivate, then delete"
wps s2 plugin deactivate scrapelock >/dev/null 2>&1
t "no cron events" "$(wps s2 cron event list --fields=hook 2>/dev/null | grep -c pncp)" 0
t "no lines in wp-config.php" "$(dc exec -T php grep -ci scrapelock /sites/s2/wp-config.php)" 0
t "no must-use files" "$(dc exec -T php sh -c 'ls /sites/s2/wp-content/mu-plugins 2>/dev/null | grep -ci "scrapelock\|pncp"')" 0
wps s2 plugin uninstall scrapelock >/dev/null 2>&1; t "no fatal while deleting" "$(fatals s2)" 0
t "no options left" "$(db s2 "SELECT GROUP_CONCAT(option_name) FROM wp_options WHERE option_name LIKE '%pncp%'")" NULL
t "no tables left" "$(db s2 "SHOW TABLES LIKE '%pncp%'" | wc -l)" 0
t "no user data left" "$(db s2 "SELECT COUNT(*) FROM wp_usermeta WHERE meta_key LIKE '%pncp%'")" 0
echo "-- php -l on the lowest and the highest PHP"
for s in s1 s4; do t "php -l, $(dc exec -T $(phpc $s) php -r 'echo PHP_VERSION;')" "$(dc exec -T $(phpc $s) sh -c "find /sites/$s/wp-content/plugins/scrapelock -name '*.php' -print0 | xargs -0 -P4 -n1 php -l 2>&1 | grep -vc '^No syntax'")" 0; done
echo "-- Plugin Check"
wps s1 plugin install /cache/plugin-check.2.2.0.zip --activate >/dev/null 2>&1
wps s1 plugin check scrapelock --format=csv --fields=type,code,line,message 2>/dev/null > "$SL_WORK/plugin-check-$v.txt"; t "Plugin Check: errors" "$(grep -c '^ERROR' "$SL_WORK/plugin-check-$v.txt")" 0; grep -E '^(FILE|ERROR|WARNING)' "$SL_WORK/plugin-check-$v.txt" | head -20
echo "-- debug.log"; for s in s1 s2 s4; do dc exec -T php sh -c "grep -h 'plugins/scrapelock' /sites/$s-debug.log 2>/dev/null | sort | uniq -c | head -5"; done
exit $bad
