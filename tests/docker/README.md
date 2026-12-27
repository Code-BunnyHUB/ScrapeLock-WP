# Release checks in real WordPress sites

Four sites in Docker, closed to the internet: s1 plain, s2 WooCommerce, s3 Wordfence + Rank Math + Redis (Greek),
s4 WordPress 6.2 on PHP 7.4. Needs Docker, curl and a global Playwright 1.63.

    export SL_WORK=/path/to/an/empty/folder
    ./all.sh --setup   # first time: downloads, builds the sites, runs everything
    ./all.sh           # again

Each script also runs alone (its first lines say how); most take a version to compare with, e.g. `./misc.sh 3.14.0`.
`speed.sh` measures queries, time and memory. WP Rocket is simulated (no licence).

## Settings, one by one

`./settings.sh s1` turns each setting on and off and asks as visitor, subscriber, editor and administrator (`settings.mjs`;
second argument: only the settings that start with these names). `M=settings-ui ./settings.sh s2` does the same in Chromium for
"On the page". `./cli.sh s4 < commands.txt` runs WP-CLI commands and prints their exit codes. `settings-helper.php` goes into the
test site's mu-plugins only.

`nginx.sh [version] new`: only the 3.18.0 part (headers on cached pages, `rules renew`). `apache.sh <folder>`: the same headers in a
real Apache with mod_php and with PHP-FPM; the folder is a WordPress on SQLite with the plugin active (it is copied).

`off.sh [s1]`: protection off for 1 hour, in a browser, and what a bot gets before, during and after the hour.

`trap.sh [s1] [people|programs]`: the bot trap on https, in three browsers and with 15 crawlers. It needs `$SL_WORK/crawl` with a Python venv `v` (scrapy, beautifulsoup4, requests, lxml), `npm i linkinator instant.page flying-pages`, and `httrack` on the host.
