#!/bin/bash
# Β7: on an https site, the same address is asked from wp-admin, WP-CLI and cron. scheme.sh [work|version]
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; v=${1:-work}; bad=0; "$SL_HERE/install.sh" $v s1 >/dev/null
dc exec -T php sh -c 'mkdir -p /sites/s1/wp-content/mu-plugins; cat > /sites/s1/wp-content/mu-plugins/b7.php; rm -f /sites/b7.log; touch /sites/b7.log; chmod 666 /sites/b7.log' <<'P'
<?php if ( isset( $_SERVER['HTTP_X_TEST_HTTPS'] ) ) { $_SERVER['HTTPS'] = 'on'; }
add_filter( 'pre_http_request', function ( $r, $a, $u ) { if ( preg_match( '#wp-(content|includes|admin|login)|xmlrpc|readme#', $u ) ) { file_put_contents( '/sites/b7.log', ( defined( 'WP_CLI' ) ? 'cli ' : ( wp_doing_cron() ? 'cron ' : ( is_admin() ? 'admin ' : 'front ' ) ) ) . $u . "\n", FILE_APPEND ); } return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 403, 'message' => '' ), 'cookies' => array(), 'filename' => null ); }, 10, 3 );
add_action( 'init', function () { if ( ( defined( 'WP_CLI' ) && getenv( 'B7' ) ) || isset( $_SERVER['HTTP_X_TEST_B7'] ) ) { $m = new ReflectionMethod( 'PNCP_Hardening', 'live' ); $m->setAccessible( true ); $m->getNumberOfParameters() ? $m->invoke( null, true ) : $m->invoke( null ); } }, 999 );
P
wps s1 option update home https://s1.test >/dev/null 2>&1; wps s1 option update siteurl https://s1.test >/dev/null 2>&1
clear_() { db s1 "DELETE FROM wp_options WHERE option_name LIKE '%transient%pncp%'" >/dev/null; }
clear_; dc exec -T -u www-data -e B7=1 php wp --path=/sites/s1 eval 'echo 1;' >/dev/null 2>&1
clear_; visit -o /dev/null -H 'X-Test-B7: 1' 'http://s1.test/wp-cron.php?doing_wp_cron'; sleep 2
clear_; visit -o /dev/null -H 'X-Test-B7: 1' -H 'X-Test-Https: 1' 'http://s1.test/wp-admin/admin-ajax.php?action=x'; sleep 1
for w in cli cron admin; do n=$(dc exec -T php grep -c "^$w https:" /sites/b7.log); h=$(dc exec -T php grep -c "^$w http:" /sites/b7.log); [ "$n" -gt 5 ] && [ "$h" = 0 ] && echo "PASS B7 $w: $n addresses, all https" || { echo "FAIL B7 $w: $n https, $h http"; bad=1; }; done
exit $bad
