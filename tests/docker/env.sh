# Paths of the test sites (source this file). SL_WORK can be any folder outside the repository.
SL_HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; SL_REPO="$(cd "$SL_HERE/../.." && pwd)"
SL_WORK="${SL_WORK:-/tmp/scrapelock-test}"; SL_CACHE="$SL_WORK/cache"; SL_SITES="$SL_WORK/sites"
export SL_HERE SL_REPO SL_WORK SL_CACHE SL_SITES
mkdir -p "$SL_CACHE" "$SL_SITES"
dc() { docker compose -f "$SL_HERE/compose.yml" "$@"; }
wps() { local s=$1 p=php; shift; [ "$s" = s4 ] && p=php74; dc exec -T -u www-data -e HOME=/tmp $p wp --path=/sites/$s "$@"; } # wps s2 option get …
visit() { dc exec -T visitor curl -s "$@"; }
