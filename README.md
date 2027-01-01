# Vetter for WordPress

Keeps known attackers away from your logins, forms, and checkout, using the free
[Vetter](https://vetter.sh) IP blocklist: up to 10,000 IPs caught attacking real servers, websites, and decoys.

- **Logins, forms, and checkout** (default): the login page, registrations, password resets, comments, contact
  forms, checkout, XML-RPC, and REST API changes. Technically, that's `wp-login.php`, every login through the
  `authenticate` filter, and every request that isn't GET, HEAD, or OPTIONS. Listed IPs can still view your pages.
- **Whole site** (optional): every request that reaches WordPress.
- **Test mode**: blocks nothing and shows what would have been blocked.

It does nothing until you turn it on, and it only contacts Vetter to download the list. If you use Cloudflare or
manage your own server, [use the list there instead](https://vetter.sh/setup/).

![Overview tab with the last 7 days and recent blocks (example data)](docs/overview.png)

## Install

- **WordPress.org:** [wordpress.org/plugins/vetter](https://wordpress.org/plugins/vetter/), or search for "Vetter" in *Plugins › Add New*.
- **Zip:** download `vetter.zip` from the [latest release](../../releases/latest), then
  *Plugins › Add New › Upload Plugin*.
- **WP-CLI:** `wp plugin install vetter --activate`

Then open **Settings › Vetter** and click **Turn on blocking**, or try **Test mode** first. The list downloads right away.

## Settings

| Setting | |
|---|---|
| Turn Vetter on | Off by default. Nothing is downloaded until it is on. |
| List | All attacks 7 days (recommended), all attacks 30 days, WordPress attacks 7 days, website attacks 7 days, or your Vetter Pro list. |
| Vetter Pro link | Your [Vetter Pro](https://vetter.sh/pro.html) link, which starts with `https://vetter.sh/`. It's checked when you save it, and the list updates every 15 minutes. |
| Mode | Block listed IPs (default) or Test mode, which only records what would have been blocked. |
| What to protect | Logins, forms, and checkout (recommended) or Whole site. |
| Allow list | Never blocked. One IP or CIDR per line, `#` comments. Local and private addresses are never blocked. |
| Visitor IPs | Automatic (default): `REMOTE_ADDR`, or `CF-Connecting-IP` when the connection comes from Cloudflare. For other proxies, choose `X-Forwarded-For` or `X-Real-IP`. Headers are only trusted when the connection comes from the proxy itself: Cloudflare's published ranges for `CF-Connecting-IP`, a local or private address for the other two (for `X-Forwarded-For`, the right-most address that is not your proxy or Cloudflare). Otherwise `REMOTE_ADDR` is used, so visitors cannot fake their address. |

The **Overview** tab shows blocks over the last 7 days and in total, the 50 most recent blocks (IP, what it tried,
and why it's listed), when the list was last checked, and your own IP, with a warning if it's listed. You can
allow any IP with one click. Administrators also get a Dashboard box. The box and Site Health warn you if the list stops updating.

## How it works

- A WP-Cron job (hourly, or every 15 minutes with a Vetter Pro link) downloads the list with `If-None-Match` / `If-Modified-Since`, so unchanged lists
  cost one 304. If cron is late, a refresh is queued (never during a visitor's request).
- The list is stored as sorted, merged binary ranges in `wp-content/uploads/vetter/` under a random, unguessable file name
  (about 250 KB for 10,000 entries). A lookup is a binary search: no database queries.
- Refused requests are logged by appending one short line to a small file (no database write per request,
  capped at 2 MB); the scheduled job, the settings page and the dashboard widget fold it into the stored stats
  (daily counts for 8 days, total, 50 most recent, kept separately for Test mode).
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
