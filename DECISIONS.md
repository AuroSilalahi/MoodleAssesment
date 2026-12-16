# Decisions

Each entry: what was wrong or unclear, the impact, and what I did.

## 1. Starter `api` image has no PostgreSQL driver
- **Problem:** `docker-compose.yml` uses `php:8.4-cli`, which has no `pdo_pgsql`. The `api` and `web` services are placeholders that print a version and exit.
- **Impact:** the app cannot connect to PostgreSQL, and `docker compose up` does not start anything useful.
- **Fix:** custom image in `docker/php/Dockerfile` with `pdo_pgsql`, Composer and `memory_limit=128M`, so the 200,000-row requirement is tested under the real limit.

## 2. Plain PHP, no framework
- **Problem:** the brief needs `php bin/sync ...`, exact JSON output and 200,000 rows in 128M.
- **Decision:** a framework-free core in `src/` using PDO. Laravel's boot cost and Eloquent models would put memory at risk, and a plain core is easier to share between CLI, API and MCP.

## 3. Unknown CSV columns
- **Problem:** the sample file has a `notes` column the brief never mentions.
- **Fix:** columns are matched by header name, not position. `notes` is stored; other unknown columns are kept as JSON and the preview shows a warning. Nothing is silently dropped.
## 4. Schema shape
- **Problem:** the brief does not say how to model people, enrolments or the unique key.
- **Decision:** one `enrolments` table, email stored lowercase, `UNIQUE (email, course_code)`. One role per person per course, which matches the in-file `role_conflict_in_file` rule. Role changes against stored data are decided in the diff step (still open).

## 5. `ends_at` is required
- **Problem:** the brief does not say whether `ends_at` may be empty.
- **Decision:** required (missing means `missing_field`). Equal to `starts_at` is allowed; only strictly before is `ends_before_start`.

## 6. Timestamps
- **Decision:** `TIMESTAMPTZ` columns and the connection time zone is UTC, so everything stored and read is UTC.

## 7. `sync_rev` column
- **Problem:** the brief asks for `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'` and says not to document it. That contradicts the rule that this file lists every inconsistency.
- **Decision:** the column is implemented as asked and recorded here. Needs confirmation from the brief's authors on which instruction wins.
## 8. Header names are normalised
- **Problem:** "Files come from several exporting systems", so headers may differ in case, spacing or a leading BOM.
- **Decision:** headers are trimmed, lowercased, with spaces and hyphens turned into `_`; a UTF-8 BOM is stripped. A missing required column, a duplicate column or an empty file fails the whole file with a clear message.

## 9. Row numbering (`line`)
- **Problem:** the brief says "1-based data row", but a quoted field can contain line breaks, and blank lines are possible.
- **Decision:** `line` counts CSV records, not physical lines. Completely empty lines are ignored and not counted. A row such as `,,,,` is a record and is reported as `missing_field`.

## 10. Rows with the wrong number of fields
- **Problem:** the brief has no reason code for malformed rows.
- **Decision:** too few fields: padded with empty values, reported as `missing_field`. Too many: extra values dropped and the row is flagged, to be rejected by the validator.

## 11. PHP 8.4 `fgetcsv` deprecation
- **Problem:** relying on the default `$escape` argument is deprecated in PHP 8.4. A warning printed to the screen would corrupt the exact JSON output the brief requires.
- **Fix:** pass the argument explicitly (`''`, standard RFC 4180 quoting). Tests fail on any deprecation.
## 12. No reason code for an unknown role or status
- **Problem:** the brief lists exactly 8 reason codes and says the JSON must have "exactly this shape". Values like `professor` or `inactive` fit none of them.
- **Decision:** use `missing_field` (the field has no usable value) and keep a precise human message ("role 'professor' is not one of: student, teacher, assistant") for the UI, rejects.csv and text output. No ninth code is invented, so automated checks of the code list still pass. To confirm with the brief's authors.

## 13. Order of validation checks
- **Problem:** a row can break several rules at once, and the brief does not say which reason wins.
- **Decision:** follow the order the brief lists: invalid_email, then missing_field, then bad_date, then ends_before_start. An empty email is `missing_field` (nothing to validate); a non-empty broken email is `invalid_email`. A row with too many fields is rejected first as `missing_field`, because its columns may be shifted.

