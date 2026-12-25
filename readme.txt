=== Repostock for WooCommerce ===
Contributors: angeldavo
Tags: woocommerce, stock, inventory, variations, out of stock
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

All your products and variations in one list, out of stock first. Type the units you have and save.

== Description ==

Repostock adds a **Stock** screen under **Products** that shows at a glance what needs restocking, and lets you update it without opening products one by one.

* Every simple product and every variation in a single list, with the variations grouped under their product.
* Out of stock first, then low stock, then everything else.
* Type the units you actually have: that number becomes the stock. Nothing is added or subtracted.
* Edit many rows and save them all at once.
* Products without a quantity can be switched between in stock and out of stock, also in bulk.
* Export the list to CSV, and import a CSV to update many products at once, with a preview before anything is saved.
* Search by name or SKU, filter by category, and tabs by stock level.
* "Out of stock products" widget on the WordPress dashboard.

= Safe by design =

* Only users who can manage WooCommerce (administrators and shop managers) can use it.
* If an order comes in or someone else changes the stock while you are editing, your change is not saved over it: you are shown the current value first.
* Stock is always saved through WooCommerce, so statuses, low stock emails and other plugins keep working.
* Every change is written to the WooCommerce logs.
* Nothing runs on your storefront, and no data is sent anywhere.

WooCommerce is a trademark of its respective owner. This plugin is not affiliated with or endorsed by it.

== Installation ==

1. Install and activate WooCommerce.
2. Install Repostock from **Plugins → Add New**, or upload the ZIP file, and activate it.
3. Go to **Products → Stock**.

== Frequently Asked Questions ==

= Why is the quantity empty for some products? =

Because WooCommerce is not tracking their units, only whether they are in stock or not. Type a number and save: from then on the quantity is tracked and goes down with every sale.

= Does it add the number I type to the current stock? =

No. The number you type is the final stock. If there are 4 and you type 7, the stock becomes 7.

= Which products are listed? =

Published and private simple products and variations. Variable products also appear when they track the quantity for all their variations. Grouped, external and other product types are not listed.

= How do I update the stock with a CSV file? =

1. In **Products → Stock**, click **Export CSV**. The file has the products of the list, with the filters you are using, with each variable product followed by its variations.
2. Open it with a spreadsheet and change the **Quantity** of the products you want. For products without a quantity, you can change the **Status** instead: write In stock, Out of stock or On backorder, as your store shows them. Save it as CSV.
3. Click **Import CSV** and choose the file. You will see what is going to change. Nothing is saved until you confirm.

The quantities of the file replace the current ones, so import it soon after exporting it: if something is sold in between, the preview shows it as one more change. To leave a product as it is, delete its line.

You can also import a file of your own, such as a list from a supplier, with an **ID** or **SKU** column and a **Quantity** column.

= Can I use decimals? =

Not yet. Only whole numbers can be entered.

= Where are the changes logged? =

In **WooCommerce → Status → Logs**, under "repostock".

== Screenshots ==

1. Products and variations, out of stock first.
2. Several changes ready to be saved at once.
3. Preview of a CSV file before it is imported.

== Changelog ==

= 1.1.3 =
* First release.
