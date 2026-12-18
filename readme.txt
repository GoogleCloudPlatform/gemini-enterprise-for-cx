=== Gemini Enterprise for CX - AI Shopping Assistant & Chatbot for WooCommerce ===
Contributors: google
Tags: woocommerce, ai chatbot, chatbot, shopping assistant, gemini
Requires at least: 6.3
WC requires at least: 7.1
WC tested up to: 11.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

AI chatbot and shopping assistant for WooCommerce, powered by Google Gemini. Answers product questions, tracks orders and adds items to the cart.

== Description ==

Gemini Enterprise for CX is an AI chatbot and AI shopping assistant for WooCommerce, powered by Google Gemini. Shoppers chat with an AI agent on your storefront that knows your products and store policies. It helps them find and compare products, answers order status questions and manages their cart. The agent runs on Google's Gemini Enterprise for CX (GECX) service.

The plugin is an interface to the Gemini Enterprise for CX software as a service (SaaS) provided by Google Cloud. Connecting a store requires a Google account with access to Gemini Enterprise for CX.

= What the agent does =

* Answers questions about your products and store policies, and checks stock before adding an item to the cart.
* Compares products and gives sizing advice in conversation.
* Adds and updates items in the shopper's cart. It does not apply discount codes.
* Answers "Where is my order?" questions.
* Keeps context across interactions, so it remembers a shopper's earlier product views, preferences and sizing details.

= Where shoppers find it =

* A launcher button in your header menu, a floating button, or wherever you place the `[gecx_agent_button]` shortcode or the launcher block.
* Suggested questions on product pages, placed automatically or with the `[gecx_suggested_prompts]` shortcode or block.
* A Price history link below the price on product pages, shown only when the price is lower than usual, if you turn it on in the settings. Placed automatically or with the `[gecx_price_history_link]` shortcode or block.

= Merchant console =

In the Gemini Enterprise for CX console you set the agent's greeting, tone and safety guardrails, test the agent before it goes live, measure its effect on conversion against your storefront traffic, and review trends in shopper conversations.

= Setup =

1. Activate the plugin and go to Marketing > Gemini Enterprise for CX.
2. Authorize the plugin to use the WooCommerce REST API.
3. Connect your store to Google Cloud, where the agent is built from your store's URL.
4. Customize and test the agent in the merchant console, then go live. The chat widget appears on your storefront once the agent is linked, and can be switched off on the plugin's settings page.

= Support =