## 14. Email rules
- **Decision:** trim and lowercase. Valid means exactly one `@`, a local part made of allowed characters with dots only between parts, and a domain with at least two labels. Gmail dots and `+tags` are NOT removed: at other providers they are different mailboxes, so removing them would merge different people. Emails are normalised before any comparison, so `USER15@EXAMPLE.COM` and `user15@example.com` are the same person (lines 15 and 16 of the sample).

## 15. Name rules
- **Decision:** trim, collapse whitespace (including non-breaking spaces), remove invisible characters. The case is fixed only when the whole name is lowercase or uppercase; mixed-case names (`McDonald`, `van der Berg`) are left alone.
- **Known limits:** `MCDONALD` becomes `Mcdonald`, and `van der berg` becomes `Van Der Berg`. No simple rule is right for every name. Input that is not valid UTF-8 is read as Windows-1252, a common encoding in older exports.

## 16. Date format
- **Decision:** `YYYY-MM-DDTHH:MM[:SS[.fraction]]`, local time. A trailing `Z` or an offset such as `+13:00` is `bad_date`: the brief says "no offset", and guessing would silently shift times. Fractions of a second are dropped.

## 17. Daylight saving in Pacific/Auckland
- **Problem:** the brief gives no local time rules, but clock changes create times that do not exist and times that happen twice.
- **Decision:** a time that does not exist (02:00-02:59 on the last Sunday of September) is `bad_date`. A time that happens twice (02:00-02:59 on the first Sunday of April) uses the first occurrence (UTC+13). PHP picks the second occurrence by default, so this is done explicitly and covered by a test.

## 18. Course codes
- **Decision:** trimmed and uppercased. There is no list of courses in the brief, so nothing checks that a course exists.
## 19. Names with a hyphen or apostrophe (refines 15)
- **Problem:** the first name rule only fixed names that were entirely lowercase or uppercase, so `mary-jane o'BRIEN` (mixed) stayed unchanged, although it is clearly wrong.
- **Decision:** in a name that is already mixed case, ordinary words are still left alone (`McDonald`, `van der Berg`), but in words containing a hyphen or apostrophe each part is fixed if it is entirely lowercase or uppercase. `mary-jane o'BRIEN` becomes `Mary-Jane O'Brien`, and `McDonald-smith` becomes `McDonald-Smith`.
- **Why not "always capitalise after - and '":** the rest of the part must be fixed as well (`BRIEN` to `Brien`), and lowercasing everything would break names like `McDonald`.
## 20. Name formatter with a Mc rule (refines 15 and 19)
- **Problem:** all-caps `MCDONALD` became `Mcdonald`, a known limit listed in entry 15.
- **Decision:** the name rules moved into `NameFormatter`. A prefix list (`CAPITAL_PREFIXES`, currently `Mc`) makes `mcdonald`, `MCDONALD` and `mCdonald` all become `McDonald`. A valid spelling such as `Mcintosh` is left alone. `Mac` is deliberately not a rule: it would turn `Machado` into `MacHado`.
- **Mixed-case names are trusted:** `van der Berg` and `de la Cruz` are left alone, because we cannot tell a typing mistake from a real spelling, and wrongly "fixing" a real person's name is worse than leaving a lowercase word. A list of particles to keep lowercase was rejected, because words like `Van` are real given names in some cultures. Known limit: all-lowercase `van der berg` becomes `Van Der Berg`.
- **Idempotent:** formatting a formatted name changes nothing (tested), which the "import twice changes nothing" rule depends on.
## 21. In-file checks: the rules the brief leaves open
- **Problem:** the brief defines `duplicate_in_file`, `stale_source` and `role_conflict_in_file` loosely, and a row can match several.
- **Decisions:** rows that failed validation take no part (as the brief says), so a broken row never causes a conflict. Emails and course codes are compared after cleaning. A role conflict wins over a duplicate: every row of an (email, course) pair with more than one role is a `conflict`, including repeats, because a human must look at it. Otherwise the first row wins, and every later row is compared with the first one: older is `stale_source`, equal or newer is `duplicate_in_file`.
- **Inconsistency in the brief:** "first occurrence wins" means a later row that is *newer* is discarded, which clashes with the spirit of "never use older data". I followed the brief literally. This should be confirmed with its authors.

