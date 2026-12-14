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
