=== Update Rehearsal ===
Contributors: aryanjasala
Tags: updates, staging, playground, php upgrade, testing
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Try updates, a new plugin, or life without one on a disposable copy of your site, in your browser, before you do it for real.

== Description ==

Updating a plugin, a theme, WordPress or the PHP version on a live site is a gamble. Visual regression services need a public site and an account, and they test after the fact. The PHP compatibility checkers read your code, so they miss what only breaks when it runs.

Update Rehearsal tries the change first, on a copy of your site that runs in WordPress Playground inside your browser. It requests your pages before and after, and tells you what broke and which plugin broke it. Nothing on the live site changes.

What you can try on the copy:

* **An update**: plugin, theme or WordPress updates, or a newer PHP version.
* **A plugin you have not installed yet**: search WordPress.org by name or slug, or choose a zip file. The zip stays in your browser and the copy, and is never sent to your site.
* **Life without a plugin**: deactivate, or deactivate and delete, one or several of the installed ones.
* **Restoring a backup**: open an UpdraftPlus backup in the copy and check your pages on it.

How a rehearsal works:

1. Choose what to try on Tools > Update Rehearsal: tick updates or pick another PHP version, add a plugin, or remove one. "Try on a copy first" on the cards of Plugins > Add New and "Try removing on a copy" in each row of the Plugins screen open it for you.
2. The plugin packs your database and your themes, plugins and must-use plugins into a bundle, and downloads the update packages the same way the updater would. Premium plugins that add their updates to WordPress work too.
3. Your browser starts WordPress Playground, loads the bundle into it and requests your home page, your latest posts and pages, an archive, the login page, the dashboard and the Plugins screen.
4. It applies the updates in the copy (or starts a second copy with the new PHP version) and requests the same pages again.
5. You get a verdict and a report.

What the report shows:

* **A mark on Dashboard > Updates** next to each update: the verdict of its last rehearsal, or a link to rehearse it first. You can also have new updates queued, to start when someone next opens Update Rehearsal.
* **A verdict.** Green: no new errors, and every page answers as before. Amber: new warnings, notices or deprecations, a changed status, or visible changes. Red: a fatal error, a 500 or a blank page.
* **New PHP errors grouped by plugin or theme**, read from the copy's debug.log. An error inside WordPress itself goes to the plugin that called it.
* **Each page before and after**: HTTP status, response time, new errors, and what changed in the visible text and the page's elements.
* **A side by side visual compare** of each page, right after the run.
* **What an added plugin did**: new database tables, options and autoloaded data, scheduled tasks, admin menu items, and the scripts and stylesheets it puts on each page, with their size.
* **What a removed plugin left behind**: shortcodes and blocks without their plugin in the content of the pages checked, and admin screens that went missing.
* **Update, install or deactivate for real** links to the normal WordPress action for the same items. Under an amber or red verdict it asks first and names the problems, and deleting a plugin always asks, because it cannot be undone. The report downloads as JSON or HTML, from one Download report button. Under a red verdict "Update for real" is a plain link, not a button.

Every report says that it ran on a copy and nothing changed on your site.

The Plugins screen shows "Rehearsed 2 hours ago: green" under each update you rehearsed. The Rehearse tab lists your last rehearsals with a Run again link, and the History tab keeps every report, with a filter for the kind and the verdict.

= Rehearse a restore =

Choose **Restore a backup** and pick an UpdraftPlus backup that is in UpdraftPlus's folder on your server. A set needs the database, plugins and themes; download it in UpdraftPlus first if it is in remote storage. The copy is built from the backup, your pages are requested once, and the report says what did not open, which active plugin or theme has no files in the backup, and which tables did not load.

The backup is only read, and nothing is restored on your site. The same secrets and personal data are replaced as in a normal copy. Uploaded files are not loaded or checked. Encrypted backups, networks, WordPress core files and wp-config.php are not covered. A database over 512 MB unpacked, or a copy over the size limit, stops with a message.

= Rehearse a checkout and a form =

An update can pass every page check and still break the moment people pay or write to you. On the Rehearse tab, tick "Place a test order" (WooCommerce) and any of your Contact Form 7, Gravity Forms or WPForms forms. The copy does each one before and after the change, and the report names the step that broke: add to cart, place the order, the order exists, its emails were produced, send the form, the entry was saved, the email was produced.

