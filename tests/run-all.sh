#!/bin/sh
# ScrapeLock — όλες οι δοκιμές. WP_DIR, BASE και WP_CLI: βλ. README.txt
cd "$(dirname "$0")" || exit 1
: "${WP_DIR:?}" "${BASE:?}"
PHP=${PHP:-php}
fail=0
# Βασικές δοκιμές (και σε SQLite). Οι δοκιμές πραγματικής στοίβας (WooCommerce, WPGraphQL, κανόνες server,
# cache, ασφάλεια, φορτίο) τρέχουν με FULL=1 σε WordPress με MariaDB/MySQL, Nginx + PHP-FPM και Apache.
TESTS="t_http t_metadata_paths t_fixes351 t_360 t_watermark t_admin t_precheck t_lockdown t_edge t_private_folders t_cli t_harden_headers t_metadata t_ai_lists t_plugin_bots t_bunny_rules t_site_files t_311_pipeline t_311_lists t_311_status t_311_wizard t_311_texts t_311_ui t_311_integration t_311_compat t_311_i18n t_traffic t_traffic_ops t_traffic_ui t_traffic_sec t_traffic_ms t_3121_loopback t_3122_loopback t_3121_fluent t_3121_wizard t_3121_tester t_3121_ai_search t_3121_traffic t_3121_integration t_3122_previews t_3122_wizard t_3123_rules t_3124_nginx_status t_3125_blur t_3126_stealth t_3126_status t_3126_cli t_3126_verify t_3126_profilers t_3126_wizard t_3126_integration t_3127_stealth_cache t_3127_fastcgi t_3127_traces t_3128_stealth_inner t_3128_stealth_edges t_3128_purge t_3128_bugs_d t_3128_release t_3129_precheck_io t_3129_requests t_3129_breaker t_3129_strace t_3130_owner_files t_3130_owner_data t_3130_root_wpcli t_3130_owner_static t_31211_no_php_writes t_31211_lockdown_files t_31211_signatures t_31212_plugin_file t_31214_lockdown_access t_31214_bunny t_31214_security t_31214_bots t_3142_fixes t_3143_fixes t_3143_lockdown t_3143_stealth_harden t_3143_stealth_harden_ms t_3143_bunny_edge t_3143_attacks_log_traffic t_3143_admin_ui t_3143_reports_hub t_3143_seal_login t_3143_bots_precheck t_3143_core_front t_3144_cleanup t_3150_copy t_3160_trap t_3170_off t_3180_editor t_3180_server t_3180_log"
[ "${FULL:-0}" = "1" ] && TESTS="$TESTS t_woocommerce t_graphql_rest t_security t_cache t_server_rules"
[ "${LOAD:-0}" = "1" ] && TESTS="$TESTS t_load"
# PART=2/4: μόνο το δεύτερο από τέσσερα μέρη (το CI τα τρέχει ταυτόχρονα, καθένα σε δικό του WordPress). Οι πιο αργές
# μοιράζονται πρώτες, ώστε τα μέρη να κρατούν περίπου το ίδιο· μετά όλες οι άλλες, άρα μια νέα δοκιμή μπαίνει μόνη της.
if [ -n "${PART:-}" ]; then
	SLOW="t_31214_bots t_precheck t_311_status t_3129_strace t_3126_verify t_3129_breaker t_3126_cli t_3122_previews t_traffic_ops t_3180_server t_311_compat t_311_pipeline t_3130_owner_files t_3121_loopback t_3180_log t_http"
	all=$(for t in $SLOW $TESTS; do case " $TESTS " in *" $t "*) echo "$t" ;; esac; done | awk '!seen[$0]++')
	TESTS=$(printf '%s\n' "$all" | awk -v i="${PART%/*}" -v n="${PART#*/}" '(NR - 1) % n == i - 1')
	[ -n "$TESTS" ] || { echo "PART=$PART: no tests"; exit 1; }
	echo "part $PART: $(printf '%s\n' "$TESTS" | wc -l | tr -d ' ') of $(printf '%s\n' "$all" | wc -l | tr -d ' ') test files"
fi
[ -z "${LIST:-}" ] || { printf '%s\n' $TESTS; exit 0; }
for t in $TESTS; do
	out=$(WP_DIR="$WP_DIR" BASE="$BASE" WP_CLI="${WP_CLI:-}" NGINX_URL="${NGINX_URL:-$BASE}" APACHE_URL="${APACHE_URL:-}" REDIS_DROPIN="${REDIS_DROPIN:-}" FREEZE_MOUNT="${FREEZE_MOUNT:-}" $PHP "$t.php" 2>&1)
	rc=$?
	f=$(printf '%s\n' "$out" | grep -c -E '^FAIL |Fatal error|^(PHP )?(Warning|Notice|Deprecated):')
	p=$(printf '%s\n' "$out" | grep -c '^PASS ')
	if [ "$p" -eq 0 ] && printf '%s\n' "$out" | grep -q '^SKIP'; then
		echo "skip $t ($(printf '%s\n' "$out" | grep '^SKIP' | head -1))"; continue
	fi
	if [ "$rc" -ne 0 ] || [ "$f" -ne 0 ] || [ "$p" -eq 0 ]; then
		echo "FAIL $t ($p PASS)"; printf '%s\n' "$out" | grep -E '^FAIL |Fatal|Warning|Notice|Deprecated'; fail=1
	else
		echo "ok   $t ($p PASS)"
	fi
done
if [ -n "${WP_CLI:-}" ] && [ -d browser/node_modules ]; then
	(cd browser && WP_CLI="$WP_CLI" BASE="$BASE" POST_PATH="${POST_PATH:-/}" npm test --silent) || fail=1
fi
exit $fail
