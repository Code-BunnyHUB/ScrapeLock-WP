# Helpers of the Docker tests (after env.sh).
phpc() { [ "$1" = s4 ] && echo php74 || echo php; }
snapshot() { # files + database of a site
	dc exec -T $(phpc $1) sh -c "rm -rf /sites/.snap-$1 && cp -a /sites/$1 /sites/.snap-$1"
	dc exec -T db mysqldump -uroot -proot --no-tablespaces $1 2>/dev/null > "$SL_WORK/$1.sql"
}
restore() { # back to the snapshot: no ScrapeLock, empty caches and log
	dc exec -T $(phpc $1) sh -c "rm -rf /sites/$1 && cp -a /sites/.snap-$1 /sites/$1; rm -f /sites/$1-debug.log"
	dc exec -T db sh -c "mysql -uroot -proot -e 'DROP DATABASE IF EXISTS $1; CREATE DATABASE $1' && mysql -uroot -proot $1" < "$SL_WORK/$1.sql" 2>/dev/null
	dc exec -T redis redis-cli -n ${1#s} flushdb >/dev/null
	dc exec -T nginx sh -c 'rm -rf /tmp/fcgi/*'
}
build_zip() { # the plugin as it is in the working tree -> $SL_CACHE/scrapelock.work.zip
	(cd "$SL_REPO" && rm -f "$SL_CACHE/scrapelock.work.zip" && t=$(git stash create); git archive --format=zip --prefix=scrapelock/ -o "$SL_CACHE/scrapelock.work.zip" ${t:-HEAD})
}
swap_files() { # new plugin files without WordPress noticing (as an FTP upload or an unzip): swap_files s2 work
	dc exec -T -u www-data $(phpc $1) php -r "\$z=new ZipArchive; \$z->open('/cache/scrapelock.$2.zip'); \$z->extractTo('/sites/$1/wp-content/plugins');"
}
build_old() { # a version that is only on GitHub: build_old 3.14.1 <commit>
	(cd "$SL_REPO" && git archive --format=zip --prefix=scrapelock/ -o "$SL_CACHE/scrapelock.$1.zip" $2)
}
db() { dc exec -T db mysql -uroot -proot -N $1 -e "$2" 2>/dev/null; }
opt() { db $1 "SELECT option_value FROM wp_options WHERE option_name='$2'"; }
fatals() { dc exec -T php sh -c "[ -d /sites/$1 ] && if [ -f /sites/$1-debug.log ]; then grep -c 'PHP Fatal' /sites/$1-debug.log; else echo 0; fi"; }
rules_start() { # a loop in the Nginx container that answers "test" and "reload"
	# WP-CLI is in the PHP container, Nginx in another: the test and reload commands go through a shared folder.
ng 'cat > /tmp/watch.sh; pkill -f watch.sh 2>/dev/null; true' <<'W'
while :; do for c in test reload; do if [ -f /etc/nginx/sl/$c.req ]; then rm /etc/nginx/sl/$c.req; if [ $c = test ]; then nginx -t; else nginx -s reload; fi > /etc/nginx/sl/$c.out 2>&1; echo $? > /etc/nginx/sl/$c.res; fi; done; sleep 0.2; done
W
dc exec -d nginx sh /tmp/watch.sh
dc exec -T php sh -c 'cat > /usr/local/bin/ngx && chmod +x /usr/local/bin/ngx' <<'W'
#!/bin/sh
cd /etc/nginx/sl; rm -f $1.res; touch $1.req; while [ ! -f $1.res ]; do sleep 0.1; done; cat $1.out; exit $(cat $1.res)
W
}
rules_install() { # rules_install s1
	dc exec -T php sh -c "touch /etc/nginx/sl/$1-http.conf /etc/nginx/sl/$1-server.conf"
	dc exec -T php wp --allow-root --path=/sites/$1 scrapelock rules install --nginx-http=/etc/nginx/sl/$1-http.conf --nginx-server=/etc/nginx/sl/$1-server.conf --test-cmd='ngx test' --reload-cmd='ngx reload' --yes 2>&1; sleep 1
}
rules_stop() { ng 'rm -f /etc/nginx/sl/*; nginx -s reload; pkill -f watch.sh' 2>/dev/null; }
ng() { dc exec -T nginx sh -c "$1"; }
