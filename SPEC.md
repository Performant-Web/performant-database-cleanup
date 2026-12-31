# SPEC: Performant Database Cleanup

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-database-cleanup` (free on WordPress.org when checked 2026-12-25: the API answered "Plugin not found"; recheck before submission) |
| Status | built; 0.1.0 release gate (issue #111). Sections 7a, F7 and F8 are in 0.1.0 as well. |
| Category | site-health-performance |
| Last updated | 2026-12-28 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-database-cleanup.md` (figures of 2026-12-25) |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfdbc_` (options, hooks, REST, job names); namespace `Performant\DatabaseCleanup`; text domain `performant-database-cleanup` |

## 1. One-liner

See what is bloating your database, then clean old revisions, drafts, trash and expired transients in small safe batches, with a count first.

(138 characters.)

## 2. The problem and who has it

A WordPress database grows with every revision, auto-draft, spam comment and expired transient, and with options that load on every page. Owners want to know what is big before they delete anything. The cleaners that delete everything have drawn reviews saying they broke or emptied a site. The big suites hide the plain job behind a paid tier or inside a cache and minify suite.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner | See why the database is big and shrink it without risk | The screen says what is big in plain words, shows a count before any delete, and nothing of another plugin's goes missing |
| Developer or agency | Check a client's autoload size and clear core clutter in a minute | The autoload total and its 20 largest options are one click away; a clean-up on a large site does not time out |

## 3. Evidence: the pains we fix

First page of one- and two-star reviews, read 2026-12-25 (not a full count).

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | A clean-up broke or emptied the site: "Just killed my website!", "Ate my entire site", "Deleted my slider", "SITE DELETED" | [Advanced Database Cleaner reviews](https://wordpress.org/support/plugin/advanced-database-cleaner/reviews/?filter=1); [WP-Sweep reviews](https://wordpress.org/support/plugin/wp-sweep/reviews/?filter=1) | Only a fixed list of WordPress's own objects is ever deleted, never another plugin's data (F3, Must never 1 and 2) |
| P2 | Another plugin's data removed: "Removes other Plugins (Metaslider being just one)" | [WP-Optimize reviews](https://wordpress.org/support/plugin/wp-optimize/reviews/?filter=2) | Other plugins' tables and options are shown, never changed (F1, F2, Must never 2) |
| P3 | Basics held back in the free version: "The free version is useless", "Most features work only in pro version" | [Advanced Database Cleaner reviews](https://wordpress.org/support/plugin/advanced-database-cleaner/reviews/?filter=1) | The report and every clean-up in §7 are free and complete (§7) |
| P4 | No benefit, or a crash: "88MB DB before 91.5MB after"; "Temporarily crashed my website" | [WP-Sweep reviews](https://wordpress.org/support/plugin/wp-sweep/reviews/?filter=1); [WP-Optimize reviews](https://wordpress.org/support/plugin/wp-optimize/reviews/?filter=2) | The count and the size it frees are shown before the run, and the result after it; work is in small batches (F3, F4, §10) |

## 4. Competitors and our angle

Read on 2026-12-25 from the WordPress.org plugin API and the review pages; no plugin was installed and no plugin page's feature list was read (§15 item 4).

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [WP-Optimize](https://wordpress.org/plugins/wp-optimize/) | 1,000,000+ | 2026-12-03 | 4.8/5 (2,620) | Database clean-up inside a larger speed suite | Most low-star text is about its cache and minify side |
| [Advanced Database Cleaner](https://wordpress.org/plugins/advanced-database-cleaner/) | 100,000+ | 2026-12-10 | 4.9/5 (1,973) | Highly rated | Reviews say most features need the paid version |
| [WP-Sweep](https://wordpress.org/plugins/wp-sweep/) | 100,000+ | 2026-08-24 | 4.7/5 (138) | Free and light | Reviews report lost data and sites |
| [WP-DBManager](https://wordpress.org/plugins/wp-dbmanager/) | 50,000+ | 2026-12-10 | 4.4/5 (95) | Database management | 13% one- and two-star |
| [Optimize Database after Deleting Revisions](https://wordpress.org/plugins/rvg-optimize-database/) | 50,000+ | 2026-05-21 | 4.7/5 (181) | Revisions clean-up | Not read in detail |
| [Database Cleaner](https://wordpress.org/plugins/database-cleaner/) | 10,000+ | 2026-12-25 | 5.0/5 (150) | Highly rated | Not read in detail |

**Our angle in one sentence:** a report of what bloats the database first, then a short fixed list of WordPress's own clutter cleaned in small batches after a count, and never another plugin's data.

**Parity with the closest competitor's free version.** The closest in what it promises is WP-Sweep (free and light). Its free feature list was not read (no network in the drafting run; §15 item 4), so the rows below are what the category's users ask for in the reviews, marked as such. The developer does not build a "later" row.

| What users of the free cleaners expect (from reviews) | Ours (v0.1 / later / not doing) | Where (§ or F-number) |
| --- | --- | --- |
| Delete old post revisions | v0.1, keeping the newest few per post | F3 |
| Delete auto-drafts | v0.1 | F3 |
| Delete trashed posts and comments, and spam comments | v0.1 | F3 |
| Delete expired transients | v0.1 | F3 |
| Delete orphaned post, comment and term meta | v0.1: counted and shown, not deleted (F2). **v0.3:** deleted, as a seventh kind (§7b) | F2, §7b |
| Show table sizes | v0.1 | F1 |
| Show what loads on every page (autoload) | v0.1: total and the 20 largest, no switch | F1 |
| Delete "orphaned" options and tables of inactive plugins | not doing: this is how sites were broken (P1, P2) | §7 |
| Optimise tables (`OPTIMIZE TABLE`) | not doing: it locks tables and frees little on InnoDB (P4) | §7 |
| Scheduled clean-ups | not doing for now (decision on issue #131); revisit after feedback from the first users | §7 |
| **v0.2:** See every site of a network in one place | v0.2: read-only overview from the network admin | F7 |
| **v0.2:** Clean the sites of a network without opening each one | v0.2: network-wide runs, one site at a time, each from its own count | F8 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Database Cleanup |
| Tags (up to 5) | database cleanup, revisions, transients, autoload, optimize database |
| Other phrases for the readme | clean wordpress database; delete post revisions; delete expired transients; autoload options too large; database cleaner |

How these were chosen: people type "database cleaner", "optimize database" and "clean revisions" (research file); the name keeps `Database Cleanup` as the issue fixed it. Search volumes were not measured (factory `research/METHOD.md`, known limits).

## 6. Must never

On top of STANDARDS §1. Checked against §4: the other cleaners delete more kinds of data; these rules are stricter on purpose, because their one-star reviews are about what they deleted. None limits the core job, which is clearing WordPress's own clutter.

1. **Delete anything that is not on the list in F3.** Seven kinds of WordPress object, each defined in F3 and §7b. No other row, option, table or file is deleted, by any setting, filter or request.
2. **Touch another plugin's tables or options** (STANDARDS N9). They may be listed in the report; no query of ours writes to them. Expired transients are the one case that reaches into the options table: they are expired by WordPress's own definition and WordPress deletes them itself.
3. **Delete without a count shown first.** A run starts only from a count made in the last 15 minutes by the same user, and deletes at most that count (F4).
4. **Run unasked.** No scheduled or automatic clean-up (decision on issue #131). Nothing runs until an administrator presses the button.
5. **Run one long query.** Every delete is a batch of 500 or fewer rows and 20 seconds or less; every count is capped (§10; STANDARDS N8).
6. **Change autoload.** The report shows autoload; no button turns it off.
7. **Cost anything on a normal page load.** No query, script or style on the front end, and none on an admin screen that is not ours (§10).
8. **Send anything outside the site or store personal data** (§13).

## 7. Scope

What v0.1 does, all of it free.

| Capability | In v0.1 |
| --- | --- |
| Report: size of every table of this site, the biggest 20, and which are WordPress's own and which belong to something else | yes (F1) |
| Report: autoload total, its 20 largest options, with a guess at the owner | yes (F2) |
| Report: counts per clean-up kind, and a capped count of orphaned meta rows, in the report (deleted as kind (g), F9) | yes (F2) |
| Count (dry run) for each of seven kinds, with a few examples | yes (F3) |
| Delete in batches after a count, with progress, cancel and a result | yes (F4) |
| A log of what was removed (counts per kind) | yes (F5) |
| Copy diagnostics | yes (F6) |

**Not doing (v0.1), and why:**
- **Orphaned meta, term relationships and other "orphans":** counted only in v0.1. Decision on issue #131: deleting orphaned post, comment and term meta ships in v0.3 as the seventh kind (§7b). Term relationships and other orphans are not planned.
- **Another plugin's data** (unknown options, other tables, sessions, order drafts): shown, never deleted (Must never 1, 2).
- **`OPTIMIZE TABLE`:** locks tables and frees little on InnoDB.
- **Turning autoload off, with an undo list:** not doing (decision on issue #131). It can break another plugin (Must never 2 and 6), and WordPress 6.6 and later already stops autoloading large options by itself.
- **Scheduled clean-ups:** not for now (decision on issue #131). They break Must never 3 and 4. Revisit after feedback from the first users; if yes later, a Pro candidate: weekly, expired transients and spam only, each run capped at its own fresh count and logged.
- **WooCommerce-specific clean-up** (sessions, order drafts): not doing (decision on issue #131). It is another plugin's data (Must never 2), and WooCommerce has its own tools (WooCommerce → Status → Tools).
- **Network-wide runs:** v0.2 (§7a).
- **A backup:** none is made. A reminder is shown before the first real run (F4).
- **A settings page:** the two settings (revisions age and number kept) sit beside the count button.

### 7a. Scope of v0.2

**v0.2** is the second version, written from what §4, §7 and §11 mark **later**. It adds network-wide work only; the v0.1 text above is unchanged. All of it is free. **Decision on issue #111:** the network work (F7, F8) ships in 0.1.0 with the rest, so the readme's 0.1.0 entry describes it. Every later item not listed here needs a decision first and is not specified (see the PR that added this section, "Decisions for Mike").

| Capability | In v0.2 |
| --- | --- |
| Network admin screen: one row per site with its table size, last counts and job state, read-only | yes (F7) |
| Count and delete for the F3 kinds on one chosen site from the network screen, and "Count all sites" and "Delete all counted" one site at a time | yes (F8) |

**Not in v0.2:** the four items decided on issue #131: orphaned meta deletion (v0.3, §7b), and autoload switch, scheduled clean-ups and WooCommerce clean-up (not doing, §7). Must never 1, 4 and 6 still hold in full in v0.2.

### 7b. Scope of v0.3

**Decision on issue #131:** one addition, free. Nothing is built from this section until the planner files build issues for it.

| Capability | In v0.3 |
| --- | --- |
| Delete orphaned meta as a **seventh kind**: only `postmeta`, `commentmeta` and `termmeta` rows whose object id is not 0 and has no row in `posts`, `comments` or `terms` | yes (F9) |

**F9 Delete orphaned meta.** It follows F3 to F5 unchanged: a count first (capped, as F2 shows it today), then a run from that count by the same user within 15 minutes, with the backup reminder and the log. Rows are deleted with `delete_metadata_by_mid()` in batches of 500 or fewer. Rows with object id 0 are never touched. Must never 1 reads "seven kinds". Its tests are in the v0.3 table of §12.

## 8. User flows and acceptance criteria

1. **F1 See the tables.** Tools → Database Cleanup opens on the report; nothing is changed by looking at it.
   - [ ] Given a site, when the screen opens, then it lists this site's tables with size in MB and row estimate, biggest first (top 20, then "show all"), each marked "WordPress" or "Other (shown only)".
   - [ ] Given tables of another plugin and a table that does not start with the site's prefix, then the former are marked "Other" and the latter is not listed.
   - [ ] Given a large site (500 tables), when the screen opens, then the list comes from one query on `information_schema` and no table is counted row by row.
   - [ ] Given a user without `manage_options`, when opening the screen or the REST route, then access is refused.
2. **F2 See autoload and counts.** Same screen.
   - [ ] Given options with autoload on, when the screen opens, then it shows the total autoload size and the 20 largest options by size, each with a name, size and "Likely: <plugin>" when the name starts with an installed plugin's slug, labelled as a guess, else "Unknown".
   - [ ] Given a total over 800 KB, then the status header is amber with the cause and a "Learn more" link; below that it is green. (The threshold is the developer's to confirm against WordPress's own Site Health autoload test, §15 item 2.)
   - [ ] Given any option, then no control changes its autoload.
   - [ ] Given the seven kinds in F3, when the screen opens, then each shows a count from the last count run or "not counted yet", never a fresh count on page load.
   - [ ] Given orphaned `postmeta`, `commentmeta` and `termmeta` rows, then the F2 report shows each table's count capped at 10,000 ("10,000 or more"), and the report itself has no delete control.
   - [ ] Counting and deleting them as kind (g) follows F3 to F5 and F9, with the clean-up cap of 100,000.
3. **F3 Count one kind (the dry run).** Each kind has a "Count" button. The seven kinds, and nothing else:
   (a) revisions older than N days (default 30), keeping the newest M per post (default 5); (b) auto-drafts older than 7 days; (c) posts in the trash for longer than WordPress's trash window (`EMPTY_TRASH_DAYS`, default 30); (d) expired transients (and their timeout rows); (e) spam comments; (f) comments in the trash for longer than the same window; (g) orphaned meta, as defined in §7b.
   - [ ] Given 120 revisions of one post, N = 30 days all older, M = 5, when counting, then 115 are counted.
   - [ ] Given an auto-draft 6 days old and one 8 days old, then 1 is counted.
   - [ ] Given a post trashed 10 days ago with `EMPTY_TRASH_DAYS` 30, then it is not counted; at 31 days it is.
   - [ ] Given 3 expired and 2 live transients, then 3 are counted; given a persistent object cache with no transients in the database, then the screen says "Transients live in your object cache; nothing to clean here".
   - [ ] Given any count, then it is the result of a query capped at 100,000 rows; at the cap the screen says "100,000 or more" and a run deletes at most 100,000 and offers to count again.
   - [ ] Given a count, then the screen shows up to 5 examples (post title, date, type), the number of rows, and the size it should free when the database can tell (else nothing; no estimate is invented).
   - [ ] Given a count, then nothing has been deleted (a test compares row counts of every table before and after).
4. **F4 Delete after a count.** A "Delete N items" button appears only after a count, naming the kind and the number.
   - [ ] Given no count, or a count older than 15 minutes, or one made by another user, when a delete is requested (button or REST), then it is refused with "Count first".
   - [ ] Given a count of 1,200, when "Delete 1,200 items" is pressed, then a job deletes in batches of 500 or fewer and 20 seconds or less, shows progress, and stops at 1,200 even when more rows have since matched.
   - [ ] Given the first real run on this site, then a reminder "Deleted trash cannot be brought back. Make a database backup first." is shown and a tick box "I have a backup" is needed; later runs show the reminder without the box.
   - [ ] Given a run in progress, when "Cancel" is pressed, then it stops after the current batch, and the screen says how many were removed.
   - [ ] Given a run in progress and the owner leaves the screen, then it continues in the background and the screen shows its state when reopened; a second run of the same kind cannot start.
   - [ ] Given a post deleted by the run, then it is deleted through `wp_delete_post( $id, true )` (or the revision and comment equivalents), so its own meta, terms and hooks run; no `DELETE` is written by hand for posts or comments.
   - [ ] Given no `manage_options`, or a bad nonce, then nothing is deleted.
   - [ ] Given a failure in a batch, then the run stops, the log records the cause and a fix, and the status header turns red (STANDARDS N10).
5. **F5 See what was removed.** The log section of the screen.
   - [ ] Given a finished run, then the log has one line: date, kind, number removed, how it ended (done, cancelled, failed).
   - [ ] Given the log, then it holds counts only: no titles, no content, no user names (§13).
   - [ ] Given more than 500 lines or lines older than 180 days, then the oldest are removed.
6. **F6 Copy diagnostics.** One button on the screen and a block in Site Health → Info (CORE C8).
   - [ ] Given the button, then the block holds versions, the plugin's two settings, the seven counts, the autoload total and the last 20 log lines, with no option values and no titles.

7. **F7 (v0.2) See the network.** On a multisite network only: Network Admin → Settings → Database Cleanup, for super administrators. Nothing is changed by looking at it.
   - [ ] Given a network of 30 sites, when the screen opens, then it lists 20 sites a page, each with the site's table size in MB (from one `information_schema` query for the network's tables, grouped by site prefix), the last counts per kind as stored by that site's own screen (or "not counted yet"), and the state of that site's job (idle, running, failed).
   - [ ] Given a site that has never opened its own screen, then its row says "not counted yet" and no count is run on page load.
   - [ ] Given a network with one site (or a single-site install), then the network menu item does not exist.
   - [ ] Given a user who is a site administrator but not a super administrator, when opening the network screen or its REST routes, then access is refused.
   - [ ] Empty state: given no site has a stored count, then the screen says "No counts yet. Press Count all sites." Error state: given no access to `information_schema`, then sizes show "unknown" and the counts still show. Loading state: each row shows a placeholder until the report answers.
   - [ ] Given each row, then a link opens that site's own Tools → Database Cleanup screen.
8. **F8 (v0.2) Count and clean from the network.** Same screen. Super administrators only; each site is handled alone.
   - [ ] Given a row, when "Count" is pressed for a kind, then the count runs on that site only, capped as in F3, and the ticket is stored on that site (kind, number, cutoff, user, expiry as in §9).
   - [ ] Given "Count all sites", then the sites of the current page are counted one at a time, one kind per request, never in one long query (Must never 5); the screen shows progress and "Cancel".
   - [ ] Given a count on a site, when "Delete N items" is pressed for that site and kind, then the rules of F4 apply unchanged: a ticket under 15 minutes old, made by the same user, the reminder and the "I have a backup" tick box (once per network, stored per site as in F4), and at most N rows.
   - [ ] Given "Delete all counted", then one job per site with a valid ticket is started, one site at a time (the next starts when the previous ends), each stopping at its own ticketed number; a site with no valid ticket is skipped and named in the result.
   - [ ] Given a failure in one site's job, then that site is marked failed with the cause and a fix, and the others carry on.
   - [ ] Given a run in progress and the super administrator leaves the screen, then it continues in the background and the screen shows each site's state when reopened; a second run of the same kind on the same site cannot start.
   - [ ] Given the run on a site, then it deletes only that site's rows, through the same WordPress functions as F4 with that site current; no other site's rows or tables change, and no custom `DELETE` is written for posts or comments.
   - [ ] Given a bad nonce or no super administrator capability, then nothing is counted or deleted. Each finished run writes one line to that site's own log (F5).

## 9. Design

**Components** (CORE.md components excluded; they are used as named):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 1 | `Report\Tables` | Table names, sizes and row estimates from one `information_schema` query; marks WordPress's own tables | none |
| 2 | `Report\Autoload` | Autoload total and the 20 largest options; the owner guess; the amber threshold | none |
| 3 | `Report\Orphans` | Capped counts of orphaned post, comment and term meta (show only) | none |
| 4 | `Kinds\Kind` | The interface of one clean-up kind: criteria, capped count, examples, one batch of ids | none |
| 4a | `Kinds\Posts` | The capped count, examples and ids queries the post kinds (5–7) share, on a kind's prepared criteria | none |
| 4b | `Kinds\Comments` | The capped count, examples and ids queries the comment kinds (9–10) share, on a kind's prepared criteria | none |
| 5 | `Kinds\Revisions` | Kind (a) | 4 |
| 6 | `Kinds\AutoDrafts` | Kind (b) | 4 |
| 7 | `Kinds\TrashedPosts` | Kind (c) | 4 |
| 8 | `Kinds\ExpiredTransients` | Kind (d), including the object-cache case | 4 |
| 9 | `Kinds\SpamComments` | Kind (e) | 4 |
| 10 | `Kinds\TrashedComments` | Kind (f) | 4 |
| 11a | `Kinds\OrphanedMeta` | Kind (g), orphaned meta, v0.3 | 4 |
| 11 | `Count\Ticket` | Stores a count (kind, number, cutoff time, user, expiry) and checks it on delete | 4 |
| 12 | `Run\Cleaner` | The batch callback for the job runner: takes ids from a kind, deletes through WordPress functions, stops at the ticket's number | 4, 11, C5 |
| 13 | `Run\Reminder` | The first-run backup reminder and its stored flag | none |
| 14 | `Admin\Screen` | The one screen: status header, report, counts, buttons, log, copy diagnostics | 1, 2, 3, 11, 12 |
| 14a | `Admin\Runs` | The clean-up rows' Delete, progress and Cancel, and the Log section | 11, 12, C5, C6 |
| 14b | `Admin\KeepData` | The "Keep data" tick box at the bottom of the screen (a plain `admin-post.php` form, option `perfdbc_keep_data`) | 16 |
| 15 | `Admin\Rest` | Routes below | 1, 2, 3, 11, 12 |
| 16 | `Lifecycle` | Requirement check, activation, uninstall | C12 |
| 17 | `Network\Overview` | **v0.2.** One page of sites: sizes from one `information_schema` query, each site's stored counts and job state (read only, no count run) | 1 |
| 18 | `Network\Sites` | **v0.2.** Runs a count or a job in one site's context (switches to the site, calls components 4 to 12, switches back); queues sites one at a time | 4, 11, 12, C5 |
| 19 | `Admin\NetworkScreen` | **v0.2.** The network screen (F7, F8): rows, buttons, progress, cancel | 17, 18 |
| 20 | `Admin\NetworkRest` | **v0.2.** The network routes below | 17, 18 |

**Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Revisions age (days) and number kept per post | option `perfdbc_settings`, autoload off | 30 and 5 | Yes |
| Last counts per kind (number, time) | option `perfdbc_counts`, autoload off | empty | Yes |
| The count ticket of each kind (number, cutoff, user id, expiry) | transient `perfdbc_ticket_<kind>`, 15 minutes | none | Yes |
| First-run reminder done | key `reminder_done` inside the option `perfdbc_settings` (autoload off; read by the screen on opening, so no extra query) | off | Yes |
| Log of runs (date, kind, number, result) | CORE C6 event log: option `perfdbc_events`, autoload off; retention 180 days, hard cap 500 rows | empty | Yes |
| Job state | CORE C5: option `perfdbc_jobs`, and `perfdbc_joblock_<name>` while a step runs, autoload off | none | Yes |

No custom table of our own beyond what C5 and C6 use. The ticket holds the id of the administrator who counted it; it lives 15 minutes and is not exported.

**Hooks and REST** (all `manage_options`, nonce through the REST `X-WP-Nonce`, JSON-schema args, STANDARDS §3):

| Method and path | Does |
| --- | --- |
| `GET perfdbc/v1/report` | Tables, autoload and last counts (F1, F2) |
| `POST perfdbc/v1/count` | `kind`; runs the capped count and stores the ticket (F3) |
| `POST perfdbc/v1/run` | `kind`; starts the job from a valid ticket (F4) |
| `POST perfdbc/v1/cancel` | Stops the running job (F4) |
| `GET perfdbc/v1/status` | Job progress and the log (F4, F5) |

**v0.2 routes** (network only; capability `manage_network_options`, nonce, JSON-schema args; the single-site routes above are unchanged):

| Method and path | Does |
| --- | --- |
| `GET perfdbc/v1/network/overview` | `page`; one page of sites, each with `reminder_done`, and `queue`, where the network queue stands (F7, F8) |
| `POST perfdbc/v1/network/count` | `site`, `kind`; counts on that site and stores its ticket (F8) |
| `POST perfdbc/v1/network/run` | `site` and `kind`, or `all` with `sites` (the current page, at most 20) for every kind with a valid ticket there; `backup_confirmed` when a site it would start has not had its first run (one tick for the request, stored on each started site, F4); starts jobs one site at a time (F8) |
| `POST perfdbc/v1/network/cancel` | Stops the running job and the queue (F8) |

v0.2 stores no new data: counts, tickets, jobs and logs stay in each site's own options (the table above), and the network screen reads them. Uninstall (§14) is unchanged. For developers: filters `perfdbc_batch_size` (can only lower it, never above 500), `perfdbc_kinds` (can only remove kinds; adding a kind is refused, Must never 1).

**Admin UI:** one submenu, Tools → Database Cleanup. The status header (green, amber or red with cause and fix), then four sections: the tables, autoload, clean-up (one row per kind with Count, the number, Delete, examples), and the log. Empty, loading and error states for each list. No dashboard widget, no admin-bar item, no notice outside the screen.

**Component → flows map** (QUALITY.md §8, item 6):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Report/Tables` | F1 | administrator |
| `src/Report/Autoload`, `src/Report/Orphans` | F2 | administrator |
| `src/Kinds/*` | F3, F4 | administrator |
| `src/Count/Ticket` | F3, F4 | administrator, editor (refused) |
| `src/Run/Cleaner` | F4, F5 | administrator |
| `src/Run/Reminder` | F4 | administrator |
| `src/Admin/Screen` | F1 to F6 | administrator |
| `src/Admin/Rest` | F1 to F4 | administrator, editor (refused), subscriber (refused) |
| `src/Lifecycle` | F6, §14 | administrator |
| `src/Network/*`, `src/Admin/NetworkScreen`, `src/Admin/NetworkRest` | F7, F8 | super administrator; site administrator, editor and subscriber (refused) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| Any admin screen but ours | +0 queries, +0 assets | a test |
| Our screen, opening | ≤ 8 queries; no count query and no write; assets only here | a test counting queries |
| One count | one query per kind, capped at 100,000 rows (a `LIMIT` inside the count); ≤ 2 s on the large fixture (judged nightly) | PHPUnit for the query shape; nightly for time |
| Tables report | one `information_schema` query | a test |
| Autoload report | two queries (the total, the top 20) | a test |
| **v0.2:** Network screen, opening | ≤ 6 queries for the page plus one stored-option read per listed site (20 a page); one `information_schema` query; no count query, no write, no switching of site for a count; assets only on that screen | a test counting queries on a 30-site fixture |
| **v0.2:** Network count or run | one site at a time; each site obeys the count and batch budgets below; a request never touches two sites | PHPUnit |
| **v0.2:** Any other screen, and the front end | +0 queries, +0 assets, as above | `FrontendBudgetTest` |
| Background work | batches of ≤ 500 rows and ≤ 20 s; a memory guard stops a batch above 80% of `WP_MEMORY_LIMIT` and resumes | PHPUnit on the large fixture |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: any plugin that stores revisions, transients or comments; a persistent object cache (the transient kind then reports nothing to clean); Action Scheduler (used by C5 when present).
- Multisite: per site only. Each site's screen reports and cleans that site's tables; network administrators open it from the site's own admin. A network-wide run is later.
- Block editor, classic editor, shortcodes, widgets: none of ours.
- WooCommerce: HPOS and block checkout are not touched. WooCommerce orders and their tables are never cleaned (Must never 1). The count of trashed posts covers only post types WordPress itself lists as trashable and excludes `shop_order`, `shop_order_refund` and `attachment` (media files are not posts for this kind; F3 test). Auto-drafts exclude the two order types, and comment kinds exclude WooCommerce order notes (`comment_type` `order_note`).
- Posts under legal hold or custom post types with their own retention: the kinds act on the post types registered with `show_ui` true and on the `revision` and `auto-draft` types, and no other (decided here so a custom type of another plugin is not removed; §15 item 3).

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, Must never 1 | PHPUnit `ListIsClosedTest` | After every kind runs on a fixture with another plugin's tables, options, products, orders and custom post types, the row counts of all of them are unchanged |
| P2, Must never 2 | PHPUnit `OtherPluginsUntouchedTest` | No write query touches a table not in WordPress's table list; only expired transient rows are deleted from options |
| P3 | PHPUnit `NoPaidGateTest` | Every feature works with no key or account |
| P4, F3, F4 | PHPUnit `CountVersusDeleteTest` | The number deleted equals the count shown and never more |
| F1 | PHPUnit `TablesTest`; Playwright `report.spec` | Sizes and marks are right; one query |
| F2 | PHPUnit `AutoloadTest` | Total and top 20 are right on a fixture; the guess is labelled; no control changes autoload |
| F3 | PHPUnit `KindsTest` (one case per kind, including the boundaries in §8) | Criteria and caps hold; a count writes nothing |
| F4, Must never 3 | PHPUnit `TicketTest`; Playwright `delete.spec` | No ticket, an old ticket or another user's ticket refuses the run; the run stops at the ticketed number |
| F4, Must never 5 | PHPUnit `BatchTest` on the large fixture (100,000 revisions) | No batch over 500 rows or 20 s; the run resumes after the memory guard stops it |
| F4 | PHPUnit `WordPressApiTest` | Deletion goes through `wp_delete_post` and `wp_delete_comment`, and their hooks fire |
| F4 | Playwright `cancel-and-resume.spec` | Cancel stops after a batch; reopening shows a running job |
| F5, §13 | PHPUnit `LogTest` | Lines hold counts only; cap and retention apply |
| F6 | PHPUnit `DiagnosticsTest` | The block holds no option values and no titles |
| Must never 4 | PHPUnit `NoScheduleTest` | No cron event or Action Scheduler action of ours exists except a running job started from a button |
| Must never 7 | PHPUnit `FrontendBudgetTest` | No asset or extra query on the front end or on another admin screen |
| Security | PHPUnit `RestPermissionTest` | Every route refuses guests, subscribers and editors, and a missing nonce |
| §14 | PHPUnit `LifecycleTest` | Deactivate keeps data; uninstall leaves no option, transient or event of ours (leftover scan) |

