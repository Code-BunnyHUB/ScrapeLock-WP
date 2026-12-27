#!/bin/bash
# 3.17.0: protection off for 1 hour, with the pre-cache check on: off.sh [s1]. In a browser, then a bot before, during and after the hour.
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; s=${1:-s1}; rc=0; mkdir -p "$SL_WORK/shots"; chmod 777 "$SL_WORK/shots"
bot() { visit -o /dev/null -w '%{http_code}' -A 'GPTBot/1.2' "http://$s.test/?nocache=$RANDOM"; } # Past the page cache of Nginx: what it holds is answered before PHP.
ok() { if [ "$2" = "$3" ]; then echo "PASS $s $1"; else echo "FAIL $s $1  [$2, expected $3]"; rc=1; fi; }
mail() { dc exec -T $(phpc $s) sh -c "cat /sites/$s/wp-content/off-mail.txt 2>/dev/null | wc -l" | tr -d ' \r'; }
# WP-Cron only when this script runs it; the emails go to a file.
dc exec -T $(phpc $s) sh -c "mkdir -p /sites/$s/wp-content/mu-plugins; rm -f /sites/$s/wp-content/off-mail.txt; cat > /sites/$s/wp-content/mu-plugins/off-lab.php" <<'P'
<?php
add_filter( 'pre_wp_mail', static function ( $x, $m ) { file_put_contents( WP_CONTENT_DIR . '/off-mail.txt', wp_json_encode( array( $m['subject'], $m['message'] ), JSON_UNESCAPED_UNICODE ) . "\n", FILE_APPEND ); return true; }, 10, 2 );
if ( ! defined( 'WP_CLI' ) ) { add_filter( 'pre_http_request', static function ( $x, $a, $u ) { return strpos( $u, 'wp-cron.php' ) ? new WP_Error( 'off-lab' ) : $x; }, 10, 3 ); }
P
wps $s eval '$s=PNCP_Options::stored(); $s["enabled"]=1; $s["block_bots"]=1; update_option(PNCP_OPTION,$s); delete_option("pncp_off");' 2>/dev/null
ok 'before: a bot is refused' "$(bot)" 403
docker run --rm --network scrapelock-test_net --ip ${BIP:-45.90.10.51} --ipc host -v "$SL_HERE:/src:ro" -v "$SL_WORK/pw:/pw/node_modules:ro" -v "$SL_WORK/shots:/shots" -e SITE=$s mcr.microsoft.com/playwright:v1.63.0-noble sh -c 'mkdir /w && cd /w && ln -s /pw/node_modules node_modules && cp /src/off.mjs . && node off.mjs' || rc=1
ok 'off: a bot gets the page' "$(bot)" 200
ok 'one email' "$(mail)" 1
wps $s eval '$o=get_option("pncp_off"); $o["at"]-=3605; $o["until"]-=3605; update_option("pncp_off",$o);' 2>/dev/null
wps $s cron event run --due-now >/dev/null 2>&1; wps $s cron event run pncp_off_tick >/dev/null 2>&1
ok 'after the hour: a bot is refused again' "$(bot)" 403
ok '... by the pre-cache check, which is back' "$(wps $s eval 'echo PNCP_Status_State::precheck(PNCP_Options::stored())["state"];' 2>/dev/null)" on
ok '... and written back, with no email' "$(wps $s eval 'echo get_option(PNCP_OPTION)["enabled"], get_option("pncp_off")["until"]??0;' 2>/dev/null) $(mail)" "10 1"
dc exec -T $(phpc $s) cat /sites/$s/wp-content/off-mail.txt
dc exec -T $(phpc $s) rm -f /sites/$s/wp-content/mu-plugins/off-lab.php /sites/$s/wp-content/off-mail.txt; exit $rc
