=== Surplus-GY Connect ===
Contributors: surplusgy
Tags: marketplace, woocommerce, inventory sync, multichannel, guyana
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell your WooCommerce products on Surplus-GY and keep prices, details and stock in step both ways.

== Description ==

Surplus-GY is an online marketplace in Guyana. This plugin lists your WooCommerce products there and keeps the two in step.

* Send your whole shop at once. It runs in the background, and every product that was left out is named with the reason.
* Products with sizes, colours and other choices go up with a price, a stock count and a picture for each choice.
* Prices, sales, stock, names, descriptions, pictures, brands, codes, weights and sizes follow within a minute or so of a change.
* A sale on Surplus-GY comes off your WooCommerce stock, and a cancelled one goes back.
* Prices are converted to Guyana dollars at the day's rate.
* A Surplus-GY tab on every product shows whether it is on sale and what it still needs.
* Answer the usual questions (condition, country it is made in, VAT) once for every product.
* Bring in products you already sell on Surplus-GY.
* Every listing is compared with your shop each night, and differences are put right.
* WP-CLI commands: `wp sgy connect`, `status`, `send`, `check`, `collect` and `disconnect`.

You need a Surplus-GY seller account on a plan that includes Store Connect.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. On your Surplus-GY seller dashboard, open Connected stores and create a WooCommerce connection.
3. In WordPress, open Surplus-GY, paste the Key ID and the Secret and press Connect.
4. Open Send, match your categories and press Send your products.

== Outside services ==

The plugin works with two outside services.

**Surplus-GY (surplusgy.com).** The marketplace itself. Once you connect, the plugin sends it your website's address, your shop's currency and, for the products you list, their name, description, pictures, price, stock, codes, weight, size and category. It asks Surplus-GY for its categories, exchange rates, your listings and your sales there. Nothing about your customers or their orders is sent. Nothing is sent before you connect or after you disconnect. [Seller Agreement](https://surplusgy.com/page/seller-agreement), [Privacy Policy](https://surplusgy.com/page/privacy-policy).

A key that starts with `sgy_test_` talks to the Surplus-GY test website, app-stg.surplus.gy, on the same terms.

**GitHub (api.github.com and github.com).** New versions of this plugin are published there. WordPress asks GitHub for the latest version when it looks for updates and downloads it when you update. Only the request itself is sent. [Terms](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service), [Privacy](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

== Frequently Asked Questions ==

= Which products are sent? =

Published simple products and products with choices. Drafts, private, grouped, external, virtual and downloadable products stay in your shop.

= What happens when I put a product in the bin? =

It comes off sale on Surplus-GY. Put it back and it goes on sale again.

= I set a price on Surplus-GY. Will my shop change it? =

No. A price set on Surplus-GY stays until you tick Use the shop's price again on the product.

= What happens when I remove the plugin? =

Your products and your listings stay. Everything the plugin stored in WordPress is deleted.

== Changelog ==

= 0.7.1 =
* A stock message this version cannot use is refused, so Surplus-GY keeps it and staff see it. It used to be answered as received.

= 0.7.0 =
* Sales on Surplus-GY now come off the stock of each size or colour, and are counted once however late or often the message arrives.
* Two sales at the same moment, one on each side, are both counted.
* If Surplus-GY cannot reach your website, the shop asks for its sales every five minutes.
* Every detail follows after the first send: brand, codes, weight, size, pictures and category.
* A scheduled sale starts on its date.
* Sizes and colours that share one stock count each show that count. It used to be added up.
* A choice left as "Any" goes up as one option for each value.
* Products you publish are sent on their own, and products you bin or delete come off sale.
* Sending runs in the background, can be stopped and carried on, and names every product left out with the reason.
* Weights and sizes are converted from your shop's units.
* Bring in every Surplus-GY product at once. A product with the same SKU is matched, not copied.
* A copy of your website, such as a test site, no longer changes your listings.
* Duplicating a product no longer copies its listing.
* A new key finds your listings again, with the sales made in between.
* New screens, a Disconnect button, and everything the plugin stored is removed when you delete it.

= 0.6.4 =
* The instructions on the Connect screen and the product tab now name the menu they mean: Send to Surplus.

= 0.6.3 =
* Security update. Updates from Surplus-GY are accepted once each; a repeated copy of the same message is refused.
* Plugin updates are checked against a published SHA-256 fingerprint before they are installed, and an update that does not match is not installed.
* Surplus-GY receives only your published products, never drafts or private ones.
* A live key only ever talks to Surplus-GY's own addresses.
* Safer display of product details on the Surplus-GY screens in your dashboard.
* A full catalogue import that keeps failing now stops after a few tries and tells you why, and only one full import runs at a time.
* The sync log keeps the last 30 days and clears older entries automatically.

= 0.6.2 =
* Adds `wp sgy connect`, so a store can be connected from the command line instead of only by pressing Test connection in the dashboard. Useful if you script your setup, or run more than one shop.
* It saves the key and secret if you pass them, checks they work, and registers this site to receive updates from Surplus-GY, which is the step that was previously impossible to do outside the dashboard.
* It tells you separately whether updates from Surplus-GY are working, because a store can upload products perfectly well while being unable to receive anything back, and a shop in that state can sell stock that has already gone.

= 0.6.1 =
* Prevents Surplus-to-WooCommerce imports and stock updates from being sent straight back to Surplus as duplicate outbound changes.
* Restores the sync guard after an import error and keeps bulk-import progress within the reported total.
* A save with no price edit no longer rounds a converted store price back into a slightly different Surplus price.

= 0.6.0 =
* Products with options (sizes, colours) now work properly in both directions. They used to be skipped on the way up and flattened into a single product on the way down.
* Each option keeps its own price and its own stock number on Surplus-GY, and a change to one option only changes that option.
* Fixes a case where saving a product with options in WooCommerce sent Surplus-GY a stock figure of 999998 instead of the real numbers, because a variable product's parent holds no stock count of its own.
* A variation with a choice left as "Any" is now named in the log and left out, rather than silently producing the wrong row. Give it an exact value and import again.
* Deleting a variation in WooCommerce now takes that option to zero stock on Surplus-GY rather than leaving it on sale. Nothing is deleted, because past orders point at it.

= 0.5.0 =
* Surplus-GY product bundles and Custom & Engraving products are now recognised and skipped when importing from Surplus (they have no WooCommerce equivalent), with a clear "skipped" entry in the sync log and on the import screen.

= 0.1.0 =
* Initial release: connect, import, product-editor tab, instant sync, two-way stock, sync log, WP-CLI.
