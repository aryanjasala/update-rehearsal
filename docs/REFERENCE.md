# Reference

## How a rehearsal runs

| Step | Where | What happens |
| --- | --- | --- |
| Build the bundle | Your site, over REST, a few seconds per request | The database is exported table by table and the code is packed into zip parts. Each request writes one part and hands back, so a big site never needs one long request. The update packages are downloaded like the updater does |
| Download it | Your browser | Each bundle file comes from an admin-only REST route, streamed. The bundle folder is removed afterwards |
| Start Playground | Your browser | `@wp-playground/client` (in the plugin, no CDN) boots `remote.html` in a frame, with your PHP version and the latest release of your WordPress branch |
| Load the copy | Inside Playground | `rehearsal/setup.php` from the bundle unpacks the code, sets the live table prefix and imports the SQL one statement per line, noting errors per table. It points `siteurl` and `home` at the copy. A must-use plugin stops email, cron and outgoing requests, and loads uploads from the live site |
| Check the pages before | Inside Playground | Each page is requested with `playground.request()`. Visitor pages are requested logged out, admin screens as a rehearsal administrator. `debug.log` is read after each one |
| Apply | Inside Playground | `rehearsal/apply.php` unpacks each package over the old folder. A core update unpacks the official zip over WordPress and runs `wp_upgrade()`. A PHP change, or a core update, starts a second copy with the same bundle |
| Check the pages after | Inside Playground | The same requests again |
| Compare | Your browser | Status, response time, new PHP errors (by plugin or theme), and a diff of the visible text and elements after normalising nonces, versions and times. The report goes back to your site |

### Three kinds of rehearsal

| Kind | What the copy does | What the report adds |
| --- | --- | --- |
| Update | Unpacks the update packages over the old folders (and starts a second copy for a PHP or core change) | New errors by plugin or theme, each page before and after |
| Add a plugin | Unpacks the plugin from WordPress.org, or from a zip file chosen in the browser, and turns it on. The request that turns it on runs inside the copy, so a plugin that breaks as it starts shows up in the log | What the plugin added: new tables, options and autoloaded bytes, scheduled tasks, admin menu items, and the new scripts and stylesheets on each page with their size |
| Remove a plugin | Deactivates the plugin, or deactivates it and deletes it with its uninstall code | Shortcodes and blocks left without their plugin in the content of the pages checked, and admin screens that went missing |

One kind at a time. A zip file chosen in the browser stays in the browser and the copy: it is never sent to your site, so it cannot be part of a bundle built on the server, and "Run again" asks for the file again. Every report says that it ran on a copy and nothing changed on the site. "Install for real", "Upload for real", "Deactivate for real" and "Delete for real" follow the same rules as "Update for real": under amber or red they ask first and name the problems. Deleting always asks, because it cannot be undone.

Each item is checked for the person who starts the rehearsal: `install_plugins` to add, `deactivate_plugin` for that plugin to remove, and `delete_plugins` too for a delete, on top of the rehearsal capability. This plugin does not offer itself for removal, because a rehearsal runs on its own code.

### Logged-in checks and steps

Each page is checked as a visitor, or as a role. The copy makes a throwaway user for each role, in the copy only, and logs in with a one-time token before it requests the page. Turn on "Logged-in checks" on the Settings tab for the presets: the dashboard and the posts list as an editor, and My account as a customer when WooCommerce is active. Under "Steps to run in the copy" write your own, one per line, and only these three kinds:

```
/shop/                      open a page as a visitor
editor: /wp-admin/edit.php  log in as a role, then open a page
search: coffee              submit a search
```

The report lists each step with its status and new errors, like every other page. A role the site does not have is skipped.

### Checkout and forms

Under **3. Checkout and forms** on the Rehearse tab, tick "Place a test order" (WooCommerce active, and `manage_woocommerce`) and any forms you may edit in their own plugin. The copy runs each one before and after the change, for every kind of rehearsal.

| Check | Steps | How |
| --- | --- | --- |
| Place a test order | The shop is ready in the copy, Add the product to the cart, Place the order, The order exists in the shop, The order emails are produced | `rehearsal/checks.php` turns on the offline cheque gateway and guest checkout, in the copy only, and picks the cheapest in-stock simple product (a virtual one first). The browser then calls the Store API inside the copy: `GET /wc/store/v1/cart` for the nonce and cart token, `POST /cart/add-item`, `POST /checkout` with a placeholder customer on the shop's base country. The script reads the order back and the emails the copy captured |
| Contact Form 7 | Send the form, The entry is saved (Flamingo only), The email is produced | `WPCF7_ContactForm::submit()` with a sample value for each simple field. Without Flamingo, CF7 keeps no entries and the email is the record |
| Gravity Forms | Send the form, The entry is saved, The email is produced | `GFAPI::submit_form()` with sample values. The entry is checked by counting entries before and after. A form with no notification skips the email step |
| WPForms | Send the form, The entry is saved (Pro only), The email is produced | The plugin's own processing with sample values |

A required field the copy cannot fill (a file upload, a quiz, a custom type), or a submission turned away by a spam check, is shown as "Not run" with the reason. The copy makes no outgoing requests, so reCAPTCHA, Akismet and payment gateways are never reached.

