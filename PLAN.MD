# Case log entries as database records: status

Branch: `caselog-entries` (based on `support/3.2`).
Design documents (outside the repository): `C:\personal\claude-plans\ormCaseLog\analysis-and-options.md` and `implementation-plan.md`.

Decisions that drive the work:

- One record per entry in `priv_caselog_entry` (class `CaseLogEntry`), no rights of their own, they follow the host object.
- One-time migration, no dual-write. The migration is implemented last.
- Global search finds hits in entries and shows them for hosts the user may read.
- No issue is referenced on this branch (explicit decision).

Verification so far: `php -l` only, plus the standalone tests listed per step. Nothing has been run inside a live iTop and no setup run has been done on this branch. Every item marked "done" below means written and syntax checked, not exercised end to end, unless stated otherwise.

## Implemented

- Class `CaseLogEntry` (core/caselogentry.class.inc.php), table `priv_caselog_entry`, composite index on host class, host id and attribute code. No `grant_by_profile`. Registered in `core/cmdbobject.class.inc.php` and the composer classmaps.

## Todo (in order)

- Refactor `ormCaseLog` to a lazy value bound to host class, id and attribute code, keeping the public API.
- `AttributeCaseLog`: no host table columns, lazy binding in `DBObject`, comparison without loading text.
- Write hook on host insert and update (same transaction), delete cascade, integrity check rule.
- `CMDBChangeOpSetAttributeCaseLog.entry_id`, activity panel origin without positional join.
- Activity panel paging, exports, REST ids, portal.
- Search: global search through nested query on entries, entry excerpts under host rows, OQL and search form translation.
- Dictionary entries (all supported languages) for new UI strings.
- Migration (last): legacy reader, batched and resumable, byte-for-byte verification, history mapping, setup integration, report.
- Tests under `tests/php-unit-tests/unitary-tests/core`.

## Blocking / open

- Unclear: how the structure update treats the legacy columns once the attribute stops declaring them (to verify in `core/metamodel.class.php` and `core/cmdbsource.class.inc.php`).
- Unclear: whether the setup wizard always takes a database backup before an upgrade (the rollback path).
- No live iTop environment wired to this worktree, so database behaviour cannot be tested yet.
