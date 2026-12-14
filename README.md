# Enrolment Sync

Loads a student information system's CSV export of enrolments into PostgreSQL, with a preview
of every change before anything is written. A web UI, a CLI, an HTTP API and an MCP server
share one import core.

Design choices and the brief's ambiguities are in [DECISIONS.md](DECISIONS.md); AI use is in
[AI_USAGE.md](AI_USAGE.md).

## Run it

```sh
docker compose up --build
```

This starts PostgreSQL 16, creates the schema, and serves:

- web UI: http://localhost:5173
- API: http://localhost:8000/api/health

Ports are bound to localhost only, because there is no authentication.

## CLI

```sh
docker compose run --rm api php bin/sync create-schema
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --format=json
```

| Option | Meaning |
| --- | --- |
| `--dry-run` | Classify every row and write nothing |
| `--format=text\|json` | `text` (default) or the brief's exact JSON shape |
| `--keep-missing` | Do not suspend enrolments that are absent from the file |

**Without `--keep-missing`, active enrolments that the file does not mention are suspended.**
Use it for partial exports, including when re-importing a corrected `rejects.csv`.

Exit codes: `0` done (some rows may have been rejected), `1` import failed, `2` bad arguments.

The CLI also runs outside Docker with PHP 8.4 (`intl`, `mbstring`, `pdo_pgsql`) and the
variables below. It needs no `composer install`.

## Configuration

| Variable | Default | Used for |
| --- | --- | --- |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | none, required | PostgreSQL connection |
| `DB_PORT` | `5432` | PostgreSQL connection |
| `SYNC_STORAGE_DIR` | `var/previews` | Uploaded files and previews (deleted after a day) |
| `API_URL` | `http://localhost:8000` | Where the Vite dev server proxies `/api` |

With Docker Compose, copy `.env.example` to `.env` to change the database credentials.
Upload limits are set on the API command in `docker-compose.yml` (100 MB).

## Input

A header row with `email, first_name, last_name, course_code, role, starts_at, ends_at,
status, source_updated_at`, in any order. Other columns are ignored. Comma, semicolon or tab
separated; UTF-8 (with or without BOM) or Windows-1252. Times are `YYYY-MM-DDTHH:MM[:SS]` in
Pacific/Auckland time.

## HTTP API

| Request | Result |
| --- | --- |
| `POST /api/imports` (multipart `file`, `suspend_missing=0\|1`) | Preview: id, summary, suspensions |
| `GET /api/imports/{id}/rows?action=&reason=&page=` | 100 classified rows per page |
| `GET /api/imports/{id}/rejects.csv` | Rows to fix, with reasons |
| `POST /api/imports/{id}/apply` | Apply; `409` if the data changed since the preview |

## MCP server

`bin/mcp` speaks MCP over stdio and offers `preview_import` and `apply_import`.
`apply_import` needs the single-use token that `preview_import` issued for the same file
content. Example client entry (run from the repository, with the database up):

```json
{"command": "docker", "args": ["compose", "run", "--rm", "-T", "--no-deps", "api", "php", "bin/mcp"]}
```

The client must start this in the repository directory. File paths are those inside the
container, where the repository is `/app`.

## Tests

```sh
docker compose run --rm api sh -c "composer install && vendor/bin/phpunit"
docker compose run --rm --no-deps web sh -c "npm ci && npm test"
```

The PHP tests use a real PostgreSQL, in their own `enrolment_sync_test` schema. They cover the
reason codes, idempotency, stale data, concurrent imports, the dry run, the CLI's JSON and exit
codes, the API, the MCP token rule, and 200,000 rows at `memory_limit=128M` (about 30 seconds).

## Layout

```
src/Csv      streaming CSV reader
src/Import   validation, normalisation and the SQL that classifies and applies rows
src/Cli, src/Http, src/Mcp   the three front ends over Import\Importer
web/         React + TypeScript (Vite)
```
