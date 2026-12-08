=== Mobilize Pulse ===
Contributors: mobilizecloud
Tags: analytics, privacy, cookieless, statistics, web analytics
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cookieless, privacy-first website analytics from Mobilize Cloud. No cookies, no browser storage, no IP addresses kept.

== Description ==

Mobilize Pulse is website analytics without cookies. This plugin adds the Pulse tracker to your site and connects it to your Mobilize Pulse account.

**A Mobilize Pulse account is required.** Mobilize Pulse is a paid service from Mobilize Cloud: the reports live on the Pulse dashboard (app.mobilizepulse.com), and the plugin sends your site's visits there (see External services below). Without an account the plugin does nothing and sends nothing. Start a 30-day free trial (no card needed) at https://mobilizepulse.com/pricing/.

What makes Pulse different from other analytics plugins:

* No cookies, browser storage or fingerprinting, and no IP addresses kept, by design rather than as a setting.
* AI crawler and assistant visits (ChatGPT, Claude, Perplexity, Gemini and others), which JavaScript analytics never sees, reported from your server.
* Change markers: plugin, theme and WordPress updates and new posts appear on your charts next to the traffic they affect.
* Optional first-party proxy mode with a signed visitor address, so ad blockers don't hide visits and the visitor's address is still never stored.
* Global Privacy Control is honored everywhere: browsers that send it are never counted.

The tracker uses no cookies, localStorage, sessionStorage or any other storage on the visitor's device, and no fingerprinting. Visitor IP addresses and full user agents are never stored: the collector turns them into a daily code that can't be linked across days or across websites, then discards them. Nothing is shared with ad platforms.