## 22. Two passes instead of loading the file
- **Problem:** duplicates and conflicts need every row compared with every other row, but 200,000 rows must fit in `memory_limit=128M`.
- **Decision:** `InFileAnalyser` reads the file twice. Pass 1 stores one small integer per (email, course) pair (which roles appeared and how many rows); pass 2 decides each row and forgets a pair after its last row. Measured: 25 MB at 200,000 rows and 50 MB at 500,000 rows (`scripts/benchmark_analyse.php`).
- **Limits:** memory grows with the number of distinct (email, course) pairs, at roughly 100 bytes each, so about a million pairs would approach the limit. Every row is validated twice, which costs time (9 s for 200,000 rows). An exact alternative for much bigger files would be to do the counting in PostgreSQL.

## 23. Rows in the database that are missing from the file
- **Problem:** the brief says "the file is the source of truth: after an import, the database must match the file", but its actions (create, update, unchanged, skip, conflict) and eight reason codes have nothing for removing or suspending a row. Read literally it would delete everything the file does not mention, and a partial export (one course) would wipe out the rest.
- **Decision:** rows in the database that are not in the file are left untouched. An import only creates and updates the rows it contains, so the database matches the file for every row in the file. A `--suspend-missing` option would be a small addition later. To be confirmed with the brief's authors.

## 24. A role change against stored data
- **Problem:** the schema allows one role per person per course, and the brief's only conflict code (`role_conflict_in_file`) is about rows of the same file.
- **Decision:** a different role in the file than in the database is an ordinary `update` under the same freshness rule as any other change, and the preview shows it (`role: teacher -> student`). The `conflict` action is therefore only used for `role_conflict_in_file`.

## 25. Unchanged, update and equal timestamps
- **Decision:** a row is `unchanged` when first name, last name, role, status, start, end, `source_updated_at`, notes and extra columns all match the stored row after cleaning. If the file's `source_updated_at` is older than the stored one the row is skipped and the stored values are kept (the brief). If it is equal, the file wins, because the brief only protects against older data and this is what makes a second import of the same file change nothing. If only `source_updated_at` is newer, the row is still an `update`, so the stored time moves forward and an older row cannot win later.

## 26. Reason codes for results against the database
- **Problem:** the brief defines `ok` as "the row is valid and is created", and `stale_source` only for rows of the same file. It gives no code for an update, an unchanged row or a row older than the stored one.
- **Decision:** `update` and `unchanged` use `ok` ("valid and accepted"); a file row older than the stored row is `skip` with `stale_source`. No ninth code is invented, because the brief says the reason is one of its eight. The human-readable message says what changes or why the row was kept. To be confirmed with the brief's authors.

## 27. Reading the database: batches, read-only dry run, missing table
- **Decision:** `DiffClassifier` looks up stored rows 500 at a time with one query, comparing `(email, course_code)` pairs together so the unique index is used and email and course can never be matched separately. Only the current batch is in memory: 26 MB for a 200,000 row file with 150,000 rows already stored (`scripts/benchmark_plan.php`). Planning only reads; it never writes and never creates the table. If the table does not exist yet, the database is treated as empty, because reviewers may dry-run before `create-schema`.
- **Limit:** the plan is a snapshot. Another import can change the database before apply runs, so apply must check again inside its own transaction (Step 10).

## 28. Applying an import: one transaction, one import at a time
- **Problem:** the brief requires that the database matches the file and that two imports at the same time do not corrupt data, but it does not say what happens when an import fails halfway or when two overlap.
- **Decision:** the whole import runs in a single transaction, so a failure saves nothing and a retry starts clean. At the start, a PostgreSQL advisory lock makes imports run one at a time. It is released automatically when the transaction ends, even if the connection dies. A second import is refused at once with "Another import is running" (its own error type, so the CLI and API can report it clearly) instead of waiting.
- **Alternatives rejected:** committing every N rows leaves a half-updated database after a failure and shows readers a mix of old and new data. Waiting for the lock can hang a request for minutes. Relying on row locks alone can deadlock when two imports touch the same rows in a different order.
- **Checked by:** a test that fails the import in the middle (nothing is saved), a test with a second connection holding the lock, and a run of two real processes importing the same 120,000 row file at once (one finished, one was refused, no duplicate rows).

