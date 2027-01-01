# Surplus-GY Connect for WooCommerce

Lists a WooCommerce shop's products on [Surplus-GY](https://surplusgy.com) and keeps prices, details and stock in step both ways.

- Features and download: <https://surplusgy.com/woocommerce>
- Latest version: [sgy-connect.zip](https://github.com/Surplus-GY/sgy-connect-woo/releases/latest/download/sgy-connect.zip)
- Setting it up: [VENDOR_GUIDE.md](VENDOR_GUIDE.md)
- What it sends and to whom, and what changed: [readme.txt](sgy-connect/readme.txt)

Needs WordPress 6.2, WooCommerce 7.0 and PHP 7.4 or later, and a Surplus-GY seller account on a plan that includes Store Connect.

## For developers

The plugin is in [`sgy-connect/`](sgy-connect/). It has no build step.

| File in `includes/` | What it does |
|---|---|
| `class-connection.php`, `class-client.php` | The key, signed requests, and what happens on a copied website |
| `class-payload.php`, `class-variations.php` | A WooCommerce product as Surplus-GY takes it |
| `class-job.php` | What the two long background jobs share: sending the shop and bringing products in |
| `class-sync.php`, `class-sender.php` | Changes, the nightly check and sending the whole shop |
| `class-webhook.php`, `class-stock.php` | Messages from Surplus-GY and its sales |
| `class-catalogue.php`, `class-bulk.php` | Products brought in from Surplus-GY |
| `class-updater.php` | New versions from this repository's releases, checked against their SHA-256 file |

The start of the key chooses the service: `sgy_live_` is surplusgy.com and `sgy_test_` is the test website.

A release: raise the version in `sgy-connect/sgy-connect.php` and `readme.txt`, then run `scripts/build-release.sh vX.Y.Z --publish` from a clean checkout.

Report a fault in [Issues](https://github.com/Surplus-GY/sgy-connect-woo/issues). Report a security weakness through [surplusgy.com/page/contact-us](https://surplusgy.com/page/contact-us), not in an issue.

Licence: GPL 2.0 or later.
