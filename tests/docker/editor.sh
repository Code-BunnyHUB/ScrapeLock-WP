#!/bin/bash
# 3.18.0: "No copy protection on this page" in the block editor and, on the shop, the classic editor: editor.sh [s2|s4].
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; s=${1:-s2}; mkdir -p "$SL_WORK/shots"; chmod 777 "$SL_WORK/shots"
id=$(wps $s post create --post_type=page --post_status=publish --post_title='Editor test' --post_content='Text.' --porcelain 2>/dev/null | tail -1 | tr -d '\r')
prod=$(wps $s post list --post_type=product --posts_per_page=1 --format=ids 2>/dev/null | tail -1 | tr -d '\r')
docker run --rm --network scrapelock-test_net --ip ${BIP:-45.90.10.51} --ipc host -v "$SL_HERE:/src:ro" -v "$SL_WORK/pw:/pw/node_modules:ro" -v "$SL_WORK/shots:/shots" -e SITE=$s -e POST=$id -e PRODUCT=$prod mcr.microsoft.com/playwright:v1.63.0-noble sh -c 'mkdir /w && cd /w && ln -s /pw/node_modules node_modules && cp /src/editor.mjs . && node editor.mjs'; rc=$?
wps $s post delete $id --force >/dev/null 2>&1; exit $rc