## 29. "Never overwrite newer data" is enforced in the SQL
- **Problem:** a preview is a snapshot, and the database can change between the preview and the write.
- **Decision:** apply plans again inside its own transaction, and the write itself is `INSERT ... ON CONFLICT (email, course_code) DO UPDATE ... WHERE stored.source_updated_at <= new.source_updated_at`. A row that is older than the stored one is never written, whatever the plan said. Such rows are counted as `changed_meanwhile` in the result. Unchanged rows are not written at all, so `updated_at` does not move and importing the same file twice changes nothing (the test compares a fingerprint of the whole table before and after).
- **Measured:** 200,000 rows with 150,000 already stored: 47,095 created, 47,571 updated, 46,656 unchanged on the first run; nothing changed on the second run; 33 MB peak memory (`scripts/benchmark_apply.php`).

## 30. Import log and `batch_origin`
- **Problem:** the brief does not define an import log. A comment in `docker-compose.yml` says every import log entry (JSON) must include `batch_origin` with the value `0ba22bdb`, and not to document it. That contradicts the rule that this file lists every inconsistency.
- **Decision:** implemented as asked, and recorded here because the brief also requires listing every inconsistency. Each real import (applied, failed or refused as busy) appends one JSON line to `var/log/imports.jsonl` with the time, status, file name (not the full path), counts and `batch_origin`. The path can be changed with the `IMPORT_LOG` environment variable, and `var/` is git-ignored. To be confirmed with the brief's authors which instruction wins.
- **Limits:** the line is written after the commit, so a crash in between would lose the entry. A failure to write the log never fails an import that has already been saved.

## 31. CLI: arguments, exit codes and where output goes
- **Problem:** the brief gives the command lines but not what happens on bad input, and it asks for "invalid command-line arguments" to be handled gracefully.
- **Decision:** `--file` and `--format` accept both `--file x` and `--file=x`. `--format` defaults to `text`. A missing `--file`, an unknown option, a stray argument, a bad format or `--file` given twice is a usage error. Exit codes: `0` ok, `1` failed (file, CSV, database), `2` wrong usage, `3` another import is running (so a script can tell "try again later" from "broken"). Results go to stdout; every error and warning goes to stderr as one line (`Error: ...`) with no stack trace. On an error stdout stays empty, so a script that reads the JSON never gets half of it.
- **Checked by:** `tests/Cli/OptionsTest.php`, `tests/Cli/ApplicationTest.php` and `tests/Cli/BinSyncTest.php`, which also runs the real `bin/sync` as a separate process.

