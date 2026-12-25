# Bitácora de cambios

Registro versionado de entregas: documenta los archivos modificados, qué se hizo, qué se probó y qué QA interno queda pendiente. Las horas se expresan en hora de Venezuela (VET, UTC-4).

## 2026-12-24 20:15 VET — Rama codex/owf-backend-qa-dec24 (entrega para QA interno)

- Rama: codex/owf-backend-qa-dec24
- Commit base: b600eca (origin/main)
- Commits integrados: d1eda11 (cherry-pick de 56108b9, PR 12 "Asesor IA con contexto real y permisos de transacciones compartidas") y 68ff7ee (cherry-pick de cf077a9, OCR OWF-423). Integración limpia, sin conflictos (hubo auto-merge en `app/Http/Controllers/AI/AiExtractionController.php`, que ambos commits tocan; se verificó que la condición final exige `source !== 'ocr'`).
- Destino: rama de QA en el remoto; no es producción.

### Archivos modificados

| Estado | Archivo |
|---|---|
| M | app/Http/Controllers/AI/AiChatController.php |
| M | app/Http/Controllers/AI/AiExtractionController.php |
| M | app/Http/Controllers/AI/AiUserContextController.php |
| M | app/Http/Controllers/Api/AccountController.php |
| M | app/Http/Controllers/Api/TransactionController.php |
| M | app/Http/Controllers/UserFinancialProfileController.php |
| M | app/Models/Repositories/TransactionRepo.php |
| A | app/Observers/AiUserContextObserver.php |
| M | app/Observers/TransactionObserver.php |
| M | app/Policies/TransactionPolicy.php |
| M | app/Providers/AppServiceProvider.php |
| M | app/Services/AI/AiProviderFactory.php |
| A | app/Services/AI/AiUserContextService.php |
| A | app/Services/AccountAccessService.php |
| M | app/Services/TransactionBulkService.php |
| A | tests/Feature/Api/AiAdvisorContextTest.php |
| M | tests/Feature/Api/AiExtractionDirectCreateTest.php |
| M | tests/Feature/Api/CompositeTransactionTest.php |
| M | tests/Feature/Api/PaymentTaxTest.php |
| M | tests/Feature/Api/SharedTransactionCategoryTest.php |
| M | tests/Feature/Api/TransactionCommissionTest.php |
| M | tests/Feature/Api/TransactionPeriodTest.php |
| A | tests/Feature/Api/TransactionPermissionTest.php |
| M | tests/Feature/Api/TransactionRatePrecedenceTest.php |
| M | tests/Feature/Api/TransactionTest.php |
| M | tests/TestCase.php |

Shortstat: 26 files changed, 1415 insertions(+), 253 deletions(-).

### Qué se hizo

- PR 12 (56108b9): el chat del Asesor IA reconstruye el contexto financiero en el servidor (saldos, movimientos, deudas, sueños y cántaros) mediante `AiUserContextService` y `AiUserContextObserver`; `AccountAccessService` centraliza el acceso a cuentas; se cierran fugas de aislamiento e IDOR en cuentas compartidas y transacciones personales (`TransactionPolicy`, `TransactionController`, `TransactionRepo`, `AccountController`).
- OWF-423 (cf077a9): el backend nunca marca `direct_create` cuando la fuente es OCR, aunque el nombre del archivo contenga una frase como "crea directo". Voz y texto conservan el guardado directo. Se añaden pruebas en `AiExtractionDirectCreateTest`.
- No incluido: cambios locales sin commit de OWF-383 (proveedor Codex del Asesor) en otro checkout, porque la decisión vigente es no cambiar el proveedor ni la configuración; tampoco ramas remotas antiguas `ci/pipeline-setup` y `fix/owf-129-provider-name-truncation`, que están por detrás de main.

### Qué se probó

| Prueba | Comando | Resultado |
|---|---|---|
| Suite completa | `artisan test` con PHP 8.3.33, `.env` copiado desde `.env.example` como hace CI, `APP_KEY` de prueba efímera y `GROQ_API_KEY=ci-dummy-key-never-used` | 372 passed (1981 assertions) |
| Suite completa | `vendor/bin/phpunit` con las mismas variables | OK, Tests: 372, Assertions: 1981, PHPUnit Deprecations: 2 (metadata en doc-comments, preexistente) |
| Pruebas dirigidas | `--filter 'AiExtractionDirectCreateTest\|AiAdvisorContextTest\|TransactionPermissionTest'` | 27 passed (94 assertions) |
| Sintaxis PHP | `php -l` sobre los archivos PHP modificados | Sin errores de sintaxis |
| Dependencias | Verificación de `vendor` | Copia independiente (no symlink) desde otro worktree |

### QA interno pendiente

- Probar en QA el Asesor IA con contexto real y los permisos de transacciones/cuentas compartidas con usuarios ficticios.
- Probar OCR con foto real cuyo nombre contenga "crea directo" y confirmar que pasa por revisión editable.
- Decidir el merge; no se hizo merge ni deploy.
