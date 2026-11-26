# Pañol INACAP — agent notes

## Truth and stack
- Current code, migrations, and tests are the SSOT. `GEMINI.md` is the active domain rulebook; `docs/` is historical reference and must not revert consolidated code. `.antigravity/rules.md` (docs-as-SSOT) and `CLAUDE.md` (PHP 8.5 Boost bootstrap) are stale.
- Laravel 13 / PHP 8.3, Livewire 3 + Volt, PHPUnit 12, Tailwind 3 via PostCSS (`vite.config.js` uses only the Laravel plugin despite `@tailwindcss/vite` being listed). Confirm versions with `composer show --direct` or `package.json` before relying on package APIs.

## Commands
- `composer setup`: install, copy `.env`, `key:generate`, `migrate --force`, `npm install --ignore-scripts`, `npm run build`. Local `.env.example` expects PostgreSQL `panol_inacap` on 127.0.0.1:5432.
- Docker alternative: `cp .env.docker.example .env` (`Copy-Item` in PowerShell), `docker compose run --rm app composer install`, `docker compose run --rm app php artisan key:generate`, `docker compose up -d`, `docker compose exec app php artisan migrate --seed`, `docker compose exec app npm install && npm run build`. Services: app :8000, Mailpit :8025, `queue_worker`, healthchecked `db`; see `docs/GUIA_DOCKER.md`.
- Tests: `composer test` (clears config, then `php artisan test`) or `php artisan test --compact tests/Feature/HitoCuatro/CasoIntegracionPI02Test.php` / `--filter=...`. PHPUnit forces SQLite `:memory:`; PostgreSQL-only checks skip on SQLite. No CI, lint, or typecheck scripts.
- After PHP edits run `vendor/bin/pint --dirty --format agent`. Vite manifest or missing UI changes -> `npm run build` or `npm run dev` (`.npmrc` sets `ignore-scripts=true`).
- If `vendor/autoload.php` is missing, run `composer install` before Artisan, Pint, or PHPUnit.

## Architecture and invariants
- Routes are grouped in `routes/web.php` with `role:` (`EnsureUserHasRole`) and prefixes `admin.`, `panol.`, `docente.`; policies are registered manually in `AppServiceProvider.php`, not auto-discovered.
- UI is Volt single-file components under `resources/views/livewire/pages/` (also mounts `resources/views/pages`); reuse sibling components before adding new ones.
- Business logic lives in `app/Services/`. Multi-table writes use `DB::transaction()`; stock/equipment assignment uses `lockForUpdate()` (see `CompraService`, `PrestamoService`).
- Add schema changes only via new dated migrations; never edit consolidated ones. Guard PostgreSQL-only CHECK/SQL with `DB::getDriverName() === 'pgsql'` so SQLite tests still run.
- Enforce authorization server-side (Policies + `role:`), not just hidden Blade buttons. OCR needs human confirmation before stock/budget changes. `BarcodeService` emits linear Code128 labels, not QR. Students have no login. Reuse `FormatoHelper` for RUT/CLP/+56. Incidence PDFs use the private disk behind `IncidenciaPdfController` + `FallaPolicy@view`.
- Application timezone is `America/Santiago` (`config/app.php`); use `now()`/`Carbon` and display timestamps in Chile local time.
- Tests encode CP-01..CP-28 / PI-01..PI-08 contracts in `tests/Feature/Hito*`; add PHPUnit coverage (success, controlled failure, edges, authorization) for logic changes and run affected tests.
- Ask about ambiguous role/state/inventory/UX decisions before coding; call out cross-module impacts (`solicitudes` -> `entregas` -> `devoluciones` -> `fallas` -> `mantenimientos` -> `bajas` -> dashboard/mail/PDF).

## Tooling
- Repo skills in `.agents/skills/` (Laravel best practices, testing, Volt/Livewire, Tailwind, Cloud deploy); Boost MCP is configured in `.agents/mcp_config.json`. Use `search-docs` for version-specific Laravel API questions.
