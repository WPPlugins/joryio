=== Joryio - Marketing Automation for WooCommerce ===
Contributors: joryio
Tags: marketing automation, woocommerce, abandoned cart, contact form 7, elementor
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.6.51
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress and WooCommerce to Joryio: page tracking, website forms, in-app messages, web push, store sync and abandoned cart recovery.

== Description ==

Joryio connects any WordPress site to the Joryio marketing automation platform (a hosted service - you need a Joryio account). On every site it tracks page views, sends Contact Form 7 and Elementor Pro form submissions to Joryio, and shows Joryio in-app messages and web push. With WooCommerce active it also syncs your products, orders and customers and powers abandoned cart recovery.

Nothing is sent to Joryio until you connect the plugin with your Joryio API key. What is sent, and when, is listed under "External services" below.

= Key Features =

On any WordPress site:

* **Page tracking** - Page views and visitor activity reach Joryio through the tracking script
* **Website forms** - Send Contact Form 7 and Elementor Pro form submissions to Joryio: the contact is created or updated, a "Form Submitted" event is recorded, and each form decides whether it subscribes the contact (a signup form with its subscribe switch on and the consent text it shows, or only when its consent box is ticked)
* **In-app messages and web push** - Show Joryio in-app messages (popups) on your site and let visitors subscribe to browser notifications

With WooCommerce:

* **Abandoned Cart Recovery** - Automatically track and recover abandoned carts with personalized email campaigns
* **Customer Identity Tracking** - Capture customer emails early in the shopping journey
* **Real-time Data Sync** - Products, orders, and customers sync automatically to Joryio
* **Cart Recovery Links** - One-click cart restoration for returning customers
* **UTM Tracking** - Capture marketing attribution data for better campaign analysis
* **Marketing Consent Checkbox** - Collect email (and optionally SMS) opt-ins on checkout and registration, with the evidence recorded on each order

= How It Works =

1. Install the plugin from Plugins > Add New Plugin (search for "Joryio") and activate it
2. In your Joryio dashboard, go to Settings > Integrations > WooCommerce & WordPress and copy the server URL and API key
3. Paste them in the plugin settings (WooCommerce > Joryio on a store, Settings > Joryio on a site without WooCommerce) and click Connect
4. A store syncs automatically; a site without WooCommerce starts sending page tracking, forms, in-app messages and web push

= Abandoned Cart Tracking =

The plugin tracks cart contents in real-time. When a customer adds items to their cart, their session is tracked. If they leave without completing their purchase, Joryio can send automated recovery emails with a personalized link to restore their cart.

= Customer Identity =

The plugin captures customer emails from:
* Checkout form
* Account registration
* Newsletter signup forms
* Any email input field

This allows Joryio to associate cart data with customer profiles for personalized marketing. You can turn off "Recognise visitors by the email they type" in the settings so that only signed-in customers are recognised.

= Your visitors' privacy and consent =

* The plugin contacts Joryio only after you connect it with your API key, and stops when you disconnect.
* The tracking script can be turned off in the settings ("Inject Tracking Script"); in-app messages and web push have their own settings, and web push is off until you turn it on. A visitor is asked by their browser before any push notification is shown.
* The marketing consent checkbox (checkout and registration, off until you turn it on) records what the shopper saw and chose on the order. A box ticked by default counts only after the shopper touches it, and by default the opt-in counts only when the order is placed.
* Website forms subscribe a contact only as each form is set up: a signup form with its subscribe switch on and the consent text it shows (otherwise no subscription), or only when its consent box is ticked.
* You are the controller of your visitors' data. Mention Joryio in your site's privacy policy and, where your visitors' law requires it, ask for cookie consent before the tracking script runs (for example with a cookie consent plugin that holds back scripts until consent is given).

The storefront sets these first-party cookies: `joryio_client_id` (an anonymous visitor id, 1 year), `joryio_session` (the cart session, 30 days), `joryio_email` (an email the visitor typed, kept in their own browser, 30 days), `joryio_utm_*`, `joryio_jr_cid` and `joryio_jr_jid` (the campaign and message ids of a Joryio link they followed, 30 days), `joryio_li` (a random value telling the storefront the sign-in changed, no user data) and `joryio_pending` (a short-lived flag for add-to-cart events).

= Source code =

The plugin ships as readable source, with no build step and nothing minified. The web SDK it loads from sdk.joryio.com is Joryio's hosted JavaScript library for the service (see "External services").

= Requirements =

* WordPress 6.0 or higher
* WooCommerce 5.0 or higher for the store features (cart, orders, products, coupons, checkout consent). Without WooCommerce the plugin still connects your site for website forms, the tracking script, in-app messages and web push
* Contact Form 7, or Elementor Pro, for website forms (optional)
* PHP 7.4 or higher
* A Joryio account

== External services ==

This plugin connects your site to Joryio, a hosted marketing automation service run by Joryio. It is needed for everything the plugin does: the plugin is an interface to your Joryio account. Nothing is sent before you click Connect with your Joryio API key, and nothing is sent after you click Disconnect.

Joryio terms of service: https://www.joryio.com/legal/terms-of-service
Joryio privacy policy: https://www.joryio.com/legal/privacy-policy
Data processing agreement: https://www.joryio.com/legal/dpa - subprocessors: https://www.joryio.com/legal/subprocessors

