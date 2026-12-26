# Commands used by this skill

These are the only `wp scrapelock` commands this skill uses. The plugin has more; those are left to the user.

## Read only

| Command | What it does |
|---|---|
| `status [--format=json]` | What is on and off. |
| `check --ip=<ip> [--ua=<ua>] [--address=</path>] [--browser] [--referer=<url>]` | What ScrapeLock would answer to such a request. Nothing is counted, logged or blocked. Not simulated: the human-check cookie, 404s, private URL tokens, WooCommerce cart/checkout, and the early/pre-cache checks. |
| `log [--limit=N]` | Latest blocked requests. |
| `log --top [--hours=N]` | Totals per reason, top IPs and paths. |
| `blocked` | IPs blocked now. |
| `reputation <ip>` | An IP's score and the events behind it. |
| `attacks [--days=N]` | Where bots and attackers hit the site. |
| `ai-referrals [--days=N]` | Visits sent by AI assistants. |
| `emergency status` | Whether Emergency Mode is on. |
| `settings get <name>` | One setting. |
| `settings set <name> <value> --dry-run` | What a change would do, without making it. |
| `wizard` | Proposals for this site. |

## Changes the site: only after the user's explicit yes

| Command | What it does | How to go back |
|---|---|---|
| `settings set <name> <value>` | Changes one setting from the list below. On/off take 1/0. | `settings undo` |
| `settings undo` | Puts back the previous version of the settings (last 5 are kept). | `settings undo` again: it undoes the undo, it does not go further back |
| `wizard --apply --only=<a,b> --yes` | Applies only the named proposals. Never without `--only`. | `settings undo` |
| `block <ip> [--minutes=1..43200]` | Temporary block (IPv6: its /64). Default 1440 minutes. | `unblock <ip>` |
| `unblock <ip>` | Lifts a temporary block. | `block <ip>` |
| `emergency on [--hours=1..72]` | Stricter limits for a while; ends on its own. | `emergency off` |

## Settings this skill may change

- **Bots:** `block_bots`, `block_fake_crawlers`, `block_empty_ua`, `block_headless`, `block_http_libs`, `allow_ai_search`, `verify_ai_bots`, `robots_ai_block`, `bot_list`, `allow_list`
- **IP lists:** `allow_ips`, `block_ips`
- **Limits:** `rate_limit` (pages per minute per IP), `rate_limit_search`, `rate_limit_rest`, `rate_limit_404`
- **Real visitor IP:** `ip_header`, `trust_cloudflare`, `trust_bunny`, `trusted_proxies`
- **Monitoring:** `monitor_mode` (1 = log only, nothing is blocked)