**Nothing happens on your site.** The code that places the order and sends the forms is a script inside the bundle (`rehearsal/checks.php`) and runs only in the copy. The live-side classes only list the forms and read capabilities, and a test fails if any of them could place an order or submit a form. An end-to-end test counts orders, posts, comments, emails and form mail on the live site before and after a rehearsal and requires no difference.

The copy writes each email it would have sent (recipients and subject, never the message) to a file in the copy, so the checks can see them. Nothing is sent. The placeholder customer is `rehearsal@example.invalid`.

Each check compares its steps before and after. A step that worked before and fails after is a break: the report names the step and the reason, and the verdict is red. A step that fails both times is amber, because the change did not cause it. PHP errors the copy logs during the checks count like errors on a page.

**Axle Smoke Test.** When Axle Smoke Test is active, the copy also requests its key URLs that a visitor can open, and applies each URL's must-contain and must-not-contain rules (plain text, or a CSS selector such as `.buy-button`, read the way Smoke Test reads them). A rule that already failed before the change is not counted. Smoke Test is read through its public classes with every call guarded, so a missing or older Smoke Test changes nothing (`update_rehearsal_use_smoke_test` turns it off).

### Verdicts

| Verdict | When |
| --- | --- |
| green | No new PHP errors, every page answers with the same status, nothing visible changed |
| amber | A new warning, notice, deprecation or database error, a changed status, a visible change on a page that is compared, a shortcode, block or admin screen left without its plugin after a removal, a checkout or form step that failed before and after, or an Axle Smoke Test rule that newly fails |
| red | A new fatal error, a page that answered under 500 before and 500 or more after, a page that is blank after the change, a plugin that could not be switched on in the copy, or a checkout or form step that worked before the change and fails after it |
| failed | The rehearsal could not finish: the bundle failed to build, a package could not be downloaded, or Playground did not start. The reason is stored |
| stopped | Someone left the page while the rehearsal ran. The copy lives in that page, so nothing was kept. The browser warns first, and History records "Stopped: you left the page." |

Errors are matched by level, source and message, without line numbers, so a warning that only moved is not new. Errors inside WordPress go to the first plugin or theme in the stack trace.

A page whose status changed says so in the Changes column, such as "Page broke: 200 to 500", even though its HTML is not compared. Under an amber or red verdict, "Update for real" asks first and names the problems (`updateRehearsal.confirmUpdate`).

## Restore a backup

**Restore a backup** lists the UpdraftPlus sets in the folder UpdraftPlus is set to use (`wp-content/updraft` by default, `update_rehearsal_updraft_dir` to change it). A set needs the database, plugins and themes. A backup kept in remote storage has to be downloaded in UpdraftPlus first. Who may do it: `manage_options` on top of the rehearsal capability (`update_rehearsal_restore_capability`).

The folder is only read. The database is read twice without being run on this site: once for the tables and their sizes, once to write the rows with the same rules as a normal copy. Serialized values are read as text and never unserialized. Zip entries are copied from one archive into another, not unpacked on the server. An entry that points outside its folder stops the rehearsal. The same skip list as for live code applies, so logs, `.env` files and SQL dumps stay out.

The copy runs the WordPress branch and PHP version written in the backup (the PHP of this site when Playground has no match). Each page is checked once: a server error, a blank page or a fatal error is red, another status or a warning is amber. A core table that does not load, or an active plugin or theme with no files in the backup, is red. A backup whose database ends in the middle or lacks a core table does not build.

Not covered: encrypted backups, multisite, more than one database, WordPress core files and wp-config.php. Upload archives are only opened; their files are not loaded or checked, and the copy shows pictures from the live site.

| Limit | Default | Filter |
| --- | --- | --- |
| Unpacked database | 512 MB | `update_rehearsal_backup_max_sql_bytes` |
| One SQL statement | 16 MB | `update_rehearsal_backup_max_statement_bytes` |
| Unpacked plugin and theme code | 1 GB, 100,000 files | `update_rehearsal_backup_max_code_bytes` |
| Zipped copy | the usual size limit | `update_rehearsal_bundle_max_bytes` |

## Size of the copy

The limit counts what your browser downloads: the zipped parts, not the files on disk. Code and SQL shrink to about a quarter once zipped, images and fonts hardly at all. The estimate also names the biggest file a skip rule left out (skipped folders such as `node_modules` are not read).

- **The estimate** on the Rehearse tab adds the tables copied in full and the plugin and theme code, each times how much of it is left once zipped (`update_rehearsal_pack_ratios`). It runs a little high on purpose.
- **The build** adds up the real size of each zipped part and stops as soon as the total passes the limit.
- **Measuring the code** reads the size of every file, which takes seconds on a site with tens of thousands of them. So it happens once, after the screen loads ("Estimating the size of the copy..."), and the result is kept in the `update_rehearsal_code_size` transient for a day (`update_rehearsal_estimate_lifetime`). Installing, updating, turning on or off or deleting a plugin or theme forgets it, and so does saving the settings. "Measure again" on the screen, or `wp update-rehearsal estimate --fresh`, reads the files again. Site Health only reads the stored size.
- **What stays out**: inactive plugins (unless "Copy inactive plugins too" is on), and development leftovers (`update_rehearsal_skipped_paths`): `.git`, `.svn`, `.hg`, `.github`, `.wordpress-org`, `node_modules`, `.DS_Store`, `*.zip`, `error_log`, `*.log`, `.env*`, `*.sql`, `*.bak`, `*.sqlite`, `wp-config*.php` and `.htpasswd` wherever they are, and `/tests` and `/test` at the top of a plugin or theme. A symbolic link that leads outside the plugin or theme folder is not followed. Composer packages a plugin or theme installed for development only, the `dev-package-names` in its `vendor/composer/installed.json`, stay out too, except the files its autoloader loads at start (`update_rehearsal_skip_dev_packages`).

