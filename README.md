# Enrolment Sync
 
A small tool that loads student-enrolment exports (CSV) into PostgreSQL. You can drive it three ways: a **web UI**, a **CLI**, and a small **HTTP API**. All three sit on top of the same import core, so they always agree about what a file means.
 
The flow is the one from the brief:
 
```
Upload  ->  Parse  ->  Validate  ->  Diff preview  ->  Apply
```
 
Nothing is written until you press Apply (or run the CLI without `--dry-run`).
 
## What you need
 
- Docker Desktop (Windows, macOS or Linux). That is all: PHP, Node and PostgreSQL all run in containers, so you don't need to install them locally.
- Git, if you're cloning the repo.
 
## Quick start
 
```sh
docker compose up -d --build
docker compose run --rm api php bin/sync create-schema
```
 
Then open:
 
- UI: http://localhost:5173
- API: http://localhost:8080 or http://api:8080
 
Try the sample file from the command line first:
 
```sh
docker compose run --rm api php -d memory_limit=128M bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```
 
## Using the CLI
 
```sh
php bin/sync create-schema
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
```
 
| Flag | What it does |
| --- | --- |
| `--file <csv>` | The file to import (required). |
| `--dry-run` | Classify every row and print the result, but write nothing. Works even if the schema doesn't exist yet. |
| `--format=json` | Streams `{"rows":[{"line":1,"action":"create","reason":"ok"}]}`. `line` is the 1-based data row (header excluded). |
| `--format=text` | Human-readable lines plus a summary (this is the default). |
 
Exit codes: `0` success, `1` runtime error (missing file, bad header, database problem), `2` bad command-line arguments. Errors go to stderr as a one-line message, never a stack trace.
 
Running `create-schema` twice is harmless.
 
## Using the web UI
 
1. Choose a CSV and upload it. You get a preview: counts per action, then a paginated table.
2. Filter by action (`create`, `update`, `unchanged`, `skip`, `conflict`) and by reason code to see exactly what will happen and why.
3. Press **Apply** when you're happy. You'll see the result.
4. Download `rejects.csv` for the rows that need fixing (it has the original line number, the reason and the raw values).
 
The UI is a React + TypeScript app (Vite) in `web/`. In development, Vite proxies `/api` to the PHP server. Inside Docker Compose the web container reaches the API at `http://api:8080`, so make sure `API_PROXY_TARGET=http://api:8080` is set for the `web` service (outside Docker the default `http://localhost:8080` is right).
 
## HTTP API
 
Start it with `php -S 0.0.0.0:8080 -t public public/index.php` (Compose already does this).
 
| Endpoint | Purpose |
| --- | --- |
| `POST /preview` | Multipart upload, field `file`. Returns a `preview_id` and counts per action. |
| `GET /preview/{preview_id}/rows?page=1&action=&reason=` | Matching rows, 50 per page. Never sends the whole file. |
| `POST /apply` | JSON body `{"preview_id":"..."}`. Applies that saved upload. |
| `GET /preview/{preview_id}/rejects.csv` | Skipped and conflicting rows with line number, reason and raw fields. |
 
Uploads and results are kept in the OS temp directory by default. Set `PREVIEW_STORAGE` to use another folder.
 
## How the backend works
 
Everything interesting lives in `src/Import/`. The CLI, API and UI only parse arguments, move files around and format output.
 
1. **Read** (`CsvReader`). Streams the file one row at a time with `fgetcsv`; nothing is ever loaded whole. It copes with a UTF-8 BOM, comma / semicolon / tab delimiters, header case and spacing, blank lines, and Windows-1252 text. A missing, empty or unreadable file, or a header without all nine columns, stops the import with a clear message.
2. **Parse and validate** (`RowParser`). Each row is checked and cleaned: required fields, email shape, role and status values, dates (see below), and `ends_at` not before `starts_at`. Emails are trimmed and lower-cased, names are tidied, and local Pacific/Auckland times are converted to UTC. A row that fails here is a `skip` with its reason and plays no further part.
3. **Classify within the file** (`Planner`). This is the part that needs two passes over the file. Pass one remembers, for each person-and-course, which roles appear and the first `source_updated_at` for each role. Pass two walks the file in order and decides `create`, `duplicate_in_file`, `stale_source` or `role_conflict_in_file`. To keep memory flat for 200,000 rows it stores short hashed keys, not rows.
4. **Compare with the database** (`Importer`). Rows still marked `create` are looked up in batches of 1,000. Compared to what's stored, a row becomes `create` (not there), `unchanged` (identical), `update` (different and not older), or `skip` / `stale_source` (older than what's stored).
5. **Apply** (`Importer` + `EnrolmentRepository`). Only with apply on: everything runs in one transaction, which first takes a PostgreSQL advisory lock so concurrent imports queue up instead of colliding. Changes are written with batched `INSERT ... ON CONFLICT DO UPDATE ... WHERE excluded.source_updated_at >= stored`, so even a race can't replace newer data with older.
 