It all happens inside the copy, in your browser. In the copy an offline payment method (cheque) is turned on, an in-stock product is added to a cart, and the order goes through the WooCommerce Store API; forms are sent through their own plugin's code with sample values. The copy writes down the emails it would have sent (recipients and subjects, not the message) instead of sending them. No order and no form entry is made on your site, and the copy makes no outgoing requests, so payment gateways and spam services are never reached. A form with a required field the copy cannot fill, or one turned away by a spam check, is listed as not run.

A step that worked before and fails after is a break, and makes the verdict red. A step that fails both times is amber: it was not working before either. When Axle Smoke Test is active, the copy also checks its key URLs and applies its must-contain rules, and only rules that newly fail after the change count.

= Pages as a logged-in person =

The last update may have been fine for visitors and broken the dashboard for every editor. Turn on the logged-in checks on the Settings tab and the copy logs in a throwaway user with the role, made in the copy only, and checks the dashboard and the posts list as an editor, and My account as a customer when WooCommerce is active. Under "Steps to run in the copy" you can add your own, and only three kinds: open a page, log in as a role and open a page (`editor: /wp-admin/edit.php`), and submit a search (`search: coffee`). The report lists each step with its status and errors.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= What goes into the copy =

* The database, table by table. Transients, login sessions and this plugin's own data stay out. Big tables of other plugins (over 10 MB) and tables that hold sessions or logs go in without their rows, and you can include any of them on the Settings tab.
* Personal data and secrets are replaced by default (the "Replace user email addresses and password hashes" setting, or the `update_rehearsal_scrub_users` filter, turns all of this off). **Replaced**: user email addresses (with `user-<id>@example.invalid`), password hashes and activation keys, comment author email addresses, IP addresses and browser strings, WooCommerce billing and shipping emails and phone numbers (user profiles, orders in the posts tables and in the HPOS tables, customer lookup), the customer IP address and the address search index of orders, the site admin email, and option values that look like secrets: names containing secret, password, token, api key, private key, credential, license, licence, salt, dsn or webhook, post and user meta under such names, a few well-known key formats, and keys like those inside arrays (a payment gateway's settings, for example). **Left out of the copy entirely**: application passwords and login sessions. **Copied as structure only**: the entry tables of Gravity Forms, WPForms, Formidable, Fluent Forms and Elementor forms, so a visitor's message is not in the copy (tick one on the Settings tab to copy it in full). **Left out with their meta**: the messages and contacts Flamingo saves for Contact Form 7 (the `update_rehearsal_excluded_post_types` filter changes the list). **Kept as they are**: names (user logins, display names, first and last names, WooCommerce billing and shipping names), postal addresses, order totals, post content, comment text, ordinary options, and the tables of other plugins, such as a CRM. Leave a table out on the Settings tab, or add your own rules with the `update_rehearsal_scrub_row`, `update_rehearsal_secret_option_patterns` and `update_rehearsal_personal_meta_keys` filters. The same rules run for the copy in the browser and for `wp update-rehearsal bundle`. The rehearsal logs in with a user of its own.
* The active theme and its parent, the active plugins (inactive ones too if you turn that on), must-use plugins and drop-ins. object-cache.php, advanced-cache.php and db.php stay out, because they would break the copy.
* Development leftovers, logs, secrets and backups stay out: .git, node_modules, .github, top-level tests folders, zip files, error_log and .log files, .env files, .sql and .bak files, and Composer packages a plugin installed for development only.
* Uploads are not copied. The copy loads images from the live site.

The copy sends no email, runs no scheduled tasks and makes no outgoing requests.

= Size limit =

A copy is capped at 100 MB once zipped, which is what your browser downloads. Code and SQL shrink to about a quarter when zipped, so most sites are far under it. The Rehearse tab shows the size first, and names the biggest file left out of the copy. Measuring reads every plugin and theme file once, so the size is remembered until plugins or themes change. A site over the limit cannot start a rehearsal, and the message names what makes it big: the plugin and theme folders, or the tables. For the tables, the screen lists the biggest ones, says what leaving each out hides (sessions, logs, analytics counters, job queues), and lets you tick the ones to copy without their rows.

= A site too big to copy =

Over the limit, the screen offers one more button: rehearse with a sample. It holds the newest 50 posts of each type and status, the newest 50 orders, the pages checked, templates, menus and patterns, a post for each block and shortcode in use, and the images, parents and variations those posts need. The report says first that it tested a sample, and how much of the site that was. A clean result reads "No problem found in the sample", never that the update is safe. A slow database upgrade on the full tables would not show. From the command line, add `--sample` to `wp update-rehearsal bundle`.

= For AI agents =

On WordPress 6.9 and later, five read-only abilities list past rehearsals (by kind and verdict), read one report, plan a rehearsal of updates, a plugin to add or a plugin to remove without running it, list the checkout and forms a rehearsal can try, and give the size of a copy. Running a rehearsal needs a browser, so an agent cannot start one.

= From the command line =

`wp update-rehearsal estimate`
`wp update-rehearsal updates`
`wp update-rehearsal search "hello dolly"`
`wp update-rehearsal bundle --output=bundle.zip`
`wp update-rehearsal bundle --add=hello-dolly --output=bundle.zip`
`wp update-rehearsal bundle --delete=akismet --output=bundle.zip`
`wp update-rehearsal list --verdict=red`
`wp update-rehearsal show 42`
`wp update-rehearsal checks`
`wp update-rehearsal settings --extra-urls=/shop/,/cart/`

The bundle from `wp update-rehearsal bundle` runs in @wp-playground/cli too, for CI. The plugin's GitHub page has the commands.

= External services =

Update Rehearsal uses WordPress Playground, from the WordPress project, to run the copy of your site in your browser.

* What: when a rehearsal starts, your browser loads Playground's runtime (remote.html, its scripts, PHP compiled to WebAssembly and a WordPress build) from https://playground.wordpress.net/ into a frame on the Update Rehearsal screen.
* When: only after you press Start rehearsal, or, if you turned on queued rehearsals, when a queued one starts on the Update Rehearsal screen after its countdown. Nothing loads from playground.wordpress.net before that, and the plugin never contacts it from the server.
* What is sent: your browser requests Playground's files the way it requests any web page, so playground.wordpress.net sees your IP address and browser. Your site's database and code go from your site to your browser, never to playground.wordpress.net. The copy runs locally in your browser.
* Terms: WordPress Playground is part of the WordPress project, https://wordpress.org/about/privacy/ applies.

To use a Playground you host yourself, point the `update_rehearsal_playground_remote_url` filter at its remote.html.

When you search for a plugin to add, your site asks WordPress.org (api.wordpress.org), the same way Plugins > Add New does, and downloads the package from downloads.wordpress.org. Nothing is sent when you choose a zip file instead.

The update packages are downloaded by your site from the addresses in WordPress's update data, the same addresses the normal updater uses (downloads.wordpress.org for plugins and themes from WordPress.org, or the address a premium plugin gives).

= Third-party library =

The plugin ships the published build of the WordPress Playground client, @wp-playground/client 3.1.60, unchanged, in assets/vendor/wp-playground-client/. It is GPL-2.0-or-later. Source: https://github.com/WordPress/wordpress-playground, package: https://www.npmjs.com/package/@wp-playground/client.

== Frequently Asked Questions ==

= Does a rehearsal change anything on my site? =

No. The updates, the added plugin or the removal run in the copy, in your browser. The plugin stores the report, and that is all it writes.

= What happens to a zip file I choose? =

It stays in your browser. It goes into the copy and nowhere else, and it is not kept after the rehearsal. To run the rehearsal again you choose the file again.

= Can it rehearse removing a plugin and deleting it? =

Yes. Choose "Deactivate and delete" and the copy deactivates the plugin and deletes it with its uninstall code. The report lists shortcodes and blocks left without it on the pages checked. This site keeps the plugin until you do it yourself, and the link in the report asks first.

= Can I rehearse every pending update at once? =

Yes: tick "Select all" in the update table. If the set turns red and holds two or more plugin or theme updates, the rehearsal tries parts of the set on fresh copies to name the update that breaks it, and marks the rest as safe when they pass together. The search starts at most 8 extra copies (`update_rehearsal_bisect_runs` changes that, 0 turns it off).

= Does it rehearse by itself when an update appears? =

Not by default. The copy runs in your browser, so a person has to open Update Rehearsal. If you turn on "Queue a rehearsal of updates that were not rehearsed yet" on the Settings tab, it starts when someone next opens that screen, after a short countdown with a Cancel button, and nowhere else. Dashboard > Updates shows a green, amber or red mark next to each rehearsed update, and can cancel a queued one. What the plugin also does: it notes when each update first showed up, lists the ones nobody rehearsed on the Update Rehearsal screen, and Tools > Site Health warns when one has waited more than 3 days (change it with the `update_rehearsal_warn_after_days` filter). A result is kept per update version, so a rehearsal by one admin counts for everyone. `wp update-rehearsal updates` shows the same list.

= My site is too big to copy. Can I still rehearse? =

Yes, with a sample of its content, as described under "A site too big to copy". When the plugin and theme code alone is over the limit, a sample does not help.

= Is the copy exactly my site? =

Close, not exact. Playground runs WordPress on SQLite instead of MySQL, with the latest release of your WordPress branch (6.6.5 for a site on 6.6.2, for example), and without your wp-config.php constants, your server setup or your uploads. If a table does not load into SQLite, the report lists it. Every report also has a Not covered panel: outgoing requests, email, scheduled tasks, drop-ins left out and tables copied without rows, so a green is read for what the copy could run. Because the before and after copies share all of that, the comparison between them is still fair.

= Can it rehearse a PHP upgrade? =

Yes. Pick a PHP version from 7.4 to 8.5. The plugin requests your pages on a copy with your current PHP version, then on a second copy with the new one, and reports what the new version broke or deprecated. You can rehearse updates and a PHP change together.

= Can it rehearse a WordPress update? =

Yes. It unpacks the official WordPress zip over the copy and runs the database upgrade, like the updater does.

= Does a green restore rehearsal mean my backup is complete? =

It means the database, plugins and themes in that set open and the pages you check load. It does not prove that uploaded files are all there, and it cannot test what needs the internet.

= Why is my update not in the list? =

The list shows the updates WordPress knows about. Check Dashboard > Updates. A premium plugin often needs a valid license key before it offers a download.

= My site is a network. What does it copy? =

The main site only, in this version.

= Why is the visual compare "best effort"? =

The two pages are shown with scripts off, and their images, styles and fonts load from the live site. A page can look different there from the real thing. The text and element comparison in the report does not depend on that.

= What if Playground does not start? =

Your browser has to reach playground.wordpress.net. A firewall, or a browser setting or extension that blocks third-party frames, stops it. The plugin tries twice, then stops and says why. To run Playground from your own server, see External services above.

= Does it work on hosts with a read-only file system? =

The bundle is built in an update-rehearsal folder inside your uploads folder, each copy in a random name, removed within the hour. On a server that ignores .htaccess, Tools > Site Health asks you to block it. If your host does not allow that, Tools > Site Health says so, and the `update_rehearsal_work_dir` filter points it elsewhere. The server also needs the PHP zip extension.

== Screenshots ==

1. Tools > Update Rehearsal: pick the updates or a PHP version. The pages to check and the size of the copy are below.
2. A rehearsal running: the copy of the site in WordPress Playground, inside the screen.
3. A red verdict: the update broke the front end, and the report names the plugin. Download report is one control, and Update for real is a plain link under red.
4. A green verdict with each page before and after.
5. The visual compare, side by side.
6. The Plugins screen: the latest rehearsal under the update notice.
7. A report with the checkout and a form: each step before and after, and the step that broke.

== Changelog ==

= 1.4.0 =
* New: rehearse with a sample when a site is too big to copy whole
* Fix: remove data from every site on multisite uninstall

= 1.3.0 =
* New: mark rehearsed updates and queue new ones
* New: name the biggest left out file in the size estimate
* New: rehearse the restore of an UpdraftPlus backup

= 1.2.0 =
* Fix: leave contact form messages out of the copy
* New: find the update that breaks a rehearsed queue
* New: warn about updates nobody has rehearsed yet
* New: list what the copy could not run on every report
* Fix: build copies in the uploads folder, not a web reachable one
* Fix: store a verdict only when it matches a built bundle
* Fix: lock a bundle step and keep the newest rehearsal
* Fix: replace license keys and keep form entries out of the copy
* Fix: leave logs, secrets and backups out of the copy
* Fix: page composite-key and keyless tables in a stable order

= 1.1.0 =
* New: wrap long code values on small screens and prefix the UI asset handles

= 1.0.1 =
* Fix: stop the WP-CLI --user warning, and pass on WordPress 7.2

= 1.0.0 =
* First release.