Over the limit, the message names what makes the copy big: the biggest plugin and theme folders when code is most of it, the biggest tables when the database is.

Under the message the screen lists the biggest tables that are not WordPress tables, each with a sentence on what leaving it out hides: sessions and carts, log screens, reports and counters, queued jobs, or "pages that read this table show no data from it". Tick the ones you can do without and press "Leave out the ticked tables and measure again". The copy keeps the table but not its rows. Tables left out this way are listed under the size with a "Copy its rows again" button, and on the Settings tab. WordPress core tables always go in full. The notes come from `update_rehearsal_table_notes`.

## A sample of a big site

A site over the limit can be rehearsed with part of its content. The Rehearse tab says "Too big to copy whole. Rehearse with a sample", with about how many posts and orders it would hold and its size, and one button. Under the limit nothing changes and the whole site is copied. `wp update-rehearsal bundle --sample` builds the same bundle.

What goes in:

- the posts behind the pages the rehearsal opens, and the front, posts, privacy policy, shop, cart, checkout and account pages
- templates, template parts, global styles, navigation, menu items, synced patterns, custom CSS and fonts, and every post type with fewer than 200 posts
- the newest 50 posts of each other post type and status
- the newest post that uses each block and each registered shortcode found in post content, and each page template
- the newest 50 orders of each order type with their refunds, items and the products in them, from the order tables or from the posts table, wherever the shop keeps them
- what those posts hang on: parents, featured images, galleries and images named by ID, pages that menus point to, and product variations
- their meta, terms and authors, and up to 50 of the newest comments on each post (all notes of a chosen order)

The IDs are chosen once, before the export, and kept in `sample.json` in the bundle's work folder, which is removed with it. The export reads only rows with those IDs, in batches of 200. Posts, post meta, term relationships, comments, comment meta and the WooCommerce order and product lookup tables are read this way, even when they are over 10 MB. A table you left out stays without its rows. Users, terms, options and every other table go in as in a full copy, and the same personal data and secrets are replaced.

If the sample is still over the limit, the 50 is halved, down to 10. After that the rehearsal is refused, with the zipped size of each table. A query that fails, or a list that cannot be read back, also refuses the rehearsal.

A sample is never reported as a full pass. The report starts with the counts, a clean result reads "No problem found in the sample", and the Plugins screen, Dashboard > Updates, History, WP-CLI and abilities mark the verdict as a sample.

What a sample does not show:

- how long a database upgrade takes on the full tables
- content that only an older post has, apart from blocks, shortcodes and page templates
- a post that another one names only by an ID inside block attributes, JSON or a page builder's meta, unless its type has fewer than 200 posts
- rows in other plugins' own tables that point to posts left out. Those tables are copied as usual, so a warning about a missing post may come from the sample

The pages requested are the same as in a full copy. An old post that holds a rare block is in the copy, and is requested only when you add its address under extra pages or steps. A backup cannot be rehearsed as a sample. A queued rehearsal waits when the site is over the limit, so press the sample button to run it.

## Hooks

Restoring a backup adds `update_rehearsal_updraft_dir`, `update_rehearsal_restore_capability` and the three `update_rehearsal_backup_max_*` filters, described under Restore a backup. The `update_rehearsal_rehearsal_*` actions fire for it too, with an item of type `restore`.