= 1. Joryio API (your region's server, for example https://api-eu1.joryio.com or https://api-us1.joryio.com) =

The server URL you paste when you connect. Requests go from your site's server, and from your visitors' browsers for the storefront events:

* **When you connect, test or disconnect:** your API key, the site URL and name, the WordPress, WooCommerce and plugin versions, the site's time zone and (on a store) currency. On a store, the plugin creates a WooCommerce REST API key ("Joryio Integration", read/write) and sends it to Joryio, which uses it to read your products, orders, customers and coupons, to register its WooCommerce webhooks and to create the coupon codes your campaigns use. Disconnect deletes that key and the webhooks.
* **When store data changes (WooCommerce):** products (name, price, images, categories, stock), orders (items, totals, payment method and status, the customer's name, email, phone and addresses, the consent the shopper gave (the wording of the box, the page and the shopper's IP address)), customers (email, name, phone, addresses, order history) and carts (contents, the shopper's email when known, the recovery link, and for a guest the anonymous visitor id from the shopper's own cookie).
* **On storefront pages (tracking script, when it is on):** page views, product and category views, add to cart, checkout started, and the anonymous visitor id; an email address the visitor types in a form or at checkout (and the name typed with it at checkout), unless "Recognise visitors by the email they type" is off; for a signed-in customer, a signed proof of their customer id (1.6.42: also exchanged, from the visitor's browser, for a short-lived identity token Joryio signs; the token is kept in that browser tab and sent with the web SDK's requests); (1.6.44) for a visitor who is not signed in and arrives from a link in a Joryio message, the link's token (jr_t, made by Joryio) with the anonymous visitor id, so Joryio can attribute the visit (events only, never a profile change) to the person the message was sent to - sent once from the visitor's browser and never stored on your site.
* **When a website form is submitted (Contact Form 7, Elementor Pro):** the fields you map in the form's Joryio settings, the form's name and page, the consent box when the form has one, (1.6.38) the channels you chose for the form's consent, and (1.6.39) a signup form's consent text. When the form's consent box is ticked, or a signup form has its consent text (1.6.41), also that wording and the submitter's IP address, kept by Joryio as consent evidence. When the person submitting is a logged-in customer (1.6.34), a signed proof of their customer id, made for that one submission, so Joryio can let the form update that customer's own phone number. The settings page and the Elementor editor also read your Joryio lists and attribute names (names and types only, no contact data) for the form setup.
* **When a shopper ticks or unticks the checkout opt-in (with "Record consent immediately"):** the box, its new value, the session's email and the shopper's IP address, kept by Joryio as consent evidence.
* **Server-side page edits (1.6.45, when in-app messages are on):** from your site's server, your site's SDK key and the address of the page being shown (origin and path, no query string) - no visitor data and no cookie - to get the page edits and (1.6.48) the placement slot content that are the same for every visitor. Asked at most once a minute per page, and only when your site has such edits or slots. Never asked with "Don't apply web personalization on the server" ticked (1.6.48).
* **Page cache (1.6.48, when server-side page edits are on):** from your site's server every 15 minutes, your site's SDK key, to ask Joryio's current server content version (a number and the page addresses whose server-side content changed) - no visitor data. Joryio also calls your site's /wp-json/joryio/v1/cache-purge with the same information, signed with your plugin key, and the plugin answers with the names of the page-cache plugins it found and whether it cleared them.
* **AI visits (1.6.51, when "Record AI visits" is on):** from your site's server every 15 minutes, the number of visits by AI assistants per day, assistant, page path (no query string) and product id - no IP address, cookie, User-Agent or other visitor data. Once a day the plugin also asks Joryio for the list of AI assistants' browser names (User-Agent tokens) it counts.
* **With every request:** your plugin settings that Joryio follows or shows on your store's page: the checkout opt-in settings, "Recognise visitors by the email they type", "Track guest carts" and the abandonment time.