**v0.2 tests:**

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| F7 | PHPUnit (multisite) `NetworkOverviewTest` | One page of 20 sites; sizes from one query; stored counts shown; no count run; a single-site install has no network item |
| F7, Security | PHPUnit (multisite) `NetworkPermissionTest` | The network screen and routes refuse site administrators, editors, subscribers, guests and a missing nonce |
| F8, Must never 3 | PHPUnit (multisite) `NetworkTicketTest` | No ticket, an old ticket or another user's ticket on a site refuses that site's run; a run stops at the ticketed number |
| F8, P1, P2 | PHPUnit (multisite) `NetworkIsolationTest` | A run on site A changes no row or table of site B or of the network tables; the site is switched back after every call, including after an error |
| F8 | PHPUnit (multisite) `NetworkQueueTest` | "Delete all counted" runs one site at a time, skips sites without a ticket, carries on after a failed site |
| F8, Must never 4 | PHPUnit `NoScheduleTest` (extended) | The network queue schedules nothing except the steps of a job started from a button |
| F7, F8 | Playwright `network.spec` | The network screen lists sites, counts one and deletes it after the count |
| §10 | PHPUnit `NetworkBudgetTest` | The opening query count holds on 30 sites |

**v0.3 tests** (orphaned meta, the seventh kind, §7b):

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| F3 (g), F9 | PHPUnit `OrphanedMetaTest` (`tests/phpunit/Kinds/`) | Only `postmeta`, `commentmeta` and `termmeta` rows with a non-zero object id and no parent row are counted; object id 0 is never counted; the count is one query with the cap inside it |
| Must never 1, F9 | PHPUnit `ListIsClosedTest` (extended) | After a run of all seven kinds, every row outside the list is unchanged and the orphaned meta is gone; object id 0 rows survive |
| Must never 2, F9 | PHPUnit `OtherPluginsUntouchedTest` (extended) | No write query touches a table outside WordPress's list; orphaned meta is removed from `postmeta`, `commentmeta` and `termmeta` only |
| F4, F9 | PHPUnit `CountVersusDeleteTest` (extended) | The orphaned meta deleted equals the count shown and never more |
| F9 | PHPUnit `WordPressApiTest` (extended) | Orphaned meta is deleted through `delete_metadata_by_mid()`, so its hooks fire |
| F8, F9, Must never 1 | PHPUnit (multisite) `NetworkIsolationTest` (extended) | An orphaned meta run on site A changes no row or table of site B or of the network tables |
| Must never 5, F9 | PHPUnit `LargeData` cases (`LargeCountTest`, `LargeRunTest`) on the large fixture | The orphaned meta count stops at its cap; no delete batch is over 500 rows or 20 s |
| F9 | Playwright `delete.spec` (orphaned meta case) | The row is counted, the run deletes the counted rows, the log line is written, and a row with object id 0 survives |