| Hook | Type | Use |
| --- | --- | --- |
| `update_rehearsal_capability` | filter | `( string $capability )`. Who can run rehearsals and read reports, on the screen, over REST and through abilities. Default `update_plugins` |
| `update_rehearsal_bundle_max_bytes` | filter | `( int $bytes )`. The size cap of a bundle (database plus code), once zipped. Default 100 MB, at least 1 MB |
| `update_rehearsal_excluded_tables` | filter | `( string[] $names, array $tables )`. Tables copied as structure only. `$tables` has every table with `rows`, `bytes` and `core`. Core tables always go in full |
| `update_rehearsal_table_size_threshold` | filter | `( int $bytes )`. Size above which a table that is not a core table goes in as structure only. Default 10 MB. 0 copies everything in full |
| `update_rehearsal_include_inactive_plugins` | filter | `( bool $include )`. Copy inactive plugins. Default false, or the setting. Inactive plugins cannot change the pages checked |
| `update_rehearsal_scrub_users` | filter | `( bool $scrub )`. Replace personal data and secrets in the copy (see What the copy keeps and replaces). Default true, or the setting. False copies everything as it is |
| `update_rehearsal_test_urls` | filter | `( array $urls )`. The pages requested before and after. Each entry: `path` (relative to the home page), `label`, `admin` (an admin screen), `as` (the role to log in as: empty for a visitor, `administrator` for admin screens), `compare` (diff the HTML; off for admin screens). Plain strings work too |
| `update_rehearsal_normalise_html` | filter | `( string[] $patterns )`. JavaScript regular expression sources removed from each page before the comparison, with the `gi` flags |
| `update_rehearsal_ignored_errors` | filter | `( string[] $patterns )`. Errors that never count: plain text found in the message or path, or `/regex/flags` |
| `update_rehearsal_require_bundle_proof` | filter | `( bool $required, array $report )`. Whether a report must name a bundle this site built for the person who sends it, with the same updates and versions. A report that does not match is stored and shown with a note, but is not remembered as the verdict next to the update. Default true |
| `update_rehearsal_bundle_proof_lifetime` | filter | `( int $seconds )`. How long after a bundle was built a report for it is accepted. Between one hour and one week. Default one day |
| `update_rehearsal_verdict` | filter | `( string $verdict, array $report )`. The verdict before the report is stored. Must return green, amber or red |
| `update_rehearsal_playground_remote_url` | filter | `( string $url )`. The `remote.html` to boot, for a self-hosted Playground. Default `https://playground.wordpress.net/remote.html` |
| `update_rehearsal_php_versions` | filter | `( array $versions )`. PHP versions offered for the copy. Default 7.4 to 8.5 |
| `update_rehearsal_not_covered` | filter | `( array $notes, array $job )`. What the report says the copy could not run or test. Each note has `id`, `label` and `detail`. Default: outgoing requests, email, scheduled tasks, drop-ins left out and tables copied without rows |
| `update_rehearsal_queue_updates` | filter | `( bool $queue )`. Queue new updates for the next visit to the screen. Default false, or the setting |
| `update_rehearsal_queue_delay_seconds` | filter | `( int $seconds )`. Countdown before a queued rehearsal starts. Default 10, between 5 and 120 |
| `update_rehearsal_queue_items` | filter | `( array $items )`. The queued updates (key, name, to). Items can be left out, not added |
| `update_rehearsal_queued` | action | `( array $update )`. An update was put in the queue |
| `update_rehearsal_queue_started` | action | `( string[] $keys )`. A queued rehearsal started |
| `update_rehearsal_queue_cancelled` | action | `( string[] $keys )`. Queued rehearsals were cancelled |
| `update_rehearsal_update_marks` | filter | `( array $marks )`. The marks on Dashboard > Updates |
| `update_rehearsal_warn_after_days` | filter | `( int $days )`. Days an update can wait for a rehearsal before Site Health and the screen warn. Default 3, 0 turns it off |
| `update_rehearsal_update_seen` | action | `( array $item )`. An update of a new version showed up on the site for the first time |
| `update_rehearsal_sample_size` | filter | `( int $size )`. Newest posts of each type and status, and newest orders, a sample starts with. Default 50, between 10 and 500 |
| `update_rehearsal_sample_post_ids` | filter | `( int[] $ids )`. Extra posts a sample must hold. Default none |
| `update_rehearsal_sample_full_types` | filter | `( string[] $types )`. Post types a sample copies whole. Default templates, template parts, global styles, navigation, menu items, synced patterns, custom CSS and fonts. Types with fewer than 200 posts go in whole as well |
| `update_rehearsal_sample_tables` | filter | `( array $tables )`. Tables read by ID: name without the prefix => `array( column, list )`, where the list is `posts`, `comments`, `orders` or `items`. A column the table does not have refuses the rehearsal |
| `update_rehearsal_sample_chosen` | action | `( array $counts )`. What a sample holds was chosen: `posts`, `posts_total`, `orders`, `orders_total`, `comments`, `comments_total`, `size` |
| `update_rehearsal_bisect_runs` | filter | `( int $runs )`. Most extra copies the search for the breaking update may start. Default 8, 0 turns it off, at most 20 |
| `update_rehearsal_dropins_to_skip` | filter | `( string[] $files )`. Drop-ins left out. Default `object-cache.php`, `advanced-cache.php`, `db.php`. `db.php` always stays out |
| `update_rehearsal_skipped_paths` | filter | `( string[] $patterns )`. Files and folders never copied from plugins and themes. A name or shell pattern matches anywhere; a leading slash matches from the top of the plugin or theme folder. Default `.git`, `.svn`, `.hg`, `.github`, `.wordpress-org`, `node_modules`, `.DS_Store`, `*.zip`, `/tests`, `/test`, `error_log`, `*.log`, `.env*`, `*.sql`, `*.bak`, `*.sqlite`, `wp-config*.php`, `.htpasswd` |
| `update_rehearsal_skip_dev_packages` | filter | `( bool $skip )`. Leave out Composer packages installed for development only, keeping their autoloaded files. Default true |
| `update_rehearsal_pack_ratios` | filter | `( array $ratios )`. How much of each file type the estimate expects to be left once zipped, by lower-case extension, plus `database` (0.25) and `default` (0.5). Clamped to 0.01 to 1 |
| `update_rehearsal_estimate_lifetime` | filter | `( int $seconds )`. How long the measured code size is kept. Default 1 day, at least 1 minute |
| `update_rehearsal_date_format` | filter | `( string $format )`. PHP date format of rehearsal times on the screen, in the site's time zone. Default the site's date format and time format |
| `update_rehearsal_excluded_options` | filter | `( string[] $patterns )`. Option names left out, as SQL LIKE patterns. Default transients and site transients. The plugin's own options always stay out |
| `update_rehearsal_excluded_post_types` | filter | `( string[] $types )`. Post types left out of the copy with their meta, because each post is a person's message. Default `flamingo_inbound`, `flamingo_outbound` and `flamingo_contact` (Flamingo, for Contact Form 7). Return an empty array to copy them |
| `update_rehearsal_rows_per_query` | filter | `( int $rows )`. Rows read per query while exporting. Default 500, between 10 and 10000 |
| `update_rehearsal_step_seconds` | filter | `( int $seconds )`. How long one build request runs. Default 8, between 1 and 60 |
| `update_rehearsal_bundle_lifetime` | filter | `( int $seconds )`. How long bundle files stay before the clean-up removes them. Default 1 hour |
| `update_rehearsal_work_dir` | filter | `( string $dir )`. Where bundles are built. Default `update-rehearsal/` in the uploads folder. A folder inside the WordPress folder or wp-content, other than uploads, is ignored |
| `update_rehearsal_retention_days` | filter | `( int $days )`. How long reports are kept. Default 90, or the setting |
| `update_rehearsal_over_limit_message` | filter | `( string $message, array $estimate )`. What people read when the site is over the cap. `$estimate` has the sizes on disk and zipped, the biggest tables (`biggest`) and folders (`folders`) |
| `update_rehearsal_can_rehearse_item` | filter | `( bool $allowed, array $item, int $user_id )`. Whether a person may rehearse one item. Default: they could do it for real (`install_plugins`, `deactivate_plugin` for that plugin, `delete_plugins`) |
| `update_rehearsal_install_package` | filter | `( string $package, string $slug, object $api )`. Where the package of a plugin to add comes from. Default the WordPress.org download link. A path on the server works too |
| `update_rehearsal_real_link` | filter | `( array $link, string $type, string $id )`. The `label` and `url` a report offers to install, upload, deactivate or delete for real |
| `update_rehearsal_role_pages` | filter | `( array $entries )`. The pages checked as a role: the presets and the steps from the settings, before roles are checked against the site. Each entry is a page with `as` (the role) |
| `update_rehearsal_table_notes` | filter | `( array $notes, string $table )`. What leaving a table out hides, as a regular expression matched against the table name => a sentence |
| `update_rehearsal_search_results` | filter | `( int $count )`. How many WordPress.org results the Add a plugin pane shows. Default 8, between 1 and 30 |
| `update_rehearsal_upload_max_bytes` | filter | `( int $bytes )`. The largest zip file that can be chosen in the browser. Default 25 MB, at least 1 MB |
| `update_rehearsal_asset_limit` | filter | `( int $limit )`. How many new scripts and stylesheets are requested to measure their size. Default 40, between 1 and 200 |
| `update_rehearsal_recent_limit` | filter | `( int $limit )`. How many recent rehearsals the Rehearse tab lists. Default 10, between 1 and 50 |
| `update_rehearsal_secret_option_patterns` | filter | `( string[] $patterns )`. Option names, as SQL LIKE patterns, whose value is replaced by an empty string in the copy. Default `%secret%`, `%password%`, `%passwd%`, `%api\_key%`, `%apikey%`, `%api-key%`, `%token%`, `%private\_key%`, `%credential%`, `%\_pass`, `%license%`, `%licence%`, `%salt%`, `%dsn%`, `%webhook%`, `%auth\_key%`, `%auth\_code%`. A plain on or off value is kept |
| `update_rehearsal_secret_value_patterns` | filter | `( string[] $patterns )`. Regular expressions (with delimiters) for values that look like secrets whatever the option is called, such as `sk_live_` keys, AWS access keys and private key blocks |
| `update_rehearsal_personal_meta_keys` | filter | `( string[] $keys )`. User, post and order meta keys, as SQL LIKE patterns, whose email, phone or address-index values are replaced. Default the WooCommerce billing and shipping email and phone keys, `_billing_address_index`, `_shipping_address_index`, `_customer_ip_address` and `_customer_user_agent` |
| `update_rehearsal_scrub_row` | filter | `( array $row, string $table )`. Each row after the built-in replacements, before it goes into the copy. Use it for a form entries table or a CRM |
| `update_rehearsal_use_smoke_test` | filter | `( bool $use )`. Whether the copy checks Axle Smoke Test's key URLs and applies its rules. Default true when Smoke Test is active |
| `update_rehearsal_can_rehearse_checkout` | filter | `( bool $allowed, int $user_id )`. Whether a person may rehearse the checkout. Default: they can `manage_woocommerce` |
| `update_rehearsal_can_rehearse_form` | filter | `( bool $allowed, array $form, int $user_id )`. Whether a person may rehearse one form. `$form`: `key` (such as `cf7:12`), `plugin`, `id`, `name`. Default: they may edit it in its own plugin |
| `update_rehearsal_form_limit` | filter | `( int $limit )`. How many forms of each plugin the screen lists. Default 50, between 1 and 200 |
| `update_rehearsal_rehearsal_started` | action | `( array $job )`. Someone pressed Start and the bundle started building. `$job`: `id`, `user`, `items` (updates, plugins to add, plugins to remove), `php` |
| `update_rehearsal_bundle_built` | action | `( string $dir, array $manifest )`. A bundle is ready, in the browser flow and for WP-CLI |
| `update_rehearsal_rehearsal_finished` | action | `( array $report, int $post_id )`. A rehearsal finished and its report was stored |
| `update_rehearsal_rehearsal_failed` | action | `( WP_Error $error, array $context )`. A rehearsal could not finish. `$context`: `items`, `php`, `post_id` (0 when the bundle failed) |
| `update_rehearsal_settings_saved` | action | `( array $settings, array $old )`. The settings changed |
| `update_rehearsal_rehearsal_stopped` | action | `( array $report, int $post_id )`. Someone left the page in the middle of a rehearsal and History recorded it |
| `update_rehearsal_cleaned_up` | action | `( int $bundles, int $reports )`. The hourly clean-up removed old bundles and reports |
| `update_rehearsal_tables_skipped` | action | `( string[] $now, string[] $before )`. Someone changed which tables are left out of the copy on the Rehearse tab |
| `update_rehearsal_steps_dismissed` | action | `( int $user_id )`. Someone closed the "Get started" card |

