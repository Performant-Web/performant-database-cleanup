=== Performant Database Cleanup ===
Contributors: performantweb
Tags: database cleanup, revisions, transients, autoload, optimize database
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See what is bloating your database, then clean old revisions, drafts, trash and expired transients in small safe batches, with a count first.

== Description ==

Performant Database Cleanup adds a screen under Tools → Database Cleanup. It shows your database tables with their sizes, and what WordPress loads on every page (autoload) with the 20 largest options. Looking at the screen changes nothing. Saving the two revision settings or the "Keep data" tick box changes only this plugin's own settings.

You can count old revisions, auto-drafts, trashed posts, expired transients, spam comments and trashed comments before anything is cleaned. A count shows the number, the size of the text in those rows and a few examples, and deletes nothing. Orphaned post, comment and term meta can be counted too, and deleted after a count like the other kinds.

After a count you can delete that number of items. The clean-up runs in batches with a progress bar and a Cancel button, and a Log section lists what was removed (counts only).

On a multisite network, super administrators get Network Admin → Settings → Database Cleanup. It lists every site with its table size, last counts and state, 20 a page. Count and Delete work per site, and "Count all sites" and "Delete all counted" handle one site at a time, each from its own count made in the last 15 minutes. Each site's own log records its runs. Nothing on the network screen runs on its own.

Only seven kinds of WordPress's own clutter are ever deleted: revisions older than 30 days (the newest 5 of each post are kept), auto-drafts older than 7 days, posts and comments in the trash for longer than WordPress's trash window, expired transients, spam comments, and post, comment and term meta whose post, comment or term no longer exists (rows with id 0 are never touched). Another plugin's tables and options are shown on the screen and are never changed, with one exception: expired transients, which WordPress itself treats as expired and removes, are cleaned like any other kind. Nothing runs on a schedule, so every clean-up starts when you click a button. No backup is made, so make one before you clean. WooCommerce orders are never cleaned. OPTIMIZE TABLE is not run, because it locks tables and frees little on InnoDB.

== Frequently Asked Questions ==

= Why does the screen turn amber for autoload? =

Options marked to load on every request are read from the database on every page. The screen turns amber when their total is above 800,000 bytes (about 781 KB), the figure WordPress's own Site Health autoload test uses (a site can change it with the `site_status_autoloaded_options_size_limit` filter). The status header at the top of Tools → Database Cleanup shows this line with a Learn more link.

= What happens when I delete the plugin? =

Deleting the plugin removes everything it stored on each site: its settings, counts, job state, log and temporary counts, and any clean-up step still waiting to run. On a network that is every site. Your posts, comments, other options and tables are never touched. To keep the settings and log, tick "Keep this plugin's settings and log when the plugin is deleted" at the bottom of Tools → Database Cleanup and click Save. Deactivating the plugin stops a running clean-up and keeps everything.

= How do I get help? =

Open Tools → Database Cleanup, copy the diagnostics block at the bottom, and paste it in the support forum.

= Why does Delete say "Count first"? =

A Delete is refused until you have counted that kind. A count is kept for 15 minutes and belongs to the administrator who made it, so a Delete is refused when there is no count, when the count is older than 15 minutes, or when another administrator made it. Click Count again and then Delete.

= Why does the count say "100,000 or more"? =

A count stops at 100,000 rows so that it stays fast on large sites. When the count is capped, the screen shows "100,000 or more". A clean-up run then deletes at most those 100,000 rows. When it ends, the screen says "There may be more. Count again to continue." Count again and clean up again to delete the rest.

= Why does transients say "Transients live in your object cache; nothing to clean here"? =

A persistent object cache (such as Redis or Memcached) keeps transients outside the database, and this plugin only cleans the database. The count says so when it finds nothing in the database. Nothing is changed.

= Why does the Delete button warn "Deleted trash cannot be brought back. Make a database backup first."? =

Deleting trash is permanent. The warning appears above the Clean up table, and before the first clean-up on a site it has an "I have a backup" box that you must tick. Later runs show the warning without the box. This plugin makes no backup.

= What do "Likely: <plugin>" and "Unknown" mean in the autoload list? =

They are a guess from the option name. "Likely: <plugin>" names the plugin that probably wrote the option. "Unknown" means no guess could be made. A guess can be wrong, so check the plugin before you remove anything.

= Why does the status header show a red line? =

