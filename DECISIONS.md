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