```php
// Shop managers may rehearse too.
add_filter( 'update_rehearsal_capability', fn() => 'manage_woocommerce' );

// Check the shop and the cart as well.
add_filter( 'update_rehearsal_test_urls', function ( $urls ) {
	$urls[] = array( 'path' => '/shop/', 'label' => 'Shop' );
	$urls[] = array( 'path' => '/cart/', 'label' => 'Cart' );
	return $urls;
} );

// Orders matter here, copy them in full whatever their size.
add_filter( 'update_rehearsal_excluded_tables', function ( $names ) {
	return array_diff( $names, array( $GLOBALS['wpdb']->prefix . 'wc_orders' ) );
} );

// A deprecation in our own theme is not a reason to hold an update.
add_filter( 'update_rehearsal_ignored_errors', function ( $patterns ) {
	$patterns[] = '/^deprecated: .* in .*\/themes\/kitchen\//';
	return $patterns;
} );

// Tell the team channel about every red rehearsal.
add_action( 'update_rehearsal_rehearsal_finished', function ( $report, $post_id ) {
	if ( 'red' === $report['verdict'] ) {
		my_team_alert( implode( "\n", $report['reasons'] ) );
	}
}, 10, 2 );
```

### JavaScript

The rehearsal screen runs `wp.hooks`, read when used, so scripts that load later can still hook in. Namespace `updateRehearsal`.