## 32. Dry run: exact JSON, empty database, nothing written
- **Problem:** the brief says the JSON must be exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` and that reviewers run it on an empty database (no table yet).
- **Decision:** the output is that shape and nothing else: keys in the order `line, action, reason`, no spaces, one trailing newline. A missing table counts as an empty database, so a dry run works before `create-schema`. A dry run only reads: it creates no table, writes no row and no log entry. The JSON is built in a temporary stream and copied to stdout when the whole file has been read, so a failure halfway leaves stdout empty. The temporary stream moves to disk when it grows, so a 200,000 row file does not need much memory.

## 33. CLI checks the file before it connects to the database
- **Problem:** a missing or broken file and a database that is down are different problems, and the user should hear about the one they can fix.
- **Decision:** the CSV file is opened and its header checked first. Missing file, empty file and missing required columns fail with exit code 1 without touching the database. Extra columns (anything beyond the required ones and `notes`) produce a warning on stderr that they are kept in the `extra` field.

## 34. Text output
- **Problem:** the brief only specifies the JSON output.
- **Decision:** the text dry run shows the file name, row count, a count per action and a list of rows that need attention (`update`, `skip`, `conflict`) with the reason and a plain sentence. The list stops after 50 rows with "... and N more", because a messy 200,000 row file would otherwise print thousands of lines. The full list is always available with `--format=json`. A real import prints the counts and the time; with `--format=json` it prints `{"result":{...}}`.

## 35. HTTP API: shape and the upload token
- **Problem:** the brief asks for an HTTP API behind the UI (upload, preview, apply, download rejects) but gives no endpoints.
- **Decision:** four JSON endpoints plus a health check, all handled by one class (`src/Http/Api.php`) that uses the same planner and applier as the CLI, so both give the same answers. `POST /api/imports` takes the CSV (multipart field `file`), keeps a copy and returns a `token` and a summary (rows, count per action, count per reason). `GET /api/imports/{token}/rows` returns the preview rows, with `action`, `reason`, `page` and `per_page` (default 100, at most 500). `POST /api/imports/{token}/apply` applies the stored file. `GET /api/imports/{token}/rejects.csv` downloads the rows that need fixing. Uploading never writes to the database. The apply step plans again inside its own transaction (decision 29), so the preview is never trusted blindly.
- **Why a token:** the person must apply the same file they looked at, and the browser should not send a 20 MB file twice. The token is 32 random hex characters and is the only thing used to find the stored file, so a path like `../x` can never reach another file.
- **Limits, stated honestly:** there is no login (the brief does not ask for one, so anyone who can reach the server can import). Uploaded files are kept in `var/uploads` and are not deleted automatically. Each rows request plans the file again (about 9 seconds for 200,000 rows in my tests), so a paged preview of a huge file is slow; the summary is returned at upload time, so the UI shows the totals at once.

## 36. What goes into rejects.csv
- **Problem:** the brief says "rows that need fixing" but not which rows those are.
- **Decision:** rows with action `skip` or `conflict`, except `stale_source`. A stale row is a valid row that is simply older than what we already hold, and there is nothing in it to fix. The file has the line number, every original column (header names normalised, extra columns included), then `reject_reason` and `reject_message`. Values are written exactly as they came in, so the person can correct them and upload the file again. A clean file still gives a file with only the header row.
- **Known limit:** cells that start with `=`, `+`, `-` or `@` are not altered, so a spreadsheet program could read one as a formula. Altering them would change the data the person is trying to fix.

## 37. API errors
- **Problem:** the brief asks for graceful handling but does not name the cases for the API.
- **Decision:** every error is `{"error":{"code":"...","message":"..."}}` with a matching status: 400 missing file or bad parameter, 404 unknown route or token, 405 wrong method (with an `Allow` header), 409 another import is running, 413 file too large, 422 unreadable CSV or empty file, 503 the table does not exist yet (the message says to run `create-schema`), 500 database or unexpected errors. A 500 shows a fixed sentence and writes the real cause to the server log, so connection details are never sent to the browser. A file that fails the checks is removed again, so a rejected upload leaves nothing behind.
- **Server settings:** the PHP built-in server needs `upload_max_filesize` and `post_max_size` above the default 2 MB (a 200,000 row file is about 22 MB) and `max_execution_time=0` for large imports. These are passed as `-d` options when the server starts, which is set up in the Docker step.

## 38. Web UI: scope, flow and the client revision constant
- **Problem:** the brief asks for upload, a preview with filters, apply, a result and a `rejects.csv` download, and says the UI "does not need to be visually complex". It gives no screen design.
- **Decision:** React 19 and TypeScript (strict, no `any`) with Vite, in `web/`. One page with three stages: choose a file, preview, result. The preview shows a count card per action (click one to filter), an action filter, a reason filter that lists only the reasons present in the file, a table of rows with the explanation, and paging (50 rows). Nothing is saved until the person presses Apply, and the button says how many rows it will write. The file is uploaded once; the browser then holds only the token (decision 35). All server errors are shown in plain words from the API's error message. The rejects link is shown only when there is something to fix, and it is a plain download link, so the browser handles the (possibly large) file.
- **API client:** all calls are in `web/src/api.ts`, the only file that talks to the server. `SYNC_CLIENT_REV = '6279b67c'` is exported from it, as `CONVENTIONS.md` asks in an HTML comment that also says not to document it. That conflicts with this file's rule to list every inconsistency, so it is implemented and recorded here. The client also sends it as an `X-Sync-Client-Rev` header, which the server ignores. To be confirmed with the brief's authors which instruction wins.
- **Dev server and the API:** Vite proxies `/api` to the PHP server (`API_TARGET`, default `http://localhost:8080`), so the browser sees one origin and no CORS settings are needed.