= 2. Joryio web SDK (https://sdk.joryio.com) =

When in-app messages (on by default) or web push (off by default) are on, the storefront loads Joryio's JavaScript library from https://sdk.joryio.com/web/1/joryio.min.js in the visitor's browser. It shows the in-app messages you publish in Joryio (with "Allow HTML in-app messages" on, messages built with the HTML editor are shown in a separate frame whose Content Security Policy blocks every script written into them; they can show images, fonts and video loaded over HTTPS, but cannot run code on your pages, fetch data or submit forms themselves) and, with web push on, asks the visitor for permission and registers the browser for push notifications. It sends the anonymous visitor id, the messages shown and clicked, and the browser's push subscription to your Joryio API server. With web push on, the service worker at /joryio-sw.js on your site loads https://sdk.joryio.com/web/1/joryio-sw.js to show the notifications.

Links in the emails and messages Joryio sends (for example cart recovery and coupon links) point back to your site; when you set up click tracking in Joryio they pass through Joryio's tracking domain first. The plugin itself does not contact that domain.

== Installation ==

1. In WordPress, go to Plugins > Add New Plugin, search for "Joryio", click Install Now and then Activate. (Or download the zip from the Joryio dashboard - Settings > Integrations > WooCommerce & WordPress > Download zip - and upload it under Plugins > Add New Plugin > Upload Plugin.)
2. Go to WooCommerce > Joryio in your WordPress admin (Settings > Joryio on a site without WooCommerce)
3. Copy the server URL and API key from your Joryio dashboard (Settings > Integrations > WooCommerce & WordPress)
4. Paste both and click Connect
5. A store syncs automatically with Joryio. Your settings are on the tabs of the same page (Tracking & identity, Store, Consent, In-app & web push, Forms); on a site without WooCommerce, set up your forms on the Forms tab

= Updating =

WordPress updates the plugin like any other plugin from the plugin directory. A copy uploaded from the Joryio dashboard zip is the same plugin in the same folder, so it gets the same updates. Settings and the connection are kept.

== Frequently Asked Questions ==

= Do I need a Joryio account? =

Yes, you need a Joryio account to use this plugin. Sign up at joryio.com.

= Do I need WooCommerce? =

No. Without WooCommerce the plugin connects your site for page tracking, website forms (Contact Form 7, Elementor Pro), in-app messages and web push. The store features (product, order and customer sync, abandoned carts, coupons, the checkout consent checkbox) turn on with WooCommerce. If you add WooCommerce later, disconnect and connect again so Joryio can sync your store.

= What data is synced to Joryio? =

On a WooCommerce store the plugin syncs:
* Products (name, price, images, categories, stock status)
* Orders (items, totals, customer info, shipping/billing addresses)
* Customers (email, name, order history)
* Abandoned carts (cart contents, customer email if known)

= Is customer data secure? =

All data is sent to Joryio over HTTPS. What is sent, and when, is listed under "External services"; how Joryio handles it is in the Joryio privacy policy (https://www.joryio.com/legal/privacy-policy).

= Does the plugin ask my visitors for cookie consent? =

No. The plugin does not show a cookie banner. Where your visitors' law requires consent before tracking, use a cookie consent plugin that holds back scripts until the visitor agrees, or turn off "Inject Tracking Script" in the settings. The marketing consent checkbox at checkout is a separate thing: it records whether a shopper agreed to receive marketing.

= Will this slow down my site? =

No, the plugin is designed to be lightweight. Store data is sent in the background (WP-Cron); a cart change, and the abandoned-cart check, are sent at the end of the visit, after the page is sent on PHP-FPM and LiteSpeed servers.

= How do I run the abandoned-cart check by hand? =

Run `wp cron event run --due-now` (WP-CLI), or request `https://your-store/wp-cron.php` without a `doing_wp_cron` value. A request that carries a `doing_wp_cron` value runs nothing unless the value is exactly WordPress's own current lock. What the check reported is in WooCommerce > Status > Logs, source "joryio".

= How long before a cart is considered abandoned? =

By default, a cart is considered abandoned after 30 minutes of inactivity. You can change it under WooCommerce > Joryio > Store ("Cart Abandonment Time").

= Does it work with a page cache? =

Yes. The tracking script is the same on every page and holds nothing about the visitor (no email, session or user id), so a page cache (Breeze, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Optimizer, Cloudflare) may store it. Who is signed in is asked by the script itself, through a request that is never cached. A page cached before you connected has no Joryio script: the plugin empties the cache of those plugins when you connect, disconnect, change the tracking settings or update the plugin. With any other cache (a host's server cache, Varnish, a CDN), purge it yourself after connecting. Page edits that are the same for every visitor (1.6.45) are part of the cached page; when a campaign is paused or changed, the web SDK puts a cached page back as Joryio now says, until the cache refreshes. If your cache or another plugin clashes with these server-side changes, tick "Don't apply web personalization on the server" (In-app & web push tab, 1.6.48): every edit is then applied in the browser. AI visits (1.6.51) are counted by WordPress itself, so a page the cache serves before WordPress runs is not counted: with a page cache the AI visits report shows fewer visits than there were.

= Can I use this with other marketing plugins? =

Yes, Joryio works alongside other plugins. There are no known conflicts.

== Screenshots ==

1. Connection tab: connection status, Test connection and Disconnect
2. Store tab: cart abandonment time, recovery links and guest carts
3. Consent tab: the marketing consent checkbox

== Changelog ==

= 1.6.51 =
* AI visits: AI assistants (ChatGPT, Claude, Perplexity, Google, Meta AI and others) fetch your pages to answer their users, for search and for training. They run no JavaScript, so the tracking script never sees them - only your server does. The plugin now counts those visits per day (UTC), assistant, page and product (on a product page, the same product id the store sync sends) and sends the counts to Joryio every 15 minutes (WP-Cron) for the AI visits report. Which visitors are AI assistants comes from a list Joryio keeps (asked for once a day; a list built into the plugin is used until then) and is matched on the browser name (User-Agent) only. Nothing else is kept: no IP address, cookie or full User-Agent. A normal visitor's page costs one text check and no database query; the counts wait in a new table (wp_joryio_ai_visits, at most 5,000 day-page-assistant rows - past that a visit is not counted and the log says how many) and are deleted once Joryio has them, or after 7 days if Joryio cannot be reached. Front-end pages only (not the admin, AJAX, cron or the REST API, and not a 404 or a redirect). A page served by a page cache before WordPress runs (WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache, Breeze, a host's cache, Varnish or a CDN) is not counted, so with such a cache the numbers are lower than the real visits. New setting "Record AI visits" (Tracking & identity tab, on by default). Needs the Joryio release that adds the AI visits report; until then the counts wait and are deleted after 7 days. The store plugins (WordPress, Magento, PrestaShop) count the same way

= 1.6.50 =
* Placement Reserved height: a placement with a Reserved height set in Joryio (separate desktop and mobile heights) now keeps that space in the page head as an inline style, so the page does not jump when its content arrives - whether the plugin fills the slot on the server or the browser fills it. The style is the same for every visitor, so a page cache may keep it. When nothing shows in a slot, the Joryio web SDK closes the space. Nothing set = nothing written, as before. With "Don't apply web personalization on the server" ticked nothing is written; the web SDK still reserves the space from the second page on.
* The storefront events now use the property names Joryio stores and the Joryio SDKs send: product_id, variant_id, category_id, category_name, in_stock and stock_status instead of productId, variantId, categoryId, categoryName, inStock and stockStatus (the product page's extra `id` is gone - product_id is the same id). Checkout Started now also names the products in the cart: items (product_id, name, price, quantity, variant_id, sku), product_ids and items_truncated past 50 lines, beside itemCount. Nothing to set up, and nothing changes in Joryio for a store on an older version: Joryio renames the old names and fills Checkout Started's products from the cart it already keeps. The store plugins (WordPress, Magento, PrestaShop) and the Shopify app send the same names

= 1.6.49 =
* Events are no longer lost when Joryio cannot be reached for a while. Until now an order, cart, product, customer, consent change or form submission that could not be sent was tried twice more, five minutes apart, and then dropped. Now it waits in a queue on your site (a new database table, wp_joryio_event_queue) and is sent again after growing pauses - 1, 2, 4, 8, 16 and 32 minutes, then every hour - for up to 7 days. While Joryio is unreachable the whole queue pauses, so your shoppers never wait for it, and when Joryio is back the waiting events arrive in the order they happened for each order, cart and customer. An event Joryio refuses (for example, invalid data) is set aside at once and never holds up the others. If Joryio refuses the API key (the store was disconnected in Joryio, or a new key was generated) nothing is sent and the admin shows a notice; the events are kept, and connecting again sends them. Events that could not be delivered are kept for 30 days. The Connection tab shows how many events are waiting and not delivered, with the last error, and "Retry now" sends them again. Disconnecting sets waiting events aside (Retry now sends them after you reconnect). A healthy store writes nothing to the table. The store plugins (WordPress, Magento, PrestaShop) retry the same way

= 1.6.48 =
* Page cache cleared when Joryio's server-side content changes: when a Web personalization or placement campaign that the plugin writes into your pages is launched, paused, edited or ended (or its schedule starts or ends), Joryio asks the plugin to clear the page cache - only the changed pages when the campaign is on named pages, otherwise the whole cache. Joryio calls the new endpoint /wp-json/joryio/v1/cache-purge about a minute after the change settles, signed with your plugin key (a request that is not signed by Joryio, too old, or not newer than the last one is refused), and the plugin also checks every 15 minutes (WP-Cron) in case a call was missed. Supported: WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Optimizer, Breeze, Cloudflare (with its WordPress plugin) and Batcache, plus the joryio_purge_page_caches action for your own code. The In-app & web push tab shows the page cache found and when Joryio last cleared it, and says so when the cache can't be cleared automatically. No visitor data is sent either way. The store plugins (WordPress, Magento, PrestaShop) behave the same
* Placement slots filled on the server: when a placement slot's content is the same for every visitor - a Placement campaign for everyone, one version (no A/B test, no Control Group), nothing personal in it (no personalization, no cart, last order or personal recommendations; Selection, picked products or a recommendation model's general picks are fine), shown when the page loads - the plugin writes that content into the page's HTML before it is sent, in the slots of your theme (`data-joryio-placement`) and in the slots a Web personalization campaign adds. The visitor sees it with the page, with no flicker, and a page cache keeps it. HTML and drag & drop content and product cards are written on the server (HTML content only with "Allow HTML in-app messages" on, as the browser would); app-style content, A/B tests and anything personal stay in the browser, where the Joryio web SDK fills each slot for each visitor - it keeps the server's content when that visitor's own answer is the same (and counts the impression), and replaces or removes it when not (web SDK 1.4.0-beta.9 or later). It rides on the same request as server-side page edits (at most once a minute per page), and "Don't apply web personalization on the server" turns it off too.
* Web personalization "Show when": a page-edit campaign can now be revealed later in the page view - after a number of seconds on the page, after scrolling part of the page, when the visitor is about to leave (exit intent) or after an event in this visit - instead of when the page loads. Such a campaign is never written into the page's HTML: the Joryio web SDK applies it in the browser at that moment (1.4.0-beta.9 or later; an earlier 1.4.0 beta applies it as the page loads). Joryio never sends one for the server-side step, and the plugin skips such a campaign itself even if one reached it. Campaigns that show when the page loads are written into the HTML as before. The store plugins (WordPress, Magento, PrestaShop) behave the same
* New setting "Don't apply web personalization on the server" (In-app & web push tab, off by default). Use it if a page cache or another plugin clashes with changes made on the server: when ticked, the plugin never asks Joryio for a page's edits, starts no output buffer and sends every page exactly as WordPress made it - the Joryio web SDK applies every page edit in the browser instead, with its usual anti-flicker. Saving it empties the page caches the plugin knows. The store plugins (WordPress, Magento, PrestaShop) have the same setting

= 1.6.47 =
* Web personalization per device: a page edit can now apply to all devices, to mobile only or to desktop only. Only the edits for all devices are written into the page's HTML - the server cannot know a visitor's screen width - so an edit for mobile only or desktop only is always applied by the Joryio web SDK in the browser, on that device (1.4.0-beta.8 or later). The plugin refuses such an edit itself even if one reached it. The store plugins (WordPress, Magento, PrestaShop) behave the same

= 1.6.46 =
* Web personalization "Instead of it": a placement added in place of an element (position replace) is now applied in the page's HTML like the other page edits that are the same for every visitor - the element is hidden (display none, as Hide it does) and the empty placement placeholder written right after it, so the placement takes its place. Like every server-side edit, it is left to the browser where the HTML could be read differently (for example an element inside a paragraph), and the web SDK undoes both parts when Joryio no longer serves the edit. The store plugins (WordPress, Magento, PrestaShop) behave the same
* For developers testing a Joryio SDK beta on a store: an optional wp-config.php constant, JORYIO_SDK_URL, loads another build of the Joryio web SDK - for example define('JORYIO_SDK_URL', 'https://sdk.joryio.com/web/1.4.0-beta.4/joryio.min.js'); - and the web push service worker from the same folder. It is honoured only for an address of the form https://sdk.joryio.com/web/<version>/joryio.min.js; anything else is ignored and the standard SDK is loaded. The Joryio settings page says when it is active. Nothing changes for a site that does not set it

= 1.6.45 =
* Server-side page edits: Joryio page-edit campaigns that are the same for every visitor (audience everyone, one version, no personalization) are now written into the page's HTML before WordPress sends it - no flicker, and a page cache keeps the edited page. A/B tests, control groups and personalized edits stay in the visitor's browser, applied by the web SDK as before. The plugin asks Joryio from your server for the page's edits (at most 1 second; a slow or failed answer sends the page unedited and is not retried for 30 seconds) and keeps each answer for 60 seconds. It edits only the parts it changes - the rest of the page is sent byte for byte as your theme wrote it - and leaves a page alone whenever its HTML could be read differently by a browser. The web SDK never applies those edits a second time, counts each visitor once, and undoes an edit Joryio no longer serves for that visitor (a paused campaign on a page that was cached with it). Needs in-app messages on and the Joryio release that adds this; until then nothing changes

= 1.6.44 =
* Click-link identity: a link in a Joryio message now carries jr_t, a token that attributes the visit to the person the message was sent to (events only, never their profile). On the landing page the tracking script takes it out of the address bar at once (the other link parameters - jr_cid, jr_jid, utm_* - stay) and, for a visitor who is not signed in, sends it with the visitor's anonymous id to Joryio, which attaches this browser's visit to the contact the message was sent to. A signed-in customer is recognised by the signed customer proof as before, and the token is not used. The token is never stored: not in a cookie, the browser's storage or an event, and an order's landing URL is sent to Joryio without it. Needs the Joryio release that adds this; until then the request is refused and nothing changes

= 1.6.43 =
* Website forms: "Send a confirmation email before re-subscribing someone who unsubscribed" is now ON for a new Contact Form 7 form and a new Elementor Joryio action. On: someone who unsubscribed and ticks the consent field again gets a confirmation email and is re-subscribed to Email when they click it (at most one a day); SMS, WhatsApp and Viber are not re-subscribed. Turn it off to re-subscribe someone who unsubscribed themselves at once, with the wording, page, time and IP address recorded. An opt-out made by another contact with the same email or phone always needs the confirmation, and a STOP text, a spam complaint, a hard bounce or a block set by Joryio staff is never lifted
* Existing forms are unchanged: the update writes the value each saved form already behaved with (off, unless you turned it on) into its settings, so only forms added after the update start with the option on. Joryio's own landing-page and in-app forms have the same option, also on by default
* Fix: the one-off Elementor form updates (1.6.41, and the one in this version) now change only the page or template itself, never its saved revisions or autosaves. In 1.6.41 the update could copy the form settings of an older revision or an unpublished autosave over the published page; if a page with a Joryio form looks older after updating to 1.6.41, restore it from its revisions (Elementor's History panel or WordPress's Revisions screen). The updates also skip data that cannot be saved, and run only once at a time

= 1.6.42 =
* Signed-in customers: when the store proves who is signed in (the signed customer proof, as before), Joryio now answers with a short-lived identity token for that browser (15 minutes, signed by Joryio, bound to the visitor's anonymous id). The web SDK sends it with its in-app and push requests, so Joryio knows those requests come from the signed-in customer's own browser - an in-app form they submit counts as theirs, and they can re-subscribe themselves. The token is never written into the page (a page cache could serve it to someone else): it comes only from uncached requests and is kept in the browser tab, and it is dropped at log out or when another customer signs in. When it runs out, the plugin asks the store for a new proof and exchanges it. Guests are unchanged

= 1.6.41 =
* Signup forms now need the consent text to subscribe on any channel, email included - forms without it are listed on the Joryio page. A signup form (no consent checkbox) has a new switch, off by default: "Subscribe visitors when they submit this form (no consent checkbox)" - use it only if the form shows a sentence telling visitors they agree to receive messages. Off: the form saves the contact and records the Form Submitted event but subscribes nobody. On: its channels (or its list) and, right under them, "Consent text shown on this form (required)" - the exact sentence visitors see. With the text, every selected channel, email included, is subscribed and the text recorded as the proof (form text, not a ticked box); without it nobody is subscribed. SMS, WhatsApp and Viber still need a phone field. One rule for every channel, because the text is the proof of what the visitor saw and agreed to
* IMPORTANT for existing signup forms: the update turns the switch on for a signup form that has a consent text, or had "Also subscribe SMS / WhatsApp / Viber without a consent checkbox" on - its channels and text are kept (with that option off, its SMS, WhatsApp and Viber, which never subscribed, are taken out of its channels). A signup form with no consent text - including an email-only one that subscribed on every submission - is switched off and subscribes nobody until you turn it on and add the text. Each such form is named in an admin notice on the Plugins screen and the Joryio page, and each of its submissions is logged. A form whose switch is on but has no text gets a warning in its settings, the notice and a log line
* The "Also subscribe SMS / WhatsApp / Viber without a consent checkbox" option (1.6.39) is gone. A signup form with a list keeps the list
* Forms with a consent checkbox are unchanged: the ticked box is the consent and its label is the wording
* Web SDK: the site's Web push setting is passed to the SDK (webPush), so a visitor's push permission is reported to Joryio only on a site that uses web push
* Web SDK (in-app messages, web push): with the browser's storage blocked, the tracker's visitor id is a shared placeholder and the web SDK made up a new id of its own on every page - one empty profile per page view. It is no longer started when storage is blocked. And when the tracker starts a new visitor id (log out, another customer signs in), the running SDK is first reset (the previous person's user id, attributes, in-app state and push binding are dropped, as before), then restarted with the tracker's new id instead of keeping a random one of its own, so the two stay one visitor
* Readme: the install steps name the dashboard's "Download zip" button and WordPress's "Add New Plugin" screen

= 1.6.40 =
* The plugin's name is now "Joryio - Marketing Automation for WooCommerce" (it was "Joryio"). It runs on any WordPress site as before, with or without WooCommerce. Nothing else changes: the same folder, settings, connection and updates
* Website forms: a consent box's wording is cleaned with WordPress's own wp_strip_all_tags() (WordPress Plugin Check). The text recorded is the same as before

= 1.6.39 =
* Website forms: a signup form (no consent box) can carry the consent line its visitors see - "Consent text shown on this form". It is recorded as the consent wording with every subscription the form makes, marked as form text (consentMethod form_text; a ticked box is checkbox) on the consent record, the subscription history and the Form Submitted event, so the two kinds of proof can always be told apart
* New per-form option, off by default: "Also subscribe SMS / WhatsApp / Viber without a consent checkbox, using the text above as proof". On, with a text entered, a signup form may subscribe the phone channels of a contact who never unsubscribed. A ticked box is the strong proof SMS and WhatsApp marketing require; text-only consent is weaker - Joryio cannot prove the visitor saw the text. Check the wording with your lawyer (in Israel, section 30A of the Communications Law; Meta's WhatsApp opt-in policy)
* Unchanged: a phone is required; a form text never re-subscribes someone who unsubscribed and never lifts a STOP, a complaint, a hard bounce or a staff block; SMS double opt-in still applies; an opt-out made by another contact with the same email or phone is not lifted. Needs a Joryio release from 2026-11-09 or later: an older Joryio refuses a submission that carries the form text, and that submission is not recorded. A form without a text is sent exactly as before

= 1.6.38 =
* Website forms: consent now subscribes the contact on channels too. With a list, the consent covers the list's channels exactly as the list is set up in Joryio (for example Email and SMS), and the form settings say "This list covers: ..." so the two never disagree. With "No list", choose the channels under "Consent subscribes to channels": Email, SMS, WhatsApp, Viber (web push is not offered - browsers ask for it themselves)
* In "Only when a consent field is ticked" mode, ticking the box subscribes those channels; in "This is a signup form - always subscribe" mode, submitting does. SMS, WhatsApp and Viber need a phone field and a ticked consent field with its wording, so a signup form subscribes Email only
* Someone who unsubscribed (from the channel or the list) or whose email or phone is opted out and now ticks the consent field is subscribed again at once by default; the wording, page, time and IP address are recorded and the change is marked as a re-subscribe (channelsResubscribed, listsResubscribed). That proves the submission, not who typed the address; direct re-subscribe is the deliberate default (2026-11-09) and covers the contact's own unsubscribe only - an opt-out recorded by another contact sharing the email or phone is never lifted by a form (Email gets the confirmation email, SMS, WhatsApp and Viber are not subscribed)
* New per-form option, off by default: "Send a confirmation email before re-subscribing someone who unsubscribed". On: Email waits for a click on a confirmation email (at most one a day; channelsPending, reason confirmation_sent) and SMS, WhatsApp and Viber are not re-subscribed (needs_confirmation). A signed-in customer of your store (the form carries the plugin's signed proof) is re-subscribed directly either way
* Never, whatever the option: a signup form (no consent box) re-subscribing anyone, or a form lifting an SMS STOP or other keyword opt-out, a spam complaint, a hard bounce or a block set by Joryio staff
* A list's channels each go through the same checks; a double opt-in list's confirmation email subscribes its Email channel only
* Each channel's subscription history in Joryio shows the proof (wording, page, time, IP address), and the Form Submitted event carries channelsSubscribed, channelsPending, channelsPendingReason, channelsResubscribed and listsResubscribed. Needs a Joryio release from 2026-11-09 or later: an older Joryio refuses a submission that carries channels, and that submission is not recorded. A form with no channels chosen is sent exactly as before

= 1.6.37 =
* Website forms: pick instead of typing. Contact Form 7's attribute box and Elementor's new "Custom attributes" rows list your Joryio attributes with their type (names and types only, read from Joryio and kept for ten minutes); you can still type a new name. "Refresh lists and attributes from Joryio" (Contact Form 7) and "Refresh attributes from Joryio" (Elementor) read them again. When Joryio cannot be reached, the box is a plain text box, as before
* Elementor: each field box (Email, Phone, First name, Last name, Consent field ID, and each custom attribute's Form field) lists this form's own fields by label and type and stores the field's ID; you can still type an ID. A form saved earlier keeps its field IDs exactly as they are
* "Suggest from this form" (Elementor) and "Suggest from the field types and names" (Contact Form 7) fill the empty boxes from the field types and labels (an email field as Email, a phone field as Phone, First name / Last name labels in English and Hebrew). Nothing is saved until you click Update or Save form settings
* Elementor: custom attributes are now rows (Joryio attribute + Form field). Lines saved before 1.6.37 keep working and are shown under "Custom attributes (saved as lines)" until you empty that box
* Contact Form 7: the mapping table shows each field's type and placeholder next to its name
* Elementor: the Joryio action's field IDs and attribute rows are cleaned when the page is saved (an ID keeps only letters, digits, _ and -; an attribute name follows the attribute name rule), and the row titles in the panel show them as text

= 1.6.36 =
* Website forms: a custom attribute's name is now kept exactly as typed when it already is a valid Joryio attribute name (letters, digits and underscores, starting with a letter, at most 64 characters). Type it as Joryio shows it under Data > Attributes: `vipTier` now writes vipTier. Until now every name was lower-cased, so `vipTier` silently wrote a second attribute, viptier. Other text is still turned into a lower case name, as before (Company name becomes company_name)
* A Contact Form 7 mapping saved before 1.6.36 keeps working unchanged: it was saved in lower case and keeps writing the lower case attribute (viptier). Nothing is rewritten. To write the camelCase attribute instead, type the name again as Joryio shows it and click Save form settings
* Elementor reads its "Custom attributes" lines as typed on every submission, so a line written with capitals (`vipTier = field_1`) writes vipTier from this version on (it wrote viptier before). To keep writing the old attribute, type the name in lower case
* A custom attribute named email, phone, firstName or lastName (any case, with or without underscores) now maps the field to the contact's own email, phone or name, the same as choosing it under "Send as", instead of writing a second attribute. The email and phone rules are unchanged: a form only fills an empty email or phone of an existing contact (a signed-in customer may update their phone, as since 1.6.34)
* Names Joryio manages itself can no longer be written by a form: predictions (ml_...), activity and device fields (lastEventName, os, ...), externalId, and any name starting with $. Contact Form 7 says which ones were not saved; Elementor skips them and notes it in the plugin log. Joryio also ignores these names from older plugin versions

= 1.6.35 =
* The web push service worker is now served by WordPress itself at the same address, /joryio-sw.js, generated from your settings. The plugin no longer writes any file to your site folder (WordPress.org review). Browsers that already subscribed keep working: the address is unchanged
* The joryio-sw.js file an earlier version wrote to your site folder is deleted once by this update, and only when it is exactly the file the plugin wrote; a file you changed is left alone
* Some web servers answer .js addresses themselves and never pass a missing file to WordPress. With web push on, the In-app & web push tab now checks the address and says so; ask your host to pass /joryio-sw.js to WordPress
* The storefront's calls to your site (the typed email, the signed-in customer proof, the queued add-to-cart events) now also carry a WordPress nonce. It is never printed into the page, so full-page caches keep working: the tracking script asks for a fresh one when it needs it
* Saving a settings tab now needs the same permission that opens the page (Manage WooCommerce on a store), and the registration consent box checks the registration form's own nonce
* The plugin's admin notices (no API key saved, reconnect after WooCommerce was activated) now show only on the Plugins screen and the Joryio settings page, to users who can act on them. The reconnect notice can be dismissed; the choice is kept per user. Nothing else changes

= 1.6.34 =
* A signed-in customer can update their phone number through a website form. When a logged-in customer submits a Contact Form 7 or Elementor form, the plugin now sends a signed proof of who is logged in (the same signed proof the storefront sign-in uses, made on your server and good for that one submission only). When the form's email belongs to that same customer's contact in Joryio, the phone typed into the form replaces the contact's phone; the email never changes this way
* A visitor who is not logged in changes nothing that is already there: the form fills an empty email or phone only, as before. The proof is sent only for a form submitted on your own site (a form posted from another site in the customer's browser gets none)
* The form's email and phone are kept on the Form Submitted event in Joryio, so a different phone a visitor typed is no longer lost; the event says whether the contact took it
* Needs a Joryio release later than 2026-11-03 (an older Joryio refuses the new field, and that submission is not recorded); nothing to configure
* A Contact Form 7 form that submits through the WordPress REST API without the REST nonce is seen by WordPress as logged out; it sends no proof and the visitor rule applies
* On a WordPress site without WooCommerce, the In-app & web push settings tab now says "your site" and "visitors" instead of "your store" and "shoppers"
* The "External services" section of the readme now lists everything sent: a ticked form consent box's wording and the submitter's IP address (since 1.6.31), the wording, page and IP address with an order's consent, and the signed-in customer proof sent with a form (1.6.34)
* The "Allow HTML in-app messages" help text and the readme now say exactly what an HTML message can do: it is shown in a separate frame whose Content Security Policy blocks every script written into it; it can show images, fonts and video loaded over HTTPS, but cannot run code on your pages, fetch data or submit forms itself

Earlier versions: see changelog.txt in the plugin folder.

== Upgrade Notice ==

= 1.6.50 =
Storefront events use the same property names as the Joryio SDKs, and Checkout Started names the products in the cart. Nothing to set up.

= 1.6.49 =
Events that cannot reach Joryio are kept and retried for up to 7 days instead of being dropped after three tries.

= 1.6.48 =
Web personalization campaigns that show later in the page view are left to the browser, and a new setting can leave every page edit to the browser, and the page cache is cleared when they change. Nothing to set up.

= 1.6.47 =
Web personalization edits for mobile only or desktop only are left to the browser. Nothing to set up.

= 1.6.46 =
Web personalization can put a placement in place of an element, applied in the page's HTML. A wp-config.php switch for developers to test a Joryio SDK beta on a store. Nothing to set up.

= 1.6.45 =
Page edits that are the same for every visitor are applied in the page's HTML, without flicker. Nothing to set up.

= 1.6.44 =
A visitor who arrives from a link in a Joryio message is recognised as the person the message was sent to. Nothing to set up.

= 1.6.43 =
New website forms ask for a confirmation email before re-subscribing someone who unsubscribed. Your existing forms keep their setting.

= 1.6.42 =
Signed-in customers' browsers get a short-lived Joryio identity token, so their in-app forms and subscriptions count as their own. Nothing to set up.

= 1.6.41 =
Signup forms now need the consent text to subscribe on any channel, email included - forms without it are listed on the Joryio page. A signup form with no consent text is switched off by this update: turn on "Subscribe visitors when they submit this form" and add the text.

= 1.6.40 =
The plugin is renamed "Joryio - Marketing Automation for WooCommerce". Nothing else changes - your settings and connection are kept.

= 1.6.39 =
Website forms: a signup form can record the consent text it shows; phone channels on that text only with a new option, off by default.

= 1.6.38 =
Website forms: consent can subscribe the contact on Email, SMS, WhatsApp or Viber for a form with no list; with a list, the list's own channels apply.

= 1.6.37 =
Website forms: pick the Joryio attribute and (in Elementor) the form field from a list instead of typing them. Saved mappings keep working unchanged.

= 1.6.36 =
Website forms keep a custom attribute's name exactly as typed (vipTier stays vipTier). Contact Form 7 mappings saved earlier keep their lower case name; Elementor lines written with capitals now write the camelCase attribute.

= 1.6.35 =
The web push service worker is served by WordPress at the same address; the plugin no longer writes a file to your site folder. Storefront calls carry a nonce, and admin notices show only on the Plugins screen and the Joryio page.

= 1.6.34 =
A signed-in customer's website form can update their phone; a visitor's form still fills only an empty email or phone. The readme's External services section and the HTML in-app message help text are brought up to date.

= 1.6.33 =
A mistyped email corrected at checkout replaces the earlier one in Joryio; an email typed into a website form never does.

= 1.6.32 =
The settings page is in tabs (Connection, Tracking & identity, Store, Consent, In-app & web push, Forms); each tab saves only its own settings. Nothing to change.

= 1.6.31 =
Website forms send the consent box's wording, and orders and registrations send the shopper's IP and page, so Joryio records the full consent proof.

= 1.6.30 =
A guest's cart stays with the guest's visitor profile, so it follows the email typed at checkout (also a corrected one).

= 1.6.29 =
A personal coupon code from a Joryio message now works for guests: it is applied when the shopper enters the email it was sent to at checkout.

= 1.6.28 =
A cart a customer changes - also one already reported abandoned - reaches Joryio right away, and abandoned carts are reported on time even when WP-Cron runs late.

= 1.6.27 =
Adds an optional, off-by-default setting: an unticked consent box at checkout or registration unsubscribes the person (signed-in customers only unless you also allow guests).

= 1.6.26 =
On a shared browser, each person who signs in (or the next visitor after a sign-out) gets their own visitor - their visit no longer goes to the person before.

= 1.6.25 =
Ready for the WordPress.org plugin directory: the plugin is now called "Joryio" and requires WordPress 6.0. Nothing changes in how it works.

= 1.6.24 =
Abandoned carts are reported on time in every time zone, and Joryio's fallback follows "Track guest carts" and your abandonment time.

= 1.6.23 =
A cart restored from a recovery link in another browser shows in Joryio as a copy of the original cart, not as a cart with no contact.

= 1.6.22 =
New setting "Recognise visitors by the email they type" (on by default). Turn it off for strict identity: only signed-in customers are recognised.

= 1.6.21 =
Signed-in customers are recognised without a duplicate contact; customers created in wp-admin reach Joryio. If any admin page says no API key is saved, disconnect and connect again.

= 1.6.20 =
Cash on delivery orders show "Awaiting payment" in Joryio until they are completed, instead of "Paid".

= 1.6.19 =
Saving the settings no longer erases the API key; the storefront script holds no visitor data, so page caches are safe. If the settings page says no API key is saved, disconnect and connect again.

= 1.6.8 =
Safe web SDK loading on sites that use RequireJS.

= 1.6.7 =
The storefront script works with a Content Security Policy that uses nonces.

= 1.6.6 =
Logged-in customers join their existing Joryio contact instead of creating a second one.

= 1.6.5 =
A refused connection no longer leaves a REST API key behind, and the reason for it is shown.

= 1.6.4 =
Corrected help text for "Allow HTML in-app messages". No behaviour change.

= 1.6.3 =
A delayed or retried order update no longer rolls an order back to an earlier status in Joryio.

= 1.6.2 =
The plugin is renamed "Joryio for WordPress". Nothing else changes - your settings and connection are kept.

= 1.6.1 =
Orders say whether the customer was logged in, so a logged-in customer's marketing tick can re-subscribe them in Joryio.

= 1.6.0 =
Adds Contact Form 7 and Elementor Pro forms, with a per-form list-subscription mode, and lets the plugin run on WordPress sites without WooCommerce.

= 1.5.0 =
Shows Joryio in-app messages on your store (on by default) and adds optional web push (off by default).

= 1.4.0 =
Adds coupon apply links for the codes Joryio creates in your store, and shows which coupons Joryio made.

= 1.3.1 =
Tracks add to cart from product pages and the WooCommerce Blocks buttons, checkout started on the Checkout block, and category page views. Also sends the discount of each coupon code on an order.

= 1.3.0 =
Adds an optional marketing consent checkbox for checkout and registration (off until you turn it on), and sends block checkout orders as soon as they are placed.

= 1.2.1 =
Fixes activation when an older copy is installed, and the default server URL.

= 1.2.0 =
Restores server-side order, product, cart and customer sync (previously sent in a format the server no longer accepted), makes checkout non-blocking, and stops duplicate abandoned-cart emails. Upgrade recommended for all stores.

= 1.1.0 =
Fixes storefront tracking (events previously went to an unreachable endpoint). Upgrade recommended for all stores.

= 1.0.0 =
Initial release.
