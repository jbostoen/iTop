# Case log entries as database records: status

Branch: `caselog-entries` (based on `support/3.2`).
Design documents (outside the repository): `C:\personal\claude-plans\ormCaseLog\analysis-and-options.md` and `implementation-plan.md`.

Decisions that drive the work:

- One record per entry in `priv_caselog_entry` (class `CaseLogEntry`), no rights of their own, they follow the host object.
- One-time migration, no dual-write. The migration is implemented last.
- Global search finds hits in entries and shows them for hosts the user may read.
- No issue is referenced on this branch (explicit decision).

Work in progress: until the attribute, write hook and search steps are done the branch is not usable in a running iTop (the attribute still loads the legacy columns). Commits are grouped by topic, not by working state.

Verification so far: `php -l` only, plus the standalone tests listed per step. Nothing has been run inside a live iTop and no setup run has been done on this branch. Every item marked "done" below means written and syntax checked, not exercised end to end, unless stated otherwise.

## Implemented

- Class `CaseLogEntry` (core/caselogentry.class.inc.php, `date` nullable for migrated text without date), table `priv_caselog_entry`, index on host id, host class and attribute code (host id first, class name and attribute code with a 24 character prefix only, so reading one log does not read the rows of the other logs of the host). Host class and attribute code stay plain strings: an enum would need a table alteration whenever an extension adds a class or log. No `grant_by_profile`. Registered in `core/cmdbobject.class.inc.php` and the composer classmaps.

- `ormCaseLog` rewritten: lazy value bound to host class, id and attribute code, pending entries kept in memory until the host is written, `DBWrite()` and `DeleteForHost()` for persistence, paging method `GetSavedEntriesPage()`, `GetIndex()` synthesised for compatibility (deprecated). Legacy text and index are read by `ormCaseLogLegacyReader` (used by the constructor and, later, the migration).
  - Verified by a standalone parity script (stubs for iTop helpers, not a live iTop): the original class from `support/3.2` and the new one give identical `GetText`, `GetAsArray`, `GetForJSON`, `GetAsPlainText`, `GetAsEmailHtml`, `GetAsSimpleHtml`, `GetLatestEntry`, `GetEntryAt`, `GetIndex` for mixed formats, multi-byte text, 400 entries, historical index variants. 479 checks pass. Script: `C:\personal\claude-plans\ormCaseLog\parity-test
un.php`.
  - Intended differences: an empty log is now `IsEmpty()` true (before: only a null text was empty); a migrated text without structure counts as one entry; `GetAsHTML()` now also shows the "initial value" block when other entries exist (before it was built but never added); `AddLogEntry()` has a fourth optional `$sDateTime` parameter.
  - Not covered by the parity script: `GetAsHTML()` (UI blocks), everything that touches the database (`DBWrite`, loading, paging).

- `AttributeCaseLog` (core/attributedef.class.inc.php): no columns on the host table (`GetSQLColumns`, `GetSQLExpressions`, `GetSQLValues` empty, `IsBasedOnDBColumns` and `LoadFromClassTables` false). It uses the generic hooks `DBObject` already has for values stored outside the host table (the ones custom fields use): `ReadExternalValues` creates the lazy bound log when an object is loaded, `WriteExternalValues` saves the pending entries inside the host transaction (insert and update), `DeleteExternalValues` is the delete cascade. No change was needed in `DBObject`.
  - Change detection no longer reads the text: `Equals`, `Fingerprint`, `IsNull` use the pending state or the entry count. `MakeRealValue` binds values built from JSON or text to the host they are assigned to. `FromLegacyColumns()` and `GetLegacySQLColumns()` exist for the migration.
  - The attribute search type is now raw, so the attribute is left out of the global full text condition and the search form until the search step is done. Until then global search does not look inside case logs.

- History and activity panel: `CMDBChangeOpSetAttributeCaseLog` has a new `entry_id` (set from the latest saved entry, used by `GetDescription()` with a fallback on the old `lastentry` position for changes recorded before). `GetAsArray()` now also returns `origin` and `change_id` per entry, and `ActivityPanelFactory` uses the origin of the entry instead of the positional join with `CMDBChange` (join and its "counts do not match" debug message removed).

- Global search (core/caselogsearch.class.inc.php, `DBObjectSearch::AddCondition_FullText*`, `pages/ajax.render.php`):
  - `CaseLogMatchExpression`: SQL `EXISTS` sub query on the entries table, correlated with the host key, restricted to the host class and its child classes and to the case log attributes the user may read. It is part of the condition of the host search, so a host that is not visible to the user cannot match (organisation scope and profile grants apply to the host query as before).
  - After the result list of a class, `CaseLogSearchHelper::RenderHits()` shows the matching entries (attribute, date, author, excerpt with the needles highlighted) under the objects found. The hosts are re-read with the user permissions before anything is shown; unreadable attributes are not searched. Done for the normal search and for the "broaden the search" operation.
  - New dictionary key `UI:Search:CaseLogHits` in all core UI dictionaries (English, and English with the `~~` marker in the other languages, the usual core convention for strings to translate).
  - Verified by a standalone script for the pure parts (SQL text of the expression, LIKE escaping, excerpt building and escaping): `C:\personal\claude-plans\ormCaseLog\parity-test\search.php`, 10 checks. Not verified: the SQL running against MariaDB, the query builder translation of the expression, the rendering in the page.
  - Known limits: the hit links to the object, not to the entry (the activity panel has no entry anchors); several words must all be found in the same object but may be in different entries; no full-text index, the search is a `LIKE` on `message`.

