#!/bin/bash
# Γ3, Γ4, Γ5 in real browsers. browsers.sh page|shop|admin
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; mkdir -p "$SL_WORK/shots"; chmod 777 "$SL_WORK/shots"
[ -d "$SL_WORK/pw/playwright-core" ] || { mkdir -p "$SL_WORK/pw"; M=$(dirname "$(readlink -f "$(npm root -g)/playwright")"); cp -rL "$M/playwright" "$M/playwright-core" "$SL_WORK/pw/"; }; PW="$SL_WORK/pw" # Playwright 1.63, as the image.
br() { docker run --rm --network scrapelock-test_net --ip ${BIP:-45.90.10.51} --ipc host --tmpfs /work:exec -v "$SL_HERE:/src:ro" -v "$PW:/pw/node_modules:ro" -v "$SL_WORK/shots:/shots" -v "$SL_CACHE/scrapelock.work.zip:/plugin.zip:ro" "${E[@]}" mcr.microsoft.com/playwright:v1.63.0-noble sh -c "cd /work && ln -s /pw/node_modules node_modules && cp /src/*.mjs . && node $1"; }
set_() { wps $1 eval "\$s=PNCP_Options::stored(); foreach(json_decode('$2',true) as \$k=>\$v) \$s[\$k]=\$v; update_option(PNCP_OPTION,\$s);" 2>/dev/null; }
rc=0
case $1 in
page)
	for s in ${2:-s1}; do
	set_ $s '{"rate_limit":600,"trap_enabled":1,"block_selection":1,"copy_mode":"block","block_context_menu":1,"block_shortcuts":1,"print_mode":"block","block_text_drag":1}'; E=(-e MODE=on -e SITE=$s); br browsers.mjs || rc=1
	set_ $s '{"block_selection":0,"copy_mode":"allow","block_context_menu":0,"block_shortcuts":0,"print_mode":"allow","block_text_drag":0}'; E=(-e MODE=off -e SITE=$s); br browsers.mjs || rc=1
	done ;;
shop) # with the server rules, the pre-cache check and the content protection on
	rules_start; rules_install s2 | tail -1
	wps s2 eval 'foreach(array("cart","checkout") as $p) if(!get_page_by_path("classic-$p")) wp_insert_post(array("post_type"=>"page","post_status"=>"publish","post_name"=>"classic-$p","post_title"=>"Classic $p","post_content"=>"<!-- wp:shortcode -->[woocommerce_$p]<!-- /wp:shortcode -->"));' 2>/dev/null
	set_ s2 '{"block_selection":1,"copy_mode":"block","block_context_menu":1,"block_shortcuts":1,"print_mode":"block"}'
	E=(-e X=1); n=$(wps s2 eval 'echo count(wc_get_orders(array("limit"=>-1)));' 2>/dev/null); br shop.mjs || rc=1
	echo "orders in the shop: $n -> $(wps s2 eval 'echo count(wc_get_orders(array("limit"=>-1)));' 2>/dev/null)"; rules_stop ;;
admin) s=${2:-s3}; dc exec -T $(phpc $s) sh -c "mkdir -p /sites/$s/wp-content/mu-plugins && cat > /sites/$s/wp-content/mu-plugins/sl-test.php" < "$SL_HERE/helper.php"; set_ $s '{"rate_limit":2000}'
	E=(-e ARG=$s); br admin.mjs || rc=1; dc exec -T php rm -f /sites/$s/wp-content/mu-plugins/sl-test.php
	echo "ScrapeLock in debug.log:"; dc exec -T php sh -c "grep -h 'plugins/scrapelock' /sites/$s-debug.log 2>/dev/null | sort | uniq -c | sort -rn | head" ;;
*) E=(-e "ARG=$2" -e "ONLY=$ONLY"); br $1.mjs || rc=1 ;;
esac
exit $rc
