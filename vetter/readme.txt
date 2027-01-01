=== Vetter ===
Contributors: hydn
Tags: security, firewall, blocklist, brute force, login
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Blocks known attackers from your logins, comments, contact forms, and checkout with a free IP blocklist, updated every hour.

== Description ==

[Vetter](https://vetter.sh) is a free blocklist of IPs caught attacking real servers, websites, and decoys. They were guessing WordPress logins, abusing XML-RPC, looking for security holes, or trying to break into SSH and mail accounts. An IP is only listed if we have direct evidence, and it drops off the list after the attacks stop.

This plugin downloads the list and blocks those IPs on your site. You don't need an account or an email address.

**What it protects**

* **Logins:** the login page, registrations, password resets, XML-RPC, and shop account logins.
* **Forms:** comments, contact forms, and any other form on your site, no matter which plugin created it.
* **Checkout:** orders and payment attempts, including card testing.
* **The REST API:** anything that tries to change your site through it.

Listed IPs can still view your pages. If you'd rather keep them out completely, turn on **Whole site** mode. Then they can't open any page that WordPress creates.

**Is it right for your site?**

It's a good fit for shared hosting, where you can't change the server's firewall. If you use Cloudflare or manage your own server, use the list there instead, because listed IPs are stopped before they reach WordPress. There are [setup guides](https://vetter.sh/setup/) for both.

It isn't a full security plugin. It doesn't scan for malware or limit login attempts, and it can't stop an attacker who isn't on the list yet.

**How it works**

* It does nothing until you turn it on.
* **Test mode** shows you what would be blocked, without blocking anyone.
* It checks for a new list every hour, and only downloads it if something changed.
* The list is saved on your own site, so checking a visitor's IP takes a fraction of a millisecond and doesn't use your database.
* If a download fails, it keeps using the last good list. If it can't get a new one for 7 days, it stops blocking and tells you why on the settings page.
* You can allow any IP with one click. It warns you if your own IP is on the Vetter list.
* It warns you on the Dashboard and in Site Health if the list stops updating.
* You can see what it blocked, and why each IP is listed.

You can choose between all attacks (7 or 30 days), WordPress attacks only, or website attacks only. If you have a [Vetter Pro](https://vetter.sh/pro.html) plan, you can paste your private link to use the complete list, and the plugin checks it every 15 minutes.

== External services ==

This plugin connects to **vetter.sh** to download the Vetter IP blocklist.

* **What is sent and when:** nothing until you turn the plugin on. After that, your server requests the list file you chose, for example `https://vetter.sh/lists/vetter-all-7d.txt`, once an hour (every 15 minutes with a Vetter Pro link) and when you save the settings. The request includes the plugin's name and version, `Vetter-WordPress/1.3.0 (+https://vetter.sh)`, and the ETag and Last-Modified values of the list you already have, so it isn't downloaded again if nothing changed. No information about your visitors or your content is sent. As with any web request, vetter.sh sees your server's IP address.
* **If you set up a link to another site before version 1.3.0,** the request goes to that site instead.
* **Service provider:** Vetter, https://vetter.sh. Terms of use: https://vetter.sh/terms.html. Privacy notice: https://vetter.sh/privacy.html.

The list is free to use on your own systems. You can't resell or republish it (see the terms).

== Installation ==

1. Install and activate the plugin.
2. Go to **Settings › Vetter** and click **Turn on blocking**, or try **Test mode** first. The list downloads right away.
3. Look at **Your IP** on the Overview tab. Cloudflare is detected automatically. If it still isn't your real IP, your site is behind another proxy. Change that in Settings, under **Visitor IPs**.

**Emergency off switch:** add `define( 'VETTER_DISABLE', true );` to `wp-config.php`. Nothing is blocked or downloaded while it's there.

== Frequently Asked Questions ==

= Will it lock me out? =

Only if your own IP is on the list. The settings page warns you if it is, and you can allow it with one click. If you ever get locked out, use the emergency off switch above.

= Can I try it without blocking anyone? =

Yes. In **Settings › Vetter**, set **Mode** to **Test mode**. Nothing is blocked, and both the settings page and Dashboard widget show which requests would have been blocked. When you're ready, click **Turn on blocking**.

= Does it work with page caching? =

Yes, in the default mode. Logins and forms aren't served from a page cache. In **Whole site** mode, a listed IP can still see pages that come from a cache (a caching plugin, your host, or a CDN) and plain files such as images, because WordPress never sees those requests. To block everything, use the list in Cloudflare or your server's firewall: https://vetter.sh/setup/.

= How often does it update? =

Every hour for the free lists, and every 15 minutes with a Vetter Pro link. WordPress runs scheduled jobs when someone visits your site, so a very quiet site may update a little later.

= How big is the list? =

The free lists have up to 10,000 IPs and ranges, strongest first. That takes about 250 KB on your site.

= An IP is listed by mistake. What can I do? =

Click **Allow** next to it on the Overview tab, and email delist@vetter.sh to have it removed for everyone. Removal is free.

= My proxy is on a shared private network. =

By default, the plugin trusts X-Forwarded-For and X-Real-IP from any local or private IP. If you share that network with machines you don't control, list your proxy's exact IPs in `wp-config.php`, for example `define( 'VETTER_TRUSTED_PROXIES', '10.0.0.5, 10.0.0.6' );`. Then only those are trusted.

= What does it store? =

Your settings, the list, daily counts for the last 8 days, a running total, and the time, IP and type of the 50 most recent requests it blocked (and the 50 most recent from Test mode). It all stays on your own site. Uninstalling the plugin deletes it.

= Does it report attackers anywhere? =

No. It only downloads the list.

== Screenshots ==

1. Overview: what Vetter blocked over the last 7 days, which IPs, and what they tried. (Example data)
2. Settings: test mode, what to protect, and IPs that are never blocked.
3. The first screen: turn on blocking, or try Test mode first.
4. The Dashboard box with the latest blocks. (Example data)

== Changelog ==

= 1.3.0 =
* Sites behind Cloudflare now work without changing a setting. Before, Vetter could see Cloudflare's IP instead of the visitor's and end up blocking nothing.
* Allow an IP with one click, including your own if it's on the list.
* Blocked logins, comments, and checkouts now show up under their own names. Most were labeled "Form or API change."
* A warning on the Dashboard and in Site Health if the list stops updating.
* Turn on blocking from Test mode with one click. Test results and real blocks are now listed separately.
* Added a one-time reminder after activation, since Vetter doesn't do anything until you turn it on.
* New look for Overview and Settings, so you can see right away whether blocking is on.
* The Vetter Pro list option now only accepts Vetter links. If you already use another link, it keeps working.
* Saving settings is faster. The list is only downloaded again when needed.

= 1.2.0 =
* With a Vetter Pro link, the plugin now checks for a new list every 15 minutes instead of every hour. Free lists are still checked every hour.
* New design for the settings page and Dashboard box, with a 7-day chart and a simple first screen.
* Shows how often the list is checked. The refresh button only appears if a download fails.
* Clearer description, FAQ, and settings.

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
