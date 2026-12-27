#!/bin/bash
# Makes protect.min.js and protect.min.css from the readable files, with the SHA-1 stamp PNCP_Frontend::asset() checks.
# Needs npm (terser, clean-css; downloaded to a temporary folder).
set -e
cd "$(dirname "$0")/../assets"; T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
npm install --prefix "$T" --silent --no-audit --no-fund terser@5 clean-css-cli@5 >/dev/null
stamp() { printf '/*! src-sha1:%s */\n' "$(tr -d '\r' < "$1" | sha1sum | cut -d' ' -f1)"; }
{ stamp js/protect.js; "$T/node_modules/.bin/terser" js/protect.js --compress passes=2 --mangle --ecma 5 --format max_line_len=1000; echo; } > "$T/js"
{ stamp css/protect.css; "$T/node_modules/.bin/cleancss" -O1 --format 'breakWith:lf;wrapAt:1000' css/protect.css; echo; } > "$T/css"
cat "$T/js" > js/protect.min.js; cat "$T/css" > css/protect.min.css
wc -c js/protect.min.js css/protect.min.css