A dry run is the same code path with the write step switched off, so the preview and the real import can't drift apart.
 
## How the brief's rules are covered
 
| Rule from the brief | Where it's handled |
| --- | --- |
| File is the source of truth | Rows in the file create or update the database; see DECISIONS.md for why I don't delete anything. |
| Never overwrite with older data | Checked in the classifier and again in the SQL `WHERE` clause. |
| Normalise names / emails | `RowParser`. |
| Timestamps in UTC | Parsed as Pacific/Auckland, stored as `timestamptz`. |
| Reject invalid rows, identify the row | Each result carries its 1-based `line`; `rejects.csv` repeats it. |
| Same file twice changes nothing | Second run is all `unchanged` and writes nothing (tested by comparing row versions). |
| Concurrent imports | Advisory lock inside the apply transaction (tested with two real processes). |
| 200,000 rows in 128M | Streaming reader, hashed keys, 1,000-row batches (tested under `memory_limit=128M`). |
 
## Project layout
 
```
.
├── bin/sync                    CLI entry point
├── public/index.php            HTTP API entry point
├── src/
│   ├── autoload.php
│   ├── Cli/Application.php     argument parsing and output
│   ├── Db/                     Connection, Schema, EnrolmentRepository
│   └── Import/                 CsvReader, RowParser, Planner, PlanRow, Importer, ImportException
├── web/                        React + TypeScript UI (Vite)
├── tests/                      PHPUnit tests
├── sample/enrolments_sample.csv
├── docs/CONVENTIONS.md
├── Dockerfile                  PHP 8.4 + pdo_pgsql + Composer
├── docker-compose.yml          PostgreSQL 16, api, web
├── composer.json, phpunit.xml
└── README.md, DECISIONS.md, AI_USAGE.md
```
 
## Configuration
 
Nothing is hard-coded; everything comes from environment variables (the defaults match `docker-compose.yml`).
 
| Variable | Default | Meaning |
| --- | --- | --- |
| `DB_HOST` | `localhost` (`db` in Compose) | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | Database name |
| `DB_USER` | `sync` | Database user |
| `DB_PASSWORD` | `sync` | Database password |
| `PREVIEW_STORAGE` | OS temp dir | Where uploads and previews are kept |
| `API_PROXY_TARGET` | `http://localhost:8080` or `http://api:8080` | Where the Vite dev server proxies `/api` |
 
## Running the tests
 
```sh
docker compose up -d db
docker compose run --rm api composer install
docker compose run --rm api vendor/bin/phpunit
```
 
Skip the slow 200,000-row test while you're iterating:
 
```sh
docker compose run --rm api vendor/bin/phpunit --exclude-group slow
```
 
What's covered:
 
- **Validation and normalisation:** every reason code, emails, names, UTC conversion in winter and summer, DST edge cases.
- **File-level rules:** duplicates, stale rows, role conflicts, precedence, and the rule that invalid rows take no part in those checks.
- **Database behaviour:** UTC storage, idempotency, older data never winning, dry run writing nothing (even with no schema), two simultaneous imports.
- **Scale:** a 200,000-row import under `memory_limit=128M`.
- **CLI:** bad arguments exit with code 2 and a usage message.
 
The database tests use their own `sync_test` database (created automatically) so they never touch your real data. If PostgreSQL isn't reachable they skip rather than fail.
 
## Error handling
 
Missing or unreadable files, empty files, missing columns, wrong column counts, bad values, database errors, concurrent imports and bad arguments all end in a short, readable message and a non-zero exit code (CLI) or a JSON error with a proper status code (API). A bad row never stops the rest of the file; a failure while writing rolls the whole import back.
 
## Not done
 
- The optional MCP server (`preview_import` / `apply_import`) isn't implemented.
- Rows that disappear from a later file are not deleted. See DECISIONS.md.
 