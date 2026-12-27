#!/bin/bash
# Builds the test sites (from scratch) without ScrapeLock and stores a snapshot of each: setup.sh [s1 s2 …]
#   s1 plain · s2 WooCommerce shop · s3 full (Wordfence, Rank Math, Redis Cache) in Greek · s4 WordPress 6.2 on PHP 7.4 (= s1)
. "$(dirname "$0")/env.sh"; . "$(dirname "$0")/lib.sh"
site() {
	local s=$1 v=7.2 p=php; [ $s = s4 ] && v=6.2 && p=php74
	dc exec -T $p sh -c "rm -rf /sites/$s && mkdir -p /sites/$s && cd /tmp && rm -rf x$s && php -r '\$z=new ZipArchive; \$z->open(\"/cache/wordpress-$v.zip\"); \$z->extractTo(\"/tmp/x$s\");' && cp -a x$s/wordpress/. /sites/$s/ && rm -rf x$s && chown -R www-data:www-data /sites/$s"
	dc exec -T db mysql -uroot -proot -e "DROP DATABASE IF EXISTS $s; CREATE DATABASE $s" 2>/dev/null
	wps $s config create --dbname=$s --dbuser=root --dbpass=root --dbhost=db --skip-check --extra-php <<P >/dev/null
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', '/sites/$s-debug.log' );
define( 'WP_REDIS_HOST', 'redis' );
define( 'WP_REDIS_PREFIX', '$s:' );
define( 'WP_REDIS_DATABASE', ${s#s} );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_ACCESSIBLE_HOSTS', '*.test' );
P
	wps $s core install --url=http://$s.test --title="Site $s" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email >/dev/null
	wps $s rewrite structure '/%postname%/' >/dev/null
	for r in subscriber editor customer; do [ $r = customer ] && [ $s != s2 ] && continue; [ $r = customer ] || wps $s user create $r $r@example.com --role=$r --user_pass=$r >/dev/null; done
	wps $s post create --post_status=publish --post_title='A long article' --post_name=article --post_content='<!-- wp:paragraph --><p>The quick brown fox jumps over the lazy dog, and nobody copies this sentence. <a href="tel:+302101234567">210 1234567</a> <a href="mailto:info@example.com">info@example.com</a></p><!-- /wp:paragraph --><!-- wp:paragraph --><p class="pncp-allow">This paragraph may be copied.</p><!-- /wp:paragraph --><!-- wp:html --><input id="t-input" value="field text"><textarea id="t-area">area text</textarea><div id="t-edit" contenteditable="true">editable text</div><!-- /wp:html -->' >/dev/null
	for i in $(seq 1 22); do echo "wp_insert_post(array('post_title'=>'Post $i','post_name'=>'post-$i','post_status'=>'publish','post_content'=>'Text of post $i.'));"; done > /tmp/$s.php
	wps $s eval "$(cat /tmp/$s.php)"
	case $s in
	s2)
		wps $s plugin install /cache/woocommerce.11.3.2.zip --activate >/dev/null 2>&1
		wps $s theme install /cache/storefront.zip --activate >/dev/null 2>&1
		wps $s wc tool run install_pages --user=admin >/dev/null 2>&1
		wps $s eval '
			update_option("woocommerce_coming_soon","no"); update_option("woocommerce_onboarding_profile",array("skipped"=>true)); update_option("woocommerce_default_country","GR:I"); update_option("woocommerce_currency","EUR");
			update_option("woocommerce_cod_settings",array("enabled"=>"yes","title"=>"Cash on delivery"));
			foreach(array("cart","checkout","myaccount") as $n){ $id=wc_get_page_id($n); if($id>0) wp_update_post(array("ID"=>$id,"post_status"=>"publish")); }
			foreach(array(array("Vitamin C","vitamin-c","9.90"),array("Sunscreen","sunscreen","19.50")) as $p){ $o=new WC_Product_Simple; $o->set_name($p[0]); $o->set_slug($p[1]); $o->set_regular_price($p[2]); $o->set_status("publish"); $o->save(); }
			$c=new WC_Coupon; $c->set_code("ten"); $c->set_discount_type("percent"); $c->set_amount(10); $c->save();
			$z=new WC_Shipping_Zone(0); $z->add_shipping_method("flat_rate");
			wp_insert_user(array("user_login"=>"customer","user_pass"=>"customer","user_email"=>"customer@example.com","role"=>"customer"));
		' ;;
	s3)
		wps $s plugin install /cache/wordfence.9.2.1.zip /cache/seo-by-rank-math.1.0.285.zip /cache/redis-cache.3.1.2.zip --activate >/dev/null 2>&1
		wps $s redis enable >/dev/null 2>&1
		dc exec -T -u www-data $p php -r "\$z=new ZipArchive; \$z->open('/cache/core-el.zip'); mkdir('/sites/$s/wp-content/languages'); \$z->extractTo('/sites/$s/wp-content/languages');"
		wps $s option add WPLANG el >/dev/null ;;
	esac
	wps $s rewrite flush >/dev/null
	snapshot $s
	echo "$s: WordPress $(wps $s core version), plugins: $(wps $s plugin list --status=active --field=name 2>/dev/null | tr '\n' ' ')"
}
until dc exec -T db mysqladmin -uroot -proot -h127.0.0.1 ping 2>/dev/null | grep -q alive; do sleep 1; done
dc exec -T php chown www-data /sites
[ $# = 0 ] && set -- s1 s2 s3 s4
for s in "$@"; do site $s & done; wait
