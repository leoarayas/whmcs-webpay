# Changelog

All notable changes to **whmcs-webpay** are documented here. The format is based
on [Keep a Changelog](https://keepachangelog.com/) and the project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Consulta de estado en Transbank (`GET /transactions/{token}`) para recuperar pagos cuyo retorno se
  perdió: corre con el cron de WHMCS y hay un botón "Consultar en Transbank" en la factura del
  administrador. Nunca confirma transacciones: solo registra las que ya estén `AUTHORIZED`.
  Requiere copiar `includes/hooks/webpaydirecto.php` al WHMCS.

### Fixed
- El registro de un pago se reserva de forma atómica, se libera si la escritura en WHMCS falla y no
  se repite si el token ya está en las transacciones. El cron consulta como máximo 5 pagos por corrida.

## [1.3.0] - 2026-12-04

### Added
- El `Callback Secret` también acepta `file:/ruta/credenciales.php` y `tbk1:...`: el callback y la
  pantalla de configuración resuelven el valor antes de validar la firma, así ningún secreto queda en
  la base de datos.
- Tests de `TransbankApi::create()` con credenciales en archivo, valores planos, valores faltantes y
  factory de pruebas.

### Changed
- PHPStan sube de nivel 3 a **nivel 6** y deja de excluir `AmountNormalizer` e `Intermediate`.
- El CI ejecuta PHPStan en modo estricto (antes usaba `|| true`, así que nunca fallaba).

## [1.2.0] - 2026-12-04

### Added
- `WebpayDirecto\Credentials` para resolver las credenciales del gateway en tres formatos:
  valor plano, `file:/ruta/credenciales.php` (fuera del webroot, permisos `600`, con las claves
  `apiKey` y `apiSecret`) y `tbk1:...` (cifrado con `encrypt()` de WHMCS). Con `file:` la base de
  datos guarda solo la ruta y el secreto no queda en `tblpaymentgateways`.
- Tests unitarios del resolver (`tests/Unit/CredentialsTest.php`).

### Fixed
- El callback server-to-server fallaba con `Class "TransactionStore" not found` porque usaba la clase
  sin el namespace: ahora importa `WebpayDirecto\TransactionStore`. Es el fallo que mantenía rojo el
  test de integración y el CI desde agosto.
- `phpstan-stubs.php` declara `QueryStub`/`SchemaStub` con tipos concretos, así PHPStan deja de reportar
  `Cannot call method table()` en `TransactionStore`.
- Timed HMAC signature validation for callback (`X-Clevers-Timestamp` header,
  configurable replay window via `callbackReplayWindow`). Closes CLE-82,
  CLE-88, CLE-106.
- Per-token rate limiting for callback, configurable via `callbackRateLimitMax`
  and `callbackRateLimitWindow`. Closes CLE-132.
- Explicit schema installer `bin/install.php` exposing
  `WebpayDirecto\TransactionStore::install()` as the canonical entrypoint for
  provisioning the gateway tables. Closes CLE-89.
- Structured logger helper `PaymentProcessor::logStructured($severity, $event,
  $context)` with `debug|info|warn|error` severity routing. Closes CLE-83.
- `TransbankClientInterface` so the create/commit flow can be exercised with
  end-to-end mocks. Closes CLE-80, CLE-142.
- New tests:
  - `tests/Unit/RateLimitTest.php`
  - `tests/Integration/CreateCommitFlowTest.php`
- CI matrix on `7.4 / 8.1 / 8.2 / 8.3` with PHPStan level 3 on `lib/`.
  Closes CLE-81, CLE-111, CLE-114, CLE-115, CLE-116, CLE-139.
- `CHANGELOG.md`, `CONTRIBUTING.md`, `CODEOWNERS`, and GitHub issue templates
  (`bug_report.md`, `feature_request.md`, `payment_incident.md`). Closes
  CLE-129, CLE-130, CLE-131, CLE-140, CLE-141, CLE-143.

### Changed
- README aligned with the actual PHP matrix in CI.
- Consolidated CI workflows into a single `.github/workflows/ci.yml`.

## [1.0.0] - 2026-06-26

### Added
- Initial public release with Webpay Directo integration for WHMCS 8.x.
