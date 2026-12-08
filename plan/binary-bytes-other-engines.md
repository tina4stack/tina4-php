# Task: Keep binary bytes on Firebird, PostgreSQL, MySQL and MSSQL

**Outcome:** a byte string written to a binary column reads back byte for byte on
every engine, through `Database` and the ORM, and text columns read back the way
tina4-python returns them. Follows tina4-php#468 (SQLite) and reuses its
`isBinaryString()` helper.

## Scope
- [x] Measure each engine on the lab (PHP vs Python, same server)
- [x] Firebird native + pdo_firebird: stop rtrim()ming fetched strings
- [x] PostgreSQL native: send a binary param as bytea hex input (`\x..`)
- [x] PostgreSQL pdo_pgsql: bind a binary param as PARAM_LOB
- [x] MySQL: measured clean, pinned with the same tests
- [x] MSSQL over pdo_dblib: SET ANSI_PADDING ON at login (VARCHAR(n)/VARBINARY(n) trimmed trailing spaces/0x00); sqlsrv measured clean
- [x] Ruby / Node read-only check (findings in the PR)

## Parity
| Engine | Python | PHP before | PHP after |
|--------|--------|------------|-----------|
| Firebird BLOB tail / VARCHAR tail | kept | trimmed | kept |
| Firebird CHAR(10) 'ab ' | 'ab' + 8 spaces | 'ab' | 'ab' + 8 spaces |
| PostgreSQL bytea with NUL | whole | cut at first NUL (0 bytes) | whole |
| MySQL | whole | whole | whole |
| MSSQL sqlsrv | NUL bytes whole | whole (0x inlined) | whole |
| MSSQL pdo_dblib VARCHAR(10) 'ab ' / VARBINARY(16) ending 0x00 | whole (pymssql: ANSI_PADDING ON) | trimmed at storage | whole |

## Tests (real engines, no mocks)
- [x] `tests/BinaryEngineRoundTripTest.php`: 4 payloads x 6 targets via execute/fetch and ORM save/load, plus CHAR/VARCHAR/text read-back. Red on v3 (34 failures, Firebird x2 + PostgreSQL x2), green after.
- [x] Mutation: each fix reverted alone turns only its own engine red; MySQL and MSSQL guards proven by mutation too.
- [x] `tests/PdoFirebirdAdapterTest.php` CHAR(8) now expects the padding (it asserted the trim).

## Bugs
- [x] Firebird rtrim() dropped trailing NUL/space/newline from BLOB and VARCHAR values
- [x] PostgreSQL text-bound byte strings cut at the first NUL
- [x] MSSQL pdo_dblib logged in with ANSI_PADDING OFF: VARCHAR(n)/VARBINARY(n) lost trailing spaces/0x00 (found by CI on PR #469)

## Commits
- see the PR (fix/binary-other-engines)

## Status: Complete
