# Enrolment Sync

Loads student enrolments from a CSV export into PostgreSQL. A file goes through
**upload, parse, validate, preview (diff) and apply**. The file is the source of truth, but
stored data is never overwritten by an older row, and importing the same file twice changes nothing.

There are three ways in, and all of them use the same import core in `src/Import`:

- a command line tool (`php bin/sync`),
- an HTTP API (plain PHP),
- a web UI (React, TypeScript, Vite).

Why plain PHP and not Laravel is explained in `DECISIONS.md`. The short version: a 200,000 row file
must import with `memory_limit=128M`, so the importer streams the file instead of loading it.

## Quick start

You need Docker (with Docker Compose). Nothing else.

```bash
docker compose up --build
```

This starts PostgreSQL 16, creates the table, serves the API on http://localhost:8080 and the UI on
http://localhost:5173. The first start takes a minute while the packages install.

Then open http://localhost:5173, choose `sample/enrolments_sample.csv`, look at the preview and press Apply.

## Using the UI

1. Choose a CSV file. It is read and checked, and nothing is saved yet.
2. Look at the preview. Click a count card, or use the action and reason filters, to narrow the table.
   Every row shows what would happen and why.
3. Press **Apply import**. The result shows how many rows were created, updated, unchanged, skipped
   or in conflict.
4. **Download rejects.csv** gives the rows that need fixing, with the original values and the reason,
   so the file can be corrected and uploaded again.

## Using the CLI

```bash
# create the table (also done automatically by docker compose up)
docker compose run --rm api php bin/sync create-schema

# see what would happen, change nothing (human readable, or JSON)
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# really import
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv
```

The dry run never writes to the database and works on an empty database. Its JSON has exactly this shape:

```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```

`line` is the data row number (the header is not counted). `action` is one of `create`, `update`,
`unchanged`, `skip`, `conflict`. `reason` is one of `ok`, `invalid_email`, `missing_field`, `bad_date`,
`ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`.

Exit codes: `0` ok, `1` failed (file, CSV or database problem), `2` wrong usage, `3` another import is running.
Errors are printed to stderr as one line, and stdout stays empty on an error.

## HTTP API

| Method and path | What it does |
| --- | --- |
| `POST /api/imports` | Upload a CSV (multipart field `file`). Returns a `token` and a summary. Saves nothing. |
| `GET /api/imports/{token}/rows` | Preview rows. Query: `action`, `reason`, `page`, `per_page` (default 100, at most 500). |
| `POST /api/imports/{token}/apply` | Apply the uploaded file. Returns the result. |
| `GET /api/imports/{token}/rejects.csv` | Download the rows that need fixing. |
| `GET /api/health` | `{"status":"ok"}` |

Errors are `{"error":{"code":"...","message":"..."}}` with a matching status (400, 404, 405, 409 when
another import is running, 413, 422, 503, 500).

## MCP server (optional)

`bin/mcp-server` exposes the import core to an AI agent or other MCP client over stdio, with two tools:

- `preview_import` (`file`): checks the file against the database, changes nothing, and returns a summary, the rows that need
  attention and a **token**.
- `apply_import` (`file`, `token`): imports the file. It refuses to run unless the token was issued by `preview_import` for the same
  file and the file has not changed since. A token works once.

Start it (the client normally does this for you):

```bash
docker compose run --rm -T api php bin/mcp-server
```

Example client configuration:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "run", "--rm", "-T", "api", "php", "bin/mcp-server"],
      "cwd": "/path/to/MoodleAssesment"
    }
  }
}
```

The server only reads files inside the project folder (or the folder in `MCP_IMPORT_ROOT`), so file paths are relative to the
project, for example `sample/enrolments_sample.csv`.

## Running the tests

```bash
# PHP (needs the database from docker compose; the tests create and drop their own schema)
docker compose run --rm --user "$(id -u):$(id -g)" api vendor/bin/phpunit

# Web client
docker compose run --rm --user "$(id -u):$(id -g)" -e npm_config_cache=/tmp/.npm web sh -c "npm install && npm test && npm run build"
```

The PHP tests cover parsing, validation, the name, email and date rules, the in-file rules, the
comparison with stored data, the apply step (single transaction, lock, stale-data guard), the CLI
(including a real `bin/sync` process) and the HTTP API. The database tests use a temporary schema per
test, so they never touch real data.

## Configuration

Everything is read from environment variables, and nothing is hard-coded.

| Variable | Default | Used for |
| --- | --- | --- |
| `DB_HOST` | `localhost` (`db` in Docker) | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | database name |
| `DB_USER` | `sync` | database user |
| `DB_PASSWORD` | `sync` | database password |
| `IMPORT_LOG` | `var/log/imports.jsonl` | where the import log is written (one JSON line per import) |
| `UPLOAD_DIR` | `var/uploads` | where uploaded files are kept for the preview and apply steps |
| `MCP_IMPORT_ROOT` | the working directory | the only folder the MCP server may read files from |
| `API_TARGET` | `http://localhost:8080` | where the Vite dev server forwards `/api` (set to `http://api:8080` in Docker) |

`docker compose` takes `DB_USER`, `DB_PASSWORD` and `DB_NAME` from your shell or a `.env` file.

## How it behaves on a 200,000 row file

The file is read twice as a stream (the first pass counts rows per email and course, the second decides),
and the database is queried in batches, so memory does not grow with the file. With `memory_limit=128M`:

- analysing 200,000 rows used about 25 MB,
- planning against 150,000 stored rows used about 26 MB,
- applying used about 33 MB, and a second apply of the same file changed nothing.

Two imports started at the same moment: one runs, the other is refused at once with "Another import is
running" (exit code 3, HTTP 409). The whole import is one transaction, so a failure saves nothing.

## Project layout

```
bin/sync              command line entry point
public/index.php      HTTP API entry point
src/Cli               argument parsing and the CLI application
src/Http              request, response and the API
src/Mcp               MCP server: preview_import and apply_import
src/Import            reading, validating, comparing and applying (the shared core)
src/Database          connection, schema, queries, writer, import lock
web/                  React + TypeScript (Vite) UI
tests/                PHPUnit tests
scripts/              benchmarks for large files
sample/               the example CSV from the brief
DECISIONS.md          every ambiguity and flaw found, and how it was resolved
AI_USAGE.md           where AI helped and where it was wrong
```

## Known limits

The full list with reasons is in `DECISIONS.md`. The main ones:

- No login. Anyone who can reach the server can import.
- Uploaded files are kept in `var/uploads` and not cleaned up automatically.
- Each preview page asks the server to plan the whole file again, so filtering a 200,000 row file takes
  several seconds. The totals are shown at once.
- PHP's built-in server and Vite's dev server are development servers.
