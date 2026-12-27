#!/bin/bash
# Fresh sites with one ScrapeLock version active: install.sh <version|work> [s1 …]; the pre-cache check on.
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; v=$1; shift; [ "$v" = work ] && build_zip; [ $# = 0 ] && set -- s1 s2 s3 s4
for s in "$@"; do { restore $s; wps $s plugin install /cache/scrapelock.$v.zip --force --activate >/dev/null 2>&1
wps $s eval '$s=PNCP_Options::stored(); $s["enabled"]=1; $s["precheck"]=1; $s["monitor_mode"]=0; $s["monitor_until"]=0; $s["block_seo_crawlers"]=1; update_option(PNCP_OPTION,$s); echo PNCP_Precheck::sync(), " ", PNCP_VERSION, PHP_EOL;' 2>/dev/null | sed "s/^/$s: /"; } & done; wait
