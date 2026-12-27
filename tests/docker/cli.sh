#!/bin/bash
# Runs WP-CLI commands of the plugin, one per line of stdin: cli.sh <site>
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"; s=${1:-s4}
while IFS= read -r l <&3; do eval "set -- $l"; o=$(wps $s scrapelock "$@" --user=admin 2>&1 </dev/null); c=$?; printf '%-60s exit %s | %s\n' "$l" $c "$(echo "$o" | grep -vE '^\s*$|skip-plugins|To skip' | tail -1 | cut -c1-150)"; done 3<&0
