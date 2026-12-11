# Firebird primary key and key position

**Outcome:** `getColumns()` marks the Firebird primary key and reports each key
column's place in the declared key (`primaryKeyPosition`, ADR-0044 amendment),
so `primaryKey()` returns `[b, a]` for `PRIMARY KEY (b, a)`, in all four
frameworks, on both PHP Firebird drivers.

## Scope
- [x] PHP: both adapters read `PK_FIELD`, but `FirebirdAdapter::columnName()`
  folds row keys to lowercase, so no key was ever found. Shared
  `FirebirdAdapter::catalogueColumns()` reads the keys exactly as folded.
- [x] PHP: report `primaryKeyPosition` from `RDB$INDEX_SEGMENTS.RDB$FIELD_POSITION`
- [x] Python: key flagged already; add `primary_key_position`
- [x] Ruby: key flagged already; add `primary_key_position`, order columns,
  drop the dual-case key fallbacks. v3 returned `[y, x]` for `PRIMARY KEY (x, y)`
  (unstable `sort_by` over nil positions).
- [x] Node: key flagged already; add `primaryKeyPosition`, order columns, drop the
  dual-case key fallbacks

## Parity
| Case | Python | PHP | Ruby | Node |
|------|--------|-----|------|------|
| key flagged | ✅ (was) | ✅ (was ❌) | ✅ (was) | ✅ (was) |
| `primaryKeyPosition` | ✅ | ✅ | ✅ | ✅ |
| `(b, a)` returns `[b, a]` | ✅ | ✅ | ✅ | ✅ |
| `(x, y)` returns `[x, y]` | ✅ | ✅ | ✅ (was ❌) | ✅ |

## Tests (real Firebird 5.0.2, no doubles)
- [x] PHP `tests/FirebirdPrimaryKeyTest.php`, ext-interbase and pdo_firebird (12)
- [x] Python `tests/test_firebird_identifier_and_pk.py::TestFirebirdLivePrimaryKeyPosition` (5)
- [x] Ruby `spec/firebird_primary_key_spec.rb` "Firebird primary-key position" (5)
- [x] Node `test/firebirdPrimaryKey.test.ts` (10)
- [x] Each proven by mutation (position null, position 0-based, key read in the
  wrong case, adapter back to v3)

## Bugs
- [x] PHP Firebird `primaryKey()` returned `[]` (both drivers)
- [x] Ruby composite key in table order came back reversed
- [ ] PostgreSQL / MySQL / MSSQL / ODBC still report no `primaryKeyPosition` in
  all four (owed since the ADR-0044 amendment; CONTRACT-MAP row "Database
  adapter" now needs Firebird moved to done)

## Commits
- PHP `d0f87c3a` database: report the Firebird primary key and its key position
- PHP `e8a68c04` database: pin a table-order composite Firebird key
- Python `915a08c7`, `f5acd7c0`; Ruby `38d03bb`, `cc8c120`; Node `10ec9060`

## Status: Complete