| Hook | Type | Use |
| --- | --- | --- |
| `updateRehearsal.testUrls` | filter | `( urls, context )`. The pages requested, after the PHP filter. Entries as above, or plain paths. `context`: `items`, `php`, `manifest` |
| `updateRehearsal.normaliseHtml` | filter | `( html, context )`. Each page's HTML after the normalise patterns, before the diff. `context`: `path`, `phase` (before or after) |
| `updateRehearsal.blueprintSteps` | filter | `( steps, context )`. [Blueprint steps](https://wordpress.github.io/wordpress-playground/blueprints/steps) run in the copy after it loads and before the first request. Default: `defineWpConfigConsts` with `WP_DEBUG_LOG` on and cron off. `context`: `phase`, `items`, `php`, `manifest` |
| `updateRehearsal.stepFinished` | action | `( step, context )`. A step finished: `bundle`, `download`, `boot`, `load`, `before`, `apply`, `after`, `compare`. `context.kind` is `update`, `add` or `remove` |
| `updateRehearsal.finished` | action | `( report, context )`. The run ended, finished or failed. `report.verdict` is the stored verdict |
| `updateRehearsal.confirmUpdate` | filter | `( ask, context )`. Whether "Update for real" asks first. `ask`: `required` (true under amber and red), `level`, `reasons` (up to five, in words), `more`. `context`: `item`, `stored`. Return `required: false` to skip the question |
| `updateRehearsal.inspect` | filter | `( reading, context )`. What the copy holds before and after adding or removing a plugin: `tables`, `options`, `autoload_bytes`, `cron`, `shortcodes`, `blocks` and, after, `orphans`. `context`: `phase`, `kind`, `items` |
| `updateRehearsal.lowMemory` | filter | `( small, context )`. Whether to show the low-memory note before Start. Default true on a narrow screen, a device reporting 4 GB of memory or less, or two cores or fewer |
| `updateRehearsal.estimated` | action | `( estimate )`. The size of the copy arrived on the Rehearse tab, after loading or "Measure again" |

```js
// Logged-in widgets show a random greeting: leave it out of the comparison.
wp.hooks.addFilter( 'updateRehearsal.normaliseHtml', 'my-plugin', ( html ) =>
	html.replace( /<p class="greeting">.*?<\/p>/g, '' )
);

// Turn on a feature flag in the copy before the pages are requested.
wp.hooks.addFilter( 'updateRehearsal.blueprintSteps', 'my-plugin', ( steps ) =>
	steps.concat( [ { step: 'defineWpConfigConsts', consts: { MY_FEATURE: true } } ] )
);
```

`window.updateRehearsal` exposes `testUrls( context )`, `run( { kind, items, php, chosen, uploads } )`, `search( term )`, `choose( plugin )`, `renderReport( element, rehearsal, options )`, `selection()` and `loadEstimate( fresh )`.

## Abilities

On WordPress 6.9 and later, Update Rehearsal registers [abilities](https://developer.wordpress.org/apis/abilities/), so AI agents can use them through the [MCP adapter](https://github.com/WordPress/mcp-adapter) and anything else through the REST API under `/wp-abilities/v1/`. Each one is read-only, marked public, and needs the rehearsal capability on the main site.

| Ability | Does |
| --- | --- |
| `update-rehearsal/list-rehearsals` | Past rehearsals, newest first, with the kind, the verdict and reasons. Input: `verdict`, `kind` (`update`, `add` or `remove`), `limit`, `page` |
| `update-rehearsal/get-rehearsal` | One rehearsal with its full report: pages, new errors by source, failed tables. Input: `id` |
| `update-rehearsal/plan-rehearsal` | What a rehearsal would run, without running it. Input: `items`, keys such as `plugin:akismet/akismet.php`, `install:hello-dolly`, `deactivate:akismet/akismet.php` or `delete:akismet/akismet.php`; empty means every pending update. Says which exist, whether this person may do each one, whether the site fits the limit, and the `wp update-rehearsal bundle` command for a CI run |
| `update-rehearsal/list-checks` | The checkout and the forms this person may rehearse, and whether Smoke Test's key URLs are used. Read-only: the checks themselves run in the browser, in the copy |
| `update-rehearsal/get-bundle-estimate` | How big a copy would be on disk and once zipped, the limit, the biggest tables and plugin or theme folders, and the tables copied as structure only |

Running a rehearsal needs a browser, because the copy runs in WordPress Playground there, so no ability starts one. For a rehearsal without a browser, see CI below.

## WP-CLI

```sh
wp update-rehearsal estimate [--fresh] [--format=table|csv|json|yaml]
wp update-rehearsal updates [--format=table|csv|json|yaml|count]
wp update-rehearsal search <term> [--format=table|csv|json|yaml|ids]
wp update-rehearsal bundle [--output=<file>] [--updates=all|none|<keys>] [--add=<slugs>] [--remove=<plugins>] [--delete=<plugins>] [--backup=<id>] [--sample] [--php=<version>]
wp update-rehearsal backups [--format=table|csv|json|yaml|ids|count]
wp update-rehearsal queue [--cancel] [--format=table|csv|json|yaml|count]
wp update-rehearsal checks [--user=<user>] [--format=table|csv|json|yaml|count]
wp update-rehearsal list [--verdict=<verdict>] [--kind=<kind>] [--per-page=<n>] [--page=<n>] [--fields=<fields>] [--format=table|csv|json|yaml|ids|count]
wp update-rehearsal show <id> [--format=table|json|yaml]
wp update-rehearsal settings [--scrub-users=on|off] [--inactive-plugins=on|off] [--include-tables=<tables>] [--skip-tables=<tables>] [--role-checks=on|off] [--steps=<steps>] [--extra-urls=<paths>] [--retention-days=<n>] [--format=table|json|yaml]
```

Update keys look like `plugin:akismet/akismet.php`, `theme:twentytwentyfive` or `core`. `wp update-rehearsal updates` lists them. `--add` takes WordPress.org slugs. `--remove` and `--delete` take plugin files such as `akismet/akismet.php`, or folders such as `akismet`. An add or a removal is its own rehearsal: with `--add`, `--remove` or `--delete` no updates are included unless you ask with `--updates`, and the kinds cannot be mixed. `--steps` takes steps separated by semicolons, such as `editor:/wp-admin/edit.php;search:coffee`.

## CI with @wp-playground/cli

`wp update-rehearsal bundle` writes the whole bundle as one zip, with a Blueprint that loads it. Mount the unpacked bundle at `/urh` and boot it:

```sh
wp update-rehearsal bundle --output=bundle.zip --updates=all
unzip -q bundle.zip -d bundle
npx @wp-playground/cli@latest server --mount=./bundle:/urh --blueprint=./bundle/blueprint.json
```

`blueprint.json` loads the copy and applies the updates, or adds, deactivates or deletes the plugins you asked for; `blueprint-before.json` loads it without them. Point your tests at both and compare. `--php` changes the PHP version the Blueprint asks for.

## REST API

Everything under `update-rehearsal/v1` needs the rehearsal capability on the main site and the REST nonce. The rehearsal screen uses these routes; you rarely need them yourself.

| Route | Does |
| --- | --- |
| `GET /estimate` | The size estimate |
| `GET /plugins/search?q=<words>` | Searches WordPress.org for a plugin to add. Needs `install_plugins` too |
| `POST /queue` | Starts or cancels the queued rehearsal. Body: `action` (`start` or `cancel`), `keys` (empty means all) |
| `POST /skip-tables` | Leaves tables out of the copy, or copies them again, and returns the new size. Body: `add`, `remove` (table names). Only tables that exist and are not WordPress core tables count |
| `POST /bundles` | Starts a bundle. Body: `items` (update keys, `install:<slug>`, `deactivate:<file>` or `delete:<file>`), `php`, `sample` (copy a sample when the site is over the cap). 413 when the site is over the cap, 403 for an item the person may not do for real, 400 for mixed kinds |
| `POST /bundles/<id>/step` | Runs the next build step and returns the progress |
| `GET /bundles/<id>/file?name=<file>` | Streams one bundle file. Only the person who started the bundle can read it |
| `DELETE /bundles/<id>` | Removes the bundle folder |
| `GET /rehearsals`, `GET /rehearsals/<id>` | Stored reports. The list takes `verdict` and `kind` |
| `POST /rehearsals` | Stores a report. Body: `report`. The report is cleaned against a fixed shape first |

## The bundle

| File | Contents |
| --- | --- |
| `manifest.json` | WordPress and PHP versions, the table prefix, the home and uploads URLs, plugins and themes with versions, which tables went in full, `sample` (the counts, or null), the `kind` (`update`, `add` or `remove`), the items, the roles the copy needs users for, and the pages to check |
| `part-NNN.zip` | `database/NNN.sql` (one statement per line, each table starting with `-- table: <name>`) and the code under `wp-content/` |
| `updates/<type>-<slug>.zip` | The update packages, and the packages of plugins to add. A removal has none |
| `rehearsal/setup.php`, `rehearsal/apply.php`, `rehearsal/operate.php`, `rehearsal/inspect.php`, `rehearsal/mu-plugin.php` | The PHP that runs inside Playground. `operate.php` turns plugins on and off and deletes them, `inspect.php` reads what the copy holds. None of it runs on your site |
| `blueprint.json`, `blueprint-before.json` | For @wp-playground/cli |

Bundles are built in `update-rehearsal/<random>/` in the system temp folder, with an `.htaccess` and `index.php` in case that folder is under the web root. The browser deletes the bundle after the download, and the hourly clean-up removes anything older than an hour.

## Data

| Where | Contents |
| --- | --- |
| `upd_rehearsal` posts | One per rehearsal: the title, who ran it (`post_author`), and the report as JSON in `_update_rehearsal_report` with the verdict in `_update_rehearsal_verdict` and the kind in `_update_rehearsal_kind` |
| `update_rehearsal_settings` | Scrub users, inactive plugins, tables to include, tables left out, logged-in checks, steps, extra pages, retention |
| User meta `update_rehearsal_steps_dismissed` | Whether this person closed the "Get started" card |
| `update_rehearsal_latest` | The latest verdict for each update key and version, for the Plugins screen |
| `update_rehearsal_cleanup` | Hourly WP-Cron job that removes old bundles and, in batches, reports past the retention period |

Uninstalling deletes the reports, the options, the user meta, the job and the work folder.

## Privacy

### What the copy keeps and replaces

The same rules run for the copy in the browser and for `wp update-rehearsal bundle` (a zip that may end up as a CI artifact). They apply while "Replace user email addresses and password hashes" is on, or `update_rehearsal_scrub_users` is true. Turning it off copies everything as it is.

| | What |
| --- | --- |
| **Replaced** | User emails (`user-<id>@example.invalid`), password hashes and activation keys. Comment author emails (`comment-<id>@example.invalid`), IP addresses and browser strings. WooCommerce billing and shipping emails and phone numbers, in user meta, in order meta in the posts tables, and in the HPOS tables (`wc_orders`, `wc_order_addresses`, `wc_customer_lookup`); the order's customer IP address, browser string and address search index. The site admin email. Option values that look like secrets: by name (secret, password, token, API key, private key, credential), by shape (live payment keys, access keys, private key blocks, Slack and GitHub tokens) and by key inside serialized or JSON settings (a gateway's webhook secret, for example). Plain on or off values are kept |
| **Left out entirely** | Application passwords, login sessions, transients, this plugin's own reports, sessions and log tables without their rows |
| **Kept as they are** | Names, postal addresses, order totals and items, post and comment text, ordinary options, every other plugin's tables (form entries, CRM data, membership records), and uploads (not copied, loaded from the live site) |

Anything personal in another plugin's tables goes into the copy. Leave such a table out on the Settings tab, or replace its columns with `update_rehearsal_scrub_row`. The filters `update_rehearsal_secret_option_patterns` and `update_rehearsal_personal_meta_keys` change what counts as a secret or a personal key.

A report notes which administrator ran it. The zip file of a plugin to add never leaves the browser, and the throwaway users in the copy have no real data. Reports take part in **Tools > Export Personal Data**, and **Tools > Erase Personal Data** removes the person from them and keeps the reports. **Settings > Privacy** gets suggested text that explains what the copy is and where it runs.

## Multisite

Tools > Update Rehearsal, the REST routes and the abilities work on the main site, and the copy is of the main site only.

## Playground client

`assets/vendor/wp-playground-client/` holds the published ES module build of [@wp-playground/client](https://www.npmjs.com/package/@wp-playground/client) 3.1.60, unchanged: `index.js` and the chunks it imports. GPL-2.0-or-later, source at [WordPress/wordpress-playground](https://github.com/WordPress/wordpress-playground). To update it, download the new tarball from npm, copy the `.js` files and `LICENSE`, and change the version here, in readme.txt and in `tests/js/i18n.test.js`.