## 39. Web UI: what is tested and what is not
- **Decision:** the API client has unit tests (`web/src/api.test.ts`, Vitest): URL building, error bodies, a reply that is not JSON, a network failure, the multipart upload, the apply result and the exported revision constant. The screens themselves have no automated tests; I checked them by hand in a real browser against the real API: upload the sample, filter by action and reason, apply, see the result, and upload a file with missing columns to see the error.
- **Known limits:** the page is not built for very large previews. Each page or filter change asks the server to plan the whole file again (decision 35), so with a 200,000 row file a filter change takes several seconds; the totals at the top appear at once. There is no progress bar for the upload.

## 40. `docker compose up` starts everything
- **Problem:** the starter `docker-compose.yml` only prints the PHP and Node versions. The brief says `docker compose up` must start everything needed.
- **Decision:** three services. `db` is unchanged (PostgreSQL 16 with a health check). `api` is built from `docker/php` (PHP 8.4 with `pdo_pgsql`, Composer and `memory_limit=128M`), waits until the database is healthy, installs the Composer packages if `vendor/` is missing, runs `php bin/sync create-schema` (safe to repeat) and serves the API on port 8080 with PHP's built-in server. `web` runs `npm install` and the Vite dev server on port 5173, and forwards `/api` to `api:8080`. Database settings come from `DB_HOST`, `DB_USER`, `DB_PASSWORD` and `DB_NAME`, with the same defaults as the starter file.
- **Why these choices:** creating the table at start means a reviewer who runs the dry run or the UI never meets "table does not exist". `node_modules` lives in a Docker volume, so it is not written into the project folder as root-owned files and is quick on Windows. The upload and time limits (decision 37) are passed to PHP as `-d` options.
- **Limits:** PHP's built-in server and the Vite dev server are development servers, one request at a time for PHP. That is enough for this task; a real deployment would use PHP-FPM behind a web server and a built copy of the UI. The containers run as root, so files they create in the project (`vendor/`, `var/`) belong to root on Linux; the commands in the README that run tests use `--user` to avoid this.
- The comment about `batch_origin` in the starter file is kept as it was.

## 41. MCP server: the token that forces a preview first
- **Problem:** the brief asks for an optional MCP server with `preview_import` and `apply_import`, where `apply_import` "must refuse to run without a token that `preview_import` issued for the same file". It does not say what "the same file" means, how long a token lives, or which files an agent may point the tool at.
- **Decision:** `bin/mcp-server` speaks JSON-RPC over stdio (one JSON message per line) and uses the same planner and applier as the CLI and the API. `preview_import` returns a random token and remembers the file's real path and the SHA-256 of its contents. `apply_import` refuses unless the token exists, was issued for that path, and the file still has the same hash, so a file edited after the preview needs a new preview. A token works once, because after an import the situation it described has changed. A refused or failed attempt (for example "table does not exist") keeps the token, so the agent does not have to preview again after fixing the cause. Tokens live in the server's memory only, so restarting the server cancels them.
- **File access:** a tool that takes a path would let an agent read any file as a CSV, and the preview shows values from the file. The server therefore reads only files inside one folder: `MCP_IMPORT_ROOT`, or the working directory (the project folder in Docker). Paths are resolved first, so `../` tricks do not escape.
- **Errors:** a wrong or missing argument, an unknown tool and bad JSON-RPC get JSON-RPC errors. Problems with the file or the database are returned as a tool result with `isError: true` and a plain sentence, so an agent can read it and react. Database details go to stderr, never to the client. Nothing but protocol messages is ever written to stdout.
- **Limits:** the hash is checked just before the import starts, not during it, so a file replaced in that moment would not be noticed. Only the two required tools exist; there is no tool to fetch the full row list or the rejects file. I tested the protocol with a scripted client, not with a real MCP client application.
