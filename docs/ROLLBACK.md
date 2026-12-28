# Rolling back Performant Database Cleanup

This plugin deletes database rows when you press Delete. It makes no backup, so a backup taken before the first clean-up is the only way to get deleted rows back. Take one first.

## Going back to the previous zip

Version 0.1.0 is the first release, so there is no earlier zip to return to. For a later release, install the previous zip from the same place you got this one (WordPress.org or your download), replacing the current plugin. The plugin's settings, counts and log are kept on the site; nothing is converted, so an older version reads them as they are.

## What deactivating does

Deactivating stops a running clean-up after its current batch, removes any clean-up step still waiting to run, and marks every run idle. It keeps everything else: settings, counts, the log and the rows already deleted. It changes no post, comment, option or table.

## What deleting the plugin removes

Deleting the plugin removes the data below on each site, unless the "Keep this plugin's settings and log when the plugin is deleted" box at the bottom of Tools → Database Cleanup is ticked and saved.

- Options: `perfdbc_settings` (the revision age and number kept), `perfdbc_counts` (the last counts), `perfdbc_events` (the log), `perfdbc_jobs` (job state), `perfdbc_joblock_*` (job locks).
- Transients: the count tickets `perfdbc_ticket_*`, with their timeout rows.
- Scheduled work: any Action Scheduler actions in the group `perfdbc`, and any WP-Cron event whose hook starts with `perfdbc_job_`.

With the box ticked, the plugin still removes its pending scheduled work, so a deleted plugin leaves nothing scheduled. The Keep box's own setting (`perfdbc_keep_data`) stays, so a later reinstall still sees it.

On a multisite network, deleting the plugin does this on every site, except a site whose owner ticked the box.

## What the plugin never removes

Posts, comments, users, options, tables and files that WordPress or other plugins own. The plugin creates no tables. Its only deletions are the six kinds of WordPress clutter it cleans when you press Delete; its other writes are the settings, counts and log listed above. Content it deleted earlier cannot come back, and the plugin keeps no copy of it.

## Restoring deleted rows

1. Restore the database backup you made before the clean-up. This also restores the plugin's own log and counts as they were then.
2. Or, if you have no backup, the rows cannot be recovered from this plugin.
