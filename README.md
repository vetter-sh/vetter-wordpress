# Vetter for WordPress

Refuses logins, form posts and (optionally) all requests from addresses on the free
[Vetter](https://vetter.sh) IP blocklist: attackers seen on real servers, websites and decoys, updated hourly.

- **Logins and forms** (default): the login page on any method (log in, register, lost password),
  XML-RPC, every login through other forms (`authenticate` filter, so shop account pages too), and
  every request whose method is not GET, HEAD or OPTIONS: comments, contact forms, registrations,
  checkout, admin-ajax and REST API changes.
- **Whole site** (optional): every request.

Off until you turn it on. Nothing is sent to Vetter: the plugin only downloads the list.

## Install

- **WordPress.org:** [wordpress.org/plugins/vetter](https://wordpress.org/plugins/vetter/), or search for "Vetter" in *Plugins › Add New*.
- **Zip:** download `vetter.zip` from the [latest release](../../releases/latest), then
  *Plugins › Add New › Upload Plugin*.
- **WP-CLI:** `wp plugin install vetter --activate`

Then open **Settings › Vetter**, click **Turn on blocking**, or try **Test mode** first. The list downloads straight away.

## Settings

| Setting | |
|---|---|
| Turn Vetter on | Off by default. Nothing is downloaded until it is on. |
| List | All attacks 7 days (recommended), all attacks 30 days, WordPress attacks 7 days, website attacks 7 days, or a custom URL. |
| Custom list URL | Your [Vetter Pro](https://vetter.sh/pro.html) list URL, or any https list with one IP or CIDR per line. |
| Mode | Block listed IPs (default) or Test mode, which only records what would have been blocked. |
| Protect | Logins and forms (recommended) or Whole site. |
| Allow list | Never blocked. One IP or CIDR per line, `#` comments. Local and private addresses are never blocked. |
| Client IP | `REMOTE_ADDR` (default), Cloudflare `CF-Connecting-IP`, `X-Forwarded-For` or `X-Real-IP`. Headers are only trusted when the connection comes from the proxy itself: Cloudflare's published ranges for `CF-Connecting-IP`, a local or private address for the other two (for `X-Forwarded-For`, the right-most address that is not your proxy or Cloudflare). Otherwise `REMOTE_ADDR` is used, so visitors cannot fake their address. |

The status box (always shown, and it says so when Vetter is off) shows requests refused today, in the last
7 days and in total, entries loaded, when the list was generated and last checked, the last error, and your
own IP (with a warning if it is listed). Below it, the 50 most recent blocks: time, IP, what it tried, and a
link to why the IP is listed. Administrators also get a Dashboard widget.

## How it works

- Hourly WP-Cron job downloads the list with `If-None-Match` / `If-Modified-Since`, so unchanged lists
  cost one 304. If cron has not run for 2 hours, a refresh is queued (never during a visitor's request).
- The list is stored as sorted, merged binary ranges in `wp-content/uploads/vetter/` under a random, unguessable file name
  (about 250 KB for 10,000 entries). A lookup is a binary search: no database queries.
- Refused requests are logged by appending one short line to a small file (no database write per request,
  capped at 2 MB); the hourly job, the settings page and the dashboard widget fold it into the stored stats
  (daily counts for 8 days, total, 50 most recent).
- Fails open: a failed download keeps the previous list; a list older than 7 days pauses blocking.
- Refused requests get HTTP 403 with a short page explaining how to check the address and ask for delisting.

### Page caching

Logins and form posts are never cached, so the default mode works with any cache. In Whole-site mode,
pages served by a full-page cache (caching plugin, web server, CDN) never reach PHP. To block those too,
use the list at the web server or firewall: [vetter.sh/setup](https://vetter.sh/setup/).

### Shared private networks

X-Forwarded-For and X-Real-IP are trusted from any local or private IP by default. To trust only your
proxy's exact IPs, add to `wp-config.php`:

```php
define( 'VETTER_TRUSTED_PROXIES', '10.0.0.5, 10.0.0.6' );
```

## Emergency off

Add to `wp-config.php`:

```php
define( 'VETTER_DISABLE', true );
```

## Privacy

Once an hour, after you enable it, the plugin makes one HTTPS GET to the list you chose on vetter.sh,
with the User-Agent `Vetter-WordPress/<version> (+https://vetter.sh)`. It sends nothing about your site,
users or visitors. vetter.sh sees your server's IP address, as with any request.
[Terms](https://vetter.sh/terms.html) · [Privacy](https://vetter.sh/privacy.html)

## License

Plugin code: GPL-2.0-or-later. List data: free for use on your own systems, no resale or republishing
([terms](https://vetter.sh/terms.html)).
