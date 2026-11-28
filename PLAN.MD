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

- Class `CaseLogEntry` (core/caselogentry.class.inc.php, `date` nullable for migrated text without date), table `priv_caselog_entry`, composite index on host class, host id and attribute code. No `grant_by_profile`. Registered in `core/cmdbobject.class.inc.php` and the composer classmaps.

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

## Todo (in order)

- Integrity check rule for entries whose host is gone.
- Check and decide: `DBClone` and copy behaviour (a cloned object re-binds the log to the new host and currently starts with no saved entries, the old code copied the whole log).
- Check: ordering a list by a case log column (the column does not exist anymore).
- Activity panel paging, exports, REST ids, portal.
- Search: conditions on the case log attribute in OQL and in saved queries (currently they would fail when the SQL is built; they should raise a clear error or be translated to the same sub query). Measure the speed of the `LIKE` on a large entries table, decide on a full-text index.
- Dictionary entries (all supported languages) for new UI strings.
- Migration (last): legacy reader, batched and resumable, byte-for-byte verification, history mapping, setup integration, report.
- Tests under `tests/php-unit-tests/unitary-tests/core`.

## Blocking / open

- Unclear: how the structure update treats the legacy columns once the attribute stops declaring them (to verify in `core/metamodel.class.php` and `core/cmdbsource.class.inc.php`).
- Unclear: whether the setup wizard always takes a database backup before an upgrade (the rollback path).
- No live iTop environment wired to this worktree, so database behaviour cannot be tested yet.