A red line means the last clean-up of that kind failed. The line gives the cause and a fix. One fix reads "Deactivate other plugins one at a time and run the clean-up again, or ask their authors; nothing else was changed." Use Learn more for details.

= Why does the network screen say "No counts yet. Press Count all sites."? =

Nothing has been counted on the network screen yet, so there is nothing to delete. Press Count all sites to count every site one at a time. Counting deletes nothing.

= Why does the network screen say "Nothing counted in the last 15 minutes. Count first."? =

The exact message "Nothing counted in the last 15 minutes. Count first." appears after Delete all counted, when no site has a count made in the last 15 minutes. Press Count all sites again, then Delete all counted. The per-site Delete button shows "Count first" instead when that site has no recent count; press Count for that site, then Delete. A count is kept for 15 minutes.

= Why does the network screen say "Tick “I have a backup” first."? =

Before a site's first clean-up, the network screen asks you to tick "I have a backup", as the single site screen does. One tick covers the sites you ask for the first time in that request. Each site then remembers it, so later runs on that site do not ask again. This plugin makes no backup.

= Why does a site show "unknown" for its size on the network screen? =

The plugin reads the table sizes of every site on the page in one query to information_schema. If that read fails, which is often because the database user cannot read information_schema, the size shows as "unknown" for every site on the page. The screen says "Table sizes are unknown: the database user cannot read information_schema." The counts and the clean-up still work. Give the database user read access to information_schema to see sizes.

= Why is there no Database Cleanup menu under Network Admin? =

The network menu is added only on a network of more than one site. On a network of one site, use Tools → Database Cleanup on that site.

= What do "skipped" and "not run (cancelled)" mean in a network result? =

"Skipped" means the site was not started: it had no count in the last 15 minutes, or a clean-up was already running there. The reason is shown beside the site. "Not run (cancelled)" means you pressed Cancel before the queue reached that site, so nothing was deleted there.

= What counts as orphaned meta? =

Orphaned meta is a row in the post, comment or term meta table whose object id is not 0 and whose post, comment or term no longer exists. Rows with object id 0 are never touched. The report on the screen stops counting at 10,000 rows per table and then shows "10,000 or more". The clean-up count stops at 100,000 rows, and a run deletes at most the number shown.

== Privacy ==

This plugin does not track you and sends no telemetry. The log and settings hold counts only. A count keeps the user id of the administrator who made it for 15 minutes. Example post titles are shown on the screen and are not stored. Deleting spam and trashed comments removes personal data that the site already held.

== External services ==

This plugin does not connect to any external service. It sends nothing off your site. The "Learn more" links in the status header open a help page in a new tab, and only when you click them.

== Changelog ==

= 0.1.0 =
* First release. Shows which tables are the largest and what WordPress loads on every page, and cleans seven kinds of WordPress's own clutter after a count: old revisions (the newest 5 of each post are kept), auto-drafts older than 7 days, posts and comments in the trash longer than WordPress's trash window, expired transients, spam comments, and orphaned post, comment and term meta (rows whose post, comment or term no longer exists; rows with id 0 are never touched).
* Every clean-up starts with a Count, which deletes nothing and shows the number, the size and a few examples. A Delete then removes that number, in batches of up to 500 rows, with a progress bar, a Cancel button and a result for each run.
* A Log section lists what was removed, as counts only: no titles, no content and no user names.
* A status header at the top of the screen: green when nothing needs attention, amber when the autoload total is above WordPress's Site Health limit or table sizes cannot be read, and red when the last clean-up of a kind failed. Each line gives the cause and a fix, and some lines also link to a Learn more page.
* Autoload report: the total WordPress loads on every request and its 20 largest options, each with a guess at the plugin that wrote it.
* Before the first clean-up on a site you tick "I have a backup". The plugin makes no backup.
* A "When you delete this plugin" tick box keeps the settings and log if you want them. Deleting the plugin otherwise removes everything it stored. Deactivating stops a running clean-up and keeps everything.
* A Copy diagnostics block, on the screen and in Site Health → Info, with versions, settings, counts and recent log lines. It holds no content of your site and nothing is sent anywhere.
* On a multisite network, super administrators get Network Admin → Settings → Database Cleanup: every site with its table size, last counts and state. Count and clean one site at a time, or count and clean all sites, each from a count made in the last 15 minutes.
* Other plugins' tables and options are shown but never changed, except expired transients, which are cleaned like any other kind.
