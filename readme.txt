=== Performant Database Cleanup ===
Tags: database cleanup, revisions, transients, autoload, optimize database
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See what is bloating your database, then clean old revisions, drafts, trash and expired transients in small safe batches, with a count first.

== Description ==

Performant Database Cleanup adds a screen under Tools → Database Cleanup. It shows your database tables with their sizes, and what WordPress loads on every page (autoload) with the 20 largest options. Looking at the screen changes nothing.

You can count old revisions, auto-drafts, trashed posts, expired transients, spam comments and trashed comments before anything is cleaned. A count shows the number, the size of the text in those rows and a few examples, and deletes nothing. Orphaned post, comment and term meta can be counted too; this version only counts them.

After a count you can delete that number of items. The clean-up runs in batches with a progress bar and a Cancel button, and a Log section lists what was removed (counts only).

Only six kinds of WordPress's own clutter are ever deleted: revisions older than 30 days (the newest 5 of each post are kept), auto-drafts older than 7 days, posts and comments in the trash for longer than WordPress's trash window, expired transients, and spam comments. Another plugin's tables and options are shown on the screen and are never changed. Nothing runs on a schedule, so every clean-up starts when you click a button. No backup is made, so make one before you clean. WooCommerce orders are never cleaned. OPTIMIZE TABLE is not run, because it locks tables and frees little on InnoDB.

== Frequently Asked Questions ==

= Why does the screen turn amber for autoload? =

Options marked to load on every request are read from the database on every page. The screen turns amber when their total is above 800,000 bytes (about 781 KB), the figure WordPress's own Site Health autoload test uses (a site can change it with the `site_status_autoloaded_options_size_limit` filter). The status header at the top of Tools → Database Cleanup shows this line with a Learn more link.

= What happens when I delete the plugin? =

Deleting the plugin removes everything it stored: its settings, counts, job state, log and temporary counts, and any clean-up step still waiting to run. Your posts, comments, other options and tables are never touched. To keep the settings and log, tick "Keep this plugin's settings and log when the plugin is deleted" at the bottom of Tools → Database Cleanup and click Save. Deactivating the plugin stops a running clean-up and keeps everything.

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

= Why are orphaned meta rows only counted? =

Orphaned post, comment and term meta is counted and shown, but it is never deleted in this version.

== Privacy ==

This plugin does not track you and sends no telemetry. The log and settings hold counts only. A count keeps the user id of the administrator who made it for 15 minutes. Example post titles are shown on the screen and are not stored. Deleting spam and trashed comments removes personal data that the site already held.

== External services ==

This plugin does not connect to any external service.

== Changelog ==

= 0.1.0 =
* A status header at the top of the screen: green when nothing needs attention, amber for a large autoload total or unreadable table sizes, red when the last clean-up of a kind failed, each with its cause, a fix and a Learn more link.
* New backup reminder above the Clean up table. Before the first clean-up on a site you tick "I have a backup"; later runs show the reminder without the box. No backup is made.
* New "When you delete this plugin" section with a Keep data tick box. Deleting the plugin removes all its data unless the box is ticked; deactivating stops a running clean-up and keeps the settings and log.
* New Copy diagnostics block at the bottom of the screen and in Site Health → Info: versions, settings, counts and the last log lines, with no content of your site. Nothing is sent anywhere.
* In development.
* The Clean up section now has a Delete button after a count, with progress, Cancel, the result of each run and a Log section of what was removed (counts only).
* New Clean up section with a Count button for each kind, examples, the two revision settings and counts of orphaned data. Counting deletes nothing.
* Groundwork for the clean-up counts: old revisions (keeping the newest 5 of each post), auto-drafts older than 7 days and posts in the trash longer than WordPress's own limit are counted in capped queries that read only. Nothing is deleted yet.
* Groundwork for three more counts: expired transients (with their timeout rows; on a single site also expired site transients), spam comments, and comments in the trash longer than WordPress's own limit. WooCommerce order notes are never counted. With a persistent object cache and nothing in the database, the count says so. Nothing is deleted yet.
* New screen under Tools → Database Cleanup with the Tables and Autoload sections, and a read-only REST report for administrators.
* Deactivating stops the plugin's scheduled work and keeps its settings; deleting the plugin removes everything it stored (options, transients, scheduled events) on every site, unless that site chose to keep the data.
* The autoload report: the total WordPress loads on every request, its 20 largest options with a guess at the plugin that owns each, and a green or amber level against WordPress's own Site Health limit.
