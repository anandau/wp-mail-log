=== WP Mail Log ===
Contributors: wpvibes , anandau14, hardiksharma
Tags: email, email log, mail, email logger, mail log
Requires at least: 6.9
Tested up to: 7.0
Stable tag: 2.0.0-beta.7
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WP Mail Log helps you to Log and view all emails from WordPress. It is useful if you have to debug email related problems or have to store sent emails for auditing. It provides an easy and simple user interface in the WordPress Admin.

== Description ==

WP Mail Log is a WordPress plugin that allows you to easily log and view all emails that were sent from WordPress. This would be very useful for debugging email related problems in your WordPress site or for storing sent emails for auditing purposes, especially on eCommerce sites.



### Support

- If you have a question about the usage of the plugin or need help to troubleshoot, then post in [WordPress forums](https://wordpress.org/support/plugin/wp-mail-log/).


### Other Plugins
✅  [AnyWhere Elementor Pro](https://bit.ly/36xcjjy): AnyWhere Elementor Pro comes with various creative dynamic content widgets that would enhance your Elementor Page Builder experience to build your dream website.
✅  [Form Vibes](https://bit.ly/3Dp0Hez): The ultimate tool to save and manage your Form submissions within WordPress Database.  It also provides a graphical analytics report that allows you to visualize how different forms are performing.
✅  [Elementor Addon Elements](https://bit.ly/3uCeIl2): With the help of Elementor Addon Elements, you can use rich and stunning widgets to build your dream website.
✅  [Frontend Product Editor](https://wordpress.org/plugins/frontend-product-editor): Frontend product editor can be a great addition to your WooCommerce websites since it allows you to modify the WooCommerce product information right from the front.
✅ [Content Lifecycle Manager](https://wordpress.org/plugins/content-lifecycle-manager): Content Lifecycle Manager helps you keep WordPress content accurate, up to date, and properly maintained over time.




== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/plugin-name` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress

== Frequently Asked Questions ==

= Does it need any configuration =

No, it is plug 'n' play plugin. Just install the plugin and it will start capturing and displaying emails. 

= Does a logged email mean it was delivered? =

No. "Logged" means WordPress handed the email to your site's mail system. The plugin does not see what happens after that: the mail server can still fail to send it, the recipient's provider can reject it, and it can land in spam. When WordPress itself reports a mail failure, the log shows it next to the emails sent at that moment.


== Changelog ==

= 2.0.0-beta.7 - beta =
* New: forward can attach files from your computer again, as in 1.1.6. They are kept with the forwarded email and deleted when it is deleted.
* New: attachments in the email detail panel open in a new tab when the file is still on the site.
* New: Source and Status filter fields.
* Changed: WordPress-style pagination above and below the email list; Refresh is an icon.
* Changed: the email detail panel has tabs and a footer with Previous, Next, Delete, Forward and Resend that stays in view.
* Changed: "No emails found." when a filter matches nothing; "Where" lines up with the filter labels.
* Fixed: "Don't log" rule counts could stay at 0 for some rules.

= 2.0.0-beta.6 - beta =
* Faster: searching for words with a space (for example "Password Reset") and the To "is" filter are about three times faster on large logs.

= 2.0.0-beta.5 - beta =
* Faster: filtering or searching by recipient (for example "To contains gmail.com") is about three times faster on large logs.
* Faster: once all old-table emails are migrated, filtered lists no longer search the old table.
* Fix: the "Old table" tab no longer shows after the old table is deleted.
* Fix: the Resend, Forward and Delete buttons at the bottom of a long email's details can be reached again.
* Fix: on phones, each email in Email Logs is one readable block; the top bar is no longer hidden under the WordPress toolbar.
* Fix: reloading the migration wizard after deleting the old table opens on Done instead of an access error.
* Fix: better contrast and heading structure in error notices and email details.

= 2.0.0-beta.4 - beta =
* New: Settings screen (WP Mail Log > Settings, administrators only).
* New: Send a test email from Settings and see straight away what WordPress reported, including the mail error if it failed. Test emails are logged and marked "Test".
* New: Export the email log to a CSV file. It contains exactly what your current search and filters show; message content only if you tick it.
* New: Automatic clean-up of emails older than a chosen number of days. Off until you turn it on, and it shows how many emails would be deleted before you confirm. The old table is never touched.
* New: Privacy rules: stop logging message content, or choose "Don't log" or "Log without content" for emails from a plugin, to a recipient or with a subject. Emails are always still sent.
* New: Resend history: each email lists when it was resent or forwarded, by whom, with a link to the new email.
* New: Emails whose attachment file is missing or unreadable are marked "Attachment missing" in the list, and the details explain why.

= 2.0.0-beta.3 - beta =
* New: The email opens in a side panel next to the list, with Previous and Next to move through the emails.
* New: Migrating the old table is a step-by-step wizard: Review, Migrate, Clean up, Done. It opens on the right step even after a reload or from another computer.
* Changed: Clearer wording: emails from version 1.1.6 are in the "old table", new ones in the "new table". The menu item is "Migrate old table", and the list tag and tab say "Old table".
* Changed: A finished migration reports only how many emails were migrated and, if any, how many were skipped.
* Fixed: Status tab separators and row checkbox alignment on the Email Logs screen.

= 2.0.0-beta.2 - beta =
* New: Email Logs screen redesigned: a search box for To and Subject, status tabs (All, Logged, Failed, Old log), and a Filters panel that stays out of the way until you need it.
* New: Filters have every date range from 1.1.6 plus Last 7 days, Last year and a custom range, conditions matched with AND or OR, and removable chips for each active filter. Filters are kept in the page address, so a filtered view can be bookmarked.
* New: View, Resend, Forward and Delete right on each row.
* New: Bulk resend from the Bulk actions menu, up to 50 emails at once, with every recipient confirmed and a result for each email.
* New: A red banner when mail failures were recorded, linking to the failed emails.
* Changed: The menu item is now "Email Logs".
* Changed: The note explaining that "Logged" does not confirm inbox delivery is removed from the screen; the readme still explains it.
* Fixed: Once every old email has been copied, the Old email log screen says so and offers only the CSV download and delete.

= 2.0.0-beta.1 - beta =
* New: Every email is logged, in a new table without the old size limits. The old log becomes read-only.
* New: Emails that WordPress reports as failed are labelled "Failed", with a failure panel and a filter.
* New: Rebuilt admin screen: filters, newer/older navigation, a safe sandboxed preview, delete, and resend or forward with every recipient confirmed.
* New: "Old email log" screen: copy all, the last 30 days or the last 7 days of the old log into the new log in the background, download it as CSV, or delete it.
* Changed: Requires PHP 8.1 and WordPress 6.9. On older sites the plugin shows a notice, stops logging and leaves existing logs untouched.
* Note: Going back to 1.1.6 still works, but 1.1.6 cannot show emails logged by 2.0. If you deleted the old log, 1.1.6 starts a new, empty log and the deleted emails cannot be recovered.

= 1.1.6 - 2026-06-25 =
* Fixed: Date Filter broken after last release fixed

= 1.1.5 - 2026-05-18 =
* Fixed: Pagination bug fixed

= 1.1.4 =
* Compatibility check with latest WordPress release

= 1.1.3 =
* Improved database queries for better security 

= 1.1.2 =
* Improved data sanitization and escaping for enhanced security


= 1.1.1 = 
* Fixed: Not creating required DB table in some cases

= 1.1 = 
* Improved UI & restructure code for better performance. 
* Fixed: Resend emails appearing as plain text

= 1.0.2 =
* Fixed: Issue with nonce verification

= 1.0.1 =
* Fixed: Conflict with WP Bakery page builder
* Fixed: Latest Wordpress Version compatibility

= 1.0 =
* Tweak: Added Mail Forward and Mail Resend functionality

= 0.5 =
* Fixed: Issue with WooCommerce product export

= 0.4 =
* Enhancements: UI improvements
* Tested for compatibility with latest WordPress release

= 0.3 =
* Revamped the whole plugin. 
* Added functionality to view mail log from admin.