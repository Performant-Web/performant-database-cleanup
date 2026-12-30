# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Report\Tables`, `Report\Autoload`, `Report\Orphans` and the screen's report sections (F1, F2). Milestone 2: `Kinds\Kind` and the six kinds, `Count\Ticket` and the count (F3). Milestone 3: `Run\Cleaner` with batches, cancel and the log of counts, `Admin\Rest` (F4, F5); the two tests named in the spec that guard a wrong criterion come first. Milestone 4: `Run\Reminder`, the status header, Copy diagnostics, the large-data, multisite and uninstall suites (F6, §14).

**Then: v0.2** (SPEC §7a, the rows marked **v0.2** in the parity table). Issues for v0.2 do not wait for a release of v0.1.

**Build order (v0.2):** Milestone 5: `Network\Overview`, `Admin\NetworkScreen` (read only) and the network permission test (F7). Milestone 6: `Network\Sites`, `Admin\NetworkRest`, the one-site-at-a-time queue, and the isolation and ticket tests, which come first (F8).

**Then: v0.3** (SPEC §7b): deleting orphaned post, comment and term meta as a seventh kind (F9). Banked work, `priority:3`.

**Decided against (issue #131):** turning autoload off, scheduled clean-ups (revisit after feedback from the first users), WooCommerce-specific clean-up, and a network summary in Site Health or Copy diagnostics. Not planned.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
