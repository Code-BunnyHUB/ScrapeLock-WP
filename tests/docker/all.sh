#!/bin/bash
# Every check of a release, in the test sites of this folder: all.sh. About half an hour; ends with one table.
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; cd "$SL_HERE" || exit 1; O="$SL_WORK/all"; mkdir -p "$O"; rc=0
[ "$1" = --setup ] && { ./fetch.sh && dc up -d --build --wait && ./setup.sh || exit 1; }
build_zip; cp "$SL_CACHE/scrapelock.work.zip" "$O/plugin.zip"
run() { local n=$1 e; shift; "$@" > "$O/$n.txt" 2>&1; e=$?; [ $e = 0 ] || rc=1; printf '%-10s exit %d  pass %4d  fail %d\n' "$n" $e "$(grep -c ^PASS "$O/$n.txt")" "$(grep -c ^FAIL "$O/$n.txt")"; grep ^FAIL "$O/$n.txt" | cut -c1-200; }
run upgrades ./matrix.sh
restore s1; run upload ./browsers.sh upload
run nginx ./nginx.sh
# apache.sh needs a WordPress on SQLite (SL_SQLITE_SITE), so only where there is one.
[ -z "$SL_SQLITE_SITE" ] || run apache ./apache.sh "$SL_SQLITE_SITE"
run misc ./misc.sh
run scheme ./scheme.sh
./install.sh work s1 s2 s3 s4
run page ./browsers.sh page
run admin-s1 ./browsers.sh admin s1
run admin-s3 ./browsers.sh admin s3
run shop ./browsers.sh shop
./install.sh work s2; rules_start; rules_install s2 >/dev/null; run visitors ./visitors.sh s2; rules_stop
exit $rc