- Migration (core/caselogmigration.class.inc.php), called from `StructureInstaller::AfterDatabaseCreation` in itop-structure, so it runs in setup after the structure update:
  - Finds every case log attribute that still has its legacy columns (text and index) in the table of the class that declares it. iTop's structure update only suggests dropping undeclared columns, it does not drop them (checked in `MetaModel::DBCheckFormat`), so the legacy data is still there when the migration runs. The legacy columns are only read, never modified or dropped: they stay as a frozen copy.
  - Reads in batches of 200 hosts ordered by id (read only SQL), skips hosts that already have entries for the attribute (safe to run again), writes the entries with the ORM (`DBInsertNoReload`) inside one transaction per host, reads them back and compares message and order; any difference raises an exception and stops the setup (legacy data untouched).
  - A log whose index does not describe the text (including an index cut at the old 65,535 byte limit, a corrupt serialization) becomes one single entry holding the whole text, flagged `{"migration":"unparsed"}`, listed in the setup log as a warning.
  - Authors that do not exist anymore are stored with an empty user id (the name is kept). Dates come from the legacy timestamps.
  - History: each `CMDBChangeOpSetAttributeCaseLog` gets its `entry_id` from the legacy position (`lastentry`); the entry gets `change_id` and `origin` from the first change that created it. Positions that do not exist are counted as unmapped in the report.
  - A completion marker (`DBProperty` `caselog_entries_migration`) is stored at the end; `CaseLogMigration::Run(true)` is a dry run that parses and counts without writing.
  - Verified by a standalone script for the parsing part (19 checks: 450 entries, text round trip, inconsistent index, corrupt serialization, no index, `DateTime` variant): `C:\personal\claude-plans\ormCaseLog\parity-test\migration.php`. Not verified: the SQL, the inserts, the read back and the history mapping against a real database, and the time it takes on large data.

- Clone: `DBObject::DBClone()` gives the clone its own copy of every case log (`ormCaseLog::CopyAsNew()`: same entries, new records, not linked to the original change), marked as touched so it is written with the clone. The copy is a separate value, so the original object is not rebound. Copy logic checked by the standalone script (484 checks); the write itself not run against a database.
- Class rename: `ModuleInstallerAPI::RenameClassInDB()` also updates `host_class` of the entries (entries refer to their host by class name). The history (`objclass` of change operations) is not updated by that helper either, which is existing behaviour.

## Decisions on the entry table index

- Index `(host_id, host_class, attcode)`: reading one log is an exact lookup and does not read the rows of the other logs of the same host (public and private log). Host id first because it is the most selective column. Class name and attribute code use a 24 character prefix (`AttributeCaseLogHostClass`, `AttributeCaseLogAttCode`), the full values are compared on the row. About 200 bytes per index row.
- One index only: a second index would be redundant and would add cost to every write.
- Enums for host class and attribute code were considered and postponed. Classes and attribute codes only change when setup recompiles the model, and adding an enum value at the end is a cheap change, so growth is not the problem. The gain is size only: about 10 instead of 200 bytes per index row (data rows hardly change, VARCHAR stores the real length).
- Why postponed: when an extension is removed (or drops a case log), rows keep a value that is no longer in the enum and the structure update of the table fails in strict mode, which would block upgrades. A safe version needs an enum made of the model values plus the values still present in the table (database read while building the table definition, to be tested live), values generated after all classes are loaded, and tolerance for values outside the list in search and migration.
- Revisit when the migration time and the index size are measured on a copy of a real database with millions of entries.

## Todo (in order)

- Integrity check rule for entries whose host is gone.
- Check and decide: `DBClone` and copy behaviour (a cloned object re-binds the log to the new host and currently starts with no saved entries, the old code copied the whole log).
- Check: ordering a list by a case log column (the column does not exist anymore).
- Activity panel paging, exports, REST ids, portal.
- Search: conditions on the case log attribute in OQL and in saved queries (currently they would fail when the SQL is built; they should raise a clear error or be translated to the same sub query). Measure the speed of the `LIKE` on a large entries table, decide on a full-text index.
- Dictionary entries (all supported languages) for new UI strings.
- Migration: run it against a copy of a real database (dry run first), measure the time, add a faster insert path if needed (one ORM object per entry is slow for millions of entries), progress display in the setup.
- Enums for host class and attribute code: see the decisions section, revisit after measuring on real data.
- Run the new tests: `tests/php-unit-tests/unitary-tests/core/CaseLogEntryTest.php` (persistence, separation per attribute and host, delete cascade, copy, history entry id, global search, search helpers, migration parsing, index definition) is written and syntax checked only; it needs the database based test environment, which is not available yet.

## Blocking / open

- Unclear: how the structure update treats the legacy columns once the attribute stops declaring them (to verify in `core/metamodel.class.php` and `core/cmdbsource.class.inc.php`).
- Unclear: whether the setup wizard always takes a database backup before an upgrade (the rollback path).
- No database test has been possible: reading the credentials of an existing local environment was refused, so nothing of this branch has run against a database yet. Needed to unblock: a scratch database (server, user, password) that may be written to, or an explicit go-ahead to use one of the local environments. Planned test, in this order: unattended install of this worktree into the scratch database (checks the model, the new tables and columns), create a ticket with entries and read it back, global search with a hit in a log, then add legacy columns and legacy rows produced by the original class and run `CaseLogMigration::Run(true)` followed by `Run()`.
- Known gaps, none of them tested: the activity panel still loads all entries (paging method exists but is not used); OQL conditions on a case log attribute fail when the SQL is built; the integrity check does not report orphan entries; no unit tests were added to the iTop test suite yet (they need a database).