Edge cases to test: no revisions at all; a post with exactly M revisions; a revision whose parent is in the trash; an auto-draft that is the only content a user has; a persistent object cache; an options table of 500,000 rows (autoload query shape); a database user without access to `information_schema` (the report says so and still shows counts); multisite subsite; a run that matches more rows than the ticket; two administrators pressing the buttons at once; a theme or plugin that hooks `before_delete_post` and fails.

## 13. Privacy, security and outside connections

- **External requests:** none. No telemetry. Nothing leaves the site.
- **Personal data stored:** none in the log or settings (counts only). The ticket holds an administrator's user id for 15 minutes. The report may display post titles as examples to an administrator; they are not stored. No exporter or eraser is needed. Deleting spam and trashed comments removes personal data the site already held; the tool does not copy it anywhere.
- **Security:** capability `manage_options` and a nonce on every request; `kind` is checked against the closed list; table names come from `$wpdb->tables()` and `information_schema` rows filtered by the site's prefix, never from input; every query goes through `$wpdb->prepare()` where it has a value; output escaped late.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** a requirement check that shows a notice on the Plugins screen, and does nothing else, when WordPress or PHP is too old. Nothing is counted or deleted on activation.
- **Upgrade:** option names never change; a later version adds, never renames. No upgrade is needed from 0.1.
- **Deactivate:** stops any running job (stop flag set, pending steps removed, job state marked idle) and keeps the settings, counts and the log.
- **Uninstall:** removes our options, transients, job state and log lines, unless "Keep data" is ticked (section "When you delete this plugin" on the screen; unticked by default). With it ticked, only pending steps are removed: a deleted plugin leaves no work scheduled. Content cleaned earlier cannot return; nothing about it is stored. Posts, comments, options and tables of the site are never touched by uninstall.

## 15. Open questions

1. The cheapest correct capped query for each kind on a table of a million rows, especially "keep the newest M revisions per post". Resolved by the developer, with a test on the large fixture, in the first PR.
2. The autoload amber threshold, and whether WordPress core's Site Health autoload test (6.6 and later) exposes a function or query to reuse. Resolved by the developer, who records the figure and its source in the readme.
3. Which post types the kinds act on (§11). Resolved by the developer against the current WordPress release; the planner records it in the issue's Decisions block.
4. The free and paid split of the competitors above, beyond their review text, was not read (the drafting run had no network). Resolved by the planner before the issues are cut, by reading each plugin's page.
5. How long a 500-row batch takes on cheap hosting. Resolved by the ci repo's large-fixture test; the budget in §10 is checked there.
6. **v0.2:** Whether a Site Health block or Copy diagnostics (F6) should also carry a network summary. **Decided on issue #131: no.** Each site's own diagnostics block already carries its counts and log, and a network-wide block would read every site's options.
7. **v0.2:** The best way to list the network's tables by site (`information_schema` grouped by the `{prefix}{blog_id}_` prefix) on a network of thousands of sites, and the page size. Resolved by the developer with a test on a large fixture; 20 is the starting figure.
8. **v0.2:** Whether the backup reminder of F4 is asked once for the network or once per site. F8 says per site as stored; confirm before building.

## 16. Sources

- Factory `research/performant-database-cleanup.md`: WordPress.org API `plugin_information` and `query_plugins`, and the review pages `/support/plugin/<slug>/reviews/?filter=1` and `filter=2` for advanced-database-cleaner, wp-optimize and wp-sweep, all 2026-12-25.
- WordPress developer documents for `wp_delete_post`, `wp_delete_comment`, `EMPTY_TRASH_DAYS` and the Transients API, to be read by the developer (§15).
