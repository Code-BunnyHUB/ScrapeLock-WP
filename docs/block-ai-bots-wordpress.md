# How to block AI bots on WordPress

A practical guide to keeping AI training crawlers such as GPTBot, ClaudeBot, CCBot and Bytespider away from a WordPress site, without losing Google, Bing or AI search. It compares four ways, including ones that need no plugin. It is written by CodeBunny, the makers of ScrapeLock, one of the options below.

## Short answer

- **Only want to ask politely?** Add the bots to `robots.txt`. It costs nothing, but bots can ignore it.
- **Already use Cloudflare or another CDN with bot controls?** Turn them on there. It stops requests before they reach your server.
- **Manage your own Nginx or Apache?** Refuse the User-Agents in the server's configuration.
- **Want it handled inside WordPress, with fake Googlebots and per-IP limits too?** Use a plugin that works on the server, such as [ScrapeLock](https://wordpress.org/plugins/scrapelock/) (free, GPL).

These combine well. No method stops every bot: a scraper that uses a real browser and changes IP addresses can only be slowed down.

## Know which bots you are blocking

| Kind | Examples | If you block them |
|---|---|---|
| AI training | GPTBot, ClaudeBot, CCBot, Bytespider | Your text is not collected by these crawlers from now on. What they already have stays with them. |
| AI search and assistants | OAI-SearchBot, ChatGPT-User, PerplexityBot, Claude-SearchBot | Your pages may stop appearing, with links, in AI answers. |
| Search engines | Googlebot, Bingbot | You drop out of search results. Do not block them. |

`Google-Extended` is not a crawler. It is a name you use in `robots.txt` to tell Google not to use your pages for some of its AI products. Blocking it as a User-Agent does nothing.

## 1. robots.txt

```
User-agent: GPTBot
User-agent: ClaudeBot
User-agent: CCBot
User-agent: Bytespider
User-agent: Google-Extended
Disallow: /
```

WordPress makes `robots.txt` itself unless there is a real file in the site's root folder. SEO plugins usually have an editor for it.

This is a request, not a lock. Use it together with one of the methods below.

## 2. At the CDN

If your site is behind a CDN that offers AI bot blocking, it is the cheapest place to stop them, because your server never sees the request. Check that AI search bots are not blocked too, if you want to appear in AI answers. Also make sure nobody can reach your server directly by its IP address, around the CDN.

## 3. In the web server

Nginx, inside `server { }`:

```
if ($http_user_agent ~* "GPTBot|ClaudeBot|CCBot|Bytespider") {
    return 403;
}
```

Apache, in `.htaccess`, above the WordPress block:

```
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteCond %{HTTP_USER_AGENT} "GPTBot|ClaudeBot|CCBot|Bytespider" [NC]
RewriteRule ^ - [F]
</IfModule>
```

This is fast and also covers cached pages. You keep the list up to date yourself, and it only catches bots that give their real name.

## 4. With ScrapeLock

1. In wp-admin, open Plugins → Add New, search for "ScrapeLock", install it and activate it.
2. If the site is behind Cloudflare, Bunny CDN or another proxy, set "Real visitor IP" first (Bots and limits). Otherwise all visitors seem to have the same address.
3. For the first 7 days it runs in **Monitor only**: it logs what it would block and blocks nothing. Look at the Log to see who visits.
4. AI training crawlers are on its list from the start. To keep AI search, turn on "Allow AI search engines and assistants".
5. If you use a page cache, read "Does it work with page cache?" in the plugin's FAQ, because cached pages can be served before WordPress runs.

It also refuses fake Googlebots, by checking the official IP lists and DNS, and limits how many pages one address can read per minute. It runs on your own server, with no account.

## Check that it works

From another computer:

```
curl -I -A "GPTBot/1.2" https://example.com/
curl -I -A "Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/128.0" https://example.com/
```

The first should answer `403`. The second should not. If the first answers `200`, a page cache or CDN may be answering before your rule, or ScrapeLock is still in Monitor only.

## Common questions

**Does blocking AI bots hurt my Google ranking?** Blocking GPTBot, ClaudeBot, CCBot or Bytespider does not touch Googlebot. Blocking Googlebot itself does.

**Can I block training but stay in ChatGPT or Perplexity answers?** Yes. Block the training crawlers and allow the search ones from the table. Whether an assistant then shows your pages is up to that service.

**Does disabling right click stop AI bots?** No. They read the page's HTML and never click.

**What about bots that lie about their name?** A name-based rule misses them. Checks of the official IP addresses catch fake search engines, and limits per address slow down the rest.

More on ScrapeLock's settings: [user guide](user-guide.md).

If you use Claude, the [ScrapeLock skill](https://claude.ai/customize/plugins/id/0db6b67b-bccf-402f-b98e-055c0e4fb9df%40anthropic-plugin-directory?via=directory) helps it set up and check the plugin on your site over WP-CLI.