Tracked automatically (no settings): pageviews (including single-page apps), engaged time, phone taps, email clicks, file downloads, outbound links (the destination's site and path plus utm_*/ref tags only) and videos (plays, 25/50/75% and completion for YouTube, Vimeo and HTML5 video).

**Pulse menu.** A Pulse item in the left menu opens **Overview**: visitors, visits, pageviews, leads, bounce rate and average visit for the last 7, 30 or 90 days against the period before, a daily chart, and your top pages, sources, channels, countries, devices and goals. **Settings** sits under the same menu.

**Dashboard widgets.** See the last 30 days without leaving WordPress: visitors, visits, pageviews and leads with the change against the 30 days before, a daily traffic chart, the number of people on the site right now, and your top pages and sources. Administrators see them (and Overview) by default; you can show them to editors too. Only totals are shown, never individual visitors.

Optional:

* Goals for Contact Form 7, WPForms, Gravity Forms, Elementor Pro, Ninja Forms, Fluent Forms, Formidable and Forminator submissions ("Form Submit") and WooCommerce orders ("Purchase", with order value and currency only, never customer details).
* Thank-you parameters: pages that open with e.g. `?sent=contact` after a theme form record a Form Submit goal.
* AI crawler and assistant visits (ChatGPT, Claude, Perplexity, Gemini and others), which don't run JavaScript, reported from the server.
* Change markers: plugin, theme and WordPress updates and new posts appear on your Pulse charts.
* Fallback counting (beta) for visitors whose browser blocks the tracker.
* Proxy mode: the tracker and its events go through your own site (first party), which ad blockers don't stop.

Custom goals from your theme: `pulse('Goal Name', { key: 'value' })`.

Visitors who turn on Global Privacy Control in their browser are not counted, by the tracker or by any of the server-side features.

== External services ==

This plugin connects to Mobilize Pulse, a service run by Mobilize Cloud (https://www.mobilizecloud.com/), to provide analytics. It sends data only to the addresses below; nothing is sent until the plugin has a site key.

**Mobilize Pulse collector** (default `https://c.mobilizepulse.com`, or the collector address you set). Used for all analytics.

* Every page view on your site: the visitor's browser loads the tracker script from the collector and sends the page address, page title, referring site, screen width and the events listed above. The visitor's IP address and user agent reach the collector with each request; they are used to make the daily visitor code, approximate location and browser type, then discarded. In proxy mode the browser sends the same data to your site instead, and your server forwards it to the collector together with the visitor's IP address and user agent (signed with your server key).
* AI crawler visits (if on): page address and the crawler's user agent, from your server.
* Change markers (if a server key is set): the kind and title of the change (for example "Updated plugin: Yoast SEO") and, for new posts, the post address.
* Fallback counting (if on): page address, title, referrer, the visitor's IP address, user agent and browser language, from your server, for pages WordPress builds itself.
* Proxy mode (if on): the tracker script is downloaded from the collector by your server and cached for up to 6 hours.
* "Test connection" on the settings page: your site key and server key, to check them. Nothing is recorded.

**Mobilize Pulse dashboard** (`https://app.mobilizepulse.com`). Used in three cases:

* **Connect to Mobilize Pulse**, when an administrator presses it: your site's home address goes to the dashboard, and after you sign in and pick a property your server fetches that property's keys from it (a single-use code, verified with PKCE).
* **Dashboard widgets and Pulse › Overview** (if a server key is set): when someone allowed to see them opens the WordPress dashboard or Pulse › Overview, your server sends your site key, server key and the chosen range (7, 30 or 90 days) to the dashboard and receives the property's totals for that range. Nothing about your visitors or your WordPress users is sent. The answer is cached on your site for 10 minutes.
* **Page numbers** (if on and a server key is set): when someone allowed to see Pulse numbers opens a content list, the block editor or Pulse › Overview, your server sends your site key and server key to the dashboard and receives the last 30 days of pageviews, visitors and visits per page address, plus the pages losing visits. Nothing about your visitors, your content or your WordPress users is sent. The answer is cached on your site for an hour.

Terms of use: https://mobilizepulse.com/terms · Privacy policy: https://mobilizepulse.com/privacy

== Installation ==

1. Install from Plugins → Add New (search "Mobilize Pulse"), or upload the zip under Plugins → Add New → Upload Plugin.
2. Activate the plugin.
3. Pulse → Settings → **Connect to Mobilize Pulse**: sign in, pick the property, and the keys are filled in for you. (Manual setup is under "Advanced / manual setup".)
4. Open the WordPress dashboard: the Mobilize Pulse widgets show your last 30 days. Pulse → Overview has more. Hide either widget from Screen Options, or turn them off under Pulse → Settings → Dashboard widgets.

== Frequently Asked Questions ==

= Who can see the dashboard widgets? =

Administrators, by default. Under Pulse → Settings → Dashboard widgets you can also show them (and Pulse → Overview) to editors, or turn the widgets off. The numbers are totals for the whole site (no individual visitors), and the button to fix the connection only appears for administrators.

= The widget says the keys weren't accepted. =

The property's server key was probably rotated in the Pulse dashboard. Press **Change property** (or **Connect to Mobilize Pulse**) on the settings page to fill in the new key.

= Do I need a cookie banner for Pulse? =

Pulse sets no cookies and stores nothing on the visitor's device, and it doesn't keep IP addresses. Whether your site needs a banner depends on your other tools and the laws that apply to you; ask your counsel.

= How can a visitor opt out? =

By turning on Global Privacy Control (GPC) in their browser: Firefox, Brave, DuckDuckGo and privacy extensions such as Privacy Badger send it. Pulse doesn't count visits from a browser that sends GPC. The Install page in Pulse has suggested wording for your privacy policy.

= Will my own visits be counted? =

Logged-in editors and administrators are not counted by default. To leave out your office or home network for everyone using it, use **Exclude this network** in the property's Settings in the Pulse dashboard.

= What does proxy mode cost my server? =

Each tracker event becomes one small request to WordPress: page views, engaged time, and a short "still here" signal every 30 seconds while someone is actively on the page. On very busy sites, use the Cloudflare Worker setup from the Pulse Install page instead.

== Screenshots ==

1. Pulse › Overview: visitors, visits, pageviews, leads, bounce rate and average visit for 7, 30 or 90 days against the period before, with a daily chart.
2. Top pages, sources, channels, countries, devices and goals on the Overview page.
3. The Traffic and Top pages and sources widgets on the WordPress dashboard.
4. Pulse › Settings: connection status, goals, AI crawler reports, fallback counting and proxy mode.
5. Connect to Mobilize Pulse: sign in and pick the property, and the keys are filled in for you.

== Changelog ==

= 1.1.1 =
* The Pulse menu now sits after the core WordPress menu items instead of near the top.

= 1.0.1 =
* The Pulse menu now sits after the core WordPress menu items instead of near the top (the first WordPress.org release).

= 1.1.0 =
* Page numbers next to your content: a "Views (30 days)" column in the Posts, Pages and other content lists, and a Mobilize Pulse panel in the block editor with the page's pageviews, visitors and visits started there.
* Pulse › Overview lists the pages losing visits against the 30 days before, with a link to edit each one.
* Automatic form goals for Elementor Pro, Ninja Forms, Fluent Forms, Formidable and Forminator (form ids only, never what people typed).
* New setting "Show page numbers next to your content" (on by default; same people as the dashboard widgets).

= 1.0.0 =
* First release on the WordPress.org Plugin Directory. Same features as 0.5.1; no code or settings changes.

= 0.5.1 =
* Prepared for the WordPress.org Plugin Directory: request headers are read one by one and sanitized, plugin names for change markers come from get_plugins(), Connect redirects with wp_safe_redirect(), and deleting the plugin cleans up every site of a multisite network.
* Plugin description and readme say up front that a Mobilize Pulse account is needed.

= 0.5.0 =
* Pulse menu in the left navigation: Overview (7, 30 or 90 days: headline numbers, a daily chart, top pages, sources, channels, countries, devices and goals) and Settings. The old Settings → Mobilize Pulse address takes you to the new page.
* New look: the settings page uses the Mobilize Pulse brand, with a connection card, setup status at a glance, switches for each option and a save bar that stays in view.
* Dashboard widgets: "Traffic" (visitors, visits, pageviews and leads for the last 30 days with the change against the 30 days before, a daily chart you can switch between visitors and pageviews, and how many people are on the site now) and "Top pages and sources". They load after the dashboard, so they never slow it down, and the numbers are cached for 10 minutes.
* New settings: show the widgets (on by default) and who sees them (administrators, or administrators and editors).
* Styles and scripts moved to their own files (no web fonts or third-party files in wp-admin).

= 0.4.0 =
* Proxy mode: the tracker loads from your site (/wp-json/mobilize-pulse/v1/s.js) and its events go to your site (/wp-json/mobilize-pulse/v1/e), which forwards them to Pulse with the visitor's address signed by the server key. Off by default.
* Ready for WordPress.org: GPLv2 or later, translatable strings, scripts printed with WordPress's script functions, an "External services" section in this readme.
* Fallback counting reads request headers the way WordPress expects (unslashed).
* WooCommerce: each order's total is sent as revenue (amount and currency only, no order or customer details), so it shows on the dashboard's Revenue card.

= 0.3.1 =
* Fallback counting respects Global Privacy Control: a visitor whose browser sends Sec-GPC: 1 is never reported from the server (the browser tracker already skipped them), and the report carries a gpc flag that the collector drops.

= 0.3.0 =
* One-click updates from the Pulse dashboard ("Update now", auto-updates), each download checked against its SHA-256.
* Connect to Mobilize Pulse: sign in and pick the property; the site key, server key and collector are filled in (no copying). Disconnect and Change property from the settings page.
* Status row and Test connection button on the settings page.
* The server key field is masked, with a Show button; leaving it empty keeps the saved key.
* The collector address must use https.
* Optional fallback counting for visitors whose browser blocks the tracker (off by default; skipped on page-cached responses and for bots).
* WooCommerce: each order is reported once, with its value and currency (no customer details).
* Change-marker titles are sent as plain text.
* Deleting the plugin removes its settings.

= 0.2.1 =
* The tracker is marked so page optimizers (NitroPack, Rocket Loader, WP Rocket, LiteSpeed, Autoptimize) don't delay or re-host it.
* Collector address defaults to https://c.mobilizepulse.com.
* Thank-you parameters: theme and custom forms that redirect with ?sent=… are recorded as Form Submit goals.

= 0.2.0 =
* Change markers: plugin, theme and WordPress updates and newly published content appear on Pulse charts.
* AI crawler and assistant tracking, reported server-side with the property's server key.

== Upgrade Notice ==

= 1.1.1 =
Moves the Pulse menu below the core WordPress menu items.

= 1.1.0 =
Adds page numbers to the Posts and Pages lists and the editor, pages losing visits on Pulse › Overview, and goals for five more form builders.

= 1.0.0 =
First WordPress.org release. Nothing changes on your site; no settings change.

= 0.5.1 =
Maintenance release: tighter input handling and multisite clean-up on delete. No settings change.

= 0.5.0 =
A Pulse menu with an Overview page, a branded settings page and WordPress dashboard widgets. Settings moved to Pulse → Settings. The widgets need the server key (Connect to Mobilize Pulse fills it in).

= 0.4.0 =
Adds optional proxy mode (first-party tracking), WooCommerce revenue and WordPress.org packaging. No settings change on update.
