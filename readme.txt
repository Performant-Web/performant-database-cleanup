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

Performant Database Cleanup is in development and not yet released.

== Frequently Asked Questions ==

= Why does the screen turn amber for autoload? =

Options marked to load on every request are read from the database on every page. The screen turns amber when their total is above 800,000 bytes (about 781 KB), the figure WordPress's own Site Health autoload test uses (a site can change it with the `site_status_autoloaded_options_size_limit` filter).

== Changelog ==

= 0.1.0 =
* In development.
* Deactivating stops the plugin's scheduled work and keeps its settings; deleting the plugin removes everything it stored (options, transients, scheduled events) on every site, unless that site chose to keep the data.
* The autoload report: the total WordPress loads on every request, its 20 largest options with a guess at the plugin that owns each, and a green or amber level against WordPress's own Site Health limit.
