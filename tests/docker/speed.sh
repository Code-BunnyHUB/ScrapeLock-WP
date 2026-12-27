#!/bin/bash
# Γ7: 50 requests of the same article, uncached: without ScrapeLock, with 3.14.0, with the working tree (three rounds, alternating).
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; build_zip
P='<?php add_action( "shutdown", function () { if ( isset( $_GET["nocache"] ) ) { global $wpdb; file_put_contents( "/sites/speed.log", $wpdb->num_queries . " " . round( ( microtime( true ) - $_SERVER["REQUEST_TIME_FLOAT"] ) * 1000, 2 ) . " " . round( memory_get_peak_usage() / 1048576, 2 ) . "\n", FILE_APPEND ); } }, 9999 );'
printf '%-8s %8s %10s %10s\n' version queries "median ms" "peak MB"
for r in 1 2 3; do for v in none 3.14.0 work; do
	restore s1; dc exec -T php sh -c 'mkdir -p /sites/s1/wp-content/mu-plugins; cat > /sites/s1/wp-content/mu-plugins/speed.php; rm -f /sites/speed.log; touch /sites/speed.log; chmod 666 /sites/speed.log' <<< "$P"
	[ $v = none ] || { wps s1 plugin install /cache/scrapelock.$v.zip --activate >/dev/null 2>&1; wps s1 eval '$s=PNCP_Options::stored(); $s["rate_limit"]=600; $s["precheck"]=1; update_option(PNCP_OPTION,$s); PNCP_Precheck::sync();' >/dev/null 2>&1; }
	dc exec -T visitor sh -c 'for i in $(seq 1 65); do curl -s -o /dev/null -A "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36" -H "Accept: text/html" -H "Accept-Language: el" -H "Accept-Encoding: gzip" -H "Sec-Fetch-Mode: navigate" "http://s1.test/article/?nocache=$i"; done'
	dc exec -T php cat /sites/speed.log | tail -50 | python3 -c "
import sys,statistics as s; r=[list(map(float,l.split())) for l in sys.stdin]; m=lambda i:s.median(x[i] for x in r); print('%-8s %8d %10.1f %10.1f   (%d requests)'%('$v',m(0),m(1),m(2),len(r)))"
done; done
