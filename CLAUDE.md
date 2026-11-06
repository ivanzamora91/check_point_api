# Kron API

Laravel 12 API for a multi-company attendance SaaS. Full plan (Spanish): docs/PLAN_DESARROLLO.md. Setup and conventions: README.md.

Sibling projects: ../check_point_web (Next.js), ../check_point_movil (Expo).

## Rules
- DB naming is mandatory: tables plural Spanish, columns singular Spanish, no ñ/accents. `tests/Feature/ConvencionNombresTest.php` enforces it.
- Models extend `App\Models\ModeloBase`, declare `$table`; soft deletes via `App\Models\Concerns\EliminacionLogica`. Migrations use `marcasTiempo()` / `eliminacionLogica()` macros.
- Domain code (models, services in `app/Servicios`, requests, routes) is named in Spanish.
- No spatie/laravel-permission: RBAC lives in `Usuario::tienePermiso()` + `App\Support\CatalogoPermisos` + `Gate::before`.
- API errors use `{codigo, mensaje}` (see `respuestaError()` and `App\Exceptions\ErrorNegocio`).
- Every tenant query must be scoped through `Usuario::empresasAccesibles()` / `acceso.empresa` middleware.
- The system admin has no access to tenant data except an open support session (`sesiones_soporte`, tied to the login token): read-only (`.ver` permissions), every request logged in `accesos_soporte`, and nothing written to the client's `auditorias`.

- Face recognition is pure PHP (no Python, no cloud — user decision): ONNX models via `ankane/onnxruntime` (FFI) + GD, behind `App\Servicios\Facial\ProveedorFacial`. Detection must stay at the model's full 640 input: smaller sizes measurably hurt landmark precision.

## Commands
- Tests: `php artisan test` (uses MariaDB database `check_point_pruebas`); facial tests need `php -d extension=ffi vendor/bin/pest`
- Format: `vendor/bin/pint`
