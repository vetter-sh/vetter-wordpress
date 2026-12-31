=== Vetter ===
Contributors: hydn
Tags: security, firewall, blocklist, brute force, login
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Blocks logins and form posts from IPs on the free Vetter blocklist: IPs caught attacking real servers. Updated hourly.

== Description ==

[Vetter](https://vetter.sh) is a free IP blocklist built from attacks on real servers, websites and decoys: WordPress login guessing, XML-RPC abuse, vulnerability probes, SSH and mail brute force. Addresses are listed only on direct evidence and expire on their own once the attacks stop.

This plugin downloads the list once an hour and blocks listed IPs before WordPress does any real work.

**What it protects**

* **Logins and forms** (default): the login page (log in, register, lost password), XML-RPC, every login made through other forms (for example shop account pages), and every form submission or API change: any request that is not a plain page view. Comment spam, contact form abuse, fake registrations, card testing at checkout and REST API abuse from listed IPs all stop here.
* **Whole site** (optional): listed IPs cannot load any page.

**How it works**

* Off until you turn it on. Nothing is downloaded before that.
* Downloads only when the list has changed (ETag / Last-Modified), stores it as a compact file in your uploads folder, and checks an IP with a binary search: a fraction of a millisecond, no database queries.
* Fails open: if a download fails, the previous list stays in use; if the list cannot be refreshed for 7 days, blocking pauses and the settings page says why.
* Local and private IPs are never blocked, and you can add your own IPs or ranges to an allow list. The settings page warns you if your own IP is listed.
* Works behind Cloudflare or a reverse proxy. Proxy headers are only trusted when the request really comes from that proxy, so visitors cannot fake their IP.
* Pick the list: all attacks (7 or 30 days), WordPress attacks only, website attacks only, or a custom URL. [Vetter Pro](https://vetter.sh/pro.html) subscribers can paste their private list URL (complete lists, updated every 15 minutes).

**What it does not do**

The plugin does not report anything to Vetter: no visitor data, no statistics, not even your site's URL. Its only contact with Vetter is downloading the list, which, like any download, shows your server's IP address (see External services below). It does not slow down page views in the default mode, and it does not touch your theme.

== External services ==

This plugin connects to **vetter.sh** to download the Vetter IP blocklist.

* **What is sent and when:** once an hour (and when you save the settings or press "Refresh now"), and only after you turn the plugin on, your server makes one HTTPS GET request for the list file you chose, for example `https://vetter.sh/lists/vetter-all-7d.txt`. The request carries a User-Agent of the form `Vetter-WordPress/1.1.0 (+https://vetter.sh)` and, when a list was downloaded before, its ETag and Last-Modified values so unchanged lists are not downloaded again. No information about your site, your users or your visitors is sent. As with any web request, vetter.sh sees your server's IP address.
* **If you choose a custom URL,** the request goes to that URL instead.
* **Service provider:** Vetter, https://vetter.sh. Terms of use: https://vetter.sh/terms.html. Privacy notice: https://vetter.sh/privacy.html.

The list data is free for use on your own systems; resale or republishing is not allowed (see the terms).

== Installation ==

1. Install and activate the plugin.
2. Go to **Settings › Vetter**, check **Enable Vetter** and save. The list downloads straight away.
3. If your site is behind Cloudflare or another proxy, set **Client IP** to match. Check that the status table shows your real IP.

**Emergency off switch:** add `define( 'VETTER_DISABLE', true );` to `wp-config.php`. Nothing is blocked or downloaded while it is set.

== Frequently Asked Questions ==

= Will it lock me out? =

Not if your IP is on the allow list. The settings page shows your IP and warns you if it is listed. Local and private IPs are never blocked. If you are ever locked out, use the emergency off switch above.

= Can I try it without blocking anyone? =

Yes. In **Settings › Vetter**, set **Mode** to **Test mode**. Nothing is blocked, and both the settings page and Dashboard widget show which requests would have been blocked. When you're ready, switch to **Block listed IPs**.

= Does it work with page caching? =

In the default mode it does not need to: logins, form posts and API changes are never served from a page cache. In "Whole site" mode, pages served by a full-page cache (a caching plugin, the web server or a CDN) never reach WordPress, so listed visitors can still see cached pages. To block everything, use the list at the web server or firewall: guides for nginx, Apache, Cloudflare and others are at https://vetter.sh/setup/.

= How big is the list? =

The free lists hold up to 10,000 IPs and ranges, the strongest first. Stored on disk that is about 250 KB.

= An IP is listed by mistake. =

Lists are built from direct evidence and entries expire once the attacks stop. To have an IP removed, email delist@vetter.sh. Meanwhile, add it to the allow list.

= My proxy is on a shared private network. =

By default, X-Forwarded-For and X-Real-IP are trusted from any local or private IP. If other machines you do not control share that network, list your proxy's exact IPs in `wp-config.php`, for example `define( 'VETTER_TRUSTED_PROXIES', '10.0.0.5, 10.0.0.6' );`. Then only those are trusted.

= Where do I see what it blocked? =

Settings › Vetter shows requests refused today, in the last 7 days and in total, and the 50 most recent blocks. Administrators also get a Vetter widget on the Dashboard. If your site is behind a CDN or firewall that already blocks the Vetter list, listed IPs are stopped there first, so the counts can stay at zero.

= What does it store? =

The downloaded list, your settings, daily counts for the last 8 days, a running total, and the time, IP and type of the 50 most recent refused requests, or in test mode the requests that would have been refused (attackers' IPs, kept on your own site for security). All of it stays on your own site; none of it is sent to Vetter or anyone else. The only outside request the plugin makes is the hourly list download described under External services. Uninstalling the plugin deletes all of it.

= Does it report attackers anywhere? =

No. The plugin only downloads the list.

== Screenshots ==

1. Status and recent blocks: how many requests were refused, which IPs, and what they tried. (Example data)
2. Settings: choose which list to use, what to protect, and IPs that are never blocked.
3. The Dashboard widget with the latest blocks. (Example data)

== Changelog ==

= 1.1.0 =
* New: Test mode. Records what would have been blocked without blocking anything, so you can review the results before turning blocking on. Existing sites keep blocking as before.

= 1.0.4 =
* The log of refused requests now has an unguessable file name, like the list file. An existing log is carried over.
* Readme: clearer wording on what is stored and what leaves your site.

= 1.0.3 =
* A list or allow-list line containing a NUL byte is now skipped as invalid instead of causing a PHP error.

= 1.0.2 =
* See it working: requests refused today, in the last 7 days and in total, plus a table of the 50 most recent blocks (time, IP, what it tried, and a link to why it is listed).
* Dashboard widget for administrators.
* The status box is always shown and says plainly when Vetter is off.

= 1.0.1 =
* Proxy headers are only trusted when the request comes from that proxy (Cloudflare ranges, or a local/private IP), so visitors cannot fake their IP.
* The stored list gets an unguessable file name.
* Downloads are capped in size and do not follow redirects.
* Requests are checked earlier (plugins_loaded).
* Refused requests are counted in a small file instead of the database, so a flood of blocked requests adds no database load.
* A site whose cron never runs queues at most one refresh every 5 minutes.
* Local and private addresses are recognised in every IPv6 form.
* Lists are parsed with about half the memory.
* The list folder gets an Apache deny file; uninstall cleans up every site of a multisite network.
* Optional VETTER_TRUSTED_PROXIES constant to trust proxy headers only from exact proxy IPs.

= 1.0.0 =
* First release.
