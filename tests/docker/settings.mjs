// Phase 1: every setting on and off, as visitor, subscriber, editor, administrator. ARG=site. Prints what was seen.
import http from 'http';
import fs from 'fs';
const S = process.env.ARG || 's1', HOST = S + '.test', ONLY = process.env.ONLY || '';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
let n = 0; const ip = () => { n++; return `45.${ 100 + ( n >> 16 & 63 ) }.${ n >> 8 & 255 }.${ n & 255 || 1 }`; };
const BH = { 'Accept': 'text/html,application/xhtml+xml', 'Accept-Language': 'en-US,en;q=0.9', 'Accept-Encoding': 'identity', 'Sec-Fetch-Mode': 'navigate', 'Sec-Fetch-Dest': 'document', 'Sec-Fetch-Site': 'none' };
let u = 0;
export const req = ( path, o = {} ) => new Promise( ( ok ) => {
	if ( 'POST' !== o.method && ! o.form && ! o.body && ! /\.(?:xml|json|txt|bak|sql)$/.test( path ) ) path += ( path.includes( '?' ) ? '&' : '?' ) + 'nocache=' + ( ++u ); // Past the page cache of Nginx.
	const h = { ...( o.bare ? {} : BH ), ...( o.ua === '' ? {} : { 'User-Agent': o.ua || UA } ), 'X-Forwarded-For': o.ip || ip(), ...( o.cookie ? { Cookie: o.cookie } : {} ), ...o.h };
	for ( const k in h ) if ( null === h[ k ] ) delete h[ k ];
	const body = o.form ? new URLSearchParams( o.form ).toString() : o.body; if ( o.form ) h[ 'Content-Type' ] = 'application/x-www-form-urlencoded'; if ( body ) h[ 'Content-Length' ] = Buffer.byteLength( body );
	const r = http.request( { host: HOST, port: 80, path, method: o.method || ( body ? 'POST' : 'GET' ), headers: { Host: o.host || HOST, ...h }, timeout: 20000 }, ( x ) => { const c = []; x.on( 'data', ( d ) => c.push( d ) ); x.on( 'end', () => ok( { s: x.statusCode, h: x.headers, b: Buffer.concat( c ).toString() } ) ); } );
	r.on( 'error', ( e ) => ok( { s: 'ERR ' + e.code, h: {}, b: '' } ) ); r.on( 'timeout', () => r.destroy() ); if ( body ) r.write( body ); r.end();
} );
export const ask = async ( d ) => { const r = await req( '/?sl_key=k3142', { form: { sl_t: JSON.stringify( d ) }, ip: '45.90.10.60', h: { 'X-ScrapeLock-CDN': 'aSecretOf20chars1234' } } ); try { return JSON.parse( r.b ).r; } catch ( e ) { return 'HELPER ' + r.s + ' ' + r.b.slice( 0, 200 ); } };
const BASE = { ip_header: 'x_forwarded_for', trusted_proxies: '45.90.10.48/28', login_limit: 0, rate_limit: 0, rate_limit_rest: 0, rate_limit_search: 0, rate_limit_404: 0, rate_limit_sitemap: 0, rate_limit_datacenter: 0, monitor_mode: 0, monitor_until: 0, auto_emergency: 0 };
const cookies = { visitor: '' };
const login = async ( u ) => { const r = await req( '/wp-login.php', { form: { log: u, pwd: u, testcookie: '1' }, cookie: 'wordpress_test_cookie=WP%20Cookie%20check' } ); return ( r.h[ 'set-cookie' ] || [] ).map( ( c ) => c.split( ';' )[ 0 ] ).filter( ( c ) => ! /=(%20|\+| )?$/.test( c ) ).join( '; ' ); };
const st = ( p, o ) => async ( r ) => String( ( await req( p, { ...o, cookie: cookies[ r ] } ) ).s );
const has = ( p, re, o ) => async ( r ) => { const x = await req( p, { ...o, cookie: cookies[ r ] } ); return ( 200 === x.s ? '' : x.s + ' ' ) + ( re.test( x.b ) ? 'yes' : 'no' ); };
const hdr = ( p, k, o ) => async ( r ) => String( ( await req( p, { ...o, cookie: cookies[ r ] } ) ).h[ k ] || '-' ).slice( 0, 60 );
const many = ( p, c, o ) => async ( r ) => { const a = ip(); let k = 0; for ( let i = 0; i < c; i++ ) if ( 429 === ( await req( p.replace( '%', i + 1 ), { ...o, ip: a, cookie: cookies[ r ] } ) ).s ) k++; return `${ k }/${ c } refused`; };
const then = ( first, o1, p ) => async ( r ) => { const a = ip(); const f = await req( first, { ...o1, ip: a, cookie: cookies[ r ] } ); const x = await req( p || '/post-2/', { ip: a, cookie: cookies[ r ] } ); return `${ f.s } then ${ x.s }`; };
const wrong = ( u, a, p = 'wrong' ) => req( '/wp-login.php', { form: { log: u, pwd: p, testcookie: '1' }, ip: a, cookie: 'wordpress_test_cookie=WP%20Cookie%20check' } ), ok_ = ( x ) => /logged_in/.test( String( x.h[ 'set-cookie' ] ) ) ? 'signs in' : 'refused ' + x.s;
const GPT = 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', FAKE = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
// name, on, off, probe
const C = [
	[ 'enabled', { enabled: 1 }, { enabled: 0 }, st( '/post-1/', { ua: GPT } ) ],
	[ 'monitor_mode', { monitor_mode: 1, monitor_until: 0 }, { monitor_mode: 0 }, st( '/post-1/', { ua: GPT } ) ],
	[ 'block_bots', { block_bots: 1 }, { block_bots: 0 }, st( '/post-1/', { ua: GPT } ) ],
	[ 'bot_list', { bot_list: 'XyzCopier' }, { bot_list: 'Other' }, st( '/post-1/', { ua: 'XyzCopier/1.0' } ) ],
	[ 'allow_list', { allow_list: 'FooMonitor', bot_list: 'FooMonitor' }, { allow_list: '', bot_list: 'FooMonitor' }, st( '/post-1/', { ua: 'FooMonitor/1.0' } ) ],
	[ 'block_empty_ua', { block_empty_ua: 1 }, { block_empty_ua: 0 }, st( '/post-1/', { ua: '' } ) ],
	[ 'block_http_libs', { block_http_libs: 1 }, { block_http_libs: 0 }, st( '/post-1/', { ua: 'python-requests/2.32' } ) ],
	[ 'block_fake_crawlers', { block_fake_crawlers: 1 }, { block_fake_crawlers: 0 }, st( '/post-1/', { ua: FAKE } ) ],
	[ 'block_fake_crawlers (real Google IP)', { block_fake_crawlers: 1 }, { block_fake_crawlers: 0 }, st( '/post-1/', { ua: FAKE, ip: '66.249.66.1' } ) ],
	[ 'require_browser_headers', { require_browser_headers: 1 }, { require_browser_headers: 0 }, st( '/post-1/', { h: { 'Accept-Language': null } } ) ],
	[ 'block_headless', { block_headless: 1 }, { block_headless: 0 }, st( '/post-1/', { ua: UA.replace( 'Chrome/', 'HeadlessChrome/' ) } ) ],
	[ 'allow_ai_search', { allow_ai_search: 1 }, { allow_ai_search: 0 }, st( '/post-1/', { ua: 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)', ip: '20.42.10.177' } ) ],
	[ 'verify_ai_bots (false address)', { verify_ai_bots: 1, allow_ai_search: 1 }, { verify_ai_bots: 0, allow_ai_search: 1 }, st( '/post-1/', { ua: 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)' } ) ],
	[ 'block_archivers', { block_archivers: 1 }, { block_archivers: 0 }, st( '/post-1/', { ua: 'Mozilla/5.0 (compatible; archive.org_bot +http://archive.org/details/archive.org_bot)' } ) ],
	[ 'block_seo_crawlers', { block_seo_crawlers: 1 }, { block_seo_crawlers: 0 }, st( '/post-1/', { ua: 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)' } ) ],
	[ 'block_tech_profilers', { block_tech_profilers: 1 }, { block_tech_profilers: 0 }, st( '/post-1/', { ua: 'Mozilla/5.0 (compatible; BuiltWith/1.4; rb.gy/xprgqj)' } ) ],
	[ 'allow_ips', { allow_ips: '45.99.0.0/16' }, { allow_ips: '' }, st( '/post-1/', { ua: GPT, ip: '45.99.1.1' } ) ],
	[ 'block_ips', { block_ips: '45.98.0.0/16' }, { block_ips: '' }, st( '/post-1/', { ip: '45.98.1.1' } ) ],
	[ 'block_referrers', { block_referrers: 'copy-site.example' }, { block_referrers: '' }, st( '/post-1/', { h: { Referer: 'https://www.copy-site.example/x' } } ) ],
	[ 'block_ip_host', { block_ip_host: 1 }, { block_ip_host: 0 }, st( '/post-1/', { host: '45.90.10.20' } ) ],
	[ 'trap_enabled', { trap_enabled: 1 }, { trap_enabled: 0 }, async ( r ) => { const a = ip(), x = await req( '/post-1/', { ip: a, cookie: cookies[ r ] } ); const m = /<a[^>]*href="([^"]+)"[^>]*pncp-hp/.exec( x.b ); if ( ! m ) return 'no link'; const u = m[ 1 ].replace( /&#038;|&amp;/g, '&' ).replace( 'http://' + HOST, '' ); return 'link, ' + await then( u, {} )( r ); } ],
	[ 'probe_ban', { probe_ban: 1 }, { probe_ban: 0 }, then( '/wp-config.php.bak', {} ) ],
	[ 'rate_limit=5', { rate_limit: 5, ban_strikes: 0 }, { rate_limit: 0 }, many( '/post-%/', 10 ) ],
	[ 'rate_limit_search=3', { rate_limit_search: 3, ban_strikes: 0 }, { rate_limit_search: 0 }, many( '/?s=post%', 8 ) ],
	[ 'rate_limit_rest=3', { rate_limit_rest: 3, ban_strikes: 0 }, { rate_limit_rest: 0 }, many( '/wp-json/wp/v2/posts?per_page=%', 8 ) ],
	[ 'rate_limit_404=3', { rate_limit_404: 3, ban_strikes: 0 }, { rate_limit_404: 0 }, many( '/nothing-%/', 8 ) ],
	[ 'rate_limit_sitemap=2', { rate_limit_sitemap: 2, ban_strikes: 0 }, { rate_limit_sitemap: 0 }, many( '/wp-sitemap.xml?x=%', 6 ) ],
	[ 'rate_limit_account=5', { rate_limit_account: 5 }, { rate_limit_account: 0 }, many( '/post-%/', 10 ) ],
	[ 'rate_limit_apionly=3', { rate_limit_apionly: 3, reputation: 1, ban_strikes: 0 }, { rate_limit_apionly: 0, reputation: 1 }, many( '/wp-json/wp/v2/posts?per_page=%', 8 ) ],
	[ 'human_check + rate_limit_unverified=3', { human_check: 1, rate_limit_unverified: 3, rate_limit: 60, ban_strikes: 0 }, { human_check: 0, rate_limit_unverified: 3, rate_limit: 60 }, many( '/post-%/', 8 ) ],
	[ 'ban_strikes=2', { rate_limit: 2, ban_strikes: 2 }, { rate_limit: 2, ban_strikes: 0 }, async ( r ) => { const a = ip(); const o = []; for ( let i = 1; i < 9; i++ ) o.push( ( await req( `/post-${ i }/`, { ip: a, cookie: cookies[ r ] } ) ).s ); return o.join( ' ' ); } ],
	[ 'ipv6_wide', { ipv6_wide: 1, rate_limit: 2, ban_strikes: 0 }, { ipv6_wide: 0, rate_limit: 2, ban_strikes: 0 }, async ( r ) => { n++; let k = 0; for ( let i = 0; i < 14; i++ ) if ( 429 === ( await req( '/post-1/', { ip: `2a02:${ n.toString( 16 ) }:1:${ i.toString( 16 ) }::1`, cookie: cookies[ r ] } ) ).s ) k++; return k + '/14 refused, 14 networks of one /56'; } ],
	[ 'cdn_only', { cdn_only: 1, cdn_secret: 'aSecretOf20chars1234' }, { cdn_only: 0, cdn_secret: 'aSecretOf20chars1234' }, st( '/post-1/' ) ],
	[ 'cdn_only (with the secret)', { cdn_only: 1, cdn_secret: 'aSecretOf20chars1234' }, { cdn_only: 0, cdn_secret: '' }, st( '/post-1/', { h: { 'X-ScrapeLock-CDN': 'aSecretOf20chars1234' } } ) ],
	[ 'trusted_proxies', { trusted_proxies: '45.90.10.48/28', block_ips: '45.98.0.0/16' }, { trusted_proxies: '', block_ips: '45.98.0.0/16' }, st( '/post-1/', { ip: '45.98.1.1' } ) ],
	[ 'trust_any_proxy', { trust_any_proxy: 1, trusted_proxies: '', block_ips: '45.98.0.0/16' }, { trust_any_proxy: 0, trusted_proxies: '', block_ips: '45.98.0.0/16' }, st( '/post-1/', { ip: '45.98.1.1' } ) ],
	[ 'ip_header', { ip_header: 'x_real_ip', block_ips: '45.98.0.0/16' }, { ip_header: 'remote_addr', block_ips: '45.98.0.0/16' }, st( '/post-1/', { h: { 'X-Real-IP': '45.98.1.1' } } ) ],
	[ 'rest_hide_content', { rest_hide_content: 1 }, { rest_hide_content: 0 }, has( '/wp-json/wp/v2/posts?search=Post', /Text of post/ ) ],
	[ 'hide_rest_discovery', { hide_rest_discovery: 1 }, { hide_rest_discovery: 0 }, async ( r ) => { const x = await req( '/wp-json/', { cookie: cookies[ r ] } ), y = await req( '/post-1/', { cookie: cookies[ r ] } ); return `${ x.s } ${ /"routes"/.test( x.b ) ? 'map' : 'no map' }, ${ /api\.w\.org/.test( y.b + y.h.link ) ? 'link' : 'no link' }`; } ],
	[ 'feed_mode=excerpt / full', { feed_mode: 'excerpt' }, { feed_mode: 'full' }, has( '/feed/', /<content:encoded>/ ) ],
	[ 'feed_mode=disabled / full', { feed_mode: 'disabled' }, { feed_mode: 'full' }, st( '/feed/' ) ],
	[ 'feed_source_link', { feed_mode: 'full', feed_source_link: 1 }, { feed_mode: 'full', feed_source_link: 0 }, has( '/feed/', /first appeared on/ ) ],
	[ 'list_excerpts', { list_excerpts: 1 }, { list_excerpts: 0 }, has( '/category/uncategorized/', /nobody copies this sentence/ ) ],
	[ 'private_paths', { private_paths: '/feed/' }, { private_paths: '' }, st( '/feed/' ) ],
	[ 'private_ips', { private_paths: '/feed/', private_ips: '45.97.0.0/16' }, { private_paths: '/feed/', private_ips: '' }, st( '/feed/', { ip: '45.97.1.1' } ) ],
	[ 'robots_ai_block', { robots_ai_block: 1 }, { robots_ai_block: 0 }, has( '/robots.txt', /User-agent: GPTBot/i ) ],
	[ 'content_signal', { content_signal: 1 }, { content_signal: 0 }, has( '/robots.txt', /Content-Signal/i ) ],
	[ 'tdm_reservation', { tdm_reservation: 1 }, { tdm_reservation: 0 }, async ( r ) => { const x = await req( '/post-1/', { cookie: cookies[ r ] } ), y = await req( '/.well-known/tdmrep.json' ); return `header ${ x.h[ 'tdm-reservation' ] || '-' }, meta ${ /tdm-reservation/.test( x.b ) }, file ${ y.s }`; } ],
	[ 'tdm_policy_url', { tdm_policy_url: 'http://s1.test/terms/' }, { tdm_policy_url: '' }, hdr( '/post-1/', 'tdm-policy' ) ],
	[ 'block_framing', { block_framing: 1 }, { block_framing: 0 }, async ( r ) => { const x = await req( '/post-1/', { cookie: cookies[ r ] } ); return `${ x.h[ 'x-frame-options' ] || '-' } / ${ x.h[ 'content-security-policy' ] || '-' }`; } ],
	[ 'block_user_enum', { block_user_enum: 1 }, { block_user_enum: 0 }, async ( r ) => { const x = await req( '/?author=1', { cookie: cookies[ r ] } ), y = await req( '/wp-json/wp/v2/users', { cookie: cookies[ r ] } ), z = await req( '/wp-sitemap-users-1.xml', { cookie: cookies[ r ] } ); return `?author ${ x.s }${ /author\/admin/.test( x.h.location || '' ) ? ' name' : '' }, users ${ y.s }${ /"slug":"admin"/.test( y.b ) ? ' name' : '' }, sitemap ${ z.s }${ /author\/admin/.test( z.b ) ? ' name' : '' }`; } ],
	[ 'block_author_archives', { block_author_archives: 1 }, { block_author_archives: 0 }, st( '/author/admin/' ) ],
	[ 'disable_pingback', { disable_pingback: 1 }, { disable_pingback: 0 }, async ( r ) => { const x = await req( '/xmlrpc.php', { body: '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName><params></params></methodCall>', h: { 'Content-Type': 'text/xml' } } ), y = await req( '/post-1/', { cookie: cookies[ r ] } ); return `xmlrpc ${ x.s } ${ /pingback\.ping/.test( x.b ) ? 'pingback' : 'none' }, header ${ y.h[ 'x-pingback' ] ? 'yes' : 'no' }`; } ],
	[ 'hide_versions', { hide_versions: 1 }, { hide_versions: 0 }, async ( r ) => { const x = await req( '/article/', { cookie: cookies[ r ] } ), f = await req( '/feed/' ); return `generator ${ /name="generator"/.test( x.b ) }, ver= ${ /\?ver=7\.2/.test( x.b ) }, feed ${ /\?v=7\.2/.test( f.b ) }, x-powered-by ${ x.h[ 'x-powered-by' ] || '-' }`; } ],
	[ 'hide_fingerprint', { hide_fingerprint: 1 }, { hide_fingerprint: 0 }, async ( r ) => { const x = await req( '/article/', { cookie: cookies[ r ] } ); return `rsd ${ /EditURI/.test( x.b ) }, emoji ${ /wp-emoji/.test( x.b ) }, api link ${ /api\.w\.org/.test( x.b + x.h.link ) }, shortlink ${ /shortlink/.test( x.b + x.h.link ) }, body class ${ /postid-/.test( x.b ) }`; } ],
	[ 'ai_referrals', { ai_referrals: 1 }, { ai_referrals: 0 }, async ( r ) => { const q = { eval: 'global $wpdb; return (int)$wpdb->get_var("SELECT SUM(hits) FROM {$wpdb->prefix}pncp_airef");' }; const a = await ask( q ); await req( '/post-1/', { cookie: cookies[ r ], h: { Referer: 'https://chatgpt.com/' } } ); await ask( { eval: 'do_action("shutdown"); return 1;' } ); return `+${ ( await ask( q ) ) - a }`; } ],
	[ 'attack_record', { attack_record: 1 }, { attack_record: 0 }, async ( r ) => { const q = { eval: 'global $wpdb; return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pncp_attacks");' }; const a = await ask( q ); await req( '/backup' + ip() + '.sql', { cookie: cookies[ r ] } ); await ask( { eval: 'if(class_exists("PNCP_Defer")&&method_exists("PNCP_Defer","run")){} return 1;' } ); await req( '/wp-cron.php' ); await new Promise( ( z ) => setTimeout( z, 300 ) ); return `rows +${ ( await ask( q ) ) - a }`; } ],
	[ 'traffic + traffic_wp', { traffic: 1, traffic_wp: 1 }, { traffic: 0, traffic_wp: 0 }, async ( r ) => { const q = { eval: 'global $wpdb; $n=0; foreach($wpdb->get_col("SHOW TABLES LIKE \'%pncp_traffic%\'") as $t) $n+=(int)$wpdb->get_var("SELECT COUNT(*) FROM $t"); return $n+count((array)glob(WP_CONTENT_DIR."/uploads/*traffic*"));' }; const a = await ask( q ); await req( '/post-3/?t=' + ip(), { cookie: cookies[ r ] } ); await ask( { eval: 'foreach(array_keys($GLOBALS["wp_filter"]) as $h) if(0===strpos($h,"pncp_traffic")&&wp_next_scheduled($h)) do_action($h); return 1;' } ); return `rows +${ ( await ask( q ) ) - a }`; } ],
	[ 'user_mark', { user_mark: 1 }, { user_mark: 0 }, has( '/article/', /pncpMark|pncp-mark/ ) ],
	[ 'user_mark_guests', { user_mark: 1, user_mark_guests: 1 }, { user_mark: 1, user_mark_guests: 0 }, has( '/article/', /pncpMark|pncp-mark/ ) ],
	[ 'text_trace', { text_trace: 1 }, { text_trace: 0 }, has( '/article/', /[\u200b-\u200d\u2060\ufeff]{4,}|&#82(?:03|04|05);/ ) ],
	[ 'block_headless (header only)', { block_headless: 1, block_bots: 0 }, { block_headless: 0, block_bots: 0 }, st( '/post-1/', { h: { 'Sec-CH-UA': '"HeadlessChrome";v="141"' } } ) ],
	[ 'list_excerpts (blog list)', { list_excerpts: 1 }, { list_excerpts: 0 }, async ( r ) => ask( { eval: 'wp_set_current_user(' + { visitor: 0, subscriber: 'get_user_by("login","subscriber")->ID', editor: 'get_user_by("login","editor")->ID', admin: 1 }[ r ] + '); PNCP_Feed::setup(); global $post; $post=get_page_by_path("article",OBJECT,"post"); setup_postdata($post); ob_start(); the_content(); $c=ob_get_clean(); return (strpos($c,"Read the full article")!==false?"excerpt and link":"full text");' } ) ],
	[ 'login_limit (3 wrong passwords, then the home page)', { login_limit: 1, login_max: 3, login_window: 15, login_ban_minutes: 30 }, { login_limit: 0 }, async () => { const a = ip(); for ( let i = 0; i < 3; i++ ) await wrong( 'admin', a ); return `home ${ ( await req( '/post-3/', { ip: a } ) ).s }, right password ${ ok_( await wrong( 'editor', a, 'editor' ) ) }`; } ],
	[ 'login_user_max=3 (one user name, many addresses)', { login_limit: 1, login_max: 50, login_user_max: 3, login_user_minutes: 15, login_user_email: 0 }, { login_limit: 1, login_max: 50, login_user_max: 0 }, async () => { const s = await ask( { eval: 'return (int)PNCP_Login::settings()["login_user_max"];' } ), u = s ? 'customer' : 'subscriber'; for ( let i = 0; i < 4; i++ ) await wrong( u, ip() ); return `right password from a new address ${ ok_( await wrong( u, ip(), u ) ) }`; } ],
	[ 'login_generic_errors', { login_generic_errors: 1 }, { login_generic_errors: 0 }, async () => { const t = ( b ) => ( ( /id="login_error"[^>]*>([\s\S]*?)<\/div>/.exec( b ) || [] )[ 1 ] || '-' ).replace( /<[^>]+>/g, '' ).trim().slice( 0, 60 ); return `known name "${ t( ( await wrong( 'admin', ip() ) ).b ) }", unknown "${ t( ( await wrong( 'nobodyx', ip() ) ).b ) }"`; } ],
	[ 'login_slug', { login_slug: 'my-door' }, { login_slug: '' }, async () => `wp-login ${ ( await req( '/wp-login.php' ) ).s }, my-door ${ ( await req( '/my-door/' ) ).s }, wp-admin ${ ( await req( '/wp-admin/' ) ).s }` ],
	[ 'rate_limit_coupon=3 (shop)', { rate_limit_coupon: 3 }, { rate_limit_coupon: 0 }, async () => { const a = ip(); let k = 0; for ( let i = 0; i < 7; i++ ) if ( 429 === ( await req( '/?wc-ajax=apply_coupon', { form: { coupon_code: 'x' + i }, ip: a } ) ).s ) k++; return `${ k }/7 refused`; } ],
	[ 'rate_limit_cart=3 (shop)', { rate_limit_cart: 3 }, { rate_limit_cart: 0 }, async () => { const a = ip(); let k = 0; for ( let i = 0; i < 7; i++ ) if ( 429 === ( await req( '/?wc-ajax=add_to_cart', { form: { product_id: 1 }, ip: a } ) ).s ) k++; return `${ k }/7 refused`; } ],
	[ 'early_mode', { early_mode: 1 }, { early_mode: 0 }, async ( r ) => { const x = await req( '/post-1/', { ua: GPT, cookie: cookies[ r ] } ); return `GPTBot ${ x.s }`; } ],
	[ 'countries_block', { countries_block: 'US', geo_db: 0 }, { countries_block: '' }, st( '/post-1/', { h: { 'X-Test-Country': 'US' } } ) ],
	[ 'reputation', { reputation: 1 }, { reputation: 0 }, st( '/post-1/' ) ],
	[ 'challenge (strict, client without browser headers)', { challenge: 1, challenge_level: 'strict' }, { challenge: 0 }, async ( r ) => { const x = await req( '/article/', { cookie: cookies[ r ], bare: 1, ua: 'SomeReader/1.0' } ); return `${ x.s }, article text ${ /quick brown/.test( x.b ) }`; } ],
	[ 'log_retention=1', { log_retention: 1 }, { log_retention: 30 }, async () => ask( { eval: 'global $wpdb; $t=PNCP_Log::table(); $wpdb->query("DELETE FROM $t WHERE path=\'/old\'"); $wpdb->insert($t,array("created"=>gmdate("Y-m-d H:i:s",time()-5*DAY_IN_SECONDS),"ip"=>"45.1.1.1","reason"=>"bot","code"=>403,"hits"=>1,"path"=>"/old","ua"=>"x")); foreach(array("cleanup","purge","prune","daily") as $m) if(is_callable(array("PNCP_Log",$m))) PNCP_Log::$m(); return $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE path=\'/old\'")." row 5 days old left";' } ) ],
	[ 'countries_strict + rate_limit_country=3', { countries_strict: 'CN', rate_limit_country: 3, rate_limit: 60 }, { countries_strict: '', rate_limit_country: 3, rate_limit: 60 }, many( '/post-%/', 8, { h: { 'X-Test-Country': 'CN' } } ) ],
];
await ask( { set: BASE } );
const roles = [ 'visitor', 'subscriber', 'editor', 'admin' ];
for ( const u of roles.slice( 1 ) ) { cookies[ u ] = await login( u ); if ( ! /wordpress_logged_in/.test( cookies[ u ] ) ) console.log( 'LOGIN FAILED ' + u ); }
const out = [];
for ( const [ name, on, off, probe ] of C ) {
	if ( ONLY && ! ONLY.split( ',' ).some( ( o ) => name.startsWith( o ) ) ) continue;
	const got = {};
	for ( const [ w, set ] of [ [ 'on', on ], [ 'off', off ] ] ) { const e = await ask( { set: { ...BASE, ...set } } ); if ( e ) console.log( name, w, e ); for ( const r of roles ) ( got[ r ] ||= {} )[ w ] = await probe( r ); }
	out.push( { name, got } );
	console.log( name + '\n' + roles.map( ( r ) => `   ${ r.padEnd( 11 ) } on: ${ got[ r ].on }  |  off: ${ got[ r ].off }` ).join( '\n' ) );
}
fs.writeFileSync( `/shots/settings-${ S }.json`, JSON.stringify( out, null, 1 ) );
