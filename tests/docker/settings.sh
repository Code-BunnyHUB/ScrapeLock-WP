#!/bin/bash
# Phase 1: every setting on and off, four roles. settings.sh <site> [names, comma separated]
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; s=${1:-s1}; "$SL_HERE/install.sh" work $s >/dev/null
dc exec -T $(phpc $s) sh -c "mkdir -p /sites/$s/wp-content/mu-plugins && cat > /sites/$s/wp-content/mu-plugins/sl-settings.php" < "$SL_HERE/settings-helper.php"
wps $s eval '$r=array(); foreach(glob("/cache/g-*.json") as $f) foreach(json_decode(file_get_contents($f),true)["prefixes"] as $p) $r[]=reset($p); update_option(PNCP_Ip::LISTS_OPTION."_google",$r); update_option(PNCP_Ip::LISTS_OPTION."_bing",array("157.55.39.0/24")); update_option(PNCP_Ip::LISTS_OPTION."_updated",array("google"=>time(),"bing"=>time()));' 2>/dev/null
BIP=45.90.10.5${s#s} ONLY=$2 "$SL_HERE/browsers.sh" ${M:-settings} $s
