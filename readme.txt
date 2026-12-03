=== Sold and Synced ===
Contributors: soldandsynced
Tags: woocommerce, etsy, ebay, inventory, stock sync
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync stock between WooCommerce, Etsy and eBay. When an item sells on one, the other two update on their own, matched by SKU.

== Description ==

You list the same piece in your store, on Etsy and on eBay. It sells on one of them, and the other two keep showing it for sale until you get to them. Sold and Synced closes that gap. It checks every channel for new sales every 10 minutes, then lowers the quantity everywhere else, or takes the listing down when that was the last one.

* It matches listings by exact SKU. It never guesses.
* Listings without a SKU show up under Matches. It suggests the ones that look like the same item (same title, same first photo) and fills in one SKU when you link them. A SKU that's already there is never changed.
* You pick what happens when the last one sells. Your store keeps it visible as out of stock, or hides it as a draft. Etsy deactivates the listing. eBay ends it, or keeps it at 0 if you've turned on eBay's out-of-stock option.
* Sold something in person? **Mark sold everywhere** on the Products list takes one off your store, Etsy and eBay.
* It starts in Preview, so you can watch before it touches anything. Activity shows what it would change for each sale, and nothing changes on its own until you switch to Active. Switch whenever you like, and back again. Linking listings under Matches is a button you press, and it fills in their SKUs right away.
* Not ready to let it loose? Review is the middle ground: it works out each change and waits for your OK in Activity. Approve them one at a time, a sale at a time or all at once (your phone's notification, with the free ntfy app, opens Activity), and switch to Active when you trust it.
* Taking a break on one marketplace? Pause it in Setup. It stays connected and its sales still count everywhere else, but nothing is changed there until you resume.
* It tells you when something needs a person, with a banner in WordPress, an email and an optional push to your phone. For example, when a channel stops answering or a listing couldn't be ended.

It doesn't create listings, write descriptions, message buyers or touch prices.

= How it connects =

You sign in to Etsy and eBay on their own sites, so your passwords never pass through this plugin. The marketplace app keys stay on the Sold and Synced service (api.soldandsynced.com), not in the plugin's files. The logins you connect are stored encrypted on your own site.

= Requirements =

* WordPress 6.8 or newer and WooCommerce 10.4 or newer
* PHP 8.1 or newer (8.3 or 8.4 recommended)
* HTTPS on your site
* A real cron job, if your host lets you set one up. WP-Cron only runs when someone visits your site, so a quiet store gets checked less often.

eBay listings with variations aren't synced. They show up under Matches, in Not matched, so you can see which ones they are.

The term 'Etsy' is a trademark of Etsy, Inc. This Application uses Etsy's API, but is not endorsed or certified by Etsy. eBay is a trademark of eBay Inc. This application is not affiliated with, endorsed or certified by eBay Inc.

== Installation ==

1. In WordPress, go to Plugins > Add Plugin (Add New on older WordPress), search for Sold and Synced, click Install Now, then Activate.
2. Open Sold and Synced > Setup and click Start.
3. Connect eBay and Etsy.
4. Leave it in Preview for a few days and check Activity after each sale. When it's doing what you would have done, click Switch to Active, or Switch to Review to approve each change yourself for a while.

The full guide, with screenshots, is at https://soldandsynced.com/setup.

== Frequently Asked Questions ==

= Is anything locked or paid? =

No. Every feature works in this plugin as it is, with nothing to buy and no key to enter. Preview, Review and Active are your choice, and you can switch between them any time.

= Do my listings need SKUs? =

To sync, yes. The SKU is how it knows a store product and an Etsy or eBay listing are the same piece. You don't have to type them all in. Matches suggests the listings that look like the same item and fills in one SKU when you link them.

= How do I record a sale I made in person? =

On the Products list, hover the item and click Mark sold everywhere. It takes one off your store and updates Etsy and eBay within a minute or two. Sold a few? Tick them and pick Mark sold everywhere from Bulk actions, and it takes one of each. The product needs the same SKU as its listings. In Preview it only records the sale, and Activity shows what would change.

= What happens if my site is down when something sells? =

Nothing is lost. Each check starts a little before the last sale it saw, so the next check picks up anything a failed one missed. Each order is acted on once, never twice.

= What if two channels sell the same item at the same moment? =

Sales for one SKU are handled one at a time, and the live quantity is read right before each change. So two sales can't both subtract from the same old number. If a one-of-a-kind piece really did sell twice, you get an alert so you can sort it out with one of the buyers.

= Does it replay old orders when I connect? =

No. Each channel starts from the moment you connect it.

= Will it slow my site down? =

No. It works in the background, not while a shopper is on a page. A checkout adds a few small records, and Etsy and eBay are read and changed in the background.

= Where do I get help? =

Email support@soldandsynced.com. A person reads it. If something went wrong with a sale, open Health, download the technical log (the last 30 days) and attach it, so we can see what happened.

== Privacy ==

The plugin keeps order references, SKUs, quantities, item titles, listing prices and the address of each listing's first photo, all on your own site. It keeps no buyer names, addresses or emails. The full policy is at https://soldandsynced.com/privacy.

== External services ==

Sold and Synced is a plugin plus a hosted service, and the service is free. The plugin needs the service for the parts it can't do on your site, and it talks to the marketplaces you connect. Here's each one, what it gets and when.

* **Sold and Synced service** (api.soldandsynced.com). It registers your site when you click Start, and signs you in to eBay and Etsy and refreshes those logins, because both need the app's secret and that secret can't ship inside a plugin. It also carries the sync's Etsy calls, because Etsy needs that secret on every call. It delivers eBay sale notices, and it hears from your site every 30 minutes so it can warn you when the sync has stopped. Etsy sets one daily limit on calls for the whole app, shared by every store that uses it, so each store can make up to 5,000 Etsy calls a day through the service. That's far more than a busy store uses. It receives your site address, the email you give at setup, a key that identifies your site and the plugin version. Every 30 minutes it also gets whether you're in Preview or Active and how the sync is doing (last checks, pending and failed counts, when logins expire). Etsy's answers, order details included, pass straight through to your site and aren't stored or logged. It counts the calls and sees the listing IDs, SKUs and quantities involved. Your marketplace logins stay encrypted on your site, and the service only unwraps one to refresh it. Terms: https://soldandsynced.com/terms. Privacy: https://soldandsynced.com/privacy.
* **eBay** (api.ebay.com). Using the eBay login you connect, the plugin reads your orders and listings, and changes quantities or ends listings. User Agreement: https://www.ebay.com/help/policies/member-behaviour-policies/user-agreement?id=4259. Privacy: https://www.ebay.com/help/policies/member-behaviour-policies/user-privacy-notice-privacy-policy?id=4260.
* **Etsy**, through the Sold and Synced service. Using the Etsy login you connect, the plugin reads your orders and listings, and changes quantities or deactivates listings. Terms: https://www.etsy.com/legal/terms-of-use. Privacy: https://www.etsy.com/legal/privacy.
* **Marketplace photo hosts** (etsystatic.com, ebayimg.com, ebaystatic.com). To suggest matches, the plugin downloads each listing's first photo and compares it with the others. The only thing sent is the request for the photo.
* **Your push URL**, only if you add one (an ntfy.sh topic, for example). Each alert's title and text go there.

== Changelog ==

= 1.0.1 =
* Security and reliability fixes.
* In Review, the phone notification now opens Activity to approve, instead of approving from the notification.

= 1.0.0 =
* First public release.
* When an item sells in your store, on Etsy or on eBay, the other two update on their own.
* Match the same item across all three, even when the SKUs don't line up yet.
* Optional email and push alerts when something sells or needs your attention.