For setup help, bug reports, or questions, post in the [WordPress.org support forum](https://wordpress.org/support/plugin/gemini-enterprise-for-cx/) or email gecx-support@google.com.

= Source code =

The plugin is developed on GitHub: https://github.com/GoogleCloudPlatform/gemini-enterprise-for-cx

== 3rd Party Services, External Assets, Privacy & Terms of Service ==

This plugin connects to 3rd-party services provided by Google to function, and loads one externally hosted script from Google rather than bundling it:

1. **Gemini Enterprise for CX Service & Onboarding Console**
   * **Service Provider:** Google LLC
   * **Endpoints:** `https://gecx.cloud.google.com`
   * **Purpose:** Merchant account authentication, store onboarding, agent configuration, and secure exchange of WooCommerce REST API credentials for authenticating to admin apis.
   * **Data Transmitted:** Store URL, admin authorization tokens, and product/catalog metadata. Admin authorization tokens are signed by the store and contain the store administrator's WordPress user ID and email address; they are sent when the store is connected, when its connection status is checked, when an agent is unlinked, and when the plugin is uninstalled from a connected store.
   * **Account Requirement:** A Google account with access to Gemini Enterprise for CX.
   * **Terms of Service:** https://cloud.google.com/terms and https://policies.google.com/terms
   * **Privacy Policy:** https://policies.google.com/privacy

2. **Storefront Chat Widget Client SDK (externally hosted script)**
   * **Service Provider:** Google LLC
   * **External source:** `https://www.gstatic.com/gecx/chat-widget/woocommerce-chat-widget.js`
   * **This file is NOT bundled with the plugin.** It is loaded at runtime from Google's servers at the URL above, directly by the visitor's browser. It is the only externally hosted asset this plugin loads; the widget stylesheet is bundled with the plugin (`assets/css/theme.css`) and is not fetched remotely.
   * **Purpose:** Delivers the client runtime required to render the interactive chat widget and product suggestion pills on the customer-facing storefront, and to communicate with the GECX service.
   * **When it loads:** Never by default. It is enqueued on storefront pages only after a store administrator has connected the store to Google Cloud, linked an agent, and enabled the agent in the plugin settings. If either condition is unmet, the script is not requested at all.
   * **Why it is hosted externally:** It is the official client runtime for the Gemini Enterprise for CX SaaS platform, versioned and released with that service rather than with this plugin. It speaks directly to the service's streaming, session and agent protocols, which change far more often than a WordPress plugin release cycle. A copy frozen inside the plugin would break storefronts for any merchant who did not update the plugin in step with every service change.
   * **Data Transmitted:** Standard HTTP request headers (IP address, User-Agent) when the browser fetches the script. Customer chat messages and product browsing context are processed by GECX during live chat interactions. If the Price history link is turned on (it is off by default), the widget also asks GECX on each product page load, before the shopper opens the chat, whether the viewed product's price is lower than usual. It sends the product ID, and the variation ID when the shopper picks a variation, and records that the link was shown when it is. For a shopper who is logged in to the store, the widget also sends GECX a token signed by the store that contains the shopper's WordPress user ID and email address; guests' tokens contain neither. When a guest uses the chat, the plugin may put their browser on the cart the agent is using. That cart, and the checkout details the guest enters while on it (name, address, email, phone), can then be read by GECX.
   * **Terms of Service:** https://cloud.google.com/terms
   * **Privacy Policy:** https://policies.google.com/privacy

== Installation ==

= Minimum Requirements =

* WordPress 6.3 or greater
* WooCommerce 7.1 or greater
* PHP version 7.4 or greater

= Automatic installation =

Log in to your WordPress dashboard, navigate to the Plugins menu and click Add New. Search for "Gemini Enterprise for CX" and click Install Now, then Activate.

= Manual installation =

Upload the plugin folder to the `/wp-content/plugins/` directory, then activate the plugin through the 'Plugins' screen in WordPress.

== FAQ ==

= Is this a chatbot for WooCommerce? =
Yes. It adds an AI chatbot to your WooCommerce storefront that acts as a shopping assistant: it answers questions about your products and store policies, compares products, checks stock, adds items to the cart and answers order status questions. It needs WooCommerce and does not work on WordPress sites without it.

= Does it use Google Gemini? =
Yes. The agent runs on Google Cloud's Gemini Enterprise for CX service, which is built on Google's Gemini models. You do not need your own Gemini or OpenAI API key; the plugin connects your store to the service with your Google account.

= Are back-in-stock alerts available? =
Not yet. Back-in-stock alerts are planned for a future release of the service.

= Who can use Gemini Enterprise for CX? =
Access is currently by invitation. You can install the plugin without it, but connecting a store and linking an agent needs a Google account that has been given access.

= Does the plugin load any files from outside the plugin directory? =
Only the chat widget script from `www.gstatic.com`, and only on storefronts with a linked, enabled agent. The widget stylesheet ships with the plugin. See 3rd Party Services above.

= What data is sent to Google? =
The store URL and admin tokens during setup, and shoppers' chat messages and viewed products while they chat. With the Price history link turned on, each product page load also asks, before any chat, whether the viewed product's price is lower than usual, sending the product (and variation) ID. The 3rd Party Services section above lists exactly what is sent and when.

= Where does the launcher appear, and what if my theme hides it? =
With the Top navigation menu placement, the launcher joins your header menu and your theme's mobile menu, and moves beside the menu (hamburger) button whenever your theme shows one. If it cannot find a place on screen, it appears as a floating button instead.

If it lands in the wrong menu, choose one under Launcher Placement > Menu. Menus built with page builders such as Elementor appear there too. To place it yourself, choose Manual and add the `[gecx_agent_button]` shortcode or the Gemini Enterprise for CX Launcher block where you want it, for example in a header template.

Themes that replace page content without a full page load can call `window.gecxInit()` afterwards. The plugin also watches for content added after the page loads.

= Can the chat widget match my theme's colors? =
The chat widget's colors, fonts and branding come from your agent's settings in the Gemini Enterprise for CX console, not from your WordPress theme. The widget applies that branding itself.

= The floating button covers part of my theme. =
The floating button moves up to clear bars your theme fixes to the bottom of the screen, and small widgets in the same corner, such as chat bubbles and store badges. Custom CSS that sets the button container's `bottom` with `!important` prevents this. To add more space, set the `--gecx-floating-extra-offset` CSS variable, for example `:root { --gecx-floating-extra-offset: 24px; }`.

= Does the plugin work with caching and optimization plugins? =
Yes. The launcher scripts (`gecx-storefront-js`, `gecxStorefrontConfig`, and `gecx-widget-script`) are kept out of the JavaScript delay features of WP Rocket, LiteSpeed Cache and Cloudflare Rocket Loader automatically. With other optimization plugins (such as WP Fastest Cache or Autoptimize), exclude `gemini-enterprise-for-cx/build/scripts/storefront/`, `gstatic.com/gecx/chat-widget/` and `gecxStorefrontConfig` from JavaScript delay, defer and combine so launcher placement and cart binding run on time, and exclude `/wp-json/gecx/*` (and `?rest_route=/gecx/*`) from page and REST caching so session and cart-binding endpoints always reach WordPress with fresh nonces. To opt out of the automatic script exclusions, return false from the `gecx_exclude_from_js_delay` filter.

= Are AMP pages, headless storefronts and custom page templates supported? =
AMP pages cannot run the chat widget, so the plugin outputs nothing on them. Headless storefronts served from a different origin are not supported, because the plugin only hands a shopper's session credentials to pages on the store's own origin. The launcher and widget load in the page footer, so custom page templates must call `wp_footer()`, as WordPress requires.

= How do I keep my theme's cart in step with the agent? =
After the agent changes the cart, the plugin refreshes WooCommerce cart fragments, updates the WooCommerce Blocks cart data store, and dispatches `wc-blocks_added_to_cart` or `wc-blocks_removed_from_cart`. Themes and side-cart plugins that need more can listen for the `gecx:cart-updated` event on `document.body` or use the filters documented in the [developer notes](https://github.com/GoogleCloudPlatform/gemini-enterprise-for-cx#developer-notes).

= How do I get support? =
Post in the [WordPress.org support forum](https://wordpress.org/support/plugin/gemini-enterprise-for-cx/) or email `gecx-support@google.com` with your store URL and a description of the issue.

== Screenshots ==

1. Step 1: Authorize WooCommerce API permissions for the agent.
2. Step 2: Connect your store to Google Cloud and link your agent.
3. Manage agent connection status, storefront launcher placement, button style, and suggested prompts.

== Changelog ==

The complete release history is kept in changelog.txt at the plugin root.

= 1.3.0 =
* Auto-detect common firewalls and security plugins (Cloudflare, Wordfence, Sucuri, Solid Security, and All In One WP Security) to auto-expand the Step 1 allowlist banner with provider-specific guidance, and run a non-blocking Step 1 REST API self-check against `/wp-json/gecx/v1/public-key` that warns merchants if the endpoint is unreachable or returns an error before clicking Authorize Store.
* Add support links (`gecx-support@google.com` and the WordPress.org support forum) to the firewall allowlist banner and the bottom of the plugin settings page across all setup states, add a `Plugin URI` header to `gecx-agent.php`, and document support channels in `readme.txt` and `README.md`.
* Extend the OAuth connection state TTL to 60 minutes to match the admin session token lifetime.
* Adopt `block.json` v3, defer storefront scripts, and register a generated `blocks-manifest.php` on WordPress 6.7+. Raises the minimum required WordPress version to 6.3.
* Extract inline CSS into stylesheets with RTL logical properties and automatic inlining via `wp_style_add_data`.
* Verify compatibility up to WordPress 7.2.

= 1.2.3 =
* Ask for a review on WordPress.org, sparingly. An administrator sees a notice on the plugin's settings page, never anywhere else in wp-admin and never in the network admin, once the agent has been linked and enabled for 14 days and the store has had a paid (processing or completed) order from a shopper who had a chat session. "Leave a review" opens the review page in a new tab and stops the notice, "Maybe later" hides it for 30 days (a third "Maybe later" counts as "Don't ask again"), and "Don't ask again" stops it for good; each administrator's answer is stored in the `gecx_review_prompt` user meta through the new `gecx/v1/review-prompt` REST route. Also adds a review line to the settings page footer until the administrator has left a review or dismissed the prompt, and "Rate" and "Support" links to the plugin's row on the Plugins page. The plugin records when the agent was linked (`gecx_linked_at`) and when the first order from a shopper with a chat session was placed (`gecx_first_attributed_order_at`) in the store's own options, makes no external requests for this, and removes these options and the user meta on uninstall. Stores linked before this release wait 14 days from the upgrade.
* Add a Price history link below the price on product pages, off by default (Settings > Show price history link on product pages). It is a custom element from the Google-hosted chat widget bundle: on page load it asks Gemini Enterprise for CX whether the viewed product's price is lower than usual and stays hidden unless it is, and a click opens the product's price history in the chat. It is placed right after `single-product/price.php` on classic templates (including Astra, OceanWP, Blocksy and Elementor Pro's Product Price widget), after the Product Price block on block templates, once per product and only for purchasable products that show a price and are not password protected, and follows the selected variation on variable products. Adds the `[gecx_price_history_link]` shortcode and block and the `gecx_render_price_history_link`, `gecx_price_history_link_attributes`, `gecx_price_history_link_hook` and `gecx_price_history_link_priority` filters. Needs a chat widget bundle that defines the element.
* Skip OceanWP's floating add-to-cart bar (`.owp-floating-bar`) when looking for the main product's add-to-cart form, which also changes where the suggested prompts fallback is placed on OceanWP.

= 1.2.2 =
* Pause the product and order webhooks that Gemini Enterprise for CX registers on the store (those delivered to `/woocommerce/webhook` on `gecx.cloud.google.com` or the staging console) when the plugin is deactivated or the agent is unlinked, resume them on reactivation or when an agent is linked again, and delete them on uninstall, after the `plugin/uninstalled` notification and even if WooCommerce is inactive. The merchant's other webhooks are not touched.

= 1.2.1 =
* Add a collapsible firewall allowlist banner above Step 1 (Authorize WooCommerce API) on the settings page with Cloudflare and Wordfence instructions for allowing Google requests to `/wp-json/gecx/v1/*`, `/wp-json/wc/v3/*`, and `/wp-json/wc/store/v1/*`.
* Lift floating and fallback launchers above corner widgets that size themselves after load (such as the Google Merchant Center store widget), watching fixed elements with `ResizeObserver` and attribute/removal observers so the offset re-measures when a widget resizes, appears, or is removed, and keeping the bottom-bar lift while the chat panel is open.
* Require same-origin requests before acting on a shopper's browser across the Store API `Cart-Token` cookie bridge and `POST /wp-json/gecx/v1/session`, gate `POST /wp-json/gecx/v1/refresh-token` with the same method-override, `no-store`, and CORS checks as `/wp-json/gecx/v1/auth-context`, and keep an already-bound session in the linked project over a session annotation from outside it.
* Support Elementor Theme Builder (`[data-elementor-type="header"]`, `.elementor-location-header`) and Max Mega Menu (`ul.mega-menu`, `ul.max-mega-menu`, `.mega-toggle-animated`) headers, place the mobile header launcher on its own centered row when the hamburger column is too narrow, and lift corner fallback launchers above fixed third-party chat bubbles (Podium, Intercom, Tidio, Crisp, HubSpot, Gorgias, Zendesk).
* Purge installed page caches (WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Speed Optimizer, SpinupWP, Pantheon, FlyingPress, WP Engine, Kinsta, Cloudflare, LiteSpeed Cache, Breeze, Cache Enabler, Nginx Helper, and Hummingbird) and fire `gecx_purge_page_caches` after saving a setting that changes storefront pages.

= 1.2.0 =
* Bind the shopper's browser to the cart the agent is using when the chat opens, so items the agent adds are in the cart the shopper checks out with. Only a guest without a cart of their own is bound: a logged-in shopper, or a guest whose browser already holds items, keeps their own cart. Adds a `gecx/v1/cart-session` REST route, which accepts only a request carrying the store's nonce.
* Read the cart past page caches after the agent changes it. A page cache such as Batcache can answer a cookieless cart read from a copy it cached by URL, which could load another shopper's cart into the page; the read now goes to a URL no other request uses.
* Let WooCommerce sign and check the session cookies the plugin sets, so a cart the plugin binds survives the session validation WooCommerce applies to its own cookies.
* Stop a fallback launcher flashing beside a launcher the widget has not revealed yet. Until the widget knows the agent is enabled every launcher is laid out but hidden, and the placement pass treated them as missing, adding a duplicate that disappeared a moment later.
* Disclose in the readme that the cart a guest's browser is bound to, and the checkout details they enter while on it, can be read by Gemini Enterprise for CX.

= 1.1.0 =
* Load the plugin's classes with a Composer autoloader, shipped in `vendor/`, under the `Google\Gemini_Enterprise_For_CX` namespace. The global `GECX_*` classes are removed without aliases, so code that referenced them must use the namespaced classes. No behavior changes.
* Build the admin, storefront and block editor scripts with the WordPress build tooling. They now load minified from `build/scripts/` instead of `assets/js/` (unminified when `SCRIPT_DEBUG` is on), with dependencies and versions taken from the generated asset files. Script handles are unchanged; if a caching or optimization plugin excludes `assets/js/storefront.js` by path, exclude `build/scripts/storefront/` instead.
* Make the settings page's error messages and the descriptions of the Launcher and Suggested Prompts blocks translatable, and translate the Suggested Prompts block label as a single string.
* Load translations for the admin, storefront and block editor scripts from WordPress.org language packs, and drop the bundled `languages/` folder and the `Domain Path` header.
* Declare compatibility with WooCommerce 11.2.

= 1.0.1 =
* Admin JWTs now last 60 minutes instead of 5, so a merchant who leaves the Gemini Enterprise for CX console to build an agent can still link it when they return.

= 1.0.0 =
* First public release.
* Tighten how cart-token authentication decides that a request is for the WooCommerce Store API, and drop a cart-token login once WordPress has routed the request anywhere else.
