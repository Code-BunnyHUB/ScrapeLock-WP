#!/bin/bash
# Γ1: every upgrade (all sites, all ways) to the version in the working tree. The sites run side by side.
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; build_zip; build_old 3.14.1 v3.14.1; build_old 3.14.2 3b1ecf5; build_old 3.14.3 c1b35da; build_old 3.14.4 f6dae6e; build_old 3.15.0 717cca7; build_old 3.16.0 1ed6073; build_old 3.17.0 v3.17.0
one() { local s=$1; shift; for f in 3.13.0 3.14.0 3.14.2 3.14.3 3.14.4 3.15.0 3.16.0 3.17.0; do for w in cli admin cron visitor; do "$SL_HERE/upgrade.sh" $s $f work $w; done; done; }
for s in s1 s2 s3 s4; do { one $s; [ $s = s2 ] && { "$SL_HERE/upgrade.sh" s2 3.13.0 work half; "$SL_HERE/upgrade.sh" s2 3.14.0 work half; }; } > "$SL_WORK/matrix-$s.txt" 2>&1 & done; wait
cat "$SL_WORK"/matrix-s?.txt | grep -v ^PASS; echo "passed $(cat "$SL_WORK"/matrix-s?.txt | grep -c ^PASS), failed $(cat "$SL_WORK"/matrix-s?.txt | grep -c ^FAIL)"
! grep -q ^FAIL "$SL_WORK"/matrix-s?.txt
