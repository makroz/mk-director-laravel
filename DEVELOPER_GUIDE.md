# 📖 Manual del Desarrollador — MK-Director (`mk-laravel`)

Bienvenido a la guía oficial de **MK-Director Core**, el motor de backend diseñado para acelerar el desarrollo de APIs robustas mediante una capa de abstracción potente sobre Laravel.

> ## 🔴 Antes de leer nada de acá
>
> **1. La versión.** Lo publicado en Packagist es `v1.8.0` (2026-06-29); la
> rama `dev` está **más de 200 commits** por delante y **sin tag**. Un
> `composer require makroz/director-laravel` se lleva la vieja —sin el flujo
> OTP de contraseña, sin los fixes de `canMk()`— y **no avisa**. El cableado
> correcto (`path repository` con symlink) está en
> **`docs/guides/ARRANQUE.md`** del monorepo.
>
> **2. Los flags `--with-*` ya no existen.** `--with-crud`,
> `--with-auth-rbac`, `--with-status` y `--status-values` fueron **eliminados**
> (BC break R-PKG-047 D2): hoy son defaults ON y se apagan con `--no-crud`,
> `--no-rbac`, `--no-status`. **Varias secciones de este documento todavía los
> muestran** — quedaron como registro de qué se arregló en cada sprint. Leelas
> por el *por qué*, no copies los comandos. La tabla de flags vigente está en
> el `README.md`.
>
> **3. Si estás arrancando un proyecto**, no empieces por esta guía:
> `docs/guides/ARRANQUE.md` (de cero a una API corriendo) y después
> `docs/guides/TRAMPAS.md` (lo que muerde cuando ya anda). Esta guía es la
> referencia del motor, no el camino de entrada.

---

## 🏗️ 1. Arquitectura y Filosofía

MK-Director se basa en el principio de **Zero-Coupling** y **Configuración sobre Código**. El objetivo es que puedas definir el comportamiento de un módulo completo (CRUD, búsquedas, caché, plugins) simplemente configurando un arreglo en tu controlador.

### Flujo Estándar de Respuesta

**R-PKG-024 (v1.7.0 GA) — SINGLE-LEVEL ENVELOPE**. Todas las respuestas de MK-Director siguen este formato canónico:

**Colección paginada** (single-level + grouped pagination envelope, R-PKG-024 v1.7.0 + R-PKG-032 v1.8.0):

```json
{
  "success": true,
  "message": "",
  "data": [...items...],          // ← array directo de items (NO paginator nested)
  "__extraData": {                // ← top-level (sibling de `data`)
    "pagination": {               // ← R-PKG-032 v1.8.0 MAJOR — pagination metadata GROUPED
      "current_page": 1,
      "last_page": 10,
      "per_page": 20,
      "total": 200,
      "has_more_pages": true
      // CursorPaginator emite: per_page + next_cursor + prev_cursor
    },
    "plugin_verified": true       // ← Custom keys del consumer viven FLAT aquí
  },
  "debugMsg": []
}
```

**Single resource** (no collection, no pagination):

```json
{
  "success": true,
  "message": "Recurso creado con éxito",
  "data": {                       // ← objeto único (resource)
    "id": "uuid-...",
    "name": "Juan Pérez",
    ...
  },
  "debugMsg": []
}
```

**Error response**:

```json
{
  "success": false,
  "message": "Recurso no encontrado",
  "errors": {                     // ← validación errors (FormRequest)
    "email": ["El email es requerido"]
  },
  "debugMsg": []
}
```

> **R-PKG-024 (v1.7.0 GA) — PROHIBIDO `data.data`**: el legacy nested shape (`data: { data: [...], links, meta }`) está **ELIMINADO** en v1.7.0. No hay flag opt-in, no hay BC bridge. El envelope es siempre single-level. Frontend `@makroz/web` + `@makroz/mobile` consumen este shape vía `useMkList` / `useMkInfiniteList` (que ahora leen solo top-level `__extraData`).
>
> **Migration**: ver CHANGELOG.md `## [v1.7.0] - GA - Single-level envelope (R-PKG-024)` para el migration guide completo (consumer code, frontend hooks, `ListManager::getExtraData` keys).
>
> **Audit**: `php artisan mk:status --response-shape` ahora detecta `data.data` y reporta como `error` (no warning). Non-ignorable post-GA.
>
> **R-PKG-032 (v1.8.0 MAJOR) — PAGINATION ENVELOPE GROUPING**: post-v1.8.0, las 5 (LengthAwarePaginator) / 3 (CursorPaginator) keys snake_case de paginación se agrupan bajo `__extraData.pagination`. Custom keys (audit_checked, request_id, etc.) siguen planas. **BC break clean** sin flag opt-in. Consumers v1.7.x que lean `response.__extraData.last_page` flat deben migrar a `response.__extraData.pagination.last_page`. Ver [CHANGELOG.md `## [v1.8.0]`](CHANGELOG.md) + `docs/UPGRADE_1.7_1.8.md` (migration guide completo con snippets PHP+TS BEFORE/AFTER).
>
> **v1.7.1-rc1 (post-fase 12 RETO feedback, 2026-06-28)** — 3 fixes pineados en este release:
>
> - **PKG-NEW-17 (HIGH) — Scaffolder `MakeAuthUserCommand` ya NO emite los placeholders `{{moduleNameLower}}` / `{{moduleNamePluralLower}}` literales en strings PHP dinámicos** (register + verify-email routes). Causa raíz: `generateStub()` solo aplica `str_replace` a los stubs, NO a los replacement values. Runtime symptom pre-fix: HTTP 500 `Auth guard [{{moduleNameLower}}] is not defined.` en `POST /api/{scope}/auth/register`. Fix: PHP interpolation `{$scopeLower}` / `{$scopePlural}` en todos los strings dinámicos + cambio de `<<<'PHP'` (NOWDOC) a `<<<"PHP"` (heredoc con interpolation) en el array de verify replacements. Solution of root: bug class completo pineado (incluye verify routes, no solo el register reportado por RETO). Consumer ya NO necesita el workaround `sed` (R-AD-020).
> - **PKG-NEW-18 (MEDIUM) — `BaseController::extractPaginationMetadata()` ahora incluye `has_more_pages` (boolean) para `LengthAwarePaginator`**. Antes solo emitía 4 keys (`current_page, last_page, per_page, total`). `ListManager::getExtraData()` ya emitía las 5 — drift entre 2 helpers del mismo paquete, fixed. `CursorPaginator` NO emite `has_more_pages` (no tiene el método). `@makroz/core` `MkListResponse<T>.__extraData` type YA pineaba `has_more_pages?: boolean` — NO requiere cross-stack update.
> - **BUG-NEW-auto-discover-serve (CRITICAL) — `MK_AUTO_DISCOVER_ABILITIES=true` + `php artisan serve` ya NO bricked dev server**. Fix: skip argv para long-running CLI contexts + `Artisan::call()` en lugar del malformed `$this->app->call(Class, params)`. Consumer ya NO necesita comentar el flag en `.env` (R-AD-021).
>
> Ver [CHANGELOG.md `## [v1.7.1-rc1]`](CHANGELOG.md) para el detalle completo + sprint `makromania/260628-2030--pkg-new-17-18-and-bug-auto-discover-serve` (PR #40 mergeado a dev 2026-06-29).

### 1.4. `__extraData` opt-in para paginators (HALLAZGO-NEW-FASE14-02)

**Regla canónica**: el campo `__extraData` se emite **SOLO** cuando el endpoint retorna un paginator (`AbstractPaginator` o `CursorPaginator`). Para endpoints no paginados, el envelope canónico es el simple `{success, message, data, debugMsg}` — **sin** `__extraData`.

Esta es la tabla resumen de qué endpoints emiten `__extraData` y cuáles no, pineada a partir del feedback RETO fase 14 (2026-06-29):

| Endpoint | ¿Emite `__extraData`? | Forma de `data` | Notas |
|---|---|---|---|
| `POST /api/{scope}/auth/login` | NO | `{access_token, refresh_token, token_type, expires_in, admin}` | Login scaffolded |
| `POST /api/{scope}/auth/refresh` | NO | `{access_token, refresh_token, token_type, expires_in}` | Refresh scaffolded |
| `POST /api/{scope}/auth/logout` | NO | `true` | Logout scaffolded (usa `AuthUser::safeLogoutCurrentToken()`) |
| `POST /api/{scope}/auth/register` | NO | subset del user model | Register scaffoldeado (no se emite con `--multi-tenant`) |
| `POST /api/{scope}/auth/forgot` | NO | `null` | Forgot scaffolded |
| `POST /api/{scope}/auth/reset` | NO | `true` | Reset scaffolded |
| `GET /api/{scope}/auth/me` | NO | user model (con `roles[].abilities[]`) | Me endpoint |
| `GET /api/{scope}/{resource}` (paginated) | **SÍ** | `data: [...items...]` + `__extraData.pagination: {...}` | Collection paginada — **único caso** que agrupa |
| `GET /api/{scope}/{resource}/{id}` | NO | user model (resource) | Show endpoint |
| `POST /api/{scope}/{resource}` | NO | model creado (resource) | Store endpoint |
| `PUT/PATCH /api/{scope}/{resource}/{id}` | NO | model actualizado (resource) | Update endpoint |
| `DELETE /api/{scope}/{resource}/{id}` | NO | `true` | Destroy endpoint — ver §1.5 (REST conventions) |

**Custom keys del consumer** (`audit_checked`, `request_id`, etc.) — viven planas en `__extraData` cuando este se emite (i.e. en endpoints paginados). NO se anidan bajo `__extraData.pagination`.

**Reglas binding**:
- `__extraData` es **opt-in** — SOLO paginators lo emiten.
- `__extraData.pagination` es grouping (R-PKG-032, v1.8.0+) — keys snake_case dentro.
- Endpoints no paginados NUNCA emiten `__extraData` (ni siquiera un objeto vacío `{}`).
- Si tu consumer necesita `__extraData` en un endpoint no paginado (e.g. agregar `audit_checked` al login), usa el parámetro `$extra` del helper `sendResponse()`: `return $this->sendResponse($result, '', 200, ['audit_checked' => true])`.

**Spec**: HALLAZGO-NEW-FASE14-02, feedback RETO fase 14 (2026-06-29).

---

### 1.5. REST conventions — DELETE 200+body vs 204 No Content (HALLAZGO-NEW-FASE14-04)

El paquete usa **HTTP 200 con envelope canónico** para TODOS los endpoints de mutación (DELETE / PUT / PATCH), incluido DELETE. Esto es decisión de diseño deliberada para mantener consistencia con el envelope JSON canónico del paquete (ver §1 arriba).

| Endpoint | HTTP status | Body | Por qué |
|---|---|---|---|
| `DELETE /api/{scope}/{resource}/{id}` | **200** | `{success: true, message: "...", data: true, debugMsg: []}` (envelope canónico) | Consistencia con envelope — 200 con body confirma éxito + audit message. El campo `data: true` es el "ack" semántico. |
| (REST-canonical alternativo) | 204 | (sin body) | Más REST-strict pero rompe la consistencia del envelope canónico |
| `DELETE` de una fila que otra tabla todavía referencia | **409** | `{success: false, message: "No se puede eliminar: tiene registros vinculados. Desactivalo en lugar de borrarlo.", __extraData: {code: "ERR_CONFLICT"}}` | Antes la violación de FK salía como **500**. Sólo las FK: PostgreSQL `23503`, MySQL/MariaDB `23000` + `1451`/`1217`, SQLite `FOREIGN KEY constraint failed`. Cualquier otro error de la consulta sigue de largo sin cambios. El borrado corre en una transacción: la fila y lo que tocaron sus hooks quedan como estaban. `HasMkMedia` borra los archivos en `deleted` (no en `deleting`), así que una FK que frena el borrado no se lleva los archivos. |

**¿Por qué 200+body en vez de 204?**

El envelope canónico del paquete siempre incluye `success`, `message`, `data`, `debugMsg`. Forzar 204 sin body rompería esta consistencia (clientes que esperan el envelope fallarían al parsear). Adicionalmente, 200 con `data: true` permite que el front distinga "borrado OK" de un "idempotent no-op" (e.g. si el ID no existía → `success: false` con `message: "Resource not found"`).

**Workaround del consumer** (si querés aceptar ambos en tests, e.g. RETO fase 14):

```php
// En vez de assertNoContent() (estricto 204)
expect($response->status())->toBeIn([200, 204]);
expect(Model::find($id))->toBeNull();  // verificación real (la fuente de verdad)
```

**Opt-in a 204 No Content**: NO soportado en v1.8.x. Si tu consumer lo requiere explícitamente, override el método `destroy()` en tu controller scaffoldeado y retornar `response()->noContent()`. Considerar soporte nativo en v1.9.0 si hay demanda concreta (RETO no lo requiere, ningún otro consumer público todavía).

**Spec**: HALLAZGO-NEW-FASE14-04, feedback RETO fase 14 (2026-06-29).

### 1.7. Modelos globales vs per-scope y tablas compartidas (R-PKG-035)

Decisión arquitectónica pineada en R-MK-001 (MME): algunos modelos son **per-scope** (viven en `App\Modules\{Scope}\Models`), otros son **globales del paquete** (compartidos por todos los scopes). Pregunta recurrente de consumers: "¿por qué existen estas tablas y cómo identifican a qué scope pertenecen?". Tabla canónica:

| Tabla | Filas por scope | Polimórfica | Quién la usa | Por qué existe |
|---|---|---|---|---|
| `users` | 0 (Laravel default) | — | Laravel | Default migration de `0001_01_01_000000_create_users_table.php`. **NO la usa el paquete** — la mantenemos por BC con defaults Laravel (no romper consumers que esperan la tabla). |
| `auth_users` | 0 (vacía siempre) | — | Base `AuthUser::$table = 'auth_users'` | Default `$table` del modelo abstracto `Mk\Director\Auth\Models\AuthUser`. **Las subclases (Admin, Member, etc.) DEBEN sobreescribirla con `protected $table = '{scope}s'`** vía scaffolder. Si una subclase NO override, **v1.8.3-rc0+ `AuthUser::boot()` defensivo lanza `LogicException`** con mensaje accionable. Antes de v1.8.3, drift footgun: el modelo intentaba usar `auth_users` (tabla vacía) → queries de login/me/refresh retornaban `null` silenciosamente. **Ahora error explícito en runtime**. |
| `{scope}s` (e.g. `admins`, `members`, `customers`) | Una fila por user | — | Modelo del scope (`Admin`, `Member`, `Customer`) | **Per-scope**. Cada scope es un bounded context autocontenido (R-MK-001). Cross-scope data leak es estructuralmente imposible. |
| `roles` | Global (4 default) | — | `Mk\Director\Auth\Models\Role` | **Global del paquete** — compartida por todos los scopes. NO crear `App\Modules\Admin\Models\Role`. Usá los globales vía `use Mk\Director\Auth\Models\Role`. Lleva `is_fixed` (`FixedStatus` enum: `0` Editable / `1` Fixed); el rol `super-admin` se siembra Fixed. |
| `abilities` | Global (~16 default) | — | `Mk\Director\Auth\Models\Ability` | **Global del paquete** — compartida por todos los scopes. Misma justificación que `roles`. Lleva `is_fixed` (`FixedStatus` enum: `0` Editable / `1` Fixed); la ability wildcard `*` se siembra Fixed. |
| `role_user` | Polimórfica | ✅ `(role_id, user_id, user_type)` con UNIQUE index | Pivot `MkRoleUserPivot` | **Polimórfica**. `user_type = 'App\Modules\Admin\Models\Admin'` (auto-set por `MkBelongsToMany::from()`). Permite que un admin y un member tengan roles independientes sin colisión. **Cross-scope data leak imposible**. |
| `ability_user` | Polimórfica | ✅ `(ability_id, user_id, user_type)` con UNIQUE index | Pivot `MkAbilityUserPivot` | **Polimórfica** (idéntica justificación a `role_user`). `user_type` discrimina el scope. |
| `ability_role` | Global (no polimórfica) | ❌ `(ability_id, role_id)` | Tabla de abilities del paquete | **NO polimórfica — y está BIEN**. Las abilities son globales del paquete, los roles son globales del paquete, por lo tanto el vínculo `ability ↔ role` también es global. La dimensión que cambia por scope es el `user` (cada scope tiene su tabla), y eso lo resuelve `user_type` en `role_user`/`ability_user`. |
| `personal_access_tokens` | Sanctum v4 | — | `Laravel\Sanctum\PersonalAccessToken` | Sanctum tokens. Si tu scope usa `HasUuids`, aplicá `php artisan mk:fix:sanctum-uuids` para parchear `morphs` → `uuidMorphs`. |

**Implicancia práctica**:
- Cuando agregues un scope nuevo (e.g. `Member` con `php artisan mk:make:auth-user Member`), el scaffolder crea la tabla `members` + asigna roles via la pivot polimórfica `role_user` con `user_type = 'App\Modules\Member\Models\Member'`. Las roles existentes (4 default: `super-admin`, `admin`, `editor`, `viewer`) son compartidas con scope Admin — un `member` puede tener el rol `viewer` si se lo asignás. Si querés segregar abilities por scope visualmente, usá convención de naming (`admin.admins.view`, `member.profiles.edit`).
- `AuthUser::boot()` defensivo (R-PKG-035, v1.8.3-rc0+) — si tu scope NO override `protected $table`, lanza error explícito en lugar de usar `auth_users` silenciosamente. Ver § 1.6 de este DEVELOPER_GUIDE para el detalle.
- **`is_fixed` (FixedStatus enum)** — ambas tablas globales `roles` y `abilities` llevan la columna `is_fixed` (`unsignedTinyInteger`, default `0`), casteada al enum int-backed `Mk\Director\Auth\Enums\FixedStatus` (`0` = Editable, `1` = Fixed). El rol `super-admin` y la ability wildcard `*` se siembran con `is_fixed = 1` (`mk:auth:create-super-admin` los pinea, y el `{Scope}RolesSeeder` scaffoldeado los marca Fixed). Semántica: una fila Fixed es de sistema y **NO debe editarse ni eliminarse desde el CRUD** — trátala como read-only en frontend/policies. Los `RoleResource`/`AbilityResource` exponen el valor numérico (`->value`, contrato API).

**Cross-ref**: R-MK-001 (MME), R-PKG-021 + R-PKG-022 (polimorfismo triple defensa), R-PKG-035 (DB defensive + helper público).

### 1.8. CORS para Sanctum cookie mode futuro (R-PKG-035 + HALLAZGO-NEW-FASE15-09)

Hoy el paquete funciona con Bearer tokens via `Authorization` header (Laravel default CORS OK). El `@makroz/web` + `@makroz/mobile` están pineando cookies httpOnly como storage backend (`CookieStorageAdapter` + `SecureStore`), pero el flujo actual sigue siendo Bearer header.

**Cuando migres a Sanctum v4 cookie mode** (cookies httpOnly emitidos por el server, browser los manda automáticamente):
- Laravel default `HandleCors` middleware NO incluye `Access-Control-Allow-Credentials: true` + el origin debe ser específico (NO `*`). Si no lo configurás, el browser bloquea la response.

**Snippet para `config/cors.php`** (futuro, post-v1.8.3 cuando bumpees a Sanctum cookie mode):
```php
<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => explode(',', env('FRONTEND_ORIGINS', 'http://localhost:3000')),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,  // ← CRÍTICO para cookies httpOnly cross-origin
];
```

**Variables de entorno necesarias** (`.env`):
```bash
FRONTEND_ORIGINS="http://localhost:3000,https://admin.tu-dominio.com"
SANCTUM_STATEFUL_DOMAINS="localhost:3000,admin.tu-dominio.com"
SESSION_DOMAIN=".tu-dominio.com"
```

**Por qué NO está pineado por default en el scaffolder**: Bearer flow funciona perfectamente con defaults. Cookie mode es decisión del consumer (YAGNI pinearlo si no se usa). El scaffolder `mk:make:auth-user --with-cookie-mode` (futuro) podría pinearlo automáticamente si Mario lo aprueba en un sprint próximo.

**Cross-ref**: HALLAZGO-NEW-FASE15-09 (R-PKG-035), `mk-director-web/SKILL.md` § CookieStorageAdapter, `mk-director-mobile/SKILL.md` § SecureStore.

---

## ⚙️ 2. Configuración (`mk_director.php`)

Después de publicar la configuración (`php artisan vendor:publish --tag=mk-config`), puedes ajustar el comportamiento global:

- **`debug`**: Habilita tiempos de ejecución y análisis de queries (EXPLAIN).
- **`list`**: Configura `default_per_page` y el `max_per_page`.
- **`features.auto_cache`**: Activa el **"Magic Cache"** global, el cual invalida automáticamente tags de caché al detectar escrituras (`INSERT`, `UPDATE`, `DELETE`) en las tablas correspondientes.

---

## ⚡ 3. Creando un Módulo con `SmartController`

La forma más rápida de crear un CRUD completo es extender `SmartController` y declarar la configuración del módulo en `$mkConfig`.

### Ejemplo de Controlador:
```php
namespace App\Modules\Surveys\Controllers;

use Mk\Director\Controllers\SmartController;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Services\SurveyService;
use App\Modules\Surveys\Resources\SurveyResource;

class SurveyController extends SmartController
{
    protected array $mkConfig = [
        'model'      => Survey::class,      // Modelo Eloquent
        'service'    => SurveyService::class, // (Opcional) Lógica de negocio (hooks)
        'resource'   => SurveyResource::class,// (Opcional) API Resource para transformar data
        'searchable' => ['title', 'description'], // Campos habilitados para búsqueda `q=`
        'with'       => ['category'],        // Eager loading fijo
        'features'   => [
            'auto_cache'       => true,      // Sobrescribe el global para este módulo
            'pagination_type'  => 'cursor',  // Options: length_aware, cursor
        ],
    ];
}
```

> 💡 **Cómo funciona**: `SmartController` ya incluye el trait `CRUDSmart`, que lee `$mkConfig` y ejecuta el CRUD completo. Los plugins (`MkAuditLoggerPlugin`, `MkMultiTenantPlugin`) detectan automáticamente los `SmartController` y hookan el ciclo de vida (audit log, multi-tenancy) sin código extra. El scaffolder `mk:module` genera exactamente este esqueleto.

### 3.1 Parámetros Disponibles en `$mkConfig`

| Parámetro | Tipo | Descripción |
|-----------|------|-------------|
| **`model`** | `string` | **Requerido**. Nombre de clase FQCN del modelo Eloquent. |
| **`service`** | `string` | **Opcional**. Nombre de clase FQCN del servicio que implementa `MkModuleServiceInterface` para interceptar eventos. |
| **`resource`** | `string` | **Opcional**. Nombre de clase FQCN del API Resource de Laravel para dar formato a las respuestas. |
| **`dto`** | `string` | **Opcional**. DTO para validación estricta del payload de entrada. |
| **`searchable`** | `array` | **Opcional**. Lista de columnas de la tabla del modelo en las cuales buscar mediante el parámetro `q=`. |
| **`with`** | `array` | **Opcional**. Relaciones Eloquent fijas a cargar mediante Eager Loading. |
| **`withCount`** | `array` | **Opcional**. Contadores de relaciones Eloquent fijos a cargar mediante `withCount()`. |
| **`allowedIncludes`** | `array` | **Opcional**. Relaciones que el frontend puede solicitar dinámicamente mediante `include=rel1,rel2`. |
| **`allowedWithCount`** | `array` | **Opcional**. Contadores de relación que el frontend puede solicitar dinámicamente mediante `with_count=rel1`. |
| **`enumMap`** | `array` | **Opcional**. Mapa de `[campo => EnumClass]` para validar y castear automáticamente valores a Enums de PHP 8.1+. |
| **`plugins`** | `array` | **Opcional**. Lista de plugins locales para interceptar el ciclo del controlador. |
| **`cache_ttl`** | `int` | **Opcional**. Tiempo de vida del caché del controlador (segundos). Sobrescribe el valor global. |
| **`cache_tags`** | `array\|string` | **Opcional**. Tags de caché a usar. Por defecto es el nombre de la tabla del modelo. |
| **`features`** | `array` | **Opcional**. Toggles de features locales: `auto_cache` (bool), `pagination_type` (`'length_aware'` o `'cursor'`). |

---

### 3.5 Scaffolding modules with RBAC (`--with-rbac`)

A partir de **v1.5.0**, el comando `mk:module` acepta el flag `--with-rbac`
que genera un trío RBAC completo (User + Role + Ability + 2 pivots + 3
Policies + RbacService + ServiceProvider con Gate bindings) en un solo paso.

#### Uso

```bash
php artisan mk:module Admin --with-rbac --middleware=api,auth:admin
```

🔴 **`--middleware` es obligatorio con `--with-rbac`.** Las 18 rutas generadas
asignan roles y editan usuarios; sin middleware quedaban públicas. La lista va
separada por coma y el `Routes/api.php` generado envuelve TODAS las rutas en
`Route::middleware([...])->group(...)`. Omitirla (o pasarla vacía) aborta antes
de escribir nada, como `--kind=consumer` sin `--managed-by` en
`mk:make:auth-user`. Un middleware con coma en sus parámetros (`throttle:60,1`)
no entra en la lista: agregalo a mano en `Routes/api.php`. `--middleware` sin
`--with-rbac` también aborta: el pack estándar no lo emite.

El middleware tiene que **autenticar al usuario del módulo en el guard por
defecto**: ahí lo buscan las Policies y `ModuleRbacGrantGuard` (ej:
`auth:admin`, que llama `shouldUse('admin')`, con un guard cuyo provider sea el
modelo del módulo). Sin actor, la Policy deniega todo.

Genera **22 archivos** en `app/Modules/Admin/`:

| Carpeta | Archivos | Propósito |
|---|---|---|
| `Models/` | `Admin.php`, `Role.php`, `Ability.php` | Eloquent models del scope RBAC |
| `Controllers/` | `AdminController.php`, `RoleController.php`, `AbilityController.php` | CRUD + acciones custom (`assignRole`, `syncAbilities`) |
| `Requests/` | `StoreAdminRequest.php`, `UpdateAdminRequest.php` | Validación del alta y la edición del usuario |
| `Policies/` | `AdminPolicy.php`, `RolePolicy.php`, `AbilityPolicy.php` | Default-deny + `before()` super-admin bypass |
| `Services/` | `RbacService.php` | Helper: `assignRole`, `syncAbilities`, `userHasAbility` |
| `Database/Migrations/` | 5 archivos con timestamps secuenciales | 3 entity tables + 2 pivots con FK + `cascadeOnDelete` |
| `Routes/` | `api.php` | CRUD endpoints para los 3 controllers |
| `Contracts/`, `DTOs/`, `Repositories/` | (reusados del módulo estándar) | DTO, Repository Interface + Implementation |
| (raíz del módulo) | `AdminModuleServiceProvider.php` | `Gate::policy()` + `Gate::define()` auto-bind, `RbacService` singleton |

#### Convenciones

- **Naming de tablas**: scope-prefixed — `admin_users`, `admin_roles`,
  `admin_abilities`, `admin_role_user`, `admin_ability_role` (decisión D3:
  evita colisión de pivots con otros módulos).
- **FK constraints**: ambos lados de los pivots tienen
  `constrained('admin_X')->cascadeOnDelete()` (R-RISK-001, hardening
  R3-014 — el bug histórico de `role_user` sin FK).
- **User model**: extiende `Illuminate\Foundation\Auth\User` (NO
  `Mk\Director\Auth\Models\AuthUser` — decisión D2). Para agregar
  login al módulo, ejecutá `mk:make:auth-user Admin` **por separado**
  (R-PKG-009 cubre el flag `--login-field`).
- **Default-deny**: cada Policy usa `$user->hasAbility('admin.admins.X')`
  en todos los métodos. `before()` retorna `true` para users con role
  `super-admin`, `null` para que el chain normal de abilities corra
  (RBAC-004).
- **El CRUD pasa por la Policy**: los tres controllers prenden
  `'authorize_with_policy' => true` y NO declaran `service` (`RbacService` no
  es un `MkModuleServiceInterface`; declararlo daba 500 en los 15 endpoints).
- **Validación del usuario**: `name`, `email` (único en `admin_users`) y `password` (8 a 255, sin carácter nulo) dan `422` en
  el campo. Al editar sólo se mira lo que viene; para no cambiar la contraseña, no la mandes (`null` es un `422`). 🔴 Si
  agregás una columna, sumá su regla en los dos Requests: sin regla no se guarda, y no hay ningún error (`write_only_validated`).
- **Escalada**: `assignRole`, `revokeRole`, `syncAbilities` y el
  `update`/`destroy` de usuarios y roles pasan por
  `Mk\Director\Auth\Access\ModuleRbacGrantGuard` (403, mismos códigos que
  `AccessGrantGuard`): `super-admin` es fijo (no se sincroniza, renombra ni
  borra, y ningún rol se renombra a él — `ERR_FIXED_ROLE`); nadie cambia sus
  roles ni las abilities de un rol que tiene, ni borra su propia cuenta
  (`ERR_SELF_ACCESS_CHANGE`, «No puede borrar su propia cuenta.»; el
  `destroy` generado llama `assertCanDeleteUser()`); nadie
  toca a un usuario —ni su contraseña— o un rol de alguien con más acceso
  (`ERR_TARGET_OUTRANKS_ACTOR`); sólo se asigna, quita o sincroniza lo que el
  actor tiene (`ERR_ACCESS_NOT_HELD`). Un super-admin queda afuera del rango y
  de lo concedido, no de lo fijo ni de sus propios roles.
- **Tenant**: usuario y rol se cargan con `findScopedOrFail()` (el del rol,
  con su tercer argumento `Role::class`): con `MkMultiTenantPlugin`, la fila
  de otro tenant da 404.
- **Ability names**: `{scope}.{resource}.{action}` — `admin.admins.view`,
  `admin.roles.syncAbilities`, `admin.abilities.viewAny`, etc. Total: 15
  abilities explícitas en `discoverAbilities()` (D5 — fuente de verdad
  para `mk:discover-abilities` en R-PKG-007).

#### End-to-end example

```bash
$ php artisan mk:module Admin --with-rbac --middleware=api,auth:admin
🚀 Iniciando generación del módulo MK-API: Admin
  📁 Controllers/, Contracts/, DTOs/, Enums/, Models/, ...
  📄 Generando archivos...
   ✅ Models/Admin.php
   ✅ Models/Role.php
   ✅ Models/Ability.php
   ✅ Controllers/AdminController.php
   ... (13 archivos más)
   ✅ Database/Migrations/2026_06_24_153022_create_admin_users_table.php
   ... (4 migrations más)
 - Auto-registrado en bootstrap/providers.php

✅ Módulo Admin con RBAC triad generado:
   • 3 Models    (User, Role, Ability) — tablas `admin_users`, `admin_roles`, `admin_abilities`
   • 3 Controllers (CRUD + assignRole/revokeRole/syncAbilities)
   • 2 Requests  (alta y edición del user)
   • 3 Policies  (AdminPolicy, RolePolicy, AbilityPolicy) — default-deny + super-admin bypass
   • 1 Service   (RbacService — singleton)
   • 5 Migrations con FK constraints
   • 1 ServiceProvider con Gate::policy + Gate::define auto-bind

   ⚠️  Próximos pasos:
      1. php artisan migrate (corre las 5 migrations en orden)
      2. mk:discover-abilities --module=Admin (crea las abilities en la tabla)
      3. mk:auth:create-super-admin (bootstrap inicial)
```

#### Cuándo usar `--with-rbac`

| Situación | Recomendación |
|---|---|
| Necesitás roles + abilities para un bounded context (ej: Admin, Member, Vendor) | `mk:module X --with-rbac` |
| Necesitás un scope de login independiente del RBAC del módulo | `mk:make:auth-user X` (R-PKG-009) **adicional** a `--with-rbac` |
| Solo necesitás CRUD simple, sin RBAC | `mk:module X` (estándar, sin flag) |
| Tenés un módulo RBAC custom pre-1.4.0 (ej: rama huérfana de RETO) | Sprint de retrofit: borrar custom, re-generar con `--with-rbac`, portar lógica de negocio sobre los stubs |

#### Composición con otros flags

- `--with-rbac` es **ortogonal** a `--login-field` (R-PKG-009):
  el primero genera RBAC triad, el segundo agrega login al scope.
  Corren en comandos separados (`mk:module X --with-rbac` +
  `mk:make:auth-user X --login-field=ci`).
- `--with-rbac` es **ortogonal** a `--profile-fields` (futuro): el
  primero genera los stubs base, el segundo agrega columnas custom al
  User model (ej: `phone`, `avatar`).

#### ¿Por qué per-module isolation (D1) en vez de reuse central?

La alternativa — reusar las tablas `roles`/`abilities` del package
central con un `guard='admin'` — acoplaría el RBAC del módulo a las
tablas de AuthUser. Esto viola el espíritu de **R-MK-001 (MME)** que
exige bounded contexts aislados. Además, hace que el FK integrity del
pivot sea imposible: si 2 módulos comparten `role_user`, no podés FK
a `{scope}_users.id`. Ver `design.md` § "Decision: D1" para el
análisis completo.

#### Spec & tests

- **Spec**: `RBAC-001..005` en
  `openspec/changes/2026-06-24-admin-with-rbac/specs/admin-with-rbac.md`
- **Por el Kernel, con efecto en la base**: `tests/Feature/MkModuleRbac{Crud,Escalation,TenantIsolation,MiddlewareOption}Test.php`
  (generan el módulo con `handle()` entero y lo levantan con `BootsGeneratedRbacModule`).
- **Tests**: 15 Pest tests en `tests/Feature/MkModuleWithRbacTest.php`
  (157 assertions). Cubren: scaffolding genera 22 archivos, FK
  constraints con `cascadeOnDelete` en pivots, `Gate::policy` auto-bind,
  15 abilities via `discoverAbilities()`, default-deny via
  `hasAbility()` en CRUD, `before()` super-admin bypass, User
  extiende `Authenticatable` NO `AuthUser`, end-to-end tempdir.

---

### 3.6 Auto-poblar abilities con `mk:discover-abilities` (R-PKG-007)

A partir de **v1.5.0-rc2**, `mk:discover-abilities` lee las abilities
del provider del módulo (preferred) y las persiste via UPSERT idempotente.
Es el segundo paso del workflow de scaffolding RBAC (después de `php artisan migrate`).

> **R-PKG-021 BUG-NEW-29 (HIGH, v1.6.0-rc10)**: la tabla destino del UPSERT ahora es **schema-aware**. Si `{scope}_abilities` per-scope existe (caso `mk:module X --with-rbac`), UPSERT ahí. Si NO existe, UPSERT en `abilities` global (caso `mk:make:auth-user X --with-crud`). Antes de rc10, el comando SIEMPRE escribía en `{scope}_abilities` y fallaba con `relation "{scope}_abilities" does not exist` para consumers `--with-crud`. Si NINGUNA tabla existe, lanza `RuntimeException` con mensaje accionable (`php artisan migrate` después de scaffoldear?).

#### Source-of-truth: hybrid (D1)

| Provider implementa `discoverAbilities()` | ¿Qué pasa? |
|---|---|
| **Sí** | Solo se usan las abilities del provider. Atributos PHP y docblocks se IGNORAN. |
| **No** | Fallback combinado: atributos PHP 8.4 (`#[\Mk\Director\Auth\Attributes\Ability]`) + docblock (`@mk-ability name|description`). |

Esto evita drift entre abilities en `Gate::define()` (provider) y filas
en `{scope}_abilities` (DB). El provider es la única fuente por módulo.

#### Atributo PHP 8.4 (primary dentro del fallback)

```php
use Mk\Director\Auth\Attributes\Ability;

class InvoiceController
{
    #[Ability('billing.invoices.list', 'Listar facturas')]
    public function index() {}

    #[Ability('billing.invoices.create')]
    public function store() {}
}
```

Atributo es repeatable (varios `#[Ability(...)]` apilados en un método).
Constructor property promotion requiere PHP 8.4+; para apps pre-8.4 usar
el docblock fallback.

#### Docblock fallback

```php
/**
 * Reembolsar una factura.
 *
 * @mk-ability billing.invoices.refund Reembolsar factura
 */
public function refund() {}
```

El prefijo `mk-` evita colisión con otros generadores de docs (ApiGen,
phpDocumentor). Regex escapada correctamente para PHP 8.5+ PCRE2.

#### Uso

```bash
# Default (interactive prompt: "¿Escribir a {scope}_abilities? [y/N]").
php artisan mk:discover-abilities --module=admin

# Skip prompt + escribir.
php artisan mk:discover-abilities --module=admin --force

# Preview sin escribir (también skip prompt).
php artisan mk:discover-abilities --module=admin --dry-run

# CI-friendly: --force + JSON output.
php artisan mk:discover-abilities --module=admin --force --json

# Todos los módulos (no --module).
php artisan mk:discover-abilities --force
```

#### Write intent (D3 — interactive con escape hatch CI)

| Flags | TTY | Result |
|---|---|---|
| `--dry-run` | * | No writes. Imprime preview. |
| `--force` | * | Writes. No prompt. |
| Sin flags | TTY | `$this->confirm(..., false)` — default **No**. |
| Sin flags | no-TTY (CI) | Laravel `--no-interaction` → confirm retorna false → safe no-op. |
| `--dry-run` + `--force` | * | Error: "No combines --dry-run y --force". |

#### Auto-register en boot (D4)

Setear `mk_director.features.auto_discover_abilities = true` (o env
`MK_AUTO_DISCOVER_ABILITIES=true`) corre `mk:discover-abilities --force
--json` automáticamente después del boot del kernel (solo consola).
Útil en sandbox/dev. **Off por default** — recomendado apagado en prod.

> **v1.7.1+ (BUG-NEW-auto-discover-serve fix)**: el boot hook ahora **skip**
> cuando `$_SERVER['argv']` incluye long-running CLI contexts
> (`serve`, `octane:start`, `octane:reload`, `horizon`, `horizon:supervisor`,
> `queue:work`, `queue:listen`, `schedule:work`, `schedule:run`). Antes
> v1.7.1, pinear el flag con `php artisan serve` brickeaba el primer
> request con HTTP 500 `Call to undefined function DiscoverAbilitiesCommand()`.
> Post-v1.7.1, el flag es **seguro** para sandbox/dev con `artisan serve`.
> El boot usa `Artisan::call('mk:discover-abilities', [...])` (no el
> malformed `$this->app->call(Class, params)` de v1.7.0).

#### Scope detection (D6)

El scope se deriva del nombre del módulo: `Str::snake(Str::plural($name))`.
Ejemplos:
- `Admin` → tabla `admin_abilities`
- `Member` → tabla `member_abilities`
- `Billing` → tabla `billing_abilities`

#### Spec & tests

- **Spec / Design**: `openspec/changes/2026-06-24-discover-abilities-to-core/`
- **Tests**: 21 Pest tests en `tests/Feature/DiscoverAbilitiesCommandTest.php`
  (104 assertions acumuladas incluyendo los 4 nuevos de R-PKG-019 OBS-NEW-02).
  Cubren: signature con 4 flags, hybrid D1 (provider OR fallback, never
  both), interactive prompt D3, UPSERT idempotente, scope detection,
  `#[Ability]` attribute TARGET_METHOD + IS_REPEATABLE, PHP 8.5 PCRE2 regex
  sin escape de llaves, end-to-end con tempdir + SQLite in-memory (5 escenarios),
  R-PKG-018 OBS-NEW-01 (4 tests del path `discoverAbilitiesFromMkConfig`),
  R-PKG-019 OBS-NEW-02 (2 tests del path `require_once` para force-load
  classes no autoloaded).

#### Force-require de classes no autoloaded (R-PKG-019 OBS-NEW-02)

Desde **v1.6.0-rc9**, `discoverClassesInDir()` hace `require_once` de cada
archivo PHP antes de iterar `get_declared_classes()`. Esto fuerza la
declaración de la clase sin depender del autoload trigger.

**Por qué**: en contexto artisan CLI (comando ejecutándose sin pasar por
`route:list` o el bootstrap completo del framework), las controllers
scaffoldeadas típicamente NO están loaded. `get_declared_classes()` solo
retorna clases ya cargadas en memoria, así que sin el force-require el
command perdía las 3 controllers scaffoldeadas (solo veía el ServiceProvider).

**Side-effects del `require_once`**: en proyectos Laravel siguiendo la
convención PSR-4 (cada archivo = una clase, sin código top-level), el
`require_once` es seguro. Si tu consumer tiene archivos PHP con código
top-level (helpers, registro de side-effects), esos side-effects ocurrirán
al ejecutar `mk:discover-abilities`. Trade-off explícito: la alternativa
(parsear namespace via regex sin ejecutar el archivo) requiere conocer
el root namespace y rechazar clases con namespaces mixtos.

**Namespace prefix configurable**: el matching de clases discovered usa
`App\Modules` como prefijo default (regla R-MK-001 — módulos bounded context
viven bajo `app/Modules/`). El método `classesNamespacePrefix()` es
overridable para tests o consumers que usen otro namespace root:

```php
class CustomDiscoverAbilitiesCommand extends DiscoverAbilitiesCommand
{
    protected function classesNamespacePrefix(): ?string
    {
        return 'Acme\\Modules'; // o `null` para skip prefix check
    }
}
```

---

#### 3.6.5. Compatibilidad con `RefreshDatabase` testing (HALLAZGO-NEW-FASE14-01, v1.8.1+)

Cuando `MK_AUTO_DISCOVER_ABILITIES=true`, el hook de boot corre `mk:discover-abilities --force` durante el boot del `MkServiceProvider`. En testing con `RefreshDatabase`, las migrations del paquete (`loadMigrationsFrom`) corren **DESPUÉS** del boot del framework → la tabla `abilities` (o `{scope}_abilities`) todavía no existe cuando auto-discover intenta ejecutarse.

**Síntoma pre-v1.8.1** (RETO fase 14 feedback):

```
RuntimeException: Ninguna tabla de abilities existe.
Esperaba 'admins_abilities' o 'abilities'.
¿Corriste `php artisan migrate` después de scaffoldear?
```

**Fix pineado en v1.8.1+** (HALLAZGO-NEW-FASE14-01): el boot hook ahora chequea `Schema::hasTable($abilitiesTable)` antes de invocar `mk:discover-abilities`. Si la tabla no existe aún (caso testing con `RefreshDatabase`), skip con `Log::debug(...)` y `return` — sin `RuntimeException`.

**En producción** (`php artisan serve`, octane, queue:work): las migrations se ejecutan **ANTES** del boot del service provider → la tabla existe → el guard es **no-op** (1 check de schema por boot, costo despreciable).

**Workaround pre-v1.8.1** (ya NO necesario, RETO fase 14 lo pineó):

```xml
<!-- phpunit.xml -->
<env name="MK_AUTO_DISCOVER_ABILITIES" value="false"/>
```

```php
// tests/Feature/Auth/AuthFlowTest.php
beforeEach(function () {
    $this->artisan('mk:discover-abilities', ['--force' => true])->assertSuccessful();
    $this->artisan('mk:auth:create-super-admin', [...])->assertSuccessful();
});
```

**Por qué `Log::debug` y no `Log::warning`**: el skip es un caso esperado en testing environments, no un error. Logging at warning level llenaría los logs del consumer con ruido innecesario.

**Spec**: HALLAZGO-NEW-FASE14-01, feedback RETO fase 14 (2026-06-29). Cross-ref: R-PKG-007 D4 (auto-discover en boot), BUG-NEW-auto-discover-serve (skip long-running CLI contexts).

### 3.6.6. `mk-studio:introspect` — la app que corre, en JSON (para `@makroz/spec`)

```bash
php artisan mk-studio:introspect            # JSON en una línea, a stdout (nada más)
php artisan mk-studio:introspect --pretty   # indentado
```

Lo consumen `mk-studio spec import` (la adopción, una vez), `mk-studio spec check` (el drift, siempre) y el grafo de relaciones del estudio (`relationGraph()` de `@makroz/spec`). **Sólo lee**: no escribe filas ni archivos. Recorre los módulos de `mk_director.paths.modules` (default `app_path('Modules')`) y saca:

| clave | de dónde sale |
|---|---|
| `driver`, `version` | el motor (`pgsql`, `mariadb` —también detrás del driver `mysql` de Laravel—, `mysql`, `sqlite`) y la versión del servidor |
| `models` | cada modelo Eloquent concreto en `<Módulo>/Models` (los `*Base` abstractos se saltean): `getTable()`, `getKeyType()`, `usesTimestamps()`, SoftDeletes, **`getFillable()`**, `getGuarded()`, `getCasts()`, los `$attributes` de una instancia nueva, `class_uses_recursive()` y las relaciones (métodos públicos sin argumentos cuyo tipo de retorno es un `Relation`, llamados sobre una instancia nueva: no corre ninguna query; `declaredIn` dice qué clase la declara, `table` la tabla del modelo relacionado; un `morphTo` trae `morphType`, `morphId` y `targets`, y un `morphMany`/`morphOne` trae `morphType`, `morphId` y el alias que escribe, `morphClass`) y `apiResource` (sólo si es **público**: `autoTransform()` lee `$model->apiResource`, y Eloquent contesta uno `protected` como un atributo nulo) |
| `tables` | `Schema::getColumns/getIndexes/getForeignKeys` de **cada tabla de la base** —las de los modelos y las demás: las del paquete (`mk_comments`), los pivots— (`type_name`, `type`, `nullable`, `default` crudos) + `partial` por índice (Postgres/sqlite) |
| `morphMap` | el morph map: alias => `{class, table}` |
| `morphs` | cada par `<nombre>_type` + `<nombre>_id` de cada tabla (una relación polimórfica, no dos) y sus `targets`, en este orden de evidencia: los alias que guardan sus filas y las de otras tablas con el mismo nombre (`select distinct … limit 50`, sólo lectura: `author` es el mismo rol en `posts`, `mk_comments` y `mk_reactions`), los modelos que declaran la inversa (`morphMany(MkComment::class, 'commentable')`), y si no hay nada, todo el morph map (`guessed: true`) |
| `enums` | los backed enums de `<Módulo>/Enums`: casos, `label()` si existe, el caso de `default()` si existe, y el docblock de la clase como texto |
| `abilities` | **el mismo** discovery de `mk:discover-abilities` (corre el comando en `--dry-run --json`): `source` `provider` o `fallback` |
| `routes` | `Route::getRoutes()`: uri, métodos, acción y los argumentos de `mk.ability:` y `mk.auth:` |
| `crud` | cada `SmartController` concreto de `<Módulo>/Http/Controllers`: su `$mkConfig` por reflexión (`getDefaultProperties()`, heredado incluido) |
| `storedAbilities` | las filas (`name`, `description`) de la tabla de abilities de cada scope de las rutas, resuelta como `mk:discover-abilities` (`{scope}_abilities` si existe, si no `abilities`): la descripción de una ability que sólo creó un seeder (`admin.members.*` en RETO) |

🔴 **El `$fillable` sale de `getFillable()`, nunca de leer el archivo**: un grep se corta y lo que se pierde es justo la columna que importa.

🔴 **Un índice parcial no es un `unique`**: `Schema::getIndexes()` informa `lands_single_active` (`… WHERE is_active`) igual que un unique entero. Sin el flag `partial`, la importación lo convertía en `unique: true` y el generador habría impedido dos terrenos inactivos. En RETO hay 9.

🔴 **Los destinos de un `morphTo` no salen del código**: Eloquent lee el alias de la fila. En RETO, `Post::author()` no nombra a nadie (R-MK-001); lo que dice `admin`/`member` son las filas de `posts`, `mk_comments` y `mk_reactions`. Dos roles distintos con el mismo nombre (`reference` en RETO) mezclan sus destinos: es el techo de la heurística.

Necesita la app booteada con su base (las columnas salen de la base real). Tests: `tests/Feature/SpecIntrospectTest.php` con el módulo de prueba `tests/Fixtures/Spec/Modules/SpecShop` (`introspection_reports_morph_targets_from_the_morph_map`).

### 3.6.7. `mk-studio:perf` — un módulo medido sobre una base descartable (para MK Studio)

```bash
php artisan mk-studio:perf --module=School                       # medium, JSON en una línea, a stdout (nada más)
php artisan mk-studio:perf --module=School --volume=small --runs=10 --keep --pretty
```

Lo corre la pestaña «Rendimiento» de MK Studio en el worktree del estudio, nunca en el checkout. Pasos:

1. **`Introspector`**, antes de tocar nada: los modelos, las FK y los pares polimórficos con sus destinos, leídos de la base de la app (sólo lectura).
2. **`ScratchDatabase`**: crea `<db>_mk_studio_perf` (vacía) en el servidor de la app y la migra con `migrate --database`. Mientras dura la corrida, la conexión por defecto y el nombre de la conexión de la app apuntan ahí; al final la borra (`--keep` la deja) y devuelve la app a su base.
3. **`VolumeSeeder`**: llena el **grafo de relaciones** del módulo: sus tablas, las hijas que listan sus modelos (`comments()` → `mk_comments`) y todo lo que esas apuntan, transitivamente, por FK o como destino de un par polimórfico; padres primero, así cada FK y cada `*_type` + `*_id` nombran una fila real (el alias del morph map y el id de su tabla). Un par cuyos destinos incluyen una tabla del módulo apunta sólo ahí. Filas: `--volume=small|medium|large` = 1.000 / 20.000 / 200.000 en cada tabla hoja del módulo y en cada hija; las demás, un décimo de su hija más grande (mínimo 10). Valores **sesgados** (unos pocos padres se llevan la mayoría, uno más que todos; lo mismo los destinos de un par), con semilla fija: dos corridas llenan lo mismo. Un enum usa **todos** sus casos, los primeros más (de cuatro: ~50, 21, 16 y 13 %). Una relación o un enum dentro de un índice único recorre sus valores en orden en vez de sesgarse (una fila de stats por alumno). Inserta de a 500.
   - **Cada columna se escribe, como la tendría una fila real**: también la que tiene un default (un `status` que se quedara en su default sería un solo valor en todas las filas, y el plan de un filtro por él no mediría nada), y la nullable en tres de cada cuatro filas (un paso que no todas alcanzaron: `released_at`, `decided_at`; una relación que no todas tienen). `deleted_at` queda vacío: las filas están vivas. Una relación nullable dentro de un índice único queda vacía cuando sus padres se agotan, en vez de chocar. El admin de la medición (`row()`) escribe sólo lo obligatorio: conserva sus defaults.
   - 🔴 **Respeta los CHECK** (`CheckConstraint`): los lee de `pg_constraint` (PostgreSQL) o `information_schema.CHECK_CONSTRAINTS` (MariaDB) y escribe filas que los cumplen: formato (`~`, `REGEXP`: genera un texto que la expresión acepta, distinto por fila), listas (`= ANY (ARRAY[…])`, `IN`), rangos, nulidad (`(a IS NULL) <> (b IS NULL)`: exactamente uno), booleanos, `col = <expresión de otras columnas>` y sus AND/OR/NOT. Lo que no entiende lo decide la base.
   - Una fila rechazada se escribe sola y se reintenta una vez con otros valores (un unique). Una tabla que rechaza 20 filas seguidas sin escribir ninguna se abandona; una que ya escribió y rechaza 200 seguidas se da por llena (sus uniques se agotaron). Las dos van a `notes` con el motivo, nunca cortan la corrida.
   - Después de llenar, `ANALYZE` de cada tabla: filas recién insertadas en lote no están en las estadísticas, y un plan leído sobre estadísticas viejas no es el que la misma data tiene en producción.
4. **`PerfAdmin`**: un usuario del scope `admin` con `'*'` y un token Sanctum con `'*'` y el scope (lo que piden `mk.auth` y `mk.ability`; no hay bypass).
5. **`ScreenRunner`** + **`QueryRecorder`**: **cada pantalla** de cada registro del módulo (las rutas GET `index` y `show` de sus `SmartController` y su `$mkConfig`), por el kernel HTTP en el mismo proceso, con el rate limit apagado y la caché en `array`. Un calentamiento y `--runs` repeticiones; las consultas se cuentan por nombre de base (`*_mk_studio_perf`).

   | pantalla | qué pide | `param` |
   |---|---|---|
   | `list` | el listado por defecto | — |
   | `filter` | cada columna de `features.allowed_filters`, con su valor **más frecuente** (el peor caso) | la columna |
   | `search` | `?q=` con las primeras letras de un valor de la primera columna de `searchable` que tenga uno (`relacion.columna` también) | el término |
   | `sort` | cada filtro permitido por el que el listado puede ordenar (fillable, clave, timestamps), salvo `features.sorting: false` | la columna |
   | `count` | el `count(*)` del paginador del listado por defecto (no con paginación por cursor). No es un request propio: su tiempo es el de esa consulta | — |
   | `show` | el detalle de la primera fila del registro (el sembrador le da a las primeras filas la mayoría de los hijos) | el id |

   - **La consulta principal** (`sql`) de una pantalla es la más lenta (mediana de su propio tiempo) **que lee la tabla del registro y no es su total**: ni el `count(*)` (tiene su pantalla) ni la búsqueda del token y las abilities que hace cada request la tapan.
   - 🔴 **N+1 por la pendiente**: cada pantalla de listado (`list`, `filter`, `search`, `sort`) se pide además con `per_page` 1, 8 y 20 (`queriesAt`, cada tamaño con su calentamiento; cuenta sólo lecturas, porque el `last_used_at` del token se escribe en un tamaño sí y en otro no). Si la cuenta de consultas crece con las filas, hay una consulta por fila. Un umbral fijo no lo mide: 12 consultas pueden ser 12 relaciones bien cargadas.
   - **`frames`** (sólo listados): las consultas que corren una vez por fila —una forma que corrió más de una vez a 20 filas y más veces que a 1— con la línea que la corrió: `{sql, file, line, module}`. Esos dos pedidos (sin cronometrar) guardan el stack de cada consulta (`QueryRecorder::record(…, frames: true)`); los cronometrados nunca, porque leer el stack cuesta tiempo. La línea sale de **`Frames`**, la misma regla de la captura: el marco más interno del código de la app; sin uno, el del paquete como `vendor/makroz/director-laravel/…` (nunca la carpeta de esta máquina; su arnés `Perf/` y los comandos no cuentan); `null` si no hay ninguno. MK Studio decide con eso de quién es el N+1: del spec (una relación que puede cargar con `with`), del código a mano del proyecto o del paquete.
   - **`duplicates`**: consultas de un mismo request que repiten una forma ya corrida en él (la forma normaliza espacios e `in (?, ?, ?)`).
6. **`PlanReader`**: el plan de **cada SELECT distinto** que corrieron las pantallas (las principales y todas las demás), una vez, sobre el volumen. Ambos motores **ejecutan** lo que analizan, así que sólo pasa un SELECT, con los bindings escritos en el SQL:
   - **PostgreSQL** (`PostgresPlanReader`): `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` dentro de `BEGIN` + `SET TRANSACTION READ ONLY` … `ROLLBACK`.
   - **MariaDB** (`MariaDbPlanReader`): `ANALYZE FORMAT=JSON`. `access_type: ALL` es tabla completa; `index` (todo un índice, p. ej. un `count(*)` sin `where`) no se marca así, `rowsRead` lo muestra.
   - Normalizado igual en los dos: `{fullScan, index, rowsRead, sort, temp, raw}`. `rowsRead` son las filas que leyeron los escaneos, también las que un filtro descartó, por sus vueltas.
   - **`versions`**: `{php, laravel, director}` de lo que corrió la medición (`director` = `InstalledVersions::getPrettyVersion('makroz/director-laravel')`, `dev` si Composer no lo conoce). Va en los reportes que MK Studio le manda a MK.
   - **`unusedIndexes`**: los índices de las tablas del módulo que **ningún plan medido** usó (así se rotula: no es «nadie en producción»). Una clave primaria o un índice único no se listan: imponen una regla aunque nadie los lea.

🔴 **Las guardas**: un nombre que no termine en `_mk_studio_perf` (o `_mk_studio_perf_tests`) se rechaza antes de crear nada, `APP_ENV=production` se rechaza, y el borrado vuelve a chequear el nombre. El usuario de la base tiene que poder `CREATE DATABASE`.

   - Un módulo sin pantallas lo dice en `notes`: ningún registro con un controlador CRUD del paquete, o controladores sin ruta GET `index` ni `show`.

7. **El código escrito a mano** (`--capture=<archivo>`): MK Studio corre antes los tests del módulo con la captura prendida y le pasa el JSONL. Cada forma SELECT que ninguna pantalla corrió se repite sobre el volumen (mediana de 5 y su plan) y sale como consulta de código. Sin `--capture`, `notes` dice que el código no se midió.

#### La captura de los tests del módulo (`--prepare-tests`, `MK_PERF_CAPTURE`)

```bash
php artisan mk-studio:perf --prepare-tests             # crea <db>_mk_studio_perf_tests vacía; imprime {"database": …}
DB_DATABASE=<db>_mk_studio_perf_tests MK_PERF_CAPTURE=/tmp/x.jsonl MK_PERF_MODULE=School \
    php vendor/bin/pest tests/Feature/School           # el binario directo, NO `php artisan test`
php artisan mk-studio:perf --module=School --capture=/tmp/x.jsonl   # repite, mide y borra las dos bases
```

- **`CaptureListener`** (lo registra `MkServiceProvider` sólo si `MK_PERF_CAPTURE` tiene valor): cada SELECT que corre el código de la app, una línea JSON `{database, connection, sql, bindings, file, line, outside, group, test, path}`. `file:line` es el marco más interno en `<modules>/<MK_PERF_MODULE>/` (la línea del módulo que pidió la consulta); sin uno, el del código de la app más cercano (`app/` u otro módulo) con `outside: true`. Lo que no corrió ningún código de la app (el test mismo, el framework) no se escribe. Los marcos de preparación (`Database/Migrations|Factories|Seeders/` de cualquier módulo, `database/` en la raíz) y el de un middleware que sólo pasa el request (`$next($request)`, que está en el stack de cada consulta del request) se saltean (`Frames`): una consulta que sólo corrieron una migración de datos o una factory no se escribe, y la de un servicio que una migración llama sale en la línea del servicio. Tampoco se escriben las escrituras (`isSelect()`: un `with … update` es una escritura; `for update` es una lectura) ni las consultas al motor mismo (`isEngineQuery()`: el catálogo, `information_schema`, `performance_schema`, `mysql.`, `SHOW`, `pg_catalog`/`pg_*`, y las funciones de bloqueo, `pg_advisory_*`, `GET_LOCK`…). Los bindings se escriben como los recibió la conexión (`bindable()`: una fecha pasa a texto, un bool sigue siendo bool; PostgreSQL no tiene `boolean = integer`). `group` cambia por app (cada test) y en cada request atendido, comando de artisan y job de la cola (al empezar y al terminar). `test` es la línea del test que llamó a la app (`Frames::testFrame()`: el marco más interno en una carpeta `tests/` que no es código de la app ni de un paquete). `path` es el sitio de la llamada: los marcos del código de la app, del más interno al más externo (`Frames::appPath()`).
- 🔴 **Se niega a arrancar** si la conexión por defecto no es una base `*_mk_studio_perf_tests`: cada test falla antes de que `RefreshDatabase` toque algo. Así la captura nunca corre sobre la base de tests del proyecto (`reto_testing`) ni sobre la de la app, aunque la variable de entorno no llegue.
- 🔴 **Por qué el binario y no `php artisan test`**: el comando `test` de Collision **borra del entorno cada variable que nombra el `.env`** antes de lanzar PHPUnit (para que valgan las de `phpunit.xml`). `DB_DATABASE` está en el `.env`, así que se pierde y `phpunit.xml` pone la base de tests del proyecto. Con `vendor/bin/pest` (o `phpunit`) la variable del proceso gana: `<env>` sin `force="true"` no pisa una que ya existe, y Dotenv tampoco.
- Una app que sólo permite comandos destructivos sobre su base de tests (`DB::prohibitDestructiveCommands()` salvo `DB_TEST_DATABASE`) necesita que el corredor nombre la nueva: MK Studio pasa también `DB_TEST_DATABASE=<db>_mk_studio_perf_tests`. Nunca `ALLOW_DESTRUCTIVE_DB`.
- **La repetición** (`--capture`): una consulta por forma (SQL normalizado) y **línea** que la corrió: cada línea del módulo, y para una forma que ninguna línea del módulo corrió, la primera de afuera. `duplicates` se cuenta **por llamada** (`group` + `test`: un request, un comando, un job o una línea del test) y por sitio (`path`): cuántas veces más que la llamada misma corrió la línea esa forma, en el peor caso, menos uno. Las veces que corrió la llamada son las de la forma que menos corrió en ella: un test que llama tres veces a un servicio corre todo tres veces y no es una repetición; un bucle dentro de la app corre su cuerpo una vez por fila. Dentro de un request, un comando o un job (`once`, del stack) la llamada entró una sola vez: toda corrida de más es una repetición, aunque todas las consultas estén dentro del bucle (filas recibidas, no leídas por una consulta de la llamada). Llamado directo desde el test, ese bucle se ve igual que un bucle del test y no cuenta. Dos lecturas de un helper desde dos líneas (dos settings) son dos sitios, no un bucle. Los bindings no se comparan: leer el mismo valor en cada fila también es un N+1. Una captura sin `test` ni `path` (un paquete viejo) cuenta por `group` y línea. Las líneas de una base que no sea `*_mk_studio_perf_tests` no se repiten (`notes`). Sale como `origin: {kind: 'code', file, line, outside}`, `replayed: true` («sobre datos de test»: el plan vale, el tiempo puede quedar bajo si el binding nombra una fila que el volumen no tiene). Una consulta con bloqueo de filas (`for update`, `for share`, `lock in share mode`) se repite sin él (`withoutLock()`; el plan corre en una transacción de sólo lectura) y sale con `unlocked: true`; su `sql` lo conserva. Una forma que falla sobre el volumen va a `notes`; la corrida sigue.
- `mk-studio:perf` borra al final también `<db>_mk_studio_perf_tests` (salvo `--keep`). Si la corrida se corta entre los tests y la medición, la próxima `--prepare-tests` o la próxima medición la borra.

Tests: `tests/Feature/Perf/PerfCommandTest.php`, contra un servidor real (`MK_PERF_TEST_DRIVER=pgsql|mariadb`, `MK_PERF_TEST_HOST`, `_PORT`, `_USERNAME`, `_PASSWORD`; sin ellas se saltean), **en los dos motores**: cada guarda se afirma en el servidor con un PDO propio, no por el código de salida. El volumen (`volume_respects_fk_order_and_fills_morph_columns_with_real_ids`, `volume_honors_check_constraints`) se afirma en la base descartable que deja `--keep`, con el módulo de prueba `PerfGraph`. Las pantallas (`screens_cover_list_each_filter_search_sort_count_show`, módulo `PerfScreens`: dos filtros dan la lista exacta), la pendiente (`slope_flags_an_n_plus_one`, módulo `PerfSlope`: una consulta por fila en `afterList` y su gemelo en lote), la línea de cada consulta por fila (`screen_queries_carry_their_first_app_frame`: el Resource a mano que carga una relación perezosa, el gancho del controlador; `frames_skip_vendor_and_setup`), las versiones (`perf_run_reports_versions`) y los planes (`plan_reader_marks_a_full_scan`, `…_an_index`, `…_refuses_a_write`, sobre 5.000 filas con `ANALYZE`: un plan sobre una tabla vacía no mide nada). El volumen como filas reales (`volume_spreads_state_columns_like_real_rows`: un enum con default en todos sus casos, un contador, un paso nullable, una relación nullable única) y un módulo sin pantallas que lo dice (`a_module_without_crud_screens_says_why_none_was_measured`). La captura: `capture_records_the_module_frame_and_marks_outside_code`, `a_repeat_is_counted_once_per_call_at_the_line_that_ran_it` (la línea del bucle y no la primera que corrió la forma; varias llamadas y un bucle del test no repiten; un helper desde tres líneas tampoco; el mismo valor por fila sí), `capture_is_off_without_the_env_var`, `capture_refuses_a_database_that_is_not_the_perf_tests_one`, `replay_reports_code_queries_with_plan_and_origin` (además, las filas de la base de la app iguales antes y después) y `a_shape_that_fails_on_the_volume_db_is_a_note_not_an_abort`: el código del módulo es `PerfShop/Services/ItemReport.php` (una tabla completa, una consulta por fila, una escritura y el mismo `count` que mide la pantalla) y el de afuera `PerfGraph/Services/OwnerCount.php`.

Medido en RETO (PostgreSQL 18.1, `medium`): School llena sus 14 tablas y 4 padres (18 de 18) en 12 s, Communications `posts` + `mk_comments`/`mk_media`/`mk_reactions` + autores (8 de 8) en 6 s. Antes de los CHECK, School llenaba 7 de 14.

Con cada pantalla y cada plan (`medium`): School mide 10 pantallas (sus dos `SmartController`, Category y Course) en 19 s y Communications 6 en 10 s. El listado de cursos lee la tabla entera (13.714 filas) para ordenar; los conteos de las pantallas quedan planos (sin N+1). Un polimórfico suma una consulta cuando aparece un segundo tipo entre las filas (Communications: 8, 8, 9): crece en un solo tramo, no es N+1.

### 3.6.8. `QueryBudget` — el test de la pendiente (N+1) para los tests de la app

```php
use Mk\Director\Testing\QueryBudget;

QueryBudget::assertFlat(
    screen: fn () => $this->getJson('/api/posts')->assertOk()->json('data'),   // devuelve las filas listadas
    seedRows: fn (int $n) => Post::factory()->count($n)->create(),           // agrega $n filas que la pantalla lista
    rows: [8, 20],                                                           // los tamaños que se comparan con 1
);
```

Siembra 1 fila, llama a `screen` una vez para calentar (la primera llamada llena cachés de sesión, permisos y config que
las siguientes no repiten) y cuenta sus consultas; después siembra hasta cada tamaño de `rows` y vuelve a contar. Falla
si un tamaño corre más consultas que con 1 fila: eso es una consulta por fila. Cuenta la conexión por defecto con su
query log, y lo deja como estaba.

- 🔴 **La pendiente, no un techo.** Con las pocas filas de un test, un N+1 cabe debajo de cualquier número (3 filas son
  ~9 consultas de más: un «menos de 25» queda verde con el bug puesto), y un techo envejece: cada relación legítima lo
  sube un poco. `ceiling:` queda para la regresión que sube todo parejo.
- **`growth:`** declara cuántas consultas de más se aceptan con más filas: un polimórfico suma una cuando aparece un
  segundo tipo entre las filas (8, 8, 9).
- 🔴 **El control del fixture.** Si `screen` devuelve un entero o algo contable (las filas), además falla cuando el
  tamaño mayor no listó más filas que con 1: un fixture que no llega a la pantalla (filas de otro usuario, un estado que
  la pantalla filtra) cuesta lo mismo en todos los tamaños y quedaría verde para siempre.
- Devuelve las cuentas por tamaño (`[1 => 7, 8 => 7, 20 => 7]`). Un tamaño ≤ 1 en `rows` es un error.

Tests: `tests/Unit/Testing/QueryBudgetTest.php` (sqlite en memoria). Cada guarda tiene el suyo que se pone rojo sin
ella: la comparación, el calentamiento (diez consultas de la primera llamada tapaban el N+1: 12 contra 9), el control
del fixture, el `growth` y el `ceiling`.

### 3.6.9. `mk-studio:data-check` — lo que «Revisar contra la app» cuenta en los datos (para MK Studio)

```bash
php artisan mk-studio:data-check '{"relations":[{"table":"school_uploads","column":"mk_upload_id","target":"mk_uploads","targetKey":"id"}],"migrations":true}'
```

Lo corre la pantalla «Revisar contra la app» del estudio, en su worktree de la api preparado como para `mk-studio:perf`
(su propio `vendor`, el `.env` del checkout). **Sólo lee**: `SELECT`s por el query builder y nada más. El pedido va como
argumento, no por stdin: el runner de artisan del estudio no tiene stdin, y lo que pide es lo que muestra la pantalla
(pocos KB). La respuesta es JSON en una línea, a stdout.

| pedido | qué contesta |
|---|---|
| `relations: [{table, column, target, targetKey}]` | `rows`, `nulls`, `orphans` (filas cuyo valor no es un `targetKey` de `target`) y hasta 20 de esos valores en `sample`; `targetExists`, `columnType`, `targetKeyType` y `sameType` |
| `columns: [{table, column}]` | `nonNull`: los valores que borraría un `dropColumn` |
| `values: [{table, column, value}]` | `rows`: las filas que usan un caso de enum que el spec saca |
| `migrations: true` | `migrations`: los nombres que la tabla de migraciones dice que corrieron (ninguno sin esa tabla) |

🔴 **Ningún nombre del pedido llega al SQL sin estar en el esquema**: cada tabla y columna se busca primero en el listado
de la base. Un nombre que el esquema no tiene contesta `error` en ese ítem y nunca se vuelve consulta.

🔴 **Dos claves de tipos distintos no se cruzan**: PostgreSQL rechaza `uuid = character varying` y, donde el motor
convierte, la coincidencia sería la de la conversión. La respuesta trae los dos tipos con `sameType: false` y no cuenta
huérfanos. Pasó en RETO: `school_uploads.mk_upload_id` es `uuid` y `mk_uploads.id` es `varchar(36)`.

🔴 **Un error no lleva la conexión**: un ítem que falla contesta el SQLSTATE y la primera línea de la base, nunca el
mensaje entero de Laravel, que trae host, puerto, base y el SQL.

Cada consulta corre con el timeout de sentencia del motor (MariaDB `max_statement_time`, MySQL `max_execution_time`,
PostgreSQL `statement_timeout`; sqlite no tiene), 5 s por defecto; un ítem que lo alcanza contesta `timedOut: true` en
lugar de un número. Es un ajuste de la sesión y se restaura al terminar: la base no cambia.

Tests: `tests/Feature/SpecDataCheckTest.php`.

## ⚙️ 3.7. Login field configurable (`--login-field=<campo>`)

`mk:make:auth-user` ahora soporta campos de login no-email. Útil para:

| País/vertical | Campo | Ejemplo |
|---|---|---|
| Bolivia | `ci` | Cédula de identidad (RETO Bolivia) |
| Genérico | `phone` | Teléfono como login |
| Genérico | `username` | Username en vez de email |
| Genérico | `documento` | Número de documento |

### Uso

```bash
# Default (BC): email — comportamiento idéntico a v1.4.0
php artisan mk:make:auth-user Admin

# Campo custom
php artisan mk:make:auth-user Admin --login-field=ci
php artisan mk:make:auth-user Member --login-field=phone
```

### Qué cambia cuando pasás `--login-field=ci`

1. **Model stub** (`app/Modules/{Scope}/Models/{Scope}.php`):
   ```php
   protected string $loginField = 'ci';

   protected $fillable = [
       'name',
       'ci',                     // ← en lugar de 'email'
       'password',
       'auth_scope',
       'client_id',
   ];

   protected $casts = [           // ← sin 'email_verified_at'
       'password' => 'hashed',
   ];
   ```

2. **Migration stub** (`..._create_{scope}s_table.php`):
   ```php
   $table->string('ci')->unique();        // ← en lugar de 'email'
   // (NO se genera email_verified_at)
   ```

3. **AuthController stub**: validación `['required', 'string']`
   (en lugar de `['required', 'email']`) y lookup `where('ci', ...)`
   (en lugar de `where('email', ...)`).

### Config global

`mk_director.auth.login_field` (env `MK_LOGIN_FIELD`, default `email`):

```php
// config/mk_director.php
'auth' => [
    'login_field' => env('MK_LOGIN_FIELD', 'email'),
],
```

### Constraints (R-PKG-009 D1-D6)

- **D1**: Solo string fields. NO int, json, composite.
- **D2**: Default `email` (BC). Sin flag, idéntico a v1.4.0.
- **D3**: Columna DB = nombre del campo (`ci`, NO `login_field`).
- **D4**: Validación mínima. Consumer customiza sobreescribiendo `customizeLoginValidationRules()` en el `AuthController` del scope (el scaffolder ya no genera `LoginRequest`: nada lo usaba).
- **D5**: `MustVerifyEmail` interface solo se importa cuando loginField=email.
- **D6**: `AuthUser::scopeWhereLoginField($value)` para queries dinámicas.

### Queries dinámicas agnósticas

```php
// Default email: WHERE email = ?
Admin::query()->whereLoginField('admin@example.com')->first();

// Override ci: WHERE ci = ?
class AdminReto extends AuthUser {
    protected string $loginField = 'ci';
}
AdminReto::query()->whereLoginField('1234567')->first();
```

### Spec

- Spec: `openspec/changes/2026-06-24-auth-user-login-field/proposal.md`
- Design: `openspec/changes/2026-06-24-auth-user-login-field/design.md`

---

## ⚙️ 3.8. RBAC integration en AuthController (`--with-auth-rbac`)

`mk:make:auth-user` ahora puede generar un `AuthController` con integración
RBAC completa: ability checks en endpoints privados, rate-limit en endpoints
públicos, y audit log automático vía eventos. Default (sin flag) preserva
el comportamiento idéntico a v1.5.0-rc3.

### Uso

```bash
# (Histórico, pre-R-PKG-047: hoy RBAC es default y el rate limit de las rutas
# públicas se emite siempre, también con --no-rbac. Ver §3.19.2.)
# Default (BC): sin RBAC, sin rate limit, sin audit log — idéntico a v1.5.0-rc3
php artisan mk:make:auth-user Admin

# Habilitar RBAC + rate limit + audit log
php artisan mk:make:auth-user Admin --with-auth-rbac

# Combinar con --login-field (R-PKG-009)
php artisan mk:make:auth-user Admin --login-field=ci --with-auth-rbac
```

### Qué cambia cuando pasás `--with-auth-rbac`

> 🔴 **Hoy las rutas de auth NO tienen ability check.** `/me`, `/logout` y el
> resto de las protegidas sólo piden `mk.auth:{scope}`; las rutas generadas no llevan `mk.ability`.
> Cada método de `BaseAuthController` declara `#[Ability('{scope}.auth.{acción}')]`,
> pero eso es catálogo: lo siembra `mk:discover-abilities` y nada lo exige. El
> `authorizeAbility()` de abajo se fue cuando el `AuthController` generado pasó a
> heredar de `BaseAuthController`. `mk_director.auth.abilities` quedó, y lo lee
> SÓLO `mk:prune-abilities` como lista de nombres a no borrar: configurarlo no
> protege ningún endpoint. Lo que sigue en esta sección es histórico salvo el
> rate limit (punto 2) y los `AuthEvent` (punto 3), que siguen vigentes y se
> emiten con o sin `--no-rbac`.

1. ~~**Ability checks en `/me` y `/logout`**~~ (histórico, ya no existe) vía `authorizeAbility()` helper:
   ```php
   public function me(Request $request): JsonResponse
   {
       $this->authorizeAbility('me', $request->user());
       return $this->sendResponse($request->user());
   }

   public function logout(Request $request): JsonResponse
   {
       $this->authorizeAbility('logout', $user);
       // ...
   }

   protected function authorizeAbility(string $endpoint, mixed $user): void
   {
       $ability = config("mk_director.auth.abilities.{$endpoint}");
       if ($ability === null || $ability === '') {
           return; // BC mode: sin check.
       }
       if ($user === null || ! $this->abilityResolver->can($user, $ability)) {
           throw new AuthorizationException("Missing ability: {$ability}");
       }
   }
   ```

2. **Rate limit middleware** en endpoints públicos (vía `routes/api.php`):
   ```php
   Route::post('login', [AuthController::class, 'login'])
       ->middleware('throttle:'.config('mk_director.auth.rate_limits.login', '5,1').',admin-login');
   Route::post('password/forgot', [AuthController::class, 'forgotPassword'])
       ->middleware('throttle:'.config('mk_director.auth.rate_limits.forgot', '3,1').',admin-forgot');
   Route::post('password/reset', [AuthController::class, 'resetPassword'])
       ->middleware('throttle:'.config('mk_director.auth.rate_limits.reset', '3,1').',admin-reset');
   ```

   > 🔴 **El tercer parámetro (`,{scope}-{endpoint}`) no es decorado.** La clave
   > de `ThrottleRequests` es `prefijo + sha1(dominio|ip)`: la ruta NO entra.
   > Sin prefijo, todos los `throttle:` de todos los scopes escriben en UN
   > contador por IP, y el TTL lo fija la primera ruta que escribe. Medido en el
   > piloto NetPizza (hallazgo #30): tres pedidos de código de recuperación
   > (`3,10`) dejaron el login (`5,1`) con dos intentos y bloqueado diez
   > minutos — detrás de un NAT, para todo el local. Ver §3.19.

   > **F10-B06 (RETO corrida 10)**: el stub llegó a apuntar `forgot`/`reset` a métodos
   > inexistentes en `BaseAuthController` (la clase real expone `forgotPassword()`/
   > `resetPassword()`) → 500 `Call to undefined method`. Fijo desde entonces: los
   > paths son `password/forgot`/`password/reset` y los métodos son
   > `forgotPassword`/`resetPassword` (los config keys `rate_limits.forgot`/`.reset`
   > NO cambiaron, solo el path/método de la ruta). El stub también expone ahora
   > `logout-all` (`logoutAll()`) y `password/change` (`changePassword()`), previamente
   > implementados en la base pero nunca rutados.

3. **Audit events** vía `Mk\Director\Auth\Events\AuthEvent`:
   ```php
   // Login exitoso:
   AuthEvent::dispatch('auth.login.success', [
       'user_id' => $user->id,
       'ip' => $request->ip(),
       'user_agent' => $request->userAgent(),
       'scope' => $user->getAuthScope(),
   ]);

   // Login fallido:
   AuthEvent::dispatch('auth.login.failed', [
       'login_field_value' => $credentials['email'] ?? null,  // NUNCA password
       'ip' => $request->ip(),
       'user_agent' => $request->userAgent(),
   ]);

   // Logout, password_reset.requested también se emiten automáticamente.
   ```

   Consumido por `MkAuditLoggerPlugin` si está activo.

### Config global

```php
// config/mk_director.php
'auth' => [
    // ... login_field, user_model, default_user_type ...
    // Sólo lo lee `mk:prune-abilities` (nombres a conservar). NO es un check.
    'abilities' => [
        'me' => env('MK_AUTH_ABILITY_ME'),
        'logout' => env('MK_AUTH_ABILITY_LOGOUT'),
    ],
    'rate_limits' => [
        'login' => env('MK_AUTH_RATE_LIMIT_LOGIN', '5,1'),
        'forgot' => env('MK_AUTH_RATE_LIMIT_FORGOT', '3,1'),
        'reset' => env('MK_AUTH_RATE_LIMIT_RESET', '3,1'),
        'refresh' => env('MK_AUTH_RATE_LIMIT_REFRESH', '20,1'),
        'register' => env('MK_AUTH_RATE_LIMIT_REGISTER', '3,1'), // sólo con --with-register
        'password_change' => env('MK_AUTH_RATE_LIMIT_PWD_CHANGE', '5,10'), // por cuenta, lo cuenta el controller
    ],
    // v1.6.0-rc4 (R-PKG-014 BUG-07 fix): rotación de refresh tokens.
    // Es el default global: cada scope la pisa con `rotatesRefreshTokens()` (§ 3.23).
    'refresh' => [
        'rotate_on_refresh' => filter_var(env('MK_AUTH_REFRESH_ROTATE_ON_REFRESH', false), FILTER_VALIDATE_BOOLEAN),
    ],
],
```

### Nombres de las abilities de auth

Los fija `BaseAuthController`: `{scope}.auth.{acción}` (`admin.auth.me`,
`member.auth.logout`, `admin.auth.password-reset-code-request`…). No se
configuran. `mk:discover-abilities` las siembra —corrélo después de `migrate`, o
scaffoldeá con `--migrate --discover`—. Quedan en el catálogo: se pueden
asignar a roles, o pedir con `mk.ability:` si la app quiere gatear una ruta,
pero ninguna ruta generada las exige.

**Wildcard para super-admin**: el role `super-admin` que crea `mk:auth:create-super-admin --roles=super-admin,admin,editor,viewer` recibe automáticamente la ability wildcard `*` que matchea cualquier otra ability (incluyendo `auth.*`).

### Cómo registrar un listener para `AuthEvent`

```php
// app/Listeners/AuthAuditListener.php
namespace App\Listeners;

use Mk\Director\Auth\Events\AuthEvent;
use Illuminate\Support\Facades\Log;

class AuthAuditListener
{
    public function handle(AuthEvent $event): void
    {
        Log::channel('audit')->info("[{$event->type}]", $event->payload);
    }
}

// app/Providers/EventServiceProvider.php
protected $listen = [
    AuthEvent::class => [AuthAuditListener::class],
];
```

### Anti-patterns (rejected)

- **Habilitar RBAC por default**: rompe BC. El flag es opt-in.
- **Loggear passwords** (ni hasheados) en audit events — **NUNCA**.
- **Rate limit muy agresivo** (5/min puede bloquear usuarios reales) —
  configurable por endpoint via `MK_AUTH_RATE_LIMIT_*`.

#### 3.8.1. `AuthUser::safeLogoutCurrentToken()` — logout null-safe (R-PKG-027, rc14)

Desde rc14, el modelo base `AuthUser` expone un helper para hacer logout sin riesgo de null-dereference:

```php
$user = $request->user();
$revoked = $user->safeLogoutCurrentToken();
// $revoked === true  → había un token bearer que se revocó
// $revoked === false → no había token (cookie-based auth stateful SPA, o token ya revocado)
```

**Por qué existe**: el patrón naive `$token = $user->currentAccessToken(); $token->delete();` revienta con `Call to a member function delete() on null` cuando `currentAccessToken()` retorna `null`. Esto pasa en:

- **Sanctum stateful SPA** (auth via cookies httpOnly, no bearer token) — `currentAccessToken()` retorna `null`.
- **Logout idempotente** — segunda llamada después de que el primer logout ya revocó el token.
- **Token ya revocado por otra request** concurrente.

El `AuthController::logout()` scaffoldeado usa este helper desde rc14. Si override `logout()` manualmente en tu consumer, **usá siempre el helper en lugar del patrón naive**.

```php
// ✅ Correcto (rc14+)
public function logout(Request $request): JsonResponse
{
    $user = $request->user();
    $user->safeLogoutCurrentToken();
    return $this->sendResponse(true, 'Sesión cerrada.');
}

// ❌ Naive (rompe con cookie-based auth)
public function logout(Request $request): JsonResponse
{
    $user = $request->user();
    $token = $user->currentAccessToken();
    $token->delete(); // FatalError si currentAccessToken() es null
    return $this->sendResponse(true, 'Sesión cerrada.');
}
```



**Testing gotcha — guard cache reset (HALLAZGO-NEW-FASE14-03, v1.8.1+)**:

En testing Pest/PHPUnit, todas las requests dentro del mismo test comparten el container PHP. Sanctum cachea el user resuelto en `Auth::guard($scope)` durante el lifecycle del container.

Si testeás `POST /api/admin/auth/logout` y después intentás `GET /api/admin/auth/me` con el mismo Bearer token (ahora revocado), el cache del guard devuelve el user authed → el test falla con 200 en vez del 401 esperado.

**Fix pineado en v1.8.1+** (HALLAZGO-NEW-FASE14-03): `safeLogoutCurrentToken()` ahora llama `\Auth::forgetGuards()` post `$token->delete()`. Esto invalida el cache del guard en el mismo process.

**En producción** (cada HTTP request = PHP process fresco): `\Auth::forgetGuards()` es **no-op** (no hay guards cacheados en un process que arranca de cero). El fix es transparente para consumidores production.

**Workaround pre-v1.8.1** (ya NO necesario):

```php
// Después del logout en el test
\Auth::forgetGuards();

// Verificar que el token está revocado
$reuse = $this->withHeaders(['Authorization' => "Bearer {$accessToken}"])->getJson('/api/admin/auth/me');
$reuse->assertStatus(401);
```

**Revoca también el refresh token de la sesión**: el access token emitido por login/refresh lleva `refresh_token_id:{id}`, y el helper borra ese refresh junto con el access. Ver §3.8.2.

**Spec**: HALLAZGO-NEW-FASE14-03, feedback RETO fase 14 (2026-06-29). Cross-ref: §3.8.2 (tokens y estado de la cuenta).

#### 3.8.2. Tokens, estado de la cuenta y qué acepta `mk.auth`

🔴 **Cambio de comportamiento (seguridad).** Hasta esta versión, `mk.auth` y
`/auth/refresh` no distinguían qué token les llegaba ni volvían a mirar el
estado de la cuenta. Medido en el piloto NetPizza, con la cadena HTTP real:

- el **refresh token** servía como Bearer (`GET /me` → 200): una sesión de 7 días;
- un **access token** mandado a `/auth/refresh` devolvía tokens nuevos: el TTL de 15 min no significaba nada;
- un usuario **bloqueado** seguía refrescando y usando su access token: bloquearlo no cortaba nada;
- después de `logout`, el refresh token de esa sesión seguía vivo.

**Los dos tokens** (los emite `TokenIssuer`):

| Token | Nombre | Abilities | TTL | Sirve para |
|---|---|---|---|---|
| Access | `access` | `auth_scope:{scope}` + `refresh_token_id:{id}` + `refresh_family:{f}` (+ `dpop_jkt:{huella}` si está atado, § 3.24) (+ `idle_seconds:{n}` en equipo público, § 3.23.6) (+ las que pase el caller) | `ttl.access_seconds` (15 min); en equipo público, nunca más que la inactividad | Bearer en rutas con `mk.auth:{scope}` |
| Refresh | `refresh` | `refresh` + `auth_scope:{scope}` + `refresh_family:{f}` (+ `dpop_jkt:{huella}`) (+ `idle_seconds:{n}`) | `ttl.refresh_seconds` (7 días), o el del scope (§ 3.23); en equipo público, `ttl.public_device_idle_seconds` (15 min) **sin uso** | **Sólo** el body de `POST /auth/refresh` |

- `mk.auth` rechaza un token con la ability `refresh` **o** el nombre `refresh` → `401 ERR_UNAUTHENTICATED`. El chequeo vive en `AuthScopeResolver`, así que aplica a todos los scopes.
- `TokenIssuer::rotateRefreshToken()` exige la ability `refresh` → un access token da `401 ERR_UNAUTHENTICATED` y no emite nada.
- `buildAccessAbilities()` descarta la ability `refresh` aunque el caller la pida: un access token nunca pasa por refresh.
- Login emite la sesión con `TokenIssuer::issueTokenPair()`: el access lleva `refresh_token_id:{id}` apuntando a su refresh. `AuthUser::safeLogoutCurrentToken()` (el que usa `logout`) revoca los dos y todo lo que salió de la misma sesión (`refresh_family:{f}`); las otras sesiones del usuario siguen vivas. Un access token emitido **antes** de esta versión no trae el vínculo: su logout revoca sólo el access, como antes.

**Ninguna sesión sobrevive a un reset de contraseña**, tampoco la que se estaba abriendo en ese momento. Todo lo que abre o cierra sesiones (login, segundo factor, login social, refresh, `logout`, `logout-all`, reset y cambio de clave) toma primero la fila del usuario con `TokenIssuer::withUserLocked($user, $paso)` y después toca los tokens. Dos reglas para el código propio:

- `issueTokenPair($user)` compara la contraseña cargada en `$user` con la de la base y tira `StaleCredentialsException` (`401` si nadie la captura) cuando cambió o la cuenta se borró. Pasale el modelo que acabás de guardar, no una copia leída antes del cambio. Un `$user` leído sin la columna de la contraseña no se compara. El login social tampoco la compara (Google o Apple prueban quién es sin ella): lo dice con el atributo del pedido `TokenIssuer::WITHOUT_PASSWORD_ATTRIBUTE`, y sólo pide que la cuenta siga estando.
- Para cerrar sesiones usá `TokenIssuer::revokeAllTokens($user)` o `revokeOtherTokens($user, $actor)`, no `$user->tokens()->delete()`: sin la fila tomada, el borrado no ve los tokens que otro pedido todavía no confirmó. 🔴 Y en una transacción que además escribe al usuario (borrar la cuenta, bloquearla), los tokens van **después** de la fila: al revés, se traba con un refresh que se cruza y PostgreSQL corta una de las dos (`deadlock detected`). `revokeAllTokens()` ya toma la fila primero. Un reset propio que guarda la clave y después borra los tokens **en la misma transacción** ya la tiene tomada.

**Estado de la cuenta — una sola regla, tres puertas.** `Mk\Director\Auth\Services\AccountStatus::allowsAuthentication()` la aplican login (y forgot/reset), el refresh y `mk.auth` **en cada request**:

1. `status` casteado a un enum con `canAuthenticate()` (`ScopeStatus`: sólo `Active`) → manda el enum.
2. Columna legacy `is_active` → `false`/`0`/`'0'` bloquea; `true`/`null` pasa.
3. Sin ninguna de las dos → pasa (BC: scopes sin estado siguen como siempre).

`is_active` se lee de los atributos ya cargados del modelo, no con `Schema::hasColumn()`: corre en cada request y el chequeo de esquema sería una query por request.

| Puerta | Cuenta que ya no autentica |
|---|---|
| `POST /auth/login` | `422 ERR_VALIDATION` "Credenciales inválidas." (sin cambios: no revela que la cuenta existe) |
| Ruta con `mk.auth:{scope}` | **`401 ERR_ACCOUNT_DISABLED`** |
| `POST /auth/refresh` | **`401 ERR_ACCOUNT_DISABLED`**, y ese refresh token queda **borrado** |

Para cambiar qué estados autentican, override `canAuthenticate()` en el enum del scope. `BaseAuthController::userHasValidStatus()` sigue existiendo por BC y delega en `AccountStatus`, pero **un override ahí sólo afecta a login/forgot/reset**: `mk.auth` y el refresh no lo ven.

**Cuando "puede autenticarse" no depende sólo del usuario — `account_checks`.**
En un SaaS se suspende a la EMPRESA, y esa suspensión tiene que cortarles a
todos sus usuarios: al que está entrando y al que ya tiene un token vivo.
Escrito como middleware nuevo cubre sólo al segundo; repetido a mano en las tres
puertas, algún día va a estar puesto en dos.

```php
// config/mk_director.php
'auth' => [
    'account_checks' => [\App\Support\Tenancy\TenantIsActive::class],
],

// Una clase invocable. `false` = esta cuenta no autentica, en las tres puertas.
final class TenantIsActive
{
    public function __invoke(Authenticatable $user): bool { /* ... */ }
}
```

- Sólo pueden **negar**: un `true` no rehabilita a quien su propio `status` ya
  bloqueó. Si alcanzara para conceder, agregar un chequeo podría abrirle la
  puerta a alguien bloqueado.
- Corren **después** del estado propio, que no cuesta una query: a un usuario ya
  bloqueado no se le consulta la empresa.
- Corren en **cada request autenticado**. El que consulte la base debería
  cachear — registrarlo como singleton alcanza.
- Si uno revienta, la excepción sube: un chequeo de seguridad que falla en
  silencio es un chequeo que no está.
- Cada uno puede decir **por qué**, con qué **código** y con qué **estado**:
  `denialMessage(): string`, `denialCode(): string` y `denialStatus(): int`
  (sólo 4xx; otro valor se ignora). Sin ellos: `AccountStatus::DEFAULT_DENIAL`,
  `ERR_ACCOUNT_DISABLED`, y el estado de cada puerta (403 en el login, 401 en
  el request y el refresh). Hace falta cuando la negativa no es «se cerró la
  sesión»: un 401 hace que el front reintente o pida la contraseña, y un
  dispositivo que dejó de estar autorizado necesita otra cosa —volver a
  vincularlo— (`ERR_DEVICE_REVOKED`, 403).

**Una condición más antes de emitir la sesión que mira el REQUEST, no sólo la
cuenta** (de qué dispositivo entra, una cabecera): override
`issueSessionResponse()` en el controller del scope, decidí, y llamá al padre.
Es el paso único por el que pasan el login, el login social y el desafío de
2FA, siempre con la identidad ya probada. `beforeLogin()` corre antes de la
contraseña (no sabe de quién es la cuenta) y `afterLogin()` con los tokens ya
emitidos: ninguno de los dos sirve para esto.

**Impacto en consumers:**

- Un usuario bloqueado/inactivo/pendiente **pierde sus sesiones vivas** en el próximo request. El front tiene que tratar `ERR_ACCOUNT_DISABLED` como "cerrar sesión", no como "reintentar refresh".
- Un cliente que (mal) mandaba el refresh token como Bearer **se rompe** con 401. Es intencional.

#### 3.8.2-bis. `AccessGrantGuard` — nadie se sube solo por el CRUD de usuarios

🔴 **Medido en el piloto NetPizza, por la cadena HTTP real:** un encargado cuya
única ability era `admin.admins.update` hizo
`POST /api/admins/{su propio id}/abilities {abilities: ['admin.branches.viewAll', 'admin.admins.delete']}`
→ **200**, y las tuvo. Las rutas de acceso generadas sólo exigían `update`.
Tener `update` sobre usuarios no puede significar poder darse cualquier permiso.

`Mk\Director\Auth\Access\AccessGrantGuard` es la regla, y el scaffolder ya la
cablea en el controller y el Service que genera. Aplica cuando actor y objetivo
son del **mismo** scope de auth:

| Regla | Código |
|---|---|
| Nadie cambia su **propio** acceso: roles, abilities directas ni `status` (mandar el propio `status` sin cambiarlo sí vale: un formulario manda el objeto entero). Tampoco **borra su propia cuenta**, ni con `*` (`No puede borrar su propia cuenta.`) | `ERR_SELF_ACCESS_CHANGE` |
| Nadie edita, bloquea, borra ni cambia el acceso de un usuario con **más** acceso que él | `ERR_TARGET_OUTRANKS_ACTOR` |
| Sólo se concede **y quita** lo que el actor tiene, ability por ability, y por cada rol que entra o sale. Quitar también cuenta: si no, un encargado desarma al dueño. `*` cubre todo | `ERR_ACCESS_NOT_HELD` |

Los tres se renderizan como **403** con el sobre del paquete. «Cubierta» es la
regla de comodines del paquete (abajo, «La regla de comodines») y se mira lo que
el actor tiene por roles y grants directos, **no** las abilities de su token.

**Actor de otro scope** (un admin administrando meseros): rigen la primera y la
tercera regla; la de «más acceso» no. La tercera deja afuera **sólo** los nombres
del scope del DESTINO (`mesero.*` que un admin le da a un mesero): ése es su
espacio de nombres y lo decide `mk.ability:{manager}.{recurso}.*` en la ruta.
Un nombre **sin** scope conocido (`kitchen.send`, `cash.charge`), `*` y un
nombre de un TERCER scope conocido (`crew.*` a un mesero) no son de ese espacio:
se exigen igual que en el mismo scope. 🔴 Medido en un consumidor:
antes, con sólo `admin.meseros.update`, un admin le daba a un mesero
compartidas que no tenía, y hasta `*`.

Fuera de la regla a propósito: sin actor autenticado (consola, seeders).

Tres métodos, en el orden en que se usan:

```php
app(AccessGrantGuard::class)->assertCanChangeAccess($request->user(), $target, $roleNames, $abilityNames);
app(AccessGrantGuard::class)->assertCanUpdate($request->user(), $target, $input);
app(AccessGrantGuard::class)->assertCanDelete($request->user(), $target);
```

🔴 `assertCanUpdate` recibe el usuario que el Service generado busca con el `$id`
de la ruta, así que ese Service es **sólo** del controller de usuarios. El
`RoleController` y el `AbilityController` generados no declaran `service`: con
el id de un rol (entero) la búsqueda sobre la columna uuid es un 500 en Postgres.

**El CRUD de roles es otra puerta al mismo acceso**: cambiarle las abilities a
un rol es cambiárselas a todos los que lo tienen. Medido en RETO: con sólo
`{scope}.roles.update`, un encargado le agregaba abilities a su propio rol por
`PUT /roles/{id}/abilities` → 200. El `RoleController` generado llama, en
`update()`, `destroy()` (como un sync a `[]`) y `syncAbilities()`:

```php
app(AccessGrantGuard::class)->assertCanChangeRole($request->user(), $role, $abilityNames); // null = no toca abilities
```

| Regla | Código |
|---|---|
| Un rol **fijo** (`is_fixed`) no se edita, sincroniza ni borra, ni con `*`. El CRUD tampoco escribe `is_fixed` | `ERR_FIXED_ROLE` |
| Nadie cambia las abilities de un rol que **tiene** | `ERR_SELF_ACCESS_CHANGE` |
| Nadie toca un rol que tiene alguien con **más** acceso | `ERR_TARGET_OUTRANKS_ACTOR` |
| Sólo se agrega o se quita lo que el actor tiene | `ERR_ACCESS_NOT_HELD` |

Fuera: quien tiene `*` (salvo el rol fijo). Un rol de **otro** scope que el del
actor (un admin armando los roles de los meseros) sólo pasa por la última regla,
y sólo para los nombres que no son del scope del rol: agregarle o sacarle una
compartida (`kitchen.send`), `*` o un nombre de un tercer scope pide tenerlo;
borrarlo (sync a `[]`) también.

**Las abilities son del sistema: el `AbilityController` generado es de sólo
lectura.** Las crea `mk:discover-abilities` leyendo el código y las limpia
`mk:prune-abilities`: una creada a mano no sirve (ninguna ruta la exige), y roles
y grants apuntan a la ability por id, así que renombrarla es cambiarles el permiso
a todos los que la tienen. Medido en RETO: con `{scope}.abilities.update`, un admin
renombró una ability suya a `{scope}.*` y tuvo el scope entero. Por eso el scaffold
monta sólo `GET /` y `GET /{ability}` (`{scope}.abilities.viewAny` / `.view`),
`store`/`update`/`destroy` responden 405 aunque se les agregue una ruta, y
`mk:discover-abilities` ya no siembra `{scope}.abilities.create|update|delete`.

Un `AbilityController` generado ANTES conserva su alta, edición y baja, que llaman
a la guarda; sigue en el paquete con estas reglas:

```php
app(AccessGrantGuard::class)->assertCanChangeAbility($request->user(), $ability, $newName); // alta: $ability = null
app(AccessGrantGuard::class)->assertCanDeleteAbility($request->user(), $ability);
```

| Regla | Código |
|---|---|
| Una ability **fija** (`is_fixed`, y `*` siempre, por nombre: `giveAbilityTo('*')` la crea sin la marca) no se edita ni se borra, ni con `*` | `ERR_FIXED_ABILITY` |
| Crear pide tener el nombre; renombrar, el viejo **y** el nuevo; borrar, el que se borra | `ERR_ACCESS_NOT_HELD` |

Un nombre de **otro** scope conocido (guard de `config/auth.php` cuyo modelo
extiende `AuthUser`, el criterio de `mk:discover-abilities`) queda afuera. Uno
sin scope conocido (`kitchen.send`) se exige.

**La regla de comodines** — una sola, en el back y en los fronts. Un nombre que
se tiene cubre a `$ability` si es:

| Tiene | Cubre |
|---|---|
| `*` | todo |
| el nombre exacto | ese nombre |
| `{primer segmento}.*` (`admin.*`) | todo lo que empieza con ese segmento (`admin.discounts.view`, y `admin` a secas) |

Nada más es comodín: `admin.discounts.*` es un **nombre** que sólo coincide con
un chequeo de `admin.discounts.*` — **no** cubre `admin.discounts.view`. Y `*`
nunca es un primer segmento: `*.*` no vale por `*`. Vive en
`Mk\Director\Auth\Services\AbilityResolver::matches()`, y la usan
`canMk()` (el resolver y su fallback sin container), `mk.ability` (por
`canMk()`; el atajo del token de Sanctum es más estrecho: `*` o exacto) y
`AccessGrantGuard::holds()`. En los fronts, `hasAbility()` de `@makroz/web` y
`@makroz/mobile` usa `matchesAbility()` de `@makroz/core`, con la misma tabla.

⚠️ **Los scopes ya generados no la tienen**: el paquete no reescribe código
emitido. Agregar las llamadas a mano, o regenerar el scope.

#### 3.8.3. Ability checks — `canMk()` vs `can()` vs `hasAbility()` (HALLAZGO-NEW-FASE14-06)

El trait `HasAbilities` (en `Mk\Director\Auth\Concerns\HasAbilities`) expone **`canMk(string $ability): bool`** como método canónico para chequear abilities. **NO expone `can()` ni `hasAbility()`**.

| Método | ¿Existe? | ¿Qué hace? |
|---|---|---|
| `$user->canMk('admin.admins.view')` | ✅ **Canónico (paquete)** | Consulta `UNION ALL` de abilities directas + abilities via roles. Cache via `AbilityResolver`. |
| `$user->can('admin.admins.view')` | ❌ NO es del paquete | `can()` es de Laravel `AuthorizesRequests` (policy-based). Llamarlo con ability name como argumento falla con `Call to undefined method` o `SQLSTATE HY000` (columna inválida). |
| `$user->hasAbility('admin.admins.view')` | ❌ Inexistente | No existe método con ese nombre. Solo `canMk()`. |

**Ejemplo correcto**:

```php
// ✅ Correcto (paquete):
if ($admin->canMk('admin.admins.view')) {
    // allowed
}

// ❌ Incorrecto (NO existe en paquete):
if ($admin->can('admin.admins.view')) {       // Laravel Gate — no del paquete
    // ...
}

if ($admin->hasAbility('admin.admins.view')) { // Inexistente
    // ...
}
```

**Por qué `canMk` y no `can`**: el trait evita colisión con Laravel `AuthorizesRequests::can()` (que es para policy methods, e.g. `$user->can('update', $post)`). `canMk` es específico del paquete y consulta via `AbilityResolver` con cache (union subquery cross-engine portable MySQL/MariaDB/PostgreSQL/SQLite).

**Workaround del consumer** (ya NO necesario post-v1.8.1 doc): si tu consumer usa `can()` esperando Laravel Gate behavior, fallará con `Call to undefined method Admin::can()` (PHP error) o `SQLSTATE HY000` con columna inválida (DB error). El paquete solo expone `canMk` — usá ese.

**Matiz importante — `hasAbility()` SÍ existe, pero en el otro pack**: la tabla de arriba habla del trait `HasAbilities`, que usan los modelos generados por `mk:make:auth-user` (extienden `AuthUser`). El pack `mk:module --with-rbac` es un mundo aparte: genera un modelo que extiende `Illuminate\Foundation\Auth\User` (decisión D2), con su propio `Role` módulo-local, sus propias pivots, y **su propio `hasAbility()` definido a mano**. Ahí `hasAbility()` es lo correcto y `canMk()` no existe.

| Pack | Modelo base | Método de abilities | Modelo `Role` |
|---|---|---|---|
| `mk:make:auth-user [--with-crud]` | `Mk\Director\Auth\Models\AuthUser` | **`canMk()`** | Central del paquete |
| `mk:module --with-rbac` | `Illuminate\Foundation\Auth\User` | **`hasAbility()`** | Módulo-local |

No son intercambiables, y el error clásico es copiar una Policy de un pack al otro: compila, pasa el lint, y muere en runtime con `BadMethodCallException` la primera vez que alguien la invoca. Regresión real: hasta v1.9.x el generador de `--with-crud` reusaba `module-rbac/policy-user.stub`, así que TODAS las policies de ese pack salían llamando a `hasAbility()`. Nadie lo notó porque el gate efectivo lo hace el middleware `mk.ability:` y las policies quedaban como código muerto. Ver §3.8.4.

**Spec**: HALLAZGO-NEW-FASE14-06, feedback RETO fase 14 (2026-06-29). Cross-ref: §3.8 RBAC integration, §3.8.4 (policies sobre modelos centrales), `references/04-auth-flow.md` (HasAbilities trait detail).

#### 3.8.3-bis. 🔴 Las Policies generadas NO corren solas — hay que prenderlas

**Éste es el matiz más importante de toda la sección, y hasta ahora no estaba escrito en ningún lado.**

`Gate::policy(Modelo::class, Policy::class)` en el ServiceProvider **registra** la policy. Quien tiene que **invocarla** es `CRUDSmart`, y hasta la versión que introdujo `authorize_with_policy` **no la invocaba nunca**: no había una sola referencia a `Gate`, `authorize()` ni `can()` en todo el trait.

O sea: `--with-crud` generaba una Policy, la registraba, la documentaba, y el archivo quedaba como **código muerto**. Medido en el piloto NetPizza — con la Policy devolviendo `false` en **todos** sus métodos, `before()` incluido, los nueve tests del backoffice seguían en verde. La única autorización real era el `mk.ability:` de la ruta.

**Cómo prenderla:**

```php
// config/mk_director.php — global
'features' => ['authorize_with_policy' => true],

// o por controller, que gana sobre el global EN LOS DOS SENTIDOS
protected array $mkConfig = [
    'model' => Producto::class,
    'features' => ['authorize_with_policy' => true],
];
```

Con eso, `CRUDSmart` autoriza así: `index→viewAny`, `show→view`, `store→create`, `update→update`, `destroy→delete`. Los de fila (`show`/`update`/`destroy`) autorizan **después** del `findOrFail`, así una fila ajena da 404 y no 403 — un 403 confirmaría que ese id existe en algún lado.

**El default es `false`, y no es timidez.** Una Policy que nunca corrió es una Policy que **nunca se probó**: prenderla de golpe en un `composer update` convierte 200 en 403 sin que nadie lo haya pedido, o directamente en 500. En NetPizza, la primera vez que la Policy del scope gestionado se ejecutó tiró `TypeError: Argument #1 ($user) must be of type Mesero, Admin given` — porque el CRUD de un scope `consumer` lo rutea el **manager**, y la Policy tipaba el consumer.

**Lo que sí es seguro por construcción**: un modelo **sin** Policy registrada no se ve afectado por el toggle. Sin esa condición, prenderlo cerraría el CRUD entero de todo consumer sin Policies — `Gate::authorize()` sin policy cae en las abilities sueltas del Gate, no encuentra ninguna, y **deniega**.

##### 🔴 Cómo probar que tu Policy corre (el test obvio no sirve)

Dos tests que quedan **en verde con la Policy desconectada**, o sea que no miden nada:

- Un test unitario de la Policy (`(new ProductoPolicy)->viewAny($user)`). Claro que pasa: la Policy funciona perfecto; lo que falta es quien la llame.
- Un request con un usuario autorizado que espera 200. Quien lo deja pasar es el `mk.ability:` de la ruta.

Lo único que discrimina es la aserción **al revés**, por HTTP:

```php
Gate::policy(Producto::class, PolicyQueNiegaTodo::class);

$this->withHeaders($cabeceras)->getJson('/api/productos')->assertForbidden();
```

Si eso da **200**, el enganche no está.

##### ⚠️ Si lo enganchás a mano: `Gate::authorize()` a secas NO sirve

El Gate resuelve el usuario por el guard **por defecto** (`web`); a tu usuario lo autenticó `mk.auth:{scope}`, que es otro. Sin `Gate::forUser($request->user())` el Gate ve `null` y **todo** da 403 — una defensa que no distingue nada, y que devuelve **el mismo código HTTP** que la implementación correcta, así que el síntoma no la delata. Al escribir el test, afirmá **qué usuario llegó** a la Policy, no sólo el status.

##### Qué va en la Policy y qué va en la ruta

No es redundancia. El middleware `mk.ability:` pregunta *"¿tenés el permiso?"* **antes** de saber sobre qué fila. La Policy recibe **la fila**, que es donde va la regla que el middleware no puede expresar: *"el encargado edita sólo lo de su sucursal"*, *"nadie se borra a sí mismo"*.

##### ⚠️ Sólo cubre los cinco verbos heredados

Los métodos propios de tu controller (`assignAccess`, `syncAbilities`, `resetPassword`, …) **no** pasan por acá: siguen defendidos únicamente por su `mk.ability:` de ruta. Si una Policy tiene que opinar sobre uno de ellos, el `authorize` va escrito a mano adentro del método.

#### 3.8.4. Policies sobre modelos centrales (`Role` / `Ability`) — colisión entre scopes

`Mk\Director\Auth\Models\Role` y `Ability` son **una sola clase compartida por todos los scopes**. `Gate::policy()` mapea clase → policy, así que dos scopes manager que registren la misma clase **no conviven**:

```php
// AdminServiceProvider::boot()
Gate::policy(\Mk\Director\Auth\Models\Role::class, \App\Modules\Admin\Policies\RolePolicy::class);

// MemberServiceProvider::boot()  ← bootea después: GANA
Gate::policy(\Mk\Director\Auth\Models\Role::class, \App\Modules\Member\Policies\RolePolicy::class);
```

Gana el provider que bootea último según `bootstrap/providers.php`. Y no es un simple "la otra policy no corre": el `before()` de la policy ganadora typehintea SU modelo (`Member $user`), así que un `Admin` pasando por ese gate entra como tipo incompatible → **`TypeError`, no un deny**.

**No es resoluble desde el Gate.** Con `Role::class` a secas no hay información para saber si el actor es Admin o Member. Cualquier "arreglo" a ese nivel es un workaround contra la arquitectura.

**El gate scope-aware es el middleware `mk.ability:`** — la ability lleva el scope en el nombre (`admin.roles.viewAny` vs `member.roles.viewAny`), así que discrimina sin ambigüedad. Es el que ya protege las rutas generadas.

**Qué hace el generador**: desde v1.9.x, `mk:make:auth-user --with-crud` detecta si otro scope ya registró Policy sobre los modelos centrales (`centralPolicyOwner()`). Si lo hay, **cede el registro al primero y avisa por consola**. Las Policies se generan igual — podés invocarlas directo (`new RolePolicy)->viewAny($user)`) — pero no se registran en el Gate.

**Recomendación para el consumer**: si tenés un solo scope manager, no te afecta. Si tenés dos o más, no dependas de `Gate::authorize()` sobre `Role`/`Ability`: usá el middleware `mk.ability:` (que ya está en las rutas) y, si necesitás el chequeo en código, `$user->canMk('{scope}.roles.{action}')` directo. Reservá las Policies para los modelos **propios** de cada scope (`Admin`, `Member`, …), donde el mapeo clase → policy sí es unívoco.

### Spec

- Spec: `openspec/changes/2026-06-24-auth-controller-rbac-stub/proposal.md`
- Spec formal: `openspec/changes/2026-06-24-auth-controller-rbac-stub/specs/auth-controller-rbac-stub.md`
- **rc14 update** (R-PKG-027): `safeLogoutCurrentToken()` helper (3.8.1) + `is_active` check default (3.8.2). Spec en `packagist/mk-director-laravel/CHANGELOG.md` § R-PKG-027.

### 3.9 Profile fields per-scope (`--profile-fields=<csv>`) (R-PKG-011)

Cada scope autenticable (`Admin`, `Member`, `Customer`) puede declarar sus
propias columnas de perfil via `--profile-fields=<csv>`. Las columnas viven
**solo en la tabla del scope** (encapsulación MME/R-MK-001) — no se
comparten entre scopes.

#### Uso

```bash
# Admin scope: name + dni + phone
php artisan mk:make:auth-user Admin --profile-fields=name,dni,phone

# Member scope: name + phone + birthdate (independiente del Admin)
php artisan mk:make:auth-user Member --profile-fields=name,phone,birthdate
```

#### Qué cambia cuando pasás `--profile-fields`

1. **Migración** (`{timestamp}_create_admins_table.php`):
   - Columnas `string` nullable para cada field (`dni`, `phone`).
   - Nullable para que la migration corra sobre tablas con data existente.
   - Si necesitás `unique()` o tipos custom, override la migration post-generación.

2. **Modelo** (`app/Modules/Admin/Models/Admin.php`):
   - `$fillable` incluye cada field después del `loginField`.
   - Docblock con `@property string|null $dni` (autocomplete en IDEs).
   - Default type: `string`. Sin cast explícito (Laravel auto-castea).

3. **AuthController** (`app/Modules/Admin/Http/Controllers/AuthController.php`):
   - **NUEVO** método `register(Request $request)`: valida `required|string|max:255`
     para cada field, crea el `Admin`, setea `authScope`, opcionalmente dispatch
     de `VerifyEmail` notification (si `--verify-email` activo).
   - **NUEVO** método `updateProfile(Request $request)`: valida + actualiza
     profile fields del user autenticado. Llamado vía `PATCH /api/admin/auth/me`.

4. **Routes** (`app/Modules/Admin/Http/Routes/api.php`):
   - **NUEVO** `Route::post('register', ...)`: crea user.
   - **NUEVO** `Route::patch('me', ...)`: actualiza profile fields (en grupo protegido).

5. **Endpoints expuestos**:
   - `GET /api/admin/auth/me` — read (incluye profile fields via `$fillable`).
   - `PATCH /api/admin/auth/me` — update con validación default.
   - `POST /api/admin/auth/register` — create con profile fields.

#### Encapsulación (MME/R-MK-001)

Cada scope tiene su propia tabla. No hay leak cross-scope:

```bash
# Genera tabla `admins` con columnas: id, name, ci, dni, phone, password, auth_scope, ...
# NO incluye `birthdate` (eso es de Member)
php artisan mk:make:auth-user Admin --login-field=ci --profile-fields=name,dni,phone

# Genera tabla `members` con columnas: id, name, phone, birthdate, password, auth_scope, ...
# NO incluye `dni` (eso es de Admin)
php artisan mk:make:auth-user Member --login-field=email --profile-fields=name,phone,birthdate
```

`Admin::$fillable = ['name', 'ci', 'dni', 'phone', 'password', 'auth_scope', 'client_id']`
`Member::$fillable = ['name', 'email', 'phone', 'birthdate', 'password', 'auth_scope', 'client_id']`

#### Custom validation

Para validación custom (regex CI, date format, etc.), override los métodos
`register()` y `updateProfile()` en el AuthController generado:

```php
// app/Modules/Admin/Http/Controllers/AuthController.php
public function register(Request $request): JsonResponse
{
    $data = $request->validate([
        'ci' => ['required', 'string', 'regex:/^[0-9]{6,8}$/'],
        'phone' => ['required', 'string', 'regex:/^\+591[0-9]{8}$/'], // Bolivia
        // ... profile fields restantes
    ]);
    // ... resto del método
}
```

#### Constraints (R-PKG-011 ADR-007 + ADR-008)

- Cada field debe ser PHP identifier válido (`/^[a-zA-Z_][a-zA-Z0-9_]*$/`).
- No duplicados dentro del CSV (fail-fast).
- No colisión con columnas reservadas: `id`, `password`, `auth_scope`, `client_id`,
  `remember_token`, `created_at`, `updated_at`, `email_verified_at`, ni con el
  `--login-field`.
- Tipos: en v1.5.0-rc5 todos los profile fields son `string`. Para tipos custom
  (`date`, `int`, `json`, `file`), usar v1.6.0 con `--profile-fields-types`.

### 3.10 Email verification opt-in (`--verify-email`) (R-PKG-011)

Habilita el flujo completo de verificación por email. Default: sin
verificación (BC con v1.5.0-rc4).

#### Uso

```bash
# Solo funciona si --login-field=email (default)
php artisan mk:make:auth-user Admin --verify-email

# Combo completo (RETO Bolivia)
php artisan mk:make:auth-user Admin --login-field=ci --with-auth-rbac --profile-fields=name,dni,phone --verify-email
```

⚠️ `--verify-email` se ignora si `--login-field != email`. El scaffolder
imprime warning explícito. ADR-009.

#### Qué cambia cuando pasás `--verify-email`

1. **Migración**: columna `email_verified_at` (timestamp nullable).
2. **Modelo**: cast `'email_verified_at' => 'datetime'` en `$casts`.
3. **AuthController**: métodos `verifyEmail($id, $hash)` + `resendVerification()`.
4. **Routes**:
   - `GET /api/admin/auth/email/verify/{id}/{hash}` (signed URL, marca verificado).
   - `POST /api/admin/auth/email/resend` (throttle 6,1, auth:admin required).
5. **Register dispatch**: sólo si además pasás `--with-register` (§3.19.3):
   `register()` envía `Illuminate\Auth\Notifications\VerifyEmail` queueable al
   crear el user. Sin `--with-register` el flujo sigue siendo coherente: el
   usuario lo crea el CRUD o `mk:auth:create-super-admin`, y el primer email
   sale por `POST /email/resend` (autenticado).

#### Flujo de verificación

```
1. POST /api/admin/auth/register { name, email, password, dni, phone }
   → 201 + VerifyEmail notification dispatched
2. User hace click en el email link
   → GET /api/admin/auth/email/verify/{id}/{hash}  (signed URL)
   → 200 + email_verified_at = now()
3. (Opcional) Re-enviar si no llegó:
   → POST /api/admin/auth/email/resend
   → throttle 6,1 por user
```

#### Custom notification template

Para customizar el template del email, override la notification:

```php
// app/Notifications/CustomVerifyEmail.php
namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail as BaseVerifyEmail;
use Illuminate\Support\Facades\URL;

class CustomVerifyEmail extends BaseVerifyEmail
{
    protected function buildMailMessage($url)
    {
        return (new \Illuminate\Mail\Message)->view('emails.verify', ['url' => $url]);
    }
}

// app/Models/Admin.php
use App\Notifications\CustomVerifyEmail;

public function sendEmailVerificationNotification()
{
    $this->notify(new CustomVerifyEmail);
}
```

#### Constraints

- `--verify-email` solo aplica si `--login-field=email`. Si pasás ambos
  flags con login-field != email, se ignora `--verify-email` con warning.
- Verification routes (`/email/verify/{id}/{hash}`) usan `signed` middleware
  (Laravel built-in, previene tampering del hash).
- Resend route tiene throttle `6,1` por defecto (configurable en routes stub).

#### Spec

- Spec: `openspec/changes/2026-06-25-profile-fields-per-scope/proposal.md`
- Spec formal: `openspec/changes/2026-06-25-profile-fields-per-scope/specs/profile-fields.md`

---

### 3.11 Profile fields con tipos custom (`--profile-fields=key:type,...`) (R-PKG-012)

Extensión backward-compatible de `--profile-fields` (R-PKG-011) que permite
declarar el tipo de cada profile field. En v1.5.0-rc5 todos los profile
fields eran `string`; en v1.6.0-rc1 hay 8 tipos soportados.

#### Sintaxis

```bash
# v1.5.0-rc5 (BC): todos string
php artisan mk:make:auth-user Admin --profile-fields=name,dni,phone

# v1.6.0-rc1: tipos custom con key:type
php artisan mk:make:auth-user Admin \
  --profile-fields=name:string,birthdate:date,age:int,biography:text,active:bool

# Mixed: default string cuando no se especifica tipo
php artisan mk:make:auth-user Admin --profile-fields=name,age:int,active:bool
```

#### Tabla de tipos (8 tipos, lista cerrada)

| Tipo | Migration column | Model cast | Validation rule |
|---|---|---|---|
| `string` (default BC) | `string` | (sin cast) | `['required', 'string', 'max:255']` |
| `text` | `text` | (sin cast) | `['required', 'string']` |
| `int` | `integer` | `'integer'` | `['required', 'integer']` |
| `decimal` | `decimal(8,2)` | `'decimal:2'` | `['required', 'numeric']` |
| `bool` | `boolean` | `'boolean'` | `['required', 'boolean']` |
| `date` | `date` | `'date'` | `['required', 'date']` |
| `datetime` | `dateTime` | `'datetime'` | `['required', 'date']` |
| `json` | `json` | `'array'` | `['required', 'array']` |

#### Ejemplo end-to-end

```bash
php artisan mk:make:auth-user Member \
  --login-field=email \
  --with-auth-rbac \
  --profile-fields=name:string,phone:string,birthdate:date,active:bool,registered_at:datetime,metadata:json
```

Output:

```php
// app/Modules/Member/Database/Migrations/YYYY_MM_DD_HHMMSS_create_members_table.php
Schema::create('members', function (Blueprint $table): void {
    $table->uuid('id')->primary();
    $table->string('name');
    $table->string('email')->unique();
    // ── Profile fields (R-PKG-012 con tipos custom) ──────
    $table->string('phone')->nullable();
    $table->date('birthdate')->nullable();
    $table->boolean('active')->nullable();
    $table->dateTime('registered_at')->nullable();
    $table->json('metadata')->nullable();

    $table->string('password');
    $table->string('auth_scope')->default('member')->index();
    $table->rememberToken();
    $table->timestamps();
});
```

```php
// app/Modules/Member/Models/Member.php — $casts
protected $casts = [
    'birthdate' => 'date',
    'active' => 'boolean',
    'registered_at' => 'datetime',
    'metadata' => 'array',  // Laravel moderno usa 'array' para JSON
    'password' => 'hashed',
];
```

```php
// app/Modules/Member/Http/Controllers/AuthController.php — register()
public function register(Request $request): JsonResponse
{
    $data = $request->validate([
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'string', 'max:255'],
        'phone' => ['required', 'string', 'max:255'],
        'birthdate' => ['required', 'date'],
        'active' => ['required', 'boolean'],
        'registered_at' => ['required', 'date'],
        'metadata' => ['required', 'array'],
        'password' => ['required', 'string', new \Mk\Director\Auth\Rules\NoNullCharacter, 'min:8', 'max:255'],
    ]);
    // ...
}
```

#### Ortogonalidad con otros flags

R-PKG-012 es extensión pura de R-PKG-011. No cambia comportamiento de:
`--login-field`, `--with-auth-rbac`, `--verify-email`. Las 16 (2⁴)
combinaciones de los 4 flags + 8 tipos = 32 combinaciones posibles.
Todas válidas (excepto `--verify-email` con `--login-field != email`,
R-PKG-011 ADR-009).

#### Consumer override

Si necesitás validación custom (regex CI, date format estricto, decimal
precision custom, etc.), override `register()` o `updateProfile()` en
el AuthController generado:

```php
// app/Modules/Member/Http/Controllers/AuthController.php
public function register(Request $request): JsonResponse
{
    $data = $request->validate([
        'birthdate' => ['required', 'date_format:Y-m-d'],  // strict format
        'metadata' => ['required', 'array'],
        // ... override el resto según necesidad
    ]);
    // ... resto de la lógica
}
```

#### Constraints

- **Tipos case-sensitive** (lowercase only): `String`, `STRING`, `sTrInG`
  se rechazan. No normalización implícita.
- **Lista cerrada**: tipos no en la tabla (e.g. `varchar`, `enum`, `file`)
  se rechazan fail-fast con error listando los 8 tipos válidos.
- **BC preservada**: `--profile-fields=name,dni` (sin tipos) se interpreta
  como `name:string,dni:string`. Output idéntico a v1.5.0-rc5.
- **`decimal` con precisión default `(8,2)`**: no custom precision en
  v1.6.0-rc1 (post-RC si RETO necesita).
- **`json` cast como `array`** (Laravel moderno): `'metadata' => 'array'`,
  NO `'metadata' => 'json'`. Consumer puede override si quiere string.
- **`date`/`datetime` validation loose**: acepta múltiples formatos
  (`Y-m-d`, `Y-m-d H:i:s`, ISO 8601). Para strict format, override.

#### Out of scope v1.6.0-rc1

- `file` / `avatar`: storage uploads (S3/R2 pluggable) → R-PKG-013+.
- `enum`: Laravel 11+ `Rule::enum()`, requiere análisis MME → R-PKG-014+.
- `decimal` con precisión custom (`decimal:10,4`): post-RC si RETO necesita.
- `uuid` / `ulid`: PKs custom → R-PKG-015+ (ortogonal, separado).
- Tipos array indexados (`int[]`, `string[]`): no es caso de uso común.

#### Spec

- Spec: `openspec/changes/2026-06-25-profile-fields-types/proposal.md`
- Spec formal: `openspec/changes/2026-06-25-profile-fields-types/specs/profile-fields-types.md`
- Design: `openspec/changes/2026-06-25-profile-fields-types/design.md`

---

### 3.12 Actualización interactiva con `mk:update` (R-PKG-013)

`php artisan mk:update` es el command de **auto-actualización del paquete**: detecta la versión instalada vía `InstalledVersions::getPrettyVersion()`, consulta Packagist por versiones superiores, deja al dev elegir interactivamente cuál instalar, corre `composer require`, y luego audita el schema + código del proyecto buscando incompatibilidades con la nueva versión.

#### Uso

```bash
# Default: menú interactivo con todas las versiones superiores
php artisan mk:update

# Simular sin ejecutar composer (útil para CI/dry-run)
php artisan mk:update --dry-run
```

#### Output típico (versión instalada v1.3.1, última publicada v1.6.0-rc2)

```
🚀 Iniciando actualización interactiva de MK-Director...

Tu versión actual es: v1.3.1
Hay 7 versiones disponibles para actualizar (incluyendo pre-releases):

  [0] v1.6.0-rc2 🧪 (pre-release)
  [1] v1.6.0-rc1 🧪 (pre-release)
  [2] v1.5.0
  [3] v1.4.0 ⭐ (última estable)
  [4] v1.3.2
  [5] v1.3.1
  [6] v1.3.0

¿A qué versión querés actualizar? (↑↓ navegá con el teclado, Enter para seleccionar) [0]:
```

El dev navega con flechas ↑↓, presiona Enter, confirma, y `composer require makroz/director-laravel:vX.Y.Z` corre en segundo plano.

#### Diferencia vs versiones previas

| Aspecto | Antes (≤ v1.6.0-rc2) | Ahora (≥ v1.6.0-rc3) |
|---|---|---|
| Versiones mostradas | Solo `vX.Y.Z` (regex `/^v?\d+\.\d+\.\d+$/`) | **Todas** las superiores (RCs, betas, alphas incluidas) |
| Selección | "Última estable" hardcoded | Menú navegable con ↑↓ + Enter |
| Flags extra | Ninguno | Ninguno (no `--include-rc`, no `--channel=stable`) |
| Composer command | `composer update makroz/director-laravel` (constraint del composer.json) | `composer require makroz/director-laravel:vX.Y.Z` (versión exacta) |
| Markers visuales | — | `⭐ (última estable)`, `🧪 (pre-release)` |

#### Bug que arregla

Pre-v1.6.0-rc3, el filtro `/^v?\d+\.\d+\.\d+$/` ocultaba cualquier versión con sufijo. Si estabas en `v1.3.1`, el command decía:

```
Tu versión actual es: v1.3.1 y la última disponible es: v1.4.0
```

…incluso cuando `v1.6.0-rc2` ya estaba en Packagist. Bug detectado por Mario en RETO. Fix: la nueva implementación consulta TODAS las versiones y filtra con `version_compare($versionNorm, $currentNorm, '>')`, que sí respeta semver + sufijos `-rcN`/`-betaN`/`-alphaN`.

#### Pipeline completo post-selección

Una vez elegida la versión:

1. **`composer require makroz/director-laravel:vX.Y.Z`** (Symfony Process, 5min timeout).
2. **Re-chequeo de versión instalada** (advertencia si quedó por debajo de la solicitada → cache de Composer).
3. **`runDatabaseMigrationsPipeline()`** — si el proyecto viene de v1.1 (BIGINT id), confirma backup y migra `auth_users.id` a UUID (CHAR 36). Irreversible.
4. **`php artisan migrate`** — corre migrations estándar de Laravel.
5. **`auditCodebaseRisks()`** — escanea modelos y routes del proyecto:
   - Modelos con `use HasTenantScope` sin `protected static bool $usesTenant` (opt-in en v1.2+, hay que declararlo explícito).
   - Routes con `mk.ability:''` (vacío) → error 500 en v1.2+. Hay que especificar al menos una ability.
6. **`php artisan mk:status`** — health check final de SmartControllers.
7. **`promptForSkillDeploy()`** — pregunta si querés deployar las skills nuevas de la agencia que aún no estén en el proyecto.

#### Casos de uso

| Situación | Recomendación |
|---|---|
| Quiero el último RC para dogfooding de RETO | `mk:update` → elegir `[0] vX.Y.Z-rcN 🧪` |
| Quiero estable para producción | `mk:update` → elegir la opción con `⭐ (última estable)` |
| Necesito quedarme en una versión específica | `mk:update` → elegir manualmente la versión del menú |
| Quiero ver qué cambios vendrían sin instalar | `mk:update --dry-run` (lista versiones pero no ejecuta composer) |
| CI / scripts automatizados | No usar `mk:update` (es interactivo). Usar `composer require makroz/director-laravel:vX.Y.Z` directo |

#### Spec

- Sprint: `openspec/changes/2026-06-26-mk-update-interactive/`
- Tests: 5 Pest tests source-parsing en `tests/Unit/MkUpdateCommandTest.php` (44 assertions, todos verde).

---

### 3.13 R-PKG-015 feedback fixes (`--with-crud` hardening + Sanctum UUID helper + FK migration removal)

> **Sprint**: `makromania/260626-1845--r-pkg-015-feedback-fixes-v1.6.0-rc5`
> **Trigger**: feedback RETO fase 2 sobre `v1.6.0-rc4` (11 bugs + 2 obs).
> **Tag**: `v1.6.0-rc5` (acumulación RELEASE_AT_END, NO bumpear RETO).

Esta sección cubre los 3 cambios estructurales del sprint R-PKG-015.

#### 3.13.1 `mk:make:auth-user --with-crud` — fixes del feedback RETO

El flag `--with-crud` (introducido en v1.6.0-rc4) ahora incluye los siguientes hardening:

- **Overrides de `roles()` y `directAbilities()` con FKs explícitas** (BUG-NEW-06). El modelo generado incluye métodos `roles()` y `directAbilities()` con FK explícita `user_id` y `wherePivot('user_type', static::class)`. Sin esto, los endpoints `assignRoles`, `assignDirectAbilities`, `syncRoles`, `syncRoleAbilities` explotaban con `no such column: role_user.admin_id` en cualquier consumer MME (tablas por scope).
- **`use` statements en routes** (BUG-NEW-05). El stub `auth-user.routes.with-crud.stub` ahora importa `AdminController`, `RoleController`, `AbilityController` al inicio del bloque. Sin esto, las 14 rutas CRUD no cargaban (`ReflectionException: Class "AdminController" does not exist`).
- **Seeder sin columnas fantasma** (BUG-NEW-03, BUG-NEW-04). El `AdminRolesSeeder` ya no setea `'module' => '...'` en `abilities` ni `'description' => '...'` en `roles`. Las migrations del paquete solo definen `id, name, [description en abilities], guard, timestamps` — sin columnas extra.

**Ejemplo**:
```bash
php artisan mk:make:auth-user Admin --with-crud --profile-fields="full_name,!ci,phone"
```

#### 3.13.2 `mk:fix:sanctum-uuids` — helper para parchar la migration de Sanctum

> **Nuevo en v1.6.0-rc5** (R-PKG-015 BUG-NEW-09).

Laravel Sanctum 4 publica por default la migration `create_personal_access_tokens_table` con `$table->morphs('tokenable')` (columnas `unsignedBigInteger`). Esto es **incompatible** con consumers que usan el trait `HasUuids` en sus modelos de AuthUser (RETO Bolivia, proyectos multi-tenant con UUIDs).

**Síntoma sin este fix**:
```
SQLSTATE[22P02]: Invalid text representation
invalid input syntax for type bigint: "019f05cf-417e-7018-aa28-3f4cf4f10c0d"
```

**Uso**:
```bash
# Después de php artisan install:api, ANTES de php artisan migrate:
php artisan mk:fix:sanctum-uuids

# Dry-run (solo mostrar qué se cambiaría):
php artisan mk:fix:sanctum-uuids --dry-run
```

**Idempotente**: si la migration ya está parcheada (`uuidMorphs`), el command no hace nada. Si la migration no existe, sugiere `composer require laravel/sanctum:^4.3` + `php artisan install:api` primero.

**⚠️ Importante**: si ya corriste `php artisan migrate` antes del fix, la tabla `personal_access_tokens` tiene columnas bigint. Necesitás `migrate:fresh` (destructivo) o una migration custom que altere las columnas a string.

#### 3.13.3 FK polimórfica `role_user.user_id → auth_users.id` — BREAKING para consumers MME

> **BREAKING en v1.6.0-rc5** (R-PKG-015 BUG-NEW-07).

La migration `2026_06_18_000001_add_fk_role_user_to_auth_users.php` (introducida en v1.2.2 hardening) **se elimina del paquete** en esta versión. Asumía que TODOS los users viven en `auth_users`, lo cual NO es válido para consumers MME (R-MK-001) que usan tablas por scope.

**¿Por qué se elimina en vez de configurar?** Bajo R-G-033 ("BC no sagrado mientras RETO migre en mismo sprint") + RELEASE_AT_END (1 solo consumer activo, RETO clean rebuild desde 0), eliminar es más sano que agregar un config flag que solo un consumer va a usar.

**Migración para consumers que aplicaron esta FK en v1.6.0-rc4** (ejecutar ANTES de `composer update`):
```sql
ALTER TABLE role_user DROP CONSTRAINT role_user_user_id_foreign;
ALTER TABLE ability_user DROP CONSTRAINT ability_user_user_id_foreign;
-- Mantener role_user.role_id → roles.id (sí aplica)
-- Mantener ability_user.ability_id → abilities.id (sí aplica)
```

Consumers con clean rebuild desde 0 (RETO fase 3+) NO necesitan esto — la nueva DB no tendrá la FK aplicada.

Si el consumer necesita la FK a su tabla custom, agrega una migration propia:
```php
Schema::table('role_user', function (Blueprint $t) {
    $t->foreign('user_id')->references('id')->on('admins')->cascadeOnDelete();
});
```

#### 3.13.4 `HasAbilities::abilities()` — SQL Postgres-compatible

> **Fix en v1.6.0-rc5** (R-PKG-015 BUG-NEW-08).

La subquery de `whereExists` ahora hace `->join('abilities', 'abilities.id', '=', 'ability_role.ability_id')` explícito. Antes referenciaba `abilities.id` vía `whereColumn` sin joinear, lo cual MySQL/MariaDB toleraban pero PostgreSQL rompía con `SQLSTATE 42P01`.

**Síntoma sin este fix**:
- `login()` y `me()` retornaban `"abilities": []` en Postgres.
- `GET /api/admins` explotaba al eager-load `abilities`.

Con el fix, el SQL es portable cross-engine (MySQL, MariaDB, PostgreSQL, SQLite).

#### 3.13.5 R-PKG-016 feedback fixes (RETO fase 3 sobre v1.6.0-rc5)

> **Fixes en v1.6.0-rc6** (R-PKG-016). 8 bugs nuevos + 2 drift fixes pineados con 8 audit tests adicionales en `AuthUserFeedbackAuditTest.php`.

**Critical** (bloqueantes para producción):

- **BUG-NEW-13** (`--with-crud` → `routes/api.php` con DOS bloques PHP): el scaffolder insertaba el CRUD stub completo (con `<?php` opener + `use` statements + body) antes del cierre del último grupo, generando un segundo bloque PHP que rompía `loadRoutesFrom` con `ReflectionException: Class "AdminController" does not exist`. **Fix**: `MakeAuthUserCommand::extendRoutesWithCrud()` extrae los `use` statements del stub via regex (`preg_match_all('/^use\s+[^;]+;\s*$/m')`) y los inyecta al inicio del `routes/api.php` (después del primer `<?php`, con dedup via `str_contains`). Luego inserta solo el cuerpo de las rutas (sin `<?php`, sin `use`) antes del cierre del grupo. Resultado: UN solo bloque PHP con imports consolidados al inicio (PSR-12).

- **BUG-NEW-16** (mutations sin `user_type` en pivot MME-polimórfica): `HasRoles::assignRole()` y `HasAbilities::giveAbilityTo()` usaban `syncWithoutDetaching([$id])` sin setear `user_type` en el pivot. En consumers MME con FK polimórfica (`role_user` con columna `user_type`), el INSERT quedaba con `user_type = NULL` → `NOT NULL violation`. **Fix**: helpers `pivotExtras()` y `abilityPivotExtras()` detectan via `Schema::hasColumn('role_user', 'user_type')` (cacheado en memoria del proceso); si la pivot tiene la columna, agregan `['user_type' => static::class]` al payload del sync. BC-safe: si la pivot NO tiene `user_type`, el comportamiento es idéntico al previo.

- **BUG-NEW-17** (`HasAbilities::abilities()` retornaba `[]` para users sin direct abilities): el método hacía `belongsToMany(static::class, 'ability_user', ...)` (JOIN directo a la pivot) + filtro `whereExists` que no aplicaba a filas inexistentes. Para users sin direct abilities, el JOIN retornaba 0 rows. **Fix**: refactor a `whereIn('abilities.id', $unionSubquery)` con subqueries `UNION ALL` (path 1: `ability_user.user_id = ?`, path 2: `ability_role JOIN role_user`). Portable cross-engine, lazy. El cambio de `whereExists` a `whereIn` también resuelve el BUG-NEW-08 (Postgres SQLSTATE 42P01).

- **BUG-NEW-20** (`CRUDSmart::show/update/destroy(int $id)` rompía con UUIDs): consumers que usan `HasUuids` generan IDs string tipo `01HXYZ...`. **Fix**: signatures cambiadas a `string|int $id` (PHP 8.0+ union type). BC: cualquier código existente que pase `int` sigue funcionando.

**High**:

- **BUG-NEW-19** (rutas con `'{ admin }'` con espacios): el stub `auth-user.routes.with-crud.stub` emitía rutas con espacios alrededor del placeholder (`'{ {{moduleNameLower}}}'`). Después del str_replace con `admin`, quedaba `'{ admin }'` que Laravel interpretaba como ` admin` (con espacio). **Fix**: stub ahora emite `'{ {{moduleNameLower}}}'` sin espacios → `'{admin}'` post-resolve.

**Medium**:

- **BUG-NEW-15** (`create-super-admin` sin `--name` en `--no-interaction` → NULL): el `$this->ask('Nombre')` retorna `null` en modo no-interactive. **Fix**: fallback chain (1) `--name=` flag, (2) prompt interactivo, (3) `ucfirst(strtolower(explode('@', $email)[0]))`, (4) default `'Admin'`.
- **BUG-NEW-18** (`AbilityController with:['roles']` no existe): el modelo `Ability` NO tiene relation `roles()`. **Fix**: stub ahora usa `'with' => []` y `'allowedIncludes' => []`.
- **BUG-NEW-14** (docblock suelto, 3er ciclo): `*/` quedaba pegado al `/**` del siguiente bloque. **Fix**: terminación con `\n\n` (doble newline).

**Drift fix**:

- **BUG-NEW-10** (`checkSanctumInstalled` drift post `composer require`): el comando seguía reportando "Sanctum no instalado" después de que el consumer instalara el package, porque `class_exists()` falla si el autoloader no regeneró el classmap. **Fix**: helper `isSanctumInstalled()` con fallback `file_exists(base_path('vendor/laravel/sanctum/composer.json'))`.

#### Spec

- Sprint: `makromania/260626-2200--r-pkg-016-feedback-fixes-v1.6.0-rc6` (en `projects/mk-director/packagist/mk-director-laravel/`).
- Tests: 22 Pest tests source-parsing + reflection en `tests/Feature/AuthUserFeedbackAuditTest.php` (117 assertions, todos verde).
- Source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (sección "🆕 Bugs nuevos en v1.6.0-rc5").

---

#### 3.13.6 R-PKG-017 feedback fixes (RETO fase 4 sobre v1.6.0-rc6)

> **Fixes en v1.6.0-rc7** (R-PKG-017). 5 bugs nuevos pineados con 5 audit tests adicionales en `Fase4FeedbackAuditTest.php` + 1 pineo actualizado (BUG-NEW-14 test reescrito para reflejar la nueva fix de BUG-NEW-25).

**Critical** (bloqueantes para producción):

- **BUG-NEW-21** (`--with-crud` rompía bootstrap con `declare(strict_types=1)`): REGRESIÓN del fix de BUG-NEW-13. El scaffolder inyectaba los `use` statements del CRUD stub DESPUÉS del `<?php` opener y ANTES del `declare`, dejando `<?php\nuse ...\ndeclare(strict_types=1);` — PHP rechaza con `Fatal error: strict_types declaration must be the very first statement in the script`. Resultado: `php artisan route:list` crasheaba con `ReflectionException` / FatalError. **Fix**: `MakeAuthUserCommand::extendRoutesWithCrud()` ahora detecta vía regex si el archivo tiene un bloque `declare(...)` (ej: `declare(strict_types=1);`) inmediatamente después del `<?php` opener (con whitespace flexible entre medio). Si lo hay, inserta los `use` statements NUEVOS DESPUÉS del bloque `declare`, no antes. Si NO hay `declare`, mantiene el comportamiento previo (insertar después de `<?php\n`). BC-safe: solo cambia el orden cuando el `declare` está presente, que es lo que `auth-user.routes.stub` SIEMPRE emite. Patrón regex: `/^(<\?php[ \t]*\R)((?:[ \t]*\R)*)(declare\s*\([^)]+\)\s*;\s*\R)((?:[ \t]*\R)*)/m`.

- **BUG-NEW-22** (`AdminRepository::syncRoles/syncDirectAbilities` sin `user_type`): el endpoint CRUD `POST /api/admins/{uuid}/roles` fallaba con `SQLSTATE[23502]: null value in column "user_type"` porque el Repository scaffoldeado usaba `$admin->roles()->sync($ids)` sin extras. La fix de BUG-NEW-16 solo había cubierto `mk:auth:create-super-admin --roles=`, no el endpoint CRUD. **Fix**: 3 cambios: (a) `HasRoles::pivotExtras()` y `HasAbilities::abilityPivotExtras()` ahora son `public` (BC-safe: solo agrega visibilidad) — el Repository scaffoldeado puede consumirlos directamente; (b) `admin-repository.stub` ahora invoca `$admin->pivotExtras()` / `$admin->abilityPivotExtras()` en el payload del `sync()` via `mapWithKeys(fn ($id) => [$id => $admin->pivotExtras()])`; (c) si la pivot NO tiene `user_type` (consumer legacy), `pivotExtras()` retorna `[]` y el comportamiento es idéntico al previo. Antes el consumer tenía que hardcodear `['user_type' => Admin::class]` manualmente — ahora el scaffolder genera el código correcto out-of-the-box.

- **BUG-NEW-23** (`TokenIssuer::rotateRefreshToken` con `Hash::check()` RuntimeException → HTTP 500): `POST /api/admin/auth/refresh` con un refresh token no-bcrypt retornaba HTTP 500 en vez de HTTP 401. Causa: `Hash::check($plaintext, $tokenModel->token)` lanza `RuntimeException: This password does not use the Bcrypt algorithm` cuando el hash en la columna `token` no es bcrypt válido (caso edge: tokens legacy con sha256, datos corruptos, scope mismatching). El `AuthController::refresh()` solo captura `InvalidRefreshTokenException`, NO `RuntimeException`. **Fix**: envolver el `Hash::check()` en try/catch; mapear CUALQUIER `RuntimeException` a `InvalidRefreshTokenException::hashMismatch()` (que SÍ retorna HTTP 401 via el controller). El path normal (hash bcrypt válido, hash no matchea) sigue funcionando idéntico. Caso test pineado: cualquier excepción de `Hash::check` se mapea consistentemente al error estándar de invalidación.

**Medium**:

- **BUG-NEW-24** (`Admin::newFactory()` retorna `AdminFactory` sin importarlo): drift nuevo introducido en `v1.6.0-rc5`/`rc6` que el scaffolder pineaba parcialmente. El modelo concreto se generaba con `protected static function newFactory(): AdminFactory` PERO sin el `use App\Modules\Admin\Database\Factories\AdminFactory;` necesario. Resultado: cualquier test que use `Admin::factory()->create()` fallaba con `Class "App\Modules\Admin\Database\Factories\AdminFactory" not found`. **Fix**: el placeholder `{{factoryHasFactoryUse}}` ahora emite 2 imports cuando `$withCrud` está activo: (a) `use Illuminate\Database\Eloquent\Factories\HasFactory;` (existente) + (b) `use App\Modules\{$scope}\Database\Factories\{$scope}Factory;` (NUEVO). Tests del factory funcionan out-of-the-box sin workarounds.

**Cosmetic (low)**:

- **BUG-NEW-25** (docblock de profile fields con drift en indentación, 4to ciclo): el fix anterior terminaba el docblock generado con `\n\n` (doble newline) para separar del próximo bloque vía `*/`. PERO el control del blank line entre docblocks vivía en el GENERADOR (no en el stub), y con 5+ profile fields el doble newline acumulaba drift visual. **Fix robusta**: el docblock generado cierra con `\n` simple (`     */\n`); el control del blank line entre docblocks vive en el STUB (`{{profileFieldsDocblock}}\n\n    /**`). Esto elimina el drift y mantiene el control de espaciado en UN lugar (single source of truth). El pineo de BUG-NEW-14 se actualizó para reflejar la nueva realidad (newline simple en el docblock generado, blank line en el stub).

#### Spec

- Sprint: `makromania/260626-2254--r-pkg-017-feedback-fixes-v1.6.0-rc7` (en `projects/mk-director/packagist/mk-director-laravel/`).
- Tests: 14 nuevos Pest tests source-parsing + reflection en `tests/Feature/Fase4FeedbackAuditTest.php` (33 assertions, todos verde). Total paquete: 489 passing, 4 pre-existing failures (UPGRADE_1.2.md backlog RC4, sin regresión).
- Audit e2e: scaffolder corrido en `apps/sandbox-laravel` con `mk:make:auth-user Admin --with-crud --profile-fields=full_name,phone,address,dni,birthdate,is_active --no-interaction`. Genera 17 archivos del CRUD + Model con 6 profile fields + 16 rutas API registradas (incluyendo `{admin}` sin espacios, gracias a R-PKG-016 BUG-NEW-19). `php artisan route:list` funciona sin FatalError.
- Source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (sección "🆕 Bugs nuevos en v1.6.0-rc6").

#### Cambios BC

- **`HasRoles::pivotExtras()` y `HasAbilities::abilityPivotExtras()` ahora son `public`** (antes `protected`). Visibilidad ampliada — no rompe ningún caller existente. Habilita que el Repository scaffoldeado (y cualquier consumer que quiera inspeccionar el payload de una pivot polimórfica) consuma el helper directamente sin reflection ni hardcodeo del FQCN. Ver BUG-NEW-22 fix arriba para el contexto completo. Si tu consumer tiene tests que mockean estos métodos con `protected function`, actualizar a `public function`. Si no, no requiere acción.

---

#### 3.13.7 R-PKG-018 feedback fixes (RETO fase 5 sobre v1.6.0-rc7)

> **Fixes en v1.6.0-rc8** (R-PKG-018). 2 bugs nuevos CRITICAL/MEDIUM pineados + 1 OBS documentada + 2 mejoras LOW. 9 nuevos tests pineados (3 BUG-NEW-26 + 3 BUG-NEW-27 + 4 OBS-NEW-01) + 2 tests actualizados (BUG-NEW-23 pineados con la nueva realidad tras descubrir la causa raíz).

**Critical** (bloqueantes para producción):

- **BUG-NEW-26** (`TokenIssuer::rotateRefreshToken` asume bcrypt, Sanctum v4 hashea con SHA256): **CAUSA RAÍZ descubierta** del BUG-NEW-23. El código previo usaba `Hash::check($plaintext, $tokenModel->token)` para comparar el plaintext del refresh token contra el hash guardado en `personal_access_tokens.token`. PERO Sanctum v4.3.2 hashea con **SHA256** (no bcrypt) — verificado en `vendor/laravel/sanctum/src/HasApiTokens.php:66` y `PersonalAccessToken.php:61,67`. El hash guardado tiene 64 chars (SHA256), no 60 (bcrypt). Resultado: `Hash::check()` SIEMPRE lanzaba `RuntimeException: This password does not use the Bcrypt algorithm`. El catch de BUG-NEW-23 mitigaba el 500 → 401, pero el refresh NUNCA funcionaba (incluso con token recién emitido y válido). **Fix**: cambiar a `hash_equals($tokenModel->token, hash('sha256', $plaintext))` — timing-safe y consistente con la implementación interna de Sanctum v4. El try/catch de BUG-NEW-23 se mantiene como **defense-in-depth** por si Sanctum rota de algoritmo en el futuro (bcrypt→argon2→sha512). Documentación actualizada para reflejar SHA256 (antes incorrectamente decía "bcrypt").

**Medium** (calidad / DX):

- **BUG-NEW-27** (`AuthController::refresh` scaffoldeado no captura `InvalidRefreshTokenException` con mensaje específico): el catch del scaffolder solo capturaba `\Illuminate\Auth\Access\AuthorizationException`. Como `InvalidRefreshTokenException` extiende `AuthorizationException`, el catch SÍ lo capturaba — pero con un mensaje genérico ("Refresh token inválido.") en vez del mensaje detallado (e.g. "Refresh token expired.", "Refresh token hash mismatch.", "Refresh token scope mismatch: expected `admin`, got `member`.", "Refresh token not found."). **Fix**: el stub `auth-user.auth-controller.stub` ahora tiene un catch específico para `InvalidRefreshTokenException` ANTES del catch genérico. El catch específico expone el mensaje detallado vía `sendError($e->getMessage(), [], 401)` para mejor DX (front-end puede mostrar mensaje preciso) y testabilidad (tests e2e pueden pinear el path específico del error). BC-safe: el catch genérico queda como defense-in-depth.

- **OBS-NEW-01** (`mk:discover-abilities` descubre abilities desde `$mkConfig` de SmartControllers, R-PKG-015): el path de fallback del comando ya estaba implementado en R-PKG-015 (release v1.6.0-rc5) para leer `$mkConfig['model']` de los SmartController scaffoldeados vía `--with-crud` y generar las 5 abilities CRUD estándar (`{scope}.{model}.viewAny|view|create|update|delete`). Sin embargo, NO había tests pineados específicos para este path — solo el código. RETO fase 5 reportó "No se descubrieron abilities" pero la causa real fue que el `ModuleServiceProvider` del módulo admin implementaba `discoverAbilities()` con un subset distinto de abilities (regla Q1 hybrid: provider es source-of-truth primario). **Pineo de tests**: 4 tests nuevos en `DiscoverAbilitiesCommandTest.php` validan que (a) `discoverAbilitiesFromMkConfig()` existe en el código, (b) se llama desde `processModule()` cuando source=fallback, (c) genera exactamente 5 abilities CRUD desde un SmartController stub con `$mkConfig['model']`, (d) ignora silenciosamente controllers que NO extienden `SmartController`. Si RETO quiere que `mk:discover-abilities` use el mkConfig path INCLUSO cuando el provider retorna abilities, es un cambio de regla Q1 (requeriría decisión de Mario).

**Low** (nice-to-have):

- **MEJORA-NEW-01** (preparación para `--with-rate-limit` flag): documentado como mejora futura. No implementado en este sprint para mantener scope acotado. Sigue el patrón de `--with-auth-rbac` (R-PKG-010).

- **MEJORA-NEW-02** (esta sección): documentar el patrón "Sanctum v4 + UUIDs + SHA256" para que otros consumers no caigan en el mismo bug.

#### Patrón Sanctum v4 + UUIDs + SHA256 (MEJORA-NEW-02)

> **Lección reusable cross-project**: cualquier consumer que use `makroz/director-laravel` con Sanctum v4.x DEBE confiar en el `TokenIssuer` del paquete para emitir/validar tokens. NO implementar la comparación hash manualmente.

**Cómo funciona Sanctum v4 internamente**:

1. **Emisión** (`HasApiTokens::createToken`):
   ```php
   'token' => hash('sha256', $plainTextToken)  // 64 chars hex
   ```

2. **Validación** (`Sanctum::findToken`):
   ```php
   hash_equals($token->token, hash('sha256', $plainText))  // timing-safe
   ```

3. **Formato del token entregado al cliente**: `<id>|<plaintext>` (e.g. `1|abc123def...`). El id y el plaintext van separados por `|`. El hash en DB se calcula SOLO sobre el plaintext.

**Anti-patterns a evitar**:

- ❌ `Hash::check($plaintext, $tokenModel->token)` — asume bcrypt (60 chars), incompatible con SHA256 de Sanctum v4 (64 chars). SIEMPRE falla con `RuntimeException`.
- ❌ `hash('sha256', $tokenCompleto)` — hashea TODO el string `<id>|<plaintext>`, no solo el plaintext. El hash en DB se calculó solo sobre el plaintext, por lo que el lookup NO matchea.
- ❌ `md5($plaintext)` / `sha1($plaintext)` — algoritmos inseguros. Sanctum usa SHA256 específicamente por balance seguridad/performance.

**Patrón correcto**:

```php
// Para refresh tokens (vía TokenIssuer del paquete, BC-safe):
$tokenIssuer->rotateRefreshToken($refreshTokenString, $expectedScope);

// Si necesitás validar manualmente (NO recomendado):
[$tokenId, $plaintext] = explode('|', $tokenString, 2);
$hashedToken = hash('sha256', $plaintext);
$token = PersonalAccessToken::find($tokenId);
$isValid = $token && hash_equals($token->token, $hashedToken);
```

**Verificación post-fix**:

```bash
# En DB: personal_access_tokens.token debe tener 64 chars (SHA256), no 60 (bcrypt)
php artisan tinker --execute 'echo strlen(Laravel\Sanctum\PersonalAccessToken::find(16)->token);'
# → 64
```

#### Spec

- Sprint: `makromania/260627-0043--r-pkg-018-feedback-fixes-v1.6.0-rc8` (en `projects/mk-director/packagist/mk-director-laravel/`).
- Tests: 9 nuevos Pest tests + 2 actualizados. Total paquete: 499 passing, 4 pre-existing failures (`UpgradeDocumentationTest` backlog RC4, sin regresión).
- BUG-NEW-26: pineado en `tests/Unit/TokenIssuerTest.php` (3 source-parsing) + `tests/Feature/Fase4FeedbackAuditTest.php` (2 actualizados de BUG-NEW-23 con la nueva realidad).
- BUG-NEW-27: pineado en `tests/Unit/Console/MakeAuthUserCommandTest.php` (3 source-parsing del stub).
- OBS-NEW-01: pineado en `tests/Feature/DiscoverAbilitiesCommandTest.php` (2 source-parsing + 2 e2e con eval-based isolated classes).
- Source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (sección "🆕 Bugs nuevos en v1.6.0-rc7").

#### Cambios BC

- **`TokenIssuer::rotateRefreshToken` cambia `Hash::check` por `hash_equals(hash('sha256', ...), ...)`**. BC-safe: corrige bug crítico, no rompe ningún caller (el método `rotateRefreshToken` sigue retornando `array{access_token, refresh_token, user_id}` o lanzando `InvalidRefreshTokenException` igual que antes). Si tu consumer mockeaba `Hash::check` en tests de `rotateRefreshToken`, actualizar para mockear `hash_equals` o usar el path real con Sanctum v4.
- **`InvalidRefreshTokenException` ahora se captura explícitamente en el `AuthController::refresh` scaffoldeado**. BC-safe: el catch genérico de `AuthorizationException` se mantiene como fallback (es la parent class), pero el específico tiene precedencia para mensajes detallados. Si tu consumer custom AuthController tenía su propio catch para esta excepción, no requiere acción (la jerarquía de catches ya la cubre).

#### 3.13.8 R-PKG-019 feedback fixes (RETO fase 6 sobre v1.6.0-rc8)

> **Fixes en v1.6.0-rc9** (R-PKG-019). 2 bugs nuevos (1 HIGH + 1 MEDIUM) + 1 cambio BC-safe (`classesNamespacePrefix()` ahora overridable). 6 nuevos tests pineados (2 OBS-NEW-02 + 4 BUG-NEW-28). Patrón consistente con R-PKG-014..018: source-parsing + e2e eval-based.

**High** (feature prometida no funcionaba end-to-end):

- **OBS-NEW-02** (`mk:discover-abilities` retorna `"count": 0` por bug en `discoverClassesInDir`): el método iteraba `get_declared_classes()` que SOLO retorna clases ya loaded. En contexto artisan CLI, las controllers scaffoldeadas NO se cargan hasta que `route:list` o el bootstrap las referencia. Resultado: el comando reportaba `"Classes: 1"` (solo el `AdminServiceProvider`) en vez de 4 (provider + 3 controllers). El path `discoverAbilitiesFromMkConfig()` pineado en R-PKG-015 funcionaba en unit tests pero NO en runtime de consumers reales. **Fix**: `discoverClassesInDir()` ahora hace `require_once $realPath` ANTES de iterar `get_declared_classes()`, forzando la declaración sin depender del autoload trigger. Después del require, el matching por suffix contra `get_declared_classes()` funciona correctamente. **Side-effects documentados**: el `require_once` es seguro en proyectos Laravel siguiendo convención PSR-4 (cada archivo = una clase, sin código top-level). Si tu consumer tiene archivos con código top-level (helpers, side-effects), esos side-effects ocurrirán — trade-off explícito vs parsear namespace via regex. Ver § 3.6 "Force-require de classes no autoloaded" para el detalle completo.

**Medium** (drift entre scaffolder y runtime):

- **BUG-NEW-28** (`AdminFactory` scaffoldeado hardcodea `email_verified_at` siempre): el stub `admin-factory.stub` emitía `'email_verified_at' => now()` SIEMPRE, sin condicional al flag `--verify-email`. Si el scaffolder se llamaba SIN `--verify-email`, la tabla `{scope}s` NO tiene columna `email_verified_at`, y cualquier test que use `{Scope}::factory()->create()` fallaba con `SQLSTATE[HY000]: General error: 1 table admins has no column named email_verified_at`. Workaround aplicado en RETO fase 6: usar `{Scope}::create([...])` directo en tests (no factory), pero el factory pattern quedaba inutilizable. **Fix**: el stub ahora envuelve `email_verified_at` en `if (Schema::hasColumn((new {Scope}())->getTable(), 'email_verified_at'))`. Si la columna existe (consumer con `--verify-email`), la factory funciona idéntico a antes (BC-safe). Si NO existe (consumer sin `--verify-email`), el array `definition()` no incluye la key y la factory funciona sin error. Implementado con check runtime en vez de dos stubs distintos — más robusto y BC-clean.

**Cambios BC-safe**:

- **`classesNamespacePrefix()` ahora es un método protected overridable**. Antes el matching de clases discovered usaba `str_starts_with($declared, 'App\\Modules')` hardcoded, lo cual rechazaba clases en otros namespaces. Ahora el prefijo default sigue siendo `App\\Modules` (regla R-MK-001) pero los tests pueden override el método para retornar `null` (skip prefix check) u otro prefijo custom. BC-safe: consumers reales mantienen el comportamiento default. Solo impacta tests que extiendan `DiscoverAbilitiesCommand`.

#### Patrón de validación `Schema::hasColumn` en factories scaffoldeadas (MEJORA-NEW-04)

> **Lección reusable**: cuando un scaffolder genera código que asume columnas opcionales (gated por flags como `--verify-email`), el stub debe usar `Schema::hasColumn()` runtime check en vez de generar código estático condicional al flag. Esto evita drift entre el scaffolder y el schema real.

**Por qué**: el scaffolder no tiene acceso al estado de la migración al momento de generar el archivo. Asumir que una columna existe (porque el scaffolder se llamó con `--verify-email`) puede ser incorrecto si el consumer revierte la migración o nunca la ejecutó. El check runtime `Schema::hasColumn()` consulta el estado actual del schema y se adapta dinámicamente.

**Aplicación**: cualquier stub que genere factories, seeders, o resources que referencien columnas opcionales debe usar este patrón. Si en el futuro se agregan más flags opt-in (e.g. `--with-audit-log`, `--with-soft-deletes`), las columnas que esos flags activan deben tener el mismo check runtime.

#### Spec

- Sprint: `makromania/260627-0045--r-pkg-019-feedback-fixes-v1.6.0-rc9` (en `projects/mk-director/packagist/mk-director-laravel/`).
- Tests: 6 nuevos Pest tests. Total paquete: 505 passing, 4 pre-existing failures (`UpgradeDocumentationTest` backlog RC4, sin regresión).
- OBS-NEW-02: pineado en `tests/Feature/DiscoverAbilitiesCommandTest.php` (1 source-parsing + 1 e2e real-disk con archivos PHP creados en tempdir).
- BUG-NEW-28: pineado en `tests/Feature/AdminUserFactoryStubTest.php` (archivo nuevo, 4 tests: source-parsing del stub, anti-regresión del hardcode, render + syntax check, render content).
- Source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (sección "🐛 BUGS NUEVOS" en fase 6 sobre v1.6.0-rc8).

#### 3.13.9 R-PKG-020 feedback fixes (HALLAZGO-NEW-01 + UPGRADE_1.2.md backlog cleanup)

> **Fixes en v1.6.0-rc9** (R-PKG-020). Cierra el HALLAZGO-NEW-01 reportado en RETO fase 6 (`$user->roles()->attach([$id])` no incluía `user_type`) y el backlog de 4 tests pre-existing del `UpgradeDocumentationTest` que fallaban desde v1.6.0-rc4.

##### HALLAZGO-NEW-01 — Pivot class con auto-set de `user_type` (solución de raíz)

**Problema**: en consumers MME-polimórficos (R-MK-001, FK polimórfica con columna `user_type` en la pivot), las mutaciones nativas de Eloquent sobre las relations `roles()` y `directAbilities()` (`attach`, `detach`, `sync`, `syncWithoutDetaching`, `toggle`, `updateExistingPivot`) NO seteaban `user_type` automáticamente. Solo los métodos helper (`assignRole`, `syncRoles`, `giveAbilityTo`, `syncDirectAbilities`) lo hacían via `pivotExtras()` / `abilityPivotExtras()`.

**Síntoma sin este fix**:
```php
$admin->roles()->attach([$roleId1, $roleId2]);
// → SQLSTATE[23502]: null value in column "user_type" of relation "role_user" violates not-null constraint
```

Workaround aplicado en RETO fase 6: usar `syncRoles([...])` en tests en vez de `attach([...])`. El helper `AdminService::syncRoles()` scaffoldeado funcionaba OK, pero cualquier consumer que usara `attach()` directo en código custom seguía rompiendo.

**Solución de raíz**: las relations `roles()` y `directAbilities()` ahora usan `->using(MkRoleUserPivot::class)` y `->using(MkAbilityUserPivot::class)`. Estas clases extienden `MkPivot` (base abstracta) que registra un listener `creating` que setea `user_type = $pivot->pivotParent->getMorphClass()` automáticamente cuando la pivot tiene la columna.

**Flujo del listener** (registrado en `MkPivot::boot()`):

1. **Skip si consumer override**: si `$pivot->user_type !== null` (consumer ya lo seteó via `attach($id, ['user_type' => 'X'])`), respeta su valor.
2. **Skip si pivot legacy**: si `Schema::hasColumn($pivot->getTable(), 'user_type')` retorna `false` (cacheado en memoria del proceso), no hace nada. BC-safe con consumers legacy que NO tienen la columna.
3. **Auto-set si MME-polimórfico**: setea `$pivot->user_type = $pivot->pivotParent->getMorphClass()` (FQCN del modelo concreto, ej: `App\Modules\Admin\Models\Admin`).

**Archivos nuevos**:

| Archivo | Propósito |
|---|---|
| `src/Auth/Pivots/MkPivot.php` | Base abstracta con `boot()` que registra el listener `creating` |
| `src/Auth/Pivots/MkRoleUserPivot.php` | Concrete pivot para `role_user` (`protected $table = 'role_user'`) |
| `src/Auth/Pivots/MkAbilityUserPivot.php` | Concrete pivot para `ability_user` (`protected $table = 'ability_user'`) |

**Archivos modificados**:

| Archivo | Cambio |
|---|---|
| `src/Auth/Concerns/HasRoles.php` | `roles()` ahora retorna `->using(MkRoleUserPivot::class)->withTimestamps()` |
| `src/Auth/Concerns/HasAbilities.php` | `directAbilities()` ahora retorna `->using(MkAbilityUserPivot::class)->withTimestamps()` |

**Pinear custom pivot class** (para consumers con tablas pivot custom, ej: `member_role` en lugar de `role_user`):

```php
namespace App\Modules\Member\Pivots;

use Mk\Director\Auth\Pivots\MkPivot;

class MkMemberRolePivot extends MkPivot
{
    protected $table = 'member_role';
}
```

```php
// En tu modelo Member:
public function roles(): BelongsToMany
{
    return $this->belongsToMany(Role::class, 'member_role')
        ->using(\App\Modules\Member\Pivots\MkMemberRolePivot::class)
        ->withTimestamps();
}
```

**Opt-out** (si un consumer quiere deshabilitar el auto-set):

```php
// Override sin ->using(...):
public function roles(): BelongsToMany
{
    return $this->belongsToMany(Role::class, 'role_user')->withTimestamps();
}
```

**Tests pineados** (9 nuevos en `tests/Unit/Auth/HallazgoNew01PivotTest.php`):

- Source-parsing: ambas concrete classes existen y extienden `MkPivot` base.
- Source-parsing: declaran `protected $table = 'role_user'` / `'ability_user'`.
- Source-parsing: `HasRoles::roles()` y `HasAbilities::directAbilities()` usan `->using(MkRoleUserPivot::class)` / `MkAbilityUserPivot::class`.
- Source-parsing: `MkPivot::boot()` registra listener `creating` con la lógica correcta.
- Anti-regresión: listener respeta `user_type` explícito del consumer.
- Anti-regresión: listener es no-op si la pivot NO tiene `user_type` (BC-safe).

**Cross-stack impact**: 0. El cambio es interno al paquete. No afecta endpoints HTTP, contratos de Provider, ni signatures de `useAuth()` / `useMkAuth()`.

##### UPGRADE_1.2.md — backlog cleanup

**Problema**: el test `tests/Unit/Process/UpgradeDocumentationTest.php` tenía 4 tests fallando desde v1.6.0-rc4 porque `docs/UPGRADE_1.2.md` no existía. Era un **pre-existing failure** del backlog RC4 sin regresión, pero contaminaba la suite (505 passing / 4 failing en vez de 509/0).

**Fix**: archivo `docs/UPGRADE_1.2.md` creado con:

- 4 breaking changes históricos del salto 1.1.x → 1.2.x documentados con detalle (UUID primary key, opt-in multi-tenancy, MkAbility refactor, ListManager unknown operator whitelist).
- Sección `## Rollback` explícita con 3 paths (restore from backup, manual SQL rollback, forward fix).
- Aviso prominente de **irreversibilidad** del UUID migration (regex `irreversible|no rollback|backup`).
- Sección `## Migration script` referenciando el companion script `bin/migrate-1.1-to-1.2.php` con sus flags (`--dry-run`, `--help`, `--connection=`).

**Tests pineados**: 0 nuevos (los 4 tests pre-existing ahora pasan). Suite completa: **518 passing, 0 failing** (de 505+4 fail).

#### Spec

- Sprint: `makromania/260627-0045--r-pkg-020-feedback-fixes-v1.6.0-rc9` (misma rama, segunda iteración post Mario "incluir de una").
- Tests: 9 nuevos Pest tests (HALLAZGO-NEW-01). Total paquete: **518 passing, 0 failing** (backlog RC4 cerrado).
- HALLAZGO-NEW-01: pineado en `tests/Unit/Auth/HallazgoNew01PivotTest.php` (9 source-parsing tests: existence + table + using + listener logic + BC-safe).
- UPGRADE_1.2.md: 4 tests pre-existing del `UpgradeDocumentationTest` ahora verde (verificado con `--filter`).
- Source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (HALLAZGO-NEW-01) + audit-2026-06-17-R3-013 (UPGRADE_1.2.md backlog original).

---

### 3.14 R-PKG-043 RETO fase 19 feedback fixes (`--with-permissions-endpoint` scaffolder hardening + `.env.example` reference)

> **Sprint**: `makromania/260701-1030--r-pkg-043-fase19-feedback-fixes`.
> **Source**: RETO fase 19 clean rebuild sobre v1.8.5-rc0.
> **Cross-stack companion**: `@makroz/web` SKILL sync (R-PKG-043 docs batch — HALLAZGO-NEW-FASE19-04..07, 10).

#### 3.14.1 `MakeAuthUserCommand` ahora pinea `use ...\MePermissionsController;` (HALLAZGO-NEW-FASE19-01, HIGH)

Pre-R-PKG-043, el scaffolder pineaba el route `Route::get('me/permissions', [MePermissionsController::class, 'show'])` en `Http/Routes/api.php` pero **NO pineaba el `use App\Modules\{Scope}\Http\Controllers\MePermissionsController;`** en el bloque `use` statements al inicio del archivo.

**Síntoma runtime**: `ReflectionException: Class "MePermissionsController" does not exist` en `php artisan route:list` / `route:cache`. Bloqueante — el consumer no podía bootear el route:list out-of-the-box.

**Post-R-PKG-043 (3 estrategias defensivas)**:

1. **Primary**: si `Http/Routes/api.php` ya pineó `use App\Modules\{Scope}\Http\Controllers\AuthController;` (canónico del scaffolder), insertar el import de `MePermissionsController` justo después.
2. **Fallback**: si el consumer customizó el routes sin AuthController import, buscar el último `use ...;` antes del primer `Route::` y pinear después.
3. **Last resort**: pinear después del `<?php` inicial.

Idempotente: si el consumer ya pineó manualmente el import, el `str_replace` no duplica.

**Workaround consumer pre-bumpear** (RETO pino en fase 19):

```php
// app/Modules/Admin/Http/Routes/api.php
use App\Modules\Admin\Http\Controllers\AuthController;
use App\Modules\Admin\Http\Controllers\MePermissionsController;  // ← agregado manualmente
use Illuminate\Support\Facades\Route;
```

#### 3.14.2 Route `me/permissions` pineada DENTRO del prefix group (HALLAZGO-NEW-FASE19-02, HIGH)

Pre-R-PKG-043, el scaffolder pineaba el route con `file_put_contents` append al final del archivo `Http/Routes/api.php`. Sin el bloque `Route::prefix('api/{scope}/auth')->group(...)` que contiene el resto del auth flow (generado por `auth-user.routes.stub`), la ruta se registraba como **`GET /me/permissions`** (path absoluto en raíz) en vez de **`GET /api/{scope}/auth/me/permissions`**.

**Síntoma runtime**: `php artisan route:list` muestra `GET|HEAD me/permissions` en vez de `GET|HEAD api/admin/auth/me/permissions`. El frontend `@makroz/web` esperaba `/api/admin/auth/me/permissions` (canónico cross-stack) → 404 silent o 401 según middleware.

**Post-R-PKG-043**: el scaffolder ahora usa `preg_replace` con el pattern `Route::get\(\s*'me'\s*,\s*\[AuthController::class,\s*'me'\]` para pinear la línea **DESPUÉS** de `Route::get('me', [AuthController::class, 'me'])` que ya está dentro del bloque `Route::middleware('mk.auth:{scope}')...->group(...)`. Esto garantiza:

- **Path canónico**: `GET /api/{scope}/auth/me/permissions` (vía `Route::prefix` del stub).
- **Middleware canónico**: `mk.auth:{scope}` (vía `Route::middleware` del stub).
- **Consistencia con `/me` y `/logout`**: misma sintaxis que el resto del flow.

**Defense-in-depth fallback**: si el consumer customizó el routes y `Route::get('me', ...)` no se encuentra, se pinea el route con `Route::prefix('api/{scope}/auth')->middleware('mk.auth:{scope}')->group(function () {...})` explícito al final del archivo + warning al scaffolder output.

**Workaround consumer pre-bumpear** (RETO pino en fase 19):

```php
// app/Modules/Admin/Http/Routes/api.php — mover manualmente la route DENTRO del group
Route::middleware('mk.auth:admin')->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::get('me/permissions', [MePermissionsController::class, 'show']);  // ← movido aquí
});
```

#### 3.14.3 Nuevo `.env.example` documentando env vars del paquete (HALLAZGO-NEW-FASE19-03, MEDIUM)

Pre-R-PKG-043, el scaffolder pineaba `config/cors.php` consumiendo `env('FRONTEND_ORIGINS', ...)` (HALLAZGO-NEW-FASE18-07) Y el `mk_director.frontend.*` config leía `env('MK_TENANT_*')`, `env('MK_AUTH_RATE_LIMIT_*')`, `env('MK_CACHE_*')`. PERO **NO había un `.env.example` en el paquete** — los consumers descubrían las env vars leyendo el config PHP (post-boot).

**Post-R-PKG-043**: `packagist/mk-director-laravel/.env.example` con todas las env vars en 9 secciones (Frontend CORS, Auth/Sanctum, Rate limiting, Cache, Multi-tenant, Module loader, List/Pagination, Debug, Cross-cutting). Cada var con default value + descripción + ejemplo dev/staging/prod.

```bash
# Comma-separated, sin espacios alrededor de comas.
FRONTEND_ORIGINS=http://localhost:3000,http://127.0.0.1:3000

# Sanctum SPA flow (cookie-based) requiere true. Bearer-only puede false.
FRONTEND_SUPPORTS_CREDENTIALS=true
```

**Conveniencia operacional**:

```bash
# El consumer puede listar todas las env vars disponibles:
grep -E '^[A-Z_]+=' vendor/makroz/director-laravel/.env.example

# O pinearlas al .env del consumer (cross-check):
diff <(grep -oE "^[A-Z_]+" .env | sort) \
     <(grep -oE "^[A-Z_]+" vendor/makroz/director-laravel/.env.example | sort)
```

**Workaround consumer pre-bumpear**: pinear `FRONTEND_ORIGINS` en `.env` manualmente vía `grep mk-director config/mk_director.php`. Ya documentado out-of-the-box post-bumpear.

---

### 3.15 S8 Fase 7 scaffolder hardening (HALLAZGO-NEW-FASE18-A/B/C — RETO fase 6 clean rebuild feedback)

> **Sprint**: `makromania/260704-1935--fase18-scaffolder-fixes`.
> **Source**: RETO fase 6 clean rebuild feedback (sprint `makromania/2026-07-04-1855--s8-fase6-admin-clean-rebuild`, commit `c2dd3f5`).
> **Acumula al lote RELEASE_AT_END**: Mario retiene tag GA + Packagist publish.
> **R-G-033**: BC break documentado (HALLAZGO-NEW-FASE18-C), autorizado por dogfooding-first (único consumer = RETO, migración en mismo sprint).

#### 3.15.1 HALLAZGO-NEW-FASE18-A — `forgot()` llaves extras en `AuthController.stub` (HIGH, parse error)

Pre-fix, el stub `src/Stubs/auth-user.auth-controller.stub` tenía 5 líneas huérfanas + 1 llave extra entre el early-return del anti-enumeration check (`if (! $user || ...)`) y la generación del token (`$token = bin2hex(random_bytes(32))`). El bloque huérfano era una copia near-duplicada del early-return.

**Síntoma runtime**: `php artisan route:list` (y `php -l` sobre el `AuthController.php` scaffoldeado) fallaba con `ParseError: syntax error, unexpected variable "$token", expecting "function"` en línea ~370. Bloqueante — el consumer no podía bootear el scaffolder out-of-the-box.

**Post-fix**: stub ahora tiene llaves balanceadas en `forgot()`. El early-return aparece una sola vez antes de la generación del token.

**Tests pineados** (regression guards en `tests/Unit/Scaffolders/HallazgoFase18AForgotBracesTest.php`):

- Source-parsing: `forgot()` body contiene exactamente 2 `$this->sendResponse(...)` calls (early-return + success-return). Pre-fix: 3 calls (extra huérfano).
- Source-parsing: balanced braces check (count `{` vs `}` después de strip strings + comments).
- Source-parsing: early-return position antes de `$token = bin2hex(...)`.

**Workaround consumer pre-bumpear** (RETO pino en fase 6, commit `c2dd3f5`):

```php
// app/Modules/Admin/Http/Controllers/AuthController.php — eliminar manualmente líneas ~363-367
        if (! $user || $user->getAuthScope() !== 'admin' || $isActiveCheck) {
            return $this->sendResponse(
                null,
                'Si el email existe, recibirá un enlace para reset.',
            );
        }
//        return $this->sendResponse(         ← ELIMINAR
//            null,                             ← ELIMINAR
//            'Si el email existe, ...',        ← ELIMINAR
//        );                                    ← ELIMINAR
//    }                                         ← ELIMINAR
```

#### 3.15.2 HALLAZGO-NEW-FASE18-B — `me/permissions` regression test guard (HIGH, HTTP 500)

Pre-R-PKG-043 (commit `99084ad`), `MakeAuthUserCommand::generatePermissionsEndpoint()` pineaba el route `Route::get('me/permissions', [MePermissionsController::class, 'show'])` al FINAL del archivo `Http/Routes/api.php` sin bloque `Route::prefix()->group(...)` ni middleware `mk.auth:{scope}`. R-PKG-043 HALLAZGO-NEW-FASE19-02 fix pineá el route DENTRO del bloque middleware existente (vía `preg_replace` sobre `Route::get('me', ...)`).

**Riesgo residual**: el fix depende del regex match sobre la línea canónica `Route::get('me', [AuthController::class, 'me'])`. Si el consumer customiza el routes y elimina/renombra esa línea, el scaffolder cae al fallback (líneas 2485-2492 del scaffolder) que pineá un SEGUNDO grupo con prefix+middleware explícito + warning al scaffolder output.

**Pre-R-PKG-043 fix**, el consumer (RETO) pineaba manualmente la route dentro del grupo (commit `c2dd3f5`).

**Tests pineados** (regression guards en `tests/Unit/Scaffolders/HallazgoFase18BPermissionsRouteTest.php`, 7 tests):

- Source-parsing: presencia de `Route::get('me/permissions', [MePermissionsController::class, 'show'])`.
- Source-parsing: anchor regex `Route::get\(\s*'me'\s*,` en `$meRoutePattern`.
- Source-parsing: `preg_replace` con `$1\n{routeLine}` placement.
- Source-parsing: primary `use` strategy (MePermissionsController + str_replace + AuthController anchor).
- Source-parsing: fallback path (Route::prefix + middleware group explícito).
- Source-parsing: fallback warning al consumer.
- Source-parsing: idempotency check (`str_contains` pre-injection).

#### 3.15.3 HALLAZGO-NEW-FASE18-C — `mk.ability` per-route en CRUD (HIGH, privilege escalation) — **BC BREAK**

Pre-fix, las 21 rutas CRUD scaffoldeadas por `--with-crud` pinean SOLO `mk.auth:{scope}` middleware a nivel de `Route::prefix(...)->middleware(...)->group(...)`. Las abilities per-action (`{scope}.{resource}.{action}`) NO se chequean — solo el RBAC del `AuthController` (`--with-auth-rbac`) cubre `/me`, `/logout`, `/login`, etc. CRUD endpoints son gateados por auth check ONLY.

**Síntoma runtime verificado en RETO** (sprint `makromania/2026-07-04-1855--s8-fase6-admin-clean-rebuild`): editor con abilities reducidas `[admin.admins.viewAny, admin.admins.view, admin.admins.update]` (sin `create`, sin `delete`) pudo ejecutar `POST /api/admins/{id}/roles` y escalar privilegios a `super-admin`. Cualquier user autenticado puede escalar privilegios en CRUD endpoints.

**Post-fix**: cada `Route::xxx` carga `->middleware(['mk.auth:{scope}', 'mk.ability:{scope}.{resource}.{action}'])` PER-ROUTE. Action mapping canónico (Laravel conventions):

| HTTP verb | Action del controller | Ability pineada |
|---|---|---|
| `GET /` | `index` | `{scope}.{resource}.viewAny` |
| `GET /{id}` | `show` | `{scope}.{resource}.view` |
| `POST /` | `store` | `{scope}.{resource}.create` |
| `PUT /{id}` | `update` | `{scope}.{resource}.update` |
| `PATCH /{id}` | `update` | `{scope}.{resource}.update` |
| `DELETE /{id}` | `destroy` | `{scope}.{resource}.delete` |
| `POST /{id}/roles` | `assignRoles` | `{scope}.{resource}.update` |
| `POST /{id}/abilities` | `assignDirectAbilities` | `{scope}.{resource}.update` |
| `PUT /{role}/abilities` (Roles) | `syncAbilities` | `{scope}.roles.update` |

Rutas de **Roles** (prefix `api/roles`): usan `{scope}.roles.{action}`.
Rutas de **Abilities** (prefix `api/{scope}/abilities`): **sólo lectura**, `GET /` con `{scope}.abilities.viewAny` y `GET /{ability}` con `{scope}.abilities.view`.

**BREAKING CHANGE** (R-G-033 autoriza):

- **Consumers con abilities pre-pineadas por-resource** (canónico si usaste `mk:discover-abilities` o pineaste manualmente abilities `{scope}.{resource}.{action}`): NO se rompen. Las rutas ahora chequean abilities que ya existen en DB.
- **Consumers SIN abilities pre-pineadas** (raro — el patrón canónico es `mk:discover-abilities` post-scaffolder): **TODAS las rutas CRUD devuelven HTTP 403** post-bumpear. Fix: `php artisan mk:discover-abilities --force` ANTES de bumpear.

**Workaround consumer pre-bumpear** (RETO pino en fase 6):

```php
// Opción 1: discover abilities ANTES de bumpear
php artisan mk:discover-abilities --force

// Opción 2: si no podés bumpear el paquete todavía, override los routes
// app/Modules/Admin/Http/Routes/api.php — agregar mk.ability per-route manualmente
Route::prefix('api/admins')->group(function () {
    Route::middleware(['mk.auth:admin', 'mk.ability:admin.admins.viewAny'])
        ->get('/',         [AdminController::class, 'index']);
    // ... etc para cada Route::xxx
});
```

**Tests pineados** (regression guards en `tests/Unit/Scaffolders/HallazgoFase18CCrudAbilityPerRouteTest.php`, 8 tests):

- Source-parsing: NO group-level `->middleware('mk.auth:{scope}')->group(...)` (defense-in-depth: ability check per-route, not group).
- Source-parsing: presencia de las 5 actions CRUD canónicas (`viewAny`, `view`, `create`, `update`, `delete`) en el resource group.
- Source-parsing: `assignRoles` + `assignDirectAbilities` requieren `update` ability (escalation guard).
- Source-parsing: roles routes usan `{scope}.roles.{action}` ability.
- Source-parsing: abilities routes usan `{scope}.abilities.{action}` ability.
- Source-parsing: count consistency — N middleware blocks === N verb routes (no routes sin middleware).
- Source-parsing: BC break documentado inline (HALLAZGO-NEW-FASE18-C + BC BREAK + `mk:discover-abilities --force`).

#### Spec

- Sprint: `makromania/260704-1935--fase18-scaffolder-fixes`.
- Tests: 18 nuevos Pest tests (3 + 7 + 8 across HALLAZGO-A/B/C). Total paquete: **536 passing, 0 failing**.

### 3.16 FEEDBACK7 — Scaffolder fixes (B01/B02/B03/W03 — RETO fase 19 feedback)

> **Sprint**: `makromania/260709-1000--feedback7-fixes-batch` (acumula al lote RELEASE_AT_END).
> **R-G-033**: BC-safe (todos additive). Mario retiene tag + publish.
> **Source**: `FEEDBACK7.md` (10 hallazgos: 4 🟠 + 6 🟡).
> **Tests**: 7 nuevos Pest tests en `tests/Unit/Scaffolders/Feedback7FixesTest.php`.

#### 3.16.1 F7-B01 — `--with-crud/--with-auth-rbac` auto-setup Sanctum PAT (silent 500)

**Síntoma pre-fix**: tras scaffoldear el scope Admin con `--with-crud --with-auth-rbac` y correr `migrate`, el primer `POST /api/admin/auth/login` reventaba con 500 silencioso al emitir el Bearer porque **no existía la tabla `personal_access_tokens`**. El scaffolder creaba `admins`, `admin_password_reset_tokens`, roles/abilities, etc., pero NO la tabla de tokens. El output "Siguientes pasos" solo mencionaba `migrate`, abilities y overrides opcionales — nunca Sanctum.

**Workaround pre-fix** (RETO fase 4):
```bash
php artisan vendor:publish --tag=sanctum-migrations
php artisan mk:fix:sanctum-uuids   # parchea a uuidMorphs (los modelos usan HasUuids)
php artisan migrate
```

**Fix**: cuando se pasa `--with-crud` o `--with-auth-rbac` (scopes que SÍ emiten tokens Sanctum), el scaffolder auto-invoca `vendor:publish --tag=sanctum-migrations` + `mk:fix:sanctum-uuids` sin requerir el flag `--setup-sanctum` explícito.

```php
// MakeAuthUserCommand.php handle() — justo después de $setupSanctum resolution
$emitsTokens = $withAuthRbac || $withCrud;
$setupSanctum = $setupSanctum || $emitsTokens;
```

**Output loud** cuando auto-activa (post-fix, RETO feedback 7 §1):
```
🔐 F7-B01: Sanctum PAT table setup automático.
   El scaffolder publicó y parcheó la migration de Sanctum (--setup-sanctum implícito).
   Para que el login funcione, corré `php artisan migrate` antes del primer /login.
```

**BC preservado**: el flag `--setup-sanctum` sigue funcionando como opt-in para scopes sin tokens (sin `--with-crud` ni `--with-auth-rbac`). Default mode: idéntico a v2.0.0.

**Idempotente**: si la migration de Sanctum ya está publicada, solo la parchea. Si ya está parcheada (uuidMorphs), no hace nada.

#### 3.16.2 F7-B02 — `me()` y `login()` pinean `abilities: string[]` flat en el response

**Síntoma pre-fix**: el user object de `admin` (login + `/me`) traía `abilities` como array plano de strings — contrato de `hasAbility` que `useMkAuth()` consume. Pero el de `member` (scope sin `--with-crud`, usa el AuthController scaffoldeado default) traía `roles: []` + `direct_abilities: []` pero **NO** la key `abilities`. Para un login+welcome no molestaba, pero rompía `useMkAuth().hasAbility(...)` en mobile/web si el member la usara.

**Fix**: el AuthController scaffoldeado ahora pinea `abilities: $user->getEffectiveAbilities()` ad-hoc en `me()` y `login()`, replicando lo que el `{Scope}Resource` scaffoldeado (con `--with-crud`) ya hacía. Aplica a TODO scope (con o sin `--with-crud`).

```php
// auth-user.auth-controller.stub — me() post-fix
public function me(Request $request): JsonResponse
{
    $user = $request->user();
    $user->loadMissing(['roles', 'directAbilities']);
    // F7-B02: pinear `abilities` flat top-level en el response
    $payload = $user->toArray();
    $payload['abilities'] = $user->getEffectiveAbilities();
    return $this->sendResponse($payload);
}
```

**Defense-in-depth**: el `{Scope}Resource` scaffoldeado (`--with-crud`) ya pineaba esto (R-PKG-035 HALLAZGO-NEW-FASE15-06, post-v1.8.3-rc0). El fix F7-B02 es la versión "sin Resource scaffoldeado" — el `AuthController` pinea `abilities` ad-hoc para que el shape sea consistente entre ambos tipos de scope.

**Parity cross-stack**: el shape `data.user.abilities: string[]` ahora aparece en TODAS las responses de `/api/{scope}/auth/me` y `/api/{scope}/auth/login`, independiente de si el scope tiene `--with-crud` o no. Frontend puede llamar `useMkAuth().hasAbility('xxx')` sin chequear el tipo de scope.

#### 3.16.3 F7-B03 — warning scaffolder si tabla del scope YA EXISTE

**Síntoma pre-fix**: si la DB `reto` traía `admins`/`members` de una corrida previa, `php artisan migrate` cortaba con `SQLSTATE[42P07] relation "..." already exists`. El scaffolder no avisaba — el dev descubría el problema al primer `migrate`.

**Fix**: nuevo método `checkScopeTableExists()` invocado antes de scaffoldear. Detecta tabla preexistente via `information_schema` (pgsql/mysql/mariadb) o `sqlite_master` (sqlite). Si existe, warning loud con sugerencia según ambiente:

```
⚠️  F7-B03: la tabla `members` YA EXISTE en la DB.
   Si corrés `php artisan migrate` ahora va a fallar con
   `SQLSTATE[42P07] relation "members" already exists`.

   Sugerencia para entornos piloto:
     php artisan migrate:fresh    # DESTRUCTIVO — borra datos
   Para producción, ver § "Migraciones incrementales".
```

**No-fatal**: el scaffolder sigue generando el código. El dev decide si aborta (migrate:fresh) o continúa (migration incremental).

**Si pidió `--migrate` y la tabla existe**: el scaffolder intenta migrar igual (cayendo al `migrate` específico que falla con el error SQLSTATE). Mejor que el silencio anterior.

#### 3.16.4 F7-W03 — `--profile-fields` ahora se exponen en `{Scope}Resource`

**Síntoma pre-fix**: el `--profile-fields="phone"` creaba la columna + validación (`StoreAdminRequest`/`UpdateAdminRequest`) + fillable, pero el `AdminResource::toArray()` scaffoldeado **no incluía `phone`**. Quedaba write-only: se podía crear/editar pero nunca leer de vuelta ni pre-fillear en edición.

**Fix**: el stub `admin-resource.stub` pinea el placeholder `{{profileFieldsResourceEntry}}` que el scaffolder popula reusando `buildProfileFieldsToArray()` (método que ya existía, lo usaba el DTO `AdminData`):

```php
// MakeAuthUserCommand.php generateCrudPack() — en $crudReplacements
'{{profileFieldsResourceEntry}}' => $this->buildProfileFieldsToArray($profileFields),
```

```php
// admin-resource.stub post-fix
public function toArray(Request $request): array
{
    return [
        'id' => $this->id,
        'name' => $this->name,
        'email' => $this->email,
        // ...
        'auth_scope' => $this->auth_scope,
{{statusResourceEntry}}{{profileFieldsResourceEntry}}            // HALLAZGO-NEW-FASE15-06: abilities flat top-level
        'abilities' => $this->getEffectiveAbilities(),
        // ...
    ];
}
```

**BC-safe**: scopes sin `--with-crud` (no tienen Resource scaffoldeado) no se afectan. El fix es solo en el flow CRUD. Si no hay `--profile-fields`, el placeholder queda string vacío (no se renderizan líneas extra).

**Round-trip completo**: `phone`, `full_name`, `address`, `birthdate`, etc. ahora son legibles de vuelta y pre-filleables en edición. Frontend puede usar `form.setField('phone', data.phone)` sin pedir el field extra fuera del Resource.
- Stubs modificados: `src/Stubs/auth-user.auth-controller.stub` (A), `src/Stubs/auth-user/auth-user.routes.with-crud.stub` (C).
- Source: `.makromania/projects/mk-director/operations/s8-f6-admin-clean-rebuild-result.md` § "Consumer-side fixes pineados" + § "Hallazgo adicional".

---

### 3.17 FEEDBACK10 — Service hooks, auth routes, RBAC + `--kind=manager|consumer` (RETO corrida 10)

> **Source**: `FEEDBACK10.md` (F10-B02/B03/B04/B06/B07/B08/B09). Todos additive/BC-safe salvo donde se indica.

#### 3.17.1 F10-B03 — `CRUDSmart::getService()` nunca resolvía el Service scaffoldeado

**Síntoma pre-fix**: `getService()` gateaba en `app()->bound($serviceClass)`, siempre `false` para la clase concreta que el scaffolder pinea en `'service' => {Scope}Service::class` (nunca bindeada en el ServiceProvider). Resultado: `beforeSearch`, `beforeShow`, `beforeCreate`, `afterCreate`, `afterUpdate`, `afterDelete`, `setExtraData`, etc. **no disparaban out-of-the-box** — silenciosamente.

**Fix**: `getService()` ahora también resuelve vía `app()->make($serviceClass)` cuando `class_exists($serviceClass)` — igual que Laravel ya auto-resuelve clases concretas sin bind explícito. No hace falta tocar el ServiceProvider para que los hooks disparen.

```php
// CRUDSmart::getService() post-fix
if (is_string($serviceClass) && (app()->bound($serviceClass) || class_exists($serviceClass))) {
    return app()->make($serviceClass);
}
```

#### 3.17.2 F10-B04 — hooks `afterCreate/afterUpdate/afterDelete` scaffoldeados sin `return` → 500

Una vez que F10-B03 hace que los hooks disparen, los 3 hooks scaffoldeados (`: mixed`, sin `return` en el cuerpo passthrough) explotaban con `TypeError: Return value must be of type mixed, none returned`. Fix: `admin-service.stub` cierra los 3 hooks con `return null;` explícito.

#### 3.17.3 F10-B06 — rutas auth apuntaban a métodos inexistentes

El stub de rutas apuntaba a `AuthController::forgot`/`reset` — la clase real (`BaseAuthController`) expone `forgotPassword()`/`resetPassword()`. Además faltaban las rutas de `logoutAll()` y `changePassword()` (ya implementados en la base, nunca expuestos). Ver §3.8.1 arriba para el detalle de paths/métodos post-fix. `{{updateProfileRoute}}` (pineado a `PATCH me → updateProfile`, solo con `--profile-fields`) ya existía pero no se estaba insertando en ningún stub — corregido.

#### 3.17.4 F10-B07 — `roles` sin columna `description` pero `RoleResource` la expone

La tabla `roles` del paquete solo tiene `id/name/guard/is_fixed/timestamps` — nunca tuvo `description` — pero el `RoleResource` scaffoldeado la exponía y el `store/update` genérico de `CRUDSmart` la aceptaba por mass-assignment, causando `SQLSTATE[42703] column "description" does not exist` en cualquier create/update de rol con ese campo. Fix: `description` retirada del `RoleResource`/requests scaffoldeados. (`Ability` SÍ tiene `description` real — no confundir.)

#### 3.17.5 F10-B08 — `--kind=manager|consumer` (scopes administrados)

Nuevo flag `mk:make:auth-user {Scope} --kind=manager|consumer` (default `manager`, BC byte-for-byte para el path default). Codifica el patrón "scope consumer self-profile-only, administrado por otro scope" que el piloto RETO tuvo que armar a mano.

```bash
php artisan mk:make:auth-user Admin --with-crud
php artisan mk:make:auth-user Member --kind=consumer --managed-by=Admin --with-crud
```

- `--kind=consumer` **requiere** `--managed-by=<Scope>` — aborta con error claro si se omite, ANTES de generar nada. El manager debe scaffoldearse primero (el comando valida que `App\Modules\{Manager}` ya exista).
- Con `--kind=consumer`, `Http/Routes/api.php` propio queda reducido a auth + self-profile (`login`, `refresh`, `logout`, `logout-all`, `me`, `PATCH me`, `password/forgot`, `password/reset`, `password/change` y las cuatro del PIN por email: `password/reset/code/{request,confirm}` públicas y `password/code/{request,confirm}` autenticadas, con el mismo throttle que en un manager) — SIN CRUD propio, SIN `/roles`, SIN `/abilities`. Stub dedicado `auth-user.routes.consumer.stub` (no string-surgery sobre el stub full).
- NO se generan `RoleController`/`AbilityController` propios ni sus Policies (quedarían sin rutas que los gateen).
- `{Scope}Controller`, DTOs, Repository, Service, Factory, Seeder y `{Scope}Policy` SÍ se generan igual — los usa el recurso managed (`--managed-by`) para exponer el CRUD bajo el guard del manager (`/api/{manager}/{scopePlural}`).
- El path `manager` (default, sin `--kind`) es idéntico al comportamiento pre-existente.

Internal: `MakeAuthUserCommand::modulesPath()` (mismo patrón que `MakeModuleCommand::modulesPath()`) como punto único de resolución de `app_path("Modules/...")`, para testear la generación de archivos end-to-end contra un tempdir real.

#### 3.17.6 F10-B09 — `{Scope}Status::default()` retornaba la clase equivocada

El enum `{Scope}Status` scaffoldeado (`--with-status`) tenía `default()` retornando `ScopeStatus::Active` (clase literal, no `self`) → `TypeError` en factories/migrations. Fix: `return self::Active;`.

#### 3.17.7 F10-B02 — `FileStoragePlugin` mal cableado en el controller stub

Ver §5.4 (`plugins`/`plugins_config`) para el detalle completo del fix — el stub ahora emite `plugins` (lista de clases, registrado per-controller por `CRUDSmart::getPluginManager()`) y `plugins_config` (config que el plugin lee vía `getConfigValue('plugins_config.<name>')`) como dos keys separadas.

---

### 3.18 Cambio de contraseña por PIN de email (OTP) + `PATCH me` ampliado (SDD `2026-07-15-profile-edit-password-otp`)

> **Source**: SDD `2026-07-15-profile-edit-password-otp`. Feature aditivo/BC-safe. Habilita cambio de contraseña vía PIN de un solo uso enviado por email (sin exigir `current_password`) y amplía la edición de perfil a `email` + `avatar`.

El flujo clásico `password/change` exige `current_password` como prueba de identidad, con un tope de pedidos **por cuenta** (`rate_limits.password_change`, default `5,10`: cinco cada diez minutos, entren o no; después, el mismo `429` con `Retry-After` de las rutas con `throttle:`). Lo cuenta `BaseAuthController::throttlePasswordChange()`, no un `throttle:` de ruta: rige también en los scopes ya generados, sin tocar sus rutas. Sin él, un token robado alcanzaba para adivinar la contraseña. Este flujo alternativo la reemplaza por un **PIN de 6 dígitos** que el paquete emite y despacha por evento para que el consumer lo mande por email. Es el patrón "olvidé mi contraseña estando logueado" / "confirmá con el código que te enviamos".

#### 3.18.1 Nuevos endpoints

Los tres viven bajo `/api/{scope}/auth/` (`{scope}` = `admin` | `member`) y requieren el guard `mk.auth:{scope}` (el usuario ya está autenticado — el PIN es una segunda prueba, no un login).

| Endpoint | Método base | Body | Éxito | Errores |
|---|---|---|---|---|
| `POST password/code/request` | `BaseAuthController::requestPasswordCode()` | (sin body) | `200` `{expires_at}` + `"Código enviado."` | `429` `ERR_THROTTLED` si está throttleado |
| `POST password/code/confirm` | `confirmPasswordCode()` | `{code, password, password_confirmation}` | `200` `data: true` + `"Contraseña actualizada."` | `410` `ERR_CODE_EXPIRED` · `423` `ERR_CODE_LOCKED` · `422` `ERR_VALIDATION` `"Código inválido."` |
| `PATCH me` (ampliado) | `updateProfile()` | `{name?, phone?, email?, avatar?}` | `200` user model actualizado | `422` validación |

**`POST password/code/request`** — no lleva body; emite un PIN nuevo para el usuario autenticado y despacha `auth.password_change_code.requested`. Throttle de ruta default `3,10` (3 requests / 10 min).

**`POST password/code/confirm`** — validación: `code` `required|string`; `password` `required|string|min:8|max:255|confirmed`. **NO** lleva `current_password` — el PIN es la prueba que lo reemplaza. Mapeo verdict → HTTP (una única fuente, `EmailOtpService::verify()`):

| Verdict | HTTP | Código | Mensaje |
|---|---|---|---|
| `Confirmed` | `200` | — | `"Contraseña actualizada."` (`data: true`) |
| `Expired` | `410` | `ERR_CODE_EXPIRED` | — |
| `Locked` | `423` | `ERR_CODE_LOCKED` | — |
| `Invalid` / `NotFound` | `422` | `ERR_VALIDATION` | `"Código inválido."` (genérico) |

> **Anti-oracle**: `Invalid` y `NotFound` colapsan al MISMO `422` genérico — el endpoint **no distingue** "nunca existió" vs "expirado/consumido con código equivocado". Evita filtrar si un identifier tiene o no un código activo.

En éxito, el confirm corre dentro de `DB::transaction`: `setAuthPassword()` (ver §3.18.4) y, si `config('mk_director.auth.password_change.revoke_other_sessions')` (default `true`), revoca las demás sesiones del usuario y **conserva la propia** (el access de la request y su refresh ligado; ver § 3.23.4). Luego despacha `auth.password_changed`. Throttle de ruta default `5,10`.

**`PATCH me` ampliado** — antes solo validaba `name` + `phone`; ahora es un **superset estricto** BC-safe (cada regla `sometimes`-guardada): `name` (`sometimes`), `phone` (`sometimes|nullable`), `email` (`sometimes|unique` ignorando al propio usuario), `avatar` (`sometimes|file|image|max:4096`, cableado a través de `FileStoragePlugin`). Solo se scaffoldea cuando el scope se genera con `--profile-fields`.

#### 3.18.2 `EmailOtpService` — fuente única del verdict

`Mk\Director\Auth\Services\EmailOtpService`:

| Método | Firma | Qué hace |
|---|---|---|
| `issue` | `issue(string $scope, string $purpose, string $identifier): OtpIssueResult` | Emite un PIN nuevo → `{plainCode, expiresAt}`. Hashea el PIN con `Hash::make`; **el plaintext NUNCA se persiste ni se loguea** (la DB guarda solo `code_hash`, bcrypt). |
| `verify` | `verify($scope, $purpose, $identifier, $code): OtpVerifyResult` | Enum `Confirmed \| Invalid \| Expired \| Locked \| NotFound`. **Fuente única** del verdict — el controller solo mapea a HTTP. |
| `isRequestThrottled` | `isRequestThrottled($scope, $purpose, $identifier): bool` | Guard del lado request, keyeado por `(auth_scope, purpose, identifier)`. Hasta `otp.throttle.max` códigos por `window_seconds` (contados en la caché) y uno por minuto mientras el último sirve; uno gastado o bloqueado no espera. 🔴 Un `false` ya cuenta ese código: se llama una sola vez, justo antes de `issue()`. Sobrevive entre IPs/sesiones para la misma cuenta — **defense-in-depth POR ENCIMA** del throttle de ruta (que es por IP/sesión). |
| `prune` | `prune()` | Housekeeping (limpieza de códigos vencidos/consumidos). |

#### 3.18.3 Store: tabla genérica `verification_codes`

Nueva tabla `verification_codes` (la migration hace no-op si ya existe vía `Schema::hasTable`). Es **genérica y reusable** — la columna `purpose` la hace apta para futuros 2FA / verificación de email, NO es password-change-specific. Columnas relevantes: `purpose`, `attempts`, `consumed_at`, `code_hash` (bcrypt). El servicio garantiza **single-use + expiry + attempt-lock**, también bajo concurrencia: `verify()` reserva el intento con un `UPDATE ... WHERE consumed_at IS NULL AND attempts < max_attempts` antes de comparar el hash, y consume con `WHERE consumed_at IS NULL`, contando filas afectadas. De dos submissions paralelas del código correcto gana una (la otra recibe `NotFound`), y N adivinanzas paralelas no pasan el tope (la que llega tarde recibe `Locked`). Un intento correcto también suma en `attempts`.

#### 3.18.4 `AuthUser::setAuthPassword()` — fix del `BadMethodCallException`

Se agregó al modelo base `Mk\Director\Auth\Models\AuthUser`:

```php
public function setAuthPassword(string $password): void
{
    $this->setAttribute($this->getAuthPasswordName(), $password);
    $this->save();
}
```

Depende del cast `'password' => 'hashed'` (sin doble-hash). Esto **arregla un `BadMethodCallException` preexistente**: `BaseAuthController` ya llamaba `setAuthPassword()` en `changePassword()` y `resetPassword()`, pero el método **no existía** en `AuthUser` → ambos flujos (más el nuevo confirm) rompían. Ahora los tres funcionan.

#### 3.18.5 Dos nuevos tipos de `AuthEvent` (email desacoplado)

El paquete no manda emails: despacha eventos y el consumer cablea un Mailable + listener.

| Evento | Payload | Notas |
|---|---|---|
| `auth.password_change_code.requested` | `{scope, user_id, code, expires_at, ip}` | ⚠️ `code` es el **PIN en PLANO** — el ÚNICO lugar donde existe en cleartext, viaja solo para que el listener del consumer lo mande por email. |
| `auth.password_changed` | `{scope, user_id, ip}` | Confirmación de cambio efectivo. |

> ⚠️ **`code` es una credencial**: un listener **NUNCA** debe loguearlo, persistirlo ni reenviarlo a terceros. Úsalo exclusivamente para renderizar el email y descártalo.

Este flujo además **desbloquea** el previamente-muerto `auth.password_reset.requested` — el consumer solo necesita cablear un listener. Ver §3.8 (`Cómo registrar un listener para AuthEvent`) para el patrón de suscripción.

#### 3.18.6 Config (`config/mk_director.php` → `auth.*`)

Todo env-overridable:

| Clave | Default | Env |
|---|---|---|
| `rate_limits.password_change` | `'5,10'` | `MK_AUTH_RATE_LIMIT_PWD_CHANGE` |
| `rate_limits.password_code_request` | `'3,10'` | `MK_AUTH_RATE_LIMIT_PWD_CODE_REQ` |
| `rate_limits.password_code_confirm` | `'5,10'` | `MK_AUTH_RATE_LIMIT_PWD_CODE_CONFIRM` |
| `otp.length` | `6` (rango `4..6`) | `MK_AUTH_OTP_LENGTH` |
| `otp.ttl_seconds` | `600` (~10 min) | `MK_AUTH_OTP_TTL_SECONDS` |
| `otp.max_attempts` | `5` | `MK_AUTH_OTP_MAX_ATTEMPTS` |
| `otp.throttle.max` (códigos por ventana) | `3` | `MK_AUTH_OTP_THROTTLE_MAX` |
| `otp.throttle.window_seconds` | `600` | `MK_AUTH_OTP_THROTTLE_WINDOW` |
| `password_change.revoke_other_sessions` | `true` | — |

#### 3.18.7 Fix del scaffolder: accessor de avatar emitido desde `--profile-fields`

`MakeAuthUserCommand::detectFileFields()` recibía el mapa plano `key => 'file'` en vez de los meta-arrays de `$profileFieldsRaw`, así que `getAvatarUrlAttribute` **nunca se emitía** salvo que se pasara `--with-crud` (raíz de que los consumers terminaran escribiendo a mano un accessor de avatar). **Ya está fijo**: el accessor se emite con `--profile-fields` solo. `buildUpdateProfileMethod` se amplió al superset estricto de §3.18.1 (cada regla `sometimes`-guardada, BC-safe).

#### 3.18.8 "Olvidé mi contraseña" por PIN (reset OTP, flujo NO autenticado)

> **Source**: mismo motor de §3.18.1–3.18.2 (`EmailOtpService` + tabla genérica `verification_codes`), esta vez con `purpose='password_reset'`. Es la **variante PIN del flujo clásico de token** `password/forgot` + `password/reset` (ver §3.3): ambos coexisten (aditivo/BC). Aplica cuando el usuario **no está logueado** y no recuerda su contraseña.

A diferencia de §3.18 (usuario autenticado, el PIN es una segunda prueba sobre el guard), acá **no hay sesión**: los dos endpoints son **públicos** y se emiten **incondicionalmente** en la sección PUBLIC del stub de rutas auth-user, al lado de `password/forgot`/`password/reset`. Los métodos viven en `BaseAuthController` y los hereda cada wrapper thin scaffoldeado, igual que el resto de los métodos auth.

| Endpoint | Método base | Body | Éxito | Errores |
|---|---|---|---|---|
| `POST password/reset/code/request` | `BaseAuthController::requestPasswordResetCode()` | `{<loginField>}` (ej. `email`) | `200` genérico (ver abajo) | — (nunca 429 por cuenta) |
| `POST password/reset/code/confirm` | `confirmPasswordResetCode()` | `{<loginField>, code, password, password_confirmation}` | `200` `data: true` | `422` `ERR_VALIDATION`, el mismo para todo rechazo |

**`POST password/reset/code/request`** — recibe el `loginField` (típicamente `email`). Emite un PIN nuevo (`EmailOtpService` con `purpose='password_reset'`) y despacha `auth.password_reset_code.requested` con payload `{scope, user_id, code, expires_at, ip}` (`code` = PIN en plano, ver aviso en §3.18.5).

> **Anti-enumeration**: SIEMPRE devuelve un `200` genérico — `"Si el {loginField} existe, recibirá un código para restablecer su contraseña."` — exista o no la cuenta, **y también cuando el throttle a nivel cuenta dispararía** (`isRequestThrottled` NO emite `429` acá: el corte de cuenta es **silencioso**, para no filtrar existencia). El abuso por IP lo corta el `throttle:` de ruta (default `3,10`), que es **por IP** y por eso no revela si la cuenta existe.

**`POST password/reset/code/confirm`** — validación: `code` `required|string`; `password` `required|string|min:8|max:255|confirmed`. Resuelve el usuario por `loginField` y verifica con `EmailOtpService::verify(purpose='password_reset')`:

| Caso | HTTP | Código | Mensaje |
|---|---|---|---|
| Código correcto | `200` | — | `data: true` |
| Código incorrecto, vencido, bloqueado por intentos, ya usado o nunca pedido; cuenta desconocida o inactiva | `422` | `ERR_VALIDATION` (`errors.code`) | `"Código inválido o expirado. Revise el código o solicite uno nuevo."` |

> 🔴 **Ningún rechazo dice si la cuenta existe.** Sólo una cuenta real puede tener un código vencido o bloqueado, así que el `410` y el `423` de §3.18.1 acá no salen (salían hasta 2026-12-16): un front que los esperaba en esta ruta recibe el `422` y alcanza con mostrar su `message`. El flujo autenticado los conserva.
>
> **Tampoco lo dice el reloj.** Estas cuatro rutas públicas (`password/forgot`, `password/reset` y las dos del código) pagan un hash en cada salida, también cuando no hay cuenta, código ni token. Lo que el paquete no puede igualar es el listener que manda el correo: si corre en la misma request, la cuenta real tarda más. 🔴 **Ponelo en cola** (`ShouldQueue`).

En éxito corre dentro de `DB::transaction`: `setAuthPassword()` (ver §3.18.4) y **revoca TODOS los tokens Sanctum** del usuario — un reset lo **desloguea en todos lados** (no hay `currentAccessToken` en el flujo no autenticado). Luego despacha `auth.password_reset.success`. Throttle de ruta default `5,10`.

**Eventos** (email desacoplado, mismo patrón que §3.18.5):

| Evento | Payload | Notas |
|---|---|---|
| `auth.password_reset_code.requested` | `{scope, user_id, code, expires_at, ip}` | ⚠️ `code` es el **PIN en PLANO** — el consumer cablea un Mailable + listener; NUNCA loguear/persistir/reenviar. |
| `auth.password_reset.success` | — | Reset efectivo. |

**Config** (`config/mk_director.php` → `auth.rate_limits`; el bloque `otp.*` es compartido con el flujo autenticado de §3.18.6):

| Clave | Default | Env |
|---|---|---|
| `rate_limits.password_reset_code_request` | `'3,10'` | `MK_AUTH_RATE_LIMIT_PWD_RESET_CODE_REQ` |
| `rate_limits.password_reset_code_confirm` | `'5,10'` | `MK_AUTH_RATE_LIMIT_PWD_RESET_CODE_CONFIRM` |

### 3.19 Piloto NetPizza: `--plural`, throttles con prefijo, `register` y `create-super-admin --scope`

Cuatro defectos que encontró el piloto NetPizza al generar un tercer scope
(operadores de plataforma, tabla `operadores`). Lo que cambia es **lo que se
genera de ahora en más**: un scope ya generado no se toca.

#### 3.19.1 `mk:make:auth-user --plural=<snake_case>`

`Str::plural()` es el inflector inglés: `operador` → `operadors`. El plural
se derivaba en tres lugares del comando, y ahora pasa por un solo helper
(`scopePlural()`), así que tabla, `$table`, provider de `config/auth.php`,
migración, rutas CRUD, rutas managed y abilities dicen lo mismo.

```bash
php artisan mk:make:auth-user Operador --plural=operadores --no-crud --no-rbac
```

- Validación: `^[a-z][a-z0-9_]*$`; otra cosa → error y `FAILURE` sin generar nada.
- Sin el flag, el default es el de siempre (BC).
- `--managed-by=<Manager>`: la FK apunta a la tabla **real** del manager (su
  `$table`), no a `Str::plural()` — un manager generado con `--plural` ya no
  rompe la migración del administrado.
- `mk:discover-abilities`: para un modelo `AuthUser`, el recurso de las
  abilities CRUD es su `$table` (`operador.operadores.*`, lo que chequean la
  Policy y el RolesSeeder). Los modelos que no son `AuthUser` siguen con el
  plural del nombre de clase: un `$table` custom renombraría abilities ya
  sembradas.

#### 3.19.2 Throttles con prefijo `{scope}-{endpoint}` (hallazgo #30)

Todo `throttle:` generado lleva tercer parámetro:

| Endpoint | Prefijo |
|---|---|
| `login` / `password/forgot` / `password/reset` (con RBAC) | `{scope}-login` / `{scope}-forgot` / `{scope}-reset` |
| `password/reset/code/request` / `confirm` | `{scope}-reset-code-req` / `{scope}-reset-code-confirm` |
| `password/code/request` / `confirm` | `{scope}-pwd-code-req` / `{scope}-pwd-code-confirm` |
| `email/resend` (`--verify-email`) | `{scope}-email-resend` |
| `register` (`--with-register`) | `{scope}-register` (clave `rate_limits.register`, default `3,1`) |
| `refresh` | `{scope}-refresh` (clave `rate_limits.refresh`, default `20,1`) |
| `email/verify/{id}/{hash}` (`--verify-email`, firmada) | `{scope}-email-verify` (`6,1`) |

🔴 **Toda ruta pública lleva throttle, con o sin `--no-rbac`.** Antes
login/forgot/reset colgaban del flag de RBAC (un scope `--no-rbac` nacía con el
login sin límite) y `refresh` no lo tenía nunca. Lo fija
`MakeAuthUserThrottlePrefixTest`, que saca la lista de rutas públicas del
archivo GENERADO: una ruta pública nueva sin throttle lo pone en rojo.

⚠️ **Scopes ya generados**: siguen sin prefijo. Agregalo a mano en su
`Http/Routes/api.php` con el mismo formato
(`'throttle:'.config('mk_director.auth.rate_limits.login', '5,1').',admin-login'`).


#### 3.19.3 `register` generado: opt-in con `--with-register` (hallazgo #49)

- 🔴 **Salía SIEMPRE.** La condición era `profile fields || --verify-email`, y
  los profile fields de base (`name`, `email`, `phone`, `status`) nunca están
  vacíos. Sin CRUD la ruta es pública, sin auth y sin throttle: generando
  `Operator --no-crud` en NetPizza, un backoffice de operadores de plataforma
  nacía con un alta abierta a internet. **Ahora sólo con `--with-register`.**
- **Throttle**: la ruta lleva `rate_limits.register` (default `3,1`) con prefijo
  `{scope}-register`. Con CRUD, además `mk.auth:{scope}` +
  `mk.ability:{scope}.{plural}.create`.
- **Daba 500 siempre**: llamaba `{Scope}::create()` sin importar el modelo, y
  PHP lo resolvía en el namespace del controller
  (`Class "App\Modules\Admin\Http\Controllers\Admin" not found`). Ahora usa
  el FQCN del modelo (y de la facade `DB`).
- **`--with-register` + `--multi-tenant` → error y `FAILURE`**, sin generar
  nada. Un alta sin contexto crea el usuario sin tenant, y con el login único
  global deja ocupar el identificador de otro cliente. Anclarlo al tenant de
  quien crea es una decisión del consumer: el alta va por el CRUD, o por un
  `register` escrito a mano.
- **`--verify-email` no requiere `--with-register`**: verify y resend no
  dependen del register (ver §3.10). Con los dos, `register()` despacha la
  verificación.
- El `Docs/api_contract.md` generado dice lo que se generó: nada, "PÚBLICO" o
  "gateado". Antes afirmaba siempre que estaba gateado.
- 🔴 **`--verify-email` generaba un controller que no compilaba**: el docblock
  del stub nombraba el placeholder viejo de los métodos de verificación con
  llaves, el `str_replace` lo expandía a métodos con su propio cierre de
  docblock, y el comentario se cerraba a la mitad (`Parse error … unexpected
  token "public"`). Los métodos viven en `BaseAuthController`; el docblock ya no
  usa la sintaxis de placeholder.

#### 3.19.4 `mk:auth:create-super-admin --scope=<scope>` (hallazgo #47)

```bash
php artisan mk:auth:create-super-admin --scope=operador --email=ops@example.com --name=Ops --password=... --no-roles --no-interaction
```

- **Modelo**: `auth.guards.{scope}.provider` → `auth.providers.{provider}.model`,
  el mismo camino por el que `mk.auth:{scope}` resuelve al usuario. Si el guard
  no está cableado, la convención `App\Modules\{Scope}\Models\{Scope}`.
  Default `--scope=admin` (BC).
- **Login field**: `--{loginField}` se ofrece para el modelo de cada guard de
  `config/auth.php` (antes, sólo el del Admin).
- **Idempotencia**: el "ya existe" va con `withoutGlobalScopes()`. En consola no
  hay tenant, y con `tenant.fail_closed` el scope agrega `where 1 = 0`: el
  usuario existía, el chequeo no lo veía y el insert reventaba contra el unique.
  Se apagan todos los scopes, no sólo el de tenant: el unique es de la tabla, y
  una fila soft-deleted con ese login también choca.
- **Roles**: rol `super-admin` con guard = scope + ability `*`, y el
  `{Scope}RolesSeeder` si existe. `--no-roles` crea sólo el usuario. Sin las
  tablas `roles`/`role_user` también se saltean, con aviso, en vez de reventar
  con el usuario ya creado.

##### El tenant del primer usuario (`--tenant=`)

```bash
php artisan mk:auth:create-super-admin --scope=admin --tenant=<id|slug> \
    --email=root@example.com --name=Root --password=... --no-interaction
```

🔴 **El comando escribía la fila sin tocar la columna de tenant.** En un scope
generado con `--multi-tenant` esa columna sale `nullable`, así que el primer
usuario —el que tiene la ability `*`— quedaba con tenant **nulo** y nadie se
enteraba. Y un usuario sin tenant era exactamente el que `TenantMembershipGate`
dejaba pasar con **cualquier** `X-Tenant-ID` (hoy da 403 salvo que tenga la
ability `tenancy.any`: ver «Cruzar de tenant» más abajo). Del otro lado, en cuanto
el consumidor endurece la columna a `NOT NULL`, el comando muere con un
`SQLSTATE[23502]` crudo que no dice qué falta.

La forma manda: **la columna existe o no existe**.

| Tabla del scope | Qué hace el comando |
|---|---|
| **sin** columna de tenant | Igual que siempre. `--tenant` / `--without-tenant` ahí son un **error**, no una opción que se descarta en silencio. |
| **con** columna de tenant | Exige `--tenant=<id|slug>` o `--without-tenant`. Sin ninguno de los dos se niega, nombra las dos opciones y **no escribe nada**. |

- **Qué columna**: `HasTenantMembership::getTenantColumn()` del modelo del
  scope — default `client_id`, el mismo que emite `mk:make:auth-user
  --multi-tenant`. Un consumidor que la llame distinto (NetPizza: `tenant_id`)
  la sobreescribe en el modelo y el comando lo sigue. Después se confirma contra
  el esquema con `Schema::hasColumn()`: **manda la base, no el modelo**.
- **Validación**: el valor de `--tenant` se busca en `mk_director.tenant.model`,
  por clave primaria primero y por `slug` después — el mismo camino que
  `TenantResolver::resolveSlugToId()`, y con `withoutGlobalScopes()` porque en
  consola no hay contexto de tenant (misma razón que la idempotencia). Sin
  `tenant.model` cableado no hay contra qué validar: se usa el valor tal cual,
  **avisando** que no se pudo verificar.
- **`--without-tenant`**: opt-in explícito al usuario sin tenant, y **sólo si la
  columna admite null**. Con `NOT NULL` se niega apuntando a `--tenant`, en vez
  de dejar que la base tire el `23502`. Ese usuario no opera en ningún tenant
  hasta que se le dé `tenancy.any` (ver «Cruzar de tenant»): el
  `TenantMembershipGate` le da 403 con cualquier `X-Tenant-ID`.
- **Idempotencia**: segunda corrida con el MISMO tenant → "No se creó nada",
  como siempre. Con OTRO tenant → se **niega**. El login es único global, así
  que "el mismo email en otro tenant" no es un usuario nuevo: es el mismo
  usuario cambiando de dueño, y eso no es idempotencia. Si el cambio es
  intencional, va por el CRUD del scope.
- La fila se escribe con `forceFill()`: el `$fillable` del modelo puede no
  declarar la columna de tenant, y el mass assignment la descartaría **sin
  error** — el mismo defecto, por otra puerta.

⚠️ **BC**: un script de CI o de seed que llamaba al comando sobre un scope con
columna de tenant falla hasta que agregue `--tenant=`. Es el punto: antes pasaba
creando un usuario sin tenant. Y los usuarios ya creados así no se tocan —
revisalos con `select id, <loginField> from <tabla> where <columna> is null`.

##### Cruzar de tenant (`belongsToTenant()` y `tenancy.any`)

`TenantMembershipGate` (en `mk.auth`) deja a un usuario con `getTenantId()`
actuar en el tenant T del request sólo si:

1. T es su propio tenant;
2. `belongsToTenant(T)` dice que sí: por defecto compara con su propio tenant;
   un proyecto con usuarios en varios tenants lo sobreescribe en el modelo para
   leer su tabla de membresías;
3. tiene la ability `mk_director.tenant.cross_tenant_ability` (default
   `tenancy.any`, env `MK_TENANT_CROSS_TENANT_ABILITY`) **por nombre exacto**,
   por rol o grant directo.

Si no, 403 `ERR_TENANT_MISMATCH`, también para un usuario **sin** tenant (antes
pasaba con cualquier header). Con un `mk_director.tenant.model` de clave numérica
(`$keyType` `int`, el default de Eloquent), un header que no son dígitos no es
tenant de nadie: 403 antes de preguntar a `belongsToTenant()` o a la ability
(antes, quien tenía `tenancy.any` pasaba y PostgreSQL rechazaba la consulta: 500). `*` y `tenancy.*` **no** cuentan: con roles por
tenant, el dueño de un tenant tiene `super-admin` con `*` dentro de SU tenant, y
con `canMk()` cada dueño navegaría todos. Tampoco cuentan las abilities del token.
Así que un super-admin de la plataforma cruza tenants sólo si se le da:

```bash
php artisan mk:auth:grant admin root@example.com --abilities=tenancy.any
```

o con `$user->giveAbilityTo('tenancy.any')`, o agregándola a un rol de la
plataforma (`tenant_id` null).

**Quién la otorga.** Por HTTP, `AccessGrantGuard` sólo deja darla, quitarla,
asignar o quitar un rol que la tiene, meterla o sacarla de un rol, y crearla,
renombrar a ella o borrarla, a quien la tiene **por nombre exacto** (`*` no
alcanza: si no, el dueño de un tenant se la daría a los suyos) → si no, 403
`ERR_ACCESS_NOT_HELD`. Y nunca con un tenant en el contexto, ni quien la tiene
→ 403 `ERR_PLATFORM_ABILITY`. La consola (`mk:auth:grant`, seeders) no tiene
actor y la otorga: es el camino del operador para darla la primera vez.
`mk:prune-abilities` no la poda, ni con `--incluir-otorgadas`.

`MkMultiTenantPlugin` sigue la misma regla
(`TenantMembershipGate::allows()`): usa el tenant del header sólo si el usuario
puede actuar ahí; si no, el suyo, y sin tenant propio nada (401 en `strict_mode`).
Un usuario **sin** `HasTenantMembership` sigue con LAR-05
(`ERR_TENANT_MEMBERSHIP_REQUIRED` en strict, salvo la allowlist).


#### 3.19.5 Modelo, migración y rutas generadas

- `$casts` tenía **dos** claves `status` (`'integer'` del profile field de base y
  el enum `{Scope}Status`). PHP se queda con la última sin avisar: el enum
  ganaba, y el `'integer'` quedaba como código muerto que se lee como cierto.
  Ahora sólo el enum; con `--no-status`, ninguna.
- Sangrías: las columnas de profile fields de la migración (`phone`) salían a 20
  espacios, y la ruta `password/forgot` a columna 0 cuando había register.

#### 3.19.6 CHECK de `status` en la migración generada

Con `--status` (el default) la migración agrega, después del `Schema::create`
de la tabla del scope:

```php
if (in_array(\Illuminate\Support\Facades\DB::getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
    \Illuminate\Support\Facades\DB::statement('ALTER TABLE operators ADD CONSTRAINT operators_status_check CHECK (status IN (1, 2, 3, 4))');
}
```

- **Por qué**: sin él la base acepta `status = 99`, y al leer la fila el cast al
  enum `{Scope}Status` tira `ValueError`: la fila queda incargable y el login de
  ese usuario da 500, lejos de donde se escribió el dato malo.
- **Valores**: los casos que pinea el enum generado (`$statusStates` resueltos
  contra `ScopeStatus`), escritos literales — una migración es un artefacto
  congelado, igual que el `default(1)`.
- **sqlite se saltea**: no admite `ALTER TABLE … ADD CONSTRAINT` sobre una tabla
  existente. Los tests de un consumer en sqlite no ven el CHECK.
- **`down()`** no cambia: `dropIfExists` se lleva la tabla con su constraint.
- **Scopes ya generados no lo tienen.** Para agregarlo, una migración nueva con
  el mismo `DB::statement` (y un `down()` con `DROP CONSTRAINT`).
- Verificado a mano contra PostgreSQL 18 y MariaDB 11.4: `status = 4` entra,
  `status = 99` lo rechaza el constraint.


#### 3.19.7 Comentarios del código generado (hallazgo #44)

El barrido de docblocks huérfanos del piloto NetPizza falló sobre el modelo de un
scope recién generado. Lo que cambió en todo lo que emite `mk:make:auth-user`:

- **Sin docblocks huérfanos.** Los `@property` de los profile fields van al
  docblock de la CLASE (antes: un bloque propio dentro de la clase, que ninguna
  herramienta lee y que sin profile fields quedaba suelto). El docblock de los
  accessors `*_url` sólo sale junto con los accessors. `@property` omite `name`
  (lo declara `AuthUser`) y `status` (lo tipa su cast al enum).
- **Sin historia del paquete.** Los stubs y los fragmentos que arma el comando
  describen qué hace el código y por qué, sin ids de tickets, fechas, nombres de
  consumers ni «pre-fix/post-fix»: eso vive en este CHANGELOG. Cambió el texto de
  37 de los 38 stubs `auth-user*` y de los fragmentos del modelo, `register()`,
  `updateProfile()`, rutas de verificación y `api_contract.md`.
- **Sin comentarios que dependan de los flags.** El de `$casts` afirmaba «queda
  solo `password`» con `status` adentro; ahora no enumera contenidos que la
  plantilla cambia.

Regla para quien toque un stub: el comentario es para el dev del consumer que lee
SU módulo. Lo mide `MakeAuthUserGeneratedCodeHygieneTest`, que genera siete
combinaciones de flags y falla ante un docblock huérfano (mismo criterio que el
barrido de NetPizza, con autoprueba), un id interno (`R-PKG-*`, `FEEDBACK*`,
`BUG-NEW-*`, `F10-B*`, `HALLAZGO*`, `ADR-*`, fechas, nombres de consumers) o un
archivo PHP que no pasa `php -l`.

⚠️ Los módulos ya generados conservan sus comentarios viejos: el cambio es sólo de
texto y no afecta el runtime.


#### 3.19.8 Búsqueda del CRUD generado y placeholders sincronizados

- **La búsqueda sólo mira columnas que la tabla tiene.** El `paginate()` del
  Repository generado buscaba en `full_name` y `ci` fijos y filtraba por
  `is_active`: en un scope por default (name, email, phone, status) la primera
  búsqueda era un 500 de SQL en Postgres/MySQL. Y el `searchable` del controller
  —el que usa el listado, vía `ListManager`— estaba fijo en `['name', 'email']`,
  así que con `--login-field=ci` no se buscaba por CI. Ahora los dos salen de las
  columnas reales: `name`, el campo de login y los profile fields `string`/`text`.
  Quedan afuera los de archivo, los numéricos/fechas y `status` (es un enum: se
  filtra con `filter[status]`, no se busca por texto). El filtro `is_active` del
  Repository y de `{Scope}FilterData` se sacó.
  ⚠️ sqlite no ve este bug: toma `"columna_inexistente"` como un string literal.
  `MakeAuthUserSearchableColumnsTest` corre la migración generada, busca, y además
  exige que toda columna citada en el SQL exista.
- **`AssignAccessRequest` no se generaba.** El controller generado lo importa para
  `POST /api/{plural}/{id}/access`, el stub existía, y el comando nunca lo
  emitía: el endpoint moría con «Class not found». Ahora se genera.
- **Placeholders.** Se borraron los reemplazos que el comando seguía armando sin
  que ningún stub los usara (`rbacImports`, `rbacConstructor`,
  `rbacAbilityCheck*`, `rbacAudit*`, `rbacAuthorizeAbilityMethod`,
  `verifyEmailMethods`, `registerVerifyEmailDispatch`, `loginResponseArray`,
  `profileFieldsList`, `emailVerifiedAtColumn`, `migrationDate`) y sus builders.
  `MakeAuthUserPlaceholderSyncTest` deriva los dos conjuntos —strings
  `'{{x}}'` del comando y `{{x}}` de los stubs que el comando nombra— y falla ante
  un reemplazo muerto, un placeholder sin reemplazo o un stub que el comando
  nunca genera. `MakeAuthUserGeneratedCodeHygieneTest` además falla si un archivo
  generado importa una clase del propio módulo que no se generó.


### 3.20 Verificación en dos pasos por TOTP (`--two-factor[=optional|required]`)

> Segundo factor por app de autenticación (Google Authenticator, Authy,
> 1Password, Aegis…), **opt-in por scope** y **apagado por defecto**. Un scope
> ya generado no cambia en nada hasta que su controller declare otra política.
> Nace del piloto NetPizza: su consola de plataforma (scope `operator`) la
> exige, y lo que necesita cualquier backoffice va en el paquete.

#### 3.20.1 La política es del SCOPE, no de un mapa de config

`Mk\Director\Auth\Enums\TwoFactorPolicy` tiene tres casos (enteros desde 1, como
el resto de los enums del paquete) y se declara sobreescribiendo **un método del
controller del scope**, igual que `loginField()`:

```php
use Mk\Director\Auth\Enums\TwoFactorPolicy;

protected function twoFactorPolicy(): TwoFactorPolicy
{
    return TwoFactorPolicy::Required;
}
```

Un mapa global (`mk_director.auth.two_factor.scopes.operator`) obligaría al
paquete a conocer los nombres de los scopes del consumer y dejaría el
comportamiento del login en un archivo que ningún test del scope lee.

La decisión del login son dos preguntas, y **nunca son las dos «sí»**:

| política | ¿usuario enrolado? | qué devuelve `POST auth/login` |
|---|---|---|
| `off` (default) | no importa | **los dos tokens de siempre** |
| `optional` | no | los dos tokens de siempre |
| `optional` | sí | un **desafío**, sin ningún token |
| `required` | no | una credencial de **enrolamiento**, sin ningún token |
| `required` | sí | un **desafío**, sin ningún token |

🔴 **`off` no mira si el usuario está enrolado.** Un scope que no pidió segundo
factor loguea exactamente como antes aunque su tabla tenga las cuatro columnas
cargadas y confirmadas — pasa cuando se apaga la política sin borrar los datos.

«Enrolado» significa las dos cosas juntas: hay secreto **y** hay
`two_factor_confirmed_at`. Un secreto sin confirmar es un enrolamiento que el
usuario abandonó a mitad de camino; si eso trabara el login, quedaría afuera de
su propia cuenta.

#### 3.20.2 El desafío NO es un token

Las dos credenciales que emite el login —el desafío y la de enrolamiento— viven
en la tabla genérica `verification_codes` (§ 3.18.3) con `purpose` `login_2fa` y
`login_2fa_setup`, su vencimiento y su tope de intentos. **No son tokens
Sanctum**: no llevan `auth_scope:{scope}`, así que `mk.auth` no las mira, y no
llevan la ability `refresh`, así que `/auth/refresh` tampoco. Cualquier token con
`auth_scope:{scope}` ES una sesión completa (§ 3.8.2) — por eso el segundo paso
no podía resolverse emitiendo «un token limitado».

Viajan como `{id del usuario}.{secreto}`: el cliente no está autenticado, así que
sin el identificador no hay forma de saber de qué fila se habla. El id es el
mismo que devuelve el login exitoso en su sobre.

```jsonc
// POST /api/operator/auth/login  → 200, y NINGÚN token
{
  "success": true,
  "message": "Ingrese el código de su app de autenticación.",
  "data": { "two_factor": "challenge", "challenge": "9f2c…:a1b2…", "expires_in": 300 },
  "__extraData": { "code": "TWO_FACTOR_REQUIRED" }
}
```

🔴 **El desafío sobrevive a un código equivocado, pero cada intento se cuenta.**
Si se consumiera en el primer error, un dígito mal tipeado mandaría a loguearse
de nuevo — y el tope de intentos no limitaría nada, porque cada intento
arrancaría con un desafío nuevo. Al llegar al tope (`max_attempts`, 5) el desafío
queda bloqueado con `423` y hay que volver a empezar.

🔴 **Y deja de valer si la contraseña cambia.** Lo que se guarda no es el secreto
sino su HMAC con el hash de la contraseña vigente: un desafío o un enrolamiento
ganado con la clave vieja no se completa después de un reset (`422`, el mismo
mensaje que uno inventado).

#### 3.20.3 Los seis endpoints

Públicos (llevan la credencial del login; cada uno con su prefijo de throttle):

| Endpoint | Body | Éxito |
|---|---|---|
| `POST two-factor/challenge` | `{challenge, code}` o `{challenge, recovery_code}` | **Exactamente** el sobre del login: `access_token`, `refresh_token`, `token_type`, `expires_in`, `{scope}` |
| `POST two-factor/setup/confirm` | `{setup, code}` | El sobre del login **+ `recovery_codes`** |

Autenticados, bajo `mk.auth:{scope}`:

| Endpoint | Body | Éxito |
|---|---|---|
| `POST two-factor/enable` | `{current_password}` si la política es `optional` | `{secret, otpauth_uri}` |
| `POST two-factor/confirm` | `{code}` | `{recovery_codes}` |
| `POST two-factor/recovery-codes` | `{code}` | `{recovery_codes}` (tanda nueva) |
| `POST two-factor/disable` | `{current_password, code}` | `true` · **403** si la política es `required` |

`recovery_codes` es siempre un `string[]` de ocho: la deduplicación no puede
usar el código como clave de un array porque PHP convierte a entero toda clave
que sea un string numérico, y un código de 10 caracteres hexa sale todo en
dígitos ~1 vez de cada 100 (lo encontró un rojo intermitente del test).

Y `GET auth/me` suma dos claves: `two_factor_enabled` (bool) y
`two_factor_confirmed_at` (ISO-8601 o `null`). **El secreto y los códigos de
recuperación nunca salen** por ningún endpoint: las cuatro columnas están en
`$hidden` del modelo base.

**Enrolar, confirmar y apagar cierran las OTRAS sesiones del usuario** (la que
hizo el cambio sigue viva). Si alguien más estaba adentro con esa cuenta, prender
el segundo factor no puede dejarlo adentro.

La contraseña actual se pide para `enable` **sólo con `optional`**: ahí el usuario
ya tiene sesión, y sin esa prueba un token robado enrolaría el dispositivo del
atacante. Con `required` el enrolamiento sale del login mismo, sin sesión, y la
prueba de identidad fue la contraseña que el usuario acaba de tipear.

#### 3.20.4 Códigos de error

| Código | HTTP | Cuándo |
|---|---|---|
| `TWO_FACTOR_REQUIRED` | 200 | El login pide el segundo factor. **No es un error**: viaja en `__extraData.code` de un 200 para que el front ramifique por donde ya ramifica |
| `TWO_FACTOR_SETUP_REQUIRED` | 200 | El login exige enrolarse primero |
| `ERR_VALIDATION` | 422 | Código equivocado, desafío inventado, vencido o ya usado, usuario inexistente o bloqueado — **todo colapsa al mismo mensaje** (anti-oracle, igual que § 3.18) |
| `ERR_CODE_EXPIRED` | 410 | El desafío venció. Volver a loguearse |
| `ERR_CODE_LOCKED` | 423 | Se agotaron los intentos del desafío. Volver a loguearse |
| `ERR_2FA_ALREADY_ENABLED` | 422 | `enable`/`confirm` con el segundo factor ya activo |
| `ERR_2FA_NOT_ENABLED` | 422 | `confirm` sin enrolamiento en curso, o `recovery-codes`/`disable` sin segundo factor activo |
| `ERR_2FA_REQUIRED_BY_SCOPE` | 403 | `disable` con la política `required` |
| `ERR_2FA_DISABLED_BY_SCOPE` | 403 | `enable` con la política `off`. Prender algo que el login va a ignorar es peor que no poder prenderlo: el usuario cree que su cuenta está protegida |

#### 3.20.5 La aritmética: `TotpService`, sin dependencias nuevas

`Mk\Director\Auth\Services\TotpService` implementa RFC 6238 con `hash_hmac` y
`pack()`, que vienen con PHP: HMAC-SHA1, 6 dígitos, paso de 30 s, ventana de ±1
paso, secreto de 20 bytes en base32. Se verifica contra los **vectores del
apéndice B de la RFC** (`TotpServiceTest`) y no contra sí mismo: un test que
genera el código y después lo valida pasa en verde con el contador armado mal,
porque las dos mitades se equivocan igual.

Los parámetros son **constantes, no configuración**: son los que generan todas
las apps por defecto, y un valor distinto no se ve como una opción mal puesta,
se ve como «el código no es válido».

🔴 **Anti-replay.** El servicio no guarda estado: `verify()` recibe el último
paso aceptado (`two_factor_last_step`) y rechaza cualquier paso **menor o igual**.
Sin eso, un código interceptado sirve los segundos que le quedan de vida —hasta
90 con la ventana—, que es justo lo que necesita quien lo leyó de un log o de un
hombro. El sellado del paso va en la misma función que valida el código, no del
lado del caller: un endpoint nuevo que se olvidara dejaría el mismo código
sirviendo toda su ventana. Y decide con la fila del usuario **bloqueada**
(`withLockedUser()`), no con lo que el request leyó al entrar: dos POST simultáneos
veían los dos el código sin gastar. Los de recuperación, igual.

**Un reset en el medio.** `withLockedUser()` no corre el paso si, desde que llegó el pedido, cambió la contraseña o se cerró su
sesión. Así, una sesión que un reset cerró no empieza un enrolamiento (`401`), ni regenera los códigos de recuperación, ni
apaga el segundo factor (el mismo `422` que un código equivocado).

**Códigos de recuperación**: ocho, de 10 caracteres hexa (40 bits), guardados con
SHA-256 y **no** con bcrypt. No son contraseñas elegidas por una persona: no hay
diccionario contra el que un hash lento proteja, y con bcrypt cada intento
costaría hasta ocho comparaciones lentas (hay que probar contra toda la lista) en
un endpoint público. Lo que corta la fuerza bruta acá es el tope de intentos.
Cada código se gasta una vez y sale de la lista **antes** de emitir la sesión.

#### 3.20.6 Las cuatro columnas — y por qué los casts van en el modelo del scope

| Columna | Tipo | Cast |
|---|---|---|
| `two_factor_secret` | `text` nullable | `encrypted` |
| `two_factor_recovery_codes` | `text` nullable | `array` (lista de hashes) |
| `two_factor_confirmed_at` | `timestamp` nullable | `datetime` |
| `two_factor_last_step` | `unsignedBigInteger` nullable | `integer` |

🔴 **Los casts tienen que estar en el modelo GENERADO, no sólo en `AuthUser`.**
El modelo del scope sobreescribe `$casts` **entero**: lo que no esté ahí no se
castea. Sin `encrypted` el secreto queda en claro en la base; sin `array` los
códigos de recuperación salen como el string JSON y ninguno matchea. Es la misma
trampa que ya mordió con `status`.

Las cuatro están en `$hidden` del modelo base, incluidas `two_factor_last_step` y
`two_factor_confirmed_at`, que no son credenciales: `toArray()` sale en el `data`
de `/me` y de cada CRUD de usuarios, y ahí no significan nada — `/me` expone
`two_factor_enabled` y `two_factor_confirmed_at` explícitamente, con el nombre
que consume el front. Ocultar una columna que no existe es un no-op.

#### 3.20.7 Receta para un scope YA generado (el `operator` de NetPizza)

El paquete **no reescribe código emitido**. Para sumarle el segundo factor a un
scope que ya existe, cuatro pasos:

**1. La migración** (el paquete no puede emitirla: no conoce la tabla del scope):

```php
// database/migrations/2026_09_15_000001_add_two_factor_to_operators_table.php
Schema::table('operators', function (Blueprint $table): void {
    $table->text('two_factor_secret')->nullable();
    $table->text('two_factor_recovery_codes')->nullable();
    $table->timestamp('two_factor_confirmed_at')->nullable();
    $table->unsignedBigInteger('two_factor_last_step')->nullable();
});
```

**2. Los casts, en el modelo del scope** (`app/Modules/Operator/Models/Operator.php`):

```php
protected $casts = [
    // …lo que ya tenía…
    'two_factor_secret' => 'encrypted',
    'two_factor_recovery_codes' => 'array',
    'two_factor_confirmed_at' => 'datetime',
    'two_factor_last_step' => 'integer',
];
```

**3. La política, en el `AuthController` del scope** (§ 3.20.1).

**4. Las seis rutas**, en `Http/Routes/api.php`. Las dos públicas van fuera del
grupo `mk.auth`, con su throttle de prefijo propio; las cuatro autenticadas van
adentro:

```php
Route::post('two-factor/challenge', [AuthController::class, 'confirmTwoFactorChallenge'])
    ->middleware('throttle:'.config('mk_director.auth.rate_limits.two_factor_challenge', '10,10').',operator-2fa-challenge');
Route::post('two-factor/setup/confirm', [AuthController::class, 'confirmTwoFactorSetup'])
    ->middleware('throttle:'.config('mk_director.auth.rate_limits.two_factor_setup', '10,10').',operator-2fa-setup');

// dentro de Route::middleware('mk.auth:operator')->group(...):
Route::post('two-factor/enable', [AuthController::class, 'enableTwoFactor'])
    ->middleware('throttle:'.config('mk_director.auth.rate_limits.two_factor_manage', '10,10').',operator-2fa-enable');
Route::post('two-factor/confirm', [AuthController::class, 'confirmTwoFactor'])
    ->middleware('throttle:'.config('mk_director.auth.rate_limits.two_factor_manage', '10,10').',operator-2fa-confirm');
Route::post('two-factor/recovery-codes', [AuthController::class, 'regenerateTwoFactorRecoveryCodes'])
    ->middleware('throttle:'.config('mk_director.auth.rate_limits.two_factor_manage', '10,10').',operator-2fa-codes');
Route::post('two-factor/disable', [AuthController::class, 'disableTwoFactor'])
    ->middleware('throttle:'.config('mk_director.auth.rate_limits.two_factor_manage', '10,10').',operator-2fa-disable');
```

⚠️ **Emitir la política sin las rutas deja el scope inaccesible**: el login
devuelve un desafío y no hay dónde contestarlo. Con `required` la cuenta queda
afuera del todo. Los cuatro pasos van juntos.

🔴 **Cada ruta pública lleva su propio prefijo de throttle.**
`ThrottleRequests` arma la clave como `$prefix.sha1(dominio|ip)` — la ruta no
entra. Sin prefijo, quemar el desafío le come los intentos al login (§ 3.19.2).

#### 3.20.8 Dispositivo perdido: `mk:auth:two-factor-reset`

Con `required`, un usuario que perdió el teléfono **y** se quedó sin códigos de
recuperación no tiene salida por la API: el login le devuelve un desafío que no
puede contestar, y `disable` responde 403. La salida es un comando:

```bash
php artisan mk:auth:two-factor-reset operator ops@netpizza.test
# --force          → no preguntar (scripts, CI)
# --keep-sessions  → no cerrar las sesiones vivas del usuario
```

Limpia las cuatro columnas y **cierra todas las sesiones** del usuario: sacarle
el enrolamiento y dejarle el token vivo no le saca nada — quien tenga el
dispositivo perdido sigue adentro hasta que expire el access, y su refresh,
siete días. Es idempotente y despacha `auth.two_factor.reset`.

#### 3.20.9 Eventos

Cinco, con el patrón de § 3.8 (`AuthEvent`): `auth.two_factor.enabled`,
`auth.two_factor.disabled`, `auth.two_factor.challenge_failed`
(`via`: `totp` | `recovery_code` | `setup`), `auth.two_factor.recovery_code_used`
(con `remaining`) y `auth.two_factor.reset`. Existen para que el consumer avise:
un `recovery_code_used` con `remaining` bajo es el momento de mandar un email, y
un `challenge_failed` repetido es lo que alimenta una alerta.

⚠️ **Ninguno lleva el secreto ni los códigos de recuperación.** Los códigos en
claro viajan UNA vez, en el body del response del enrolamiento.

#### 3.20.10 Config (`mk_director.auth.*`) — sólo lo global

| Clave | Default | Env |
|---|---|---|
| `two_factor.issuer` | `config('app.name')` | `MK_AUTH_2FA_ISSUER` |
| `two_factor.challenge_ttl_seconds` | `300` | `MK_AUTH_2FA_CHALLENGE_TTL_SECONDS` |
| `two_factor.setup_ttl_seconds` | `900` | `MK_AUTH_2FA_SETUP_TTL_SECONDS` |
| `two_factor.max_attempts` | `5` | `MK_AUTH_2FA_MAX_ATTEMPTS` |
| `rate_limits.two_factor_challenge` | `'10,10'` | `MK_AUTH_RATE_LIMIT_2FA_CHALLENGE` |
| `rate_limits.two_factor_setup` | `'10,10'` | `MK_AUTH_RATE_LIMIT_2FA_SETUP` |
| `rate_limits.two_factor_manage` | `'10,10'` | `MK_AUTH_RATE_LIMIT_2FA_MANAGE` |

La **política no está acá** (§ 3.20.1), y los parámetros del algoritmo tampoco
(§ 3.20.5).

#### 3.20.11 Qué se mide, y cómo

- `tests/Unit/Auth/TotpServiceTest.php` — los vectores de la RFC, la ventana, el
  replay, base32 y los códigos de recuperación.
- `tests/Unit/Auth/TwoFactorPolicyTest.php` — las seis casillas de la tabla de
  decisión, y que desafío y enrolamiento nunca son los dos a la vez.
- `tests/Feature/Auth/TwoFactorLoginChainTest.php` — la cadena HTTP real: que el
  login no emite tokens, que el desafío no sirve de Bearer ni refresca, el tope
  de intentos, el replay, el uso único, los códigos de recuperación, `required`,
  el 403 de `disable`, `/me` y la compatibilidad de un scope en `off`.
- `tests/Feature/Auth/TwoFactorResetCommandTest.php` — el comando, su
  idempotencia y el cierre de sesiones.
- `tests/Feature/MakeAuthUserTwoFactorTest.php` — lo que emite el scaffolder, y
  que **sin el flag no queda una sola huella** del segundo factor.

---

### 3.21 `mk:auth:grant` — el primer usuario de un scope, y el huevo y la gallina

`mk:auth:create-super-admin` es idempotente: sobre un login ya tomado avisa «no
se creó nada» y sale en verde **sin tocar roles ni abilities**. Es lo correcto
—re-correr un alta no debería reescribir permisos— pero dejaba sin salida al
usuario creado con `--no-roles`: sin capacidades, y sin forma de dárselas salvo
`tinker`. Es justo el caso del primer usuario de un scope nuevo, que todavía no
tiene pantalla de roles donde apretar el botón, y que es el único que podría
usarla.

```bash
php artisan mk:auth:grant operator mario@ejemplo.com --abilities='*'
php artisan mk:auth:grant mesero 7654321 --roles=viewer
php artisan mk:auth:grant admin ana@ejemplo.com --roles=admin --abilities=admin.reports.view
```

`{scope} {login}` posicionales, como `two-factor-reset`. Busca al usuario **sin
global scopes** (en consola no hay tenant, y con `tenant.fail_closed` el scope
agrega `where 1 = 0`: el usuario existe y la consulta no lo ve). Los roles los
crea `assignRole()` con el guard del **usuario**, no con el del argumento. Es
**acumulativo**: no le saca nada — para quitar se pasa por la pantalla de roles,
donde queda registrado quién lo hizo.

⚠️ No pasa por `AccessGrantGuard`: acá no hay actor, hay una terminal con acceso
al servidor y a la base que ya podría escribir la fila a mano.

### 3.22 Login con Google y Apple por ID token (`socialLogin`)

> Un scope acepta «Iniciar sesión con Google» y «con Apple» **sin flujo OAuth en
> el backend**: el front consigue el **ID token** con Google Identity Services o
> Sign in with Apple (JS o SDK nativo) y lo manda a un endpoint del scope. El
> paquete verifica el token, resuelve a quién pertenece y emite **la misma
> sesión que el login con contraseña**. **Opt-in por ruta**: un scope que no la
> agrega no expone nada nuevo. Nace de Mozzo (cuentas de comensal), y sirve
> igual para cualquier scope de cualquier consumer.

#### 3.22.1 Prenderlo en un scope: una ruta

`BaseAuthController::socialLogin(Request $request, string $provider)` ya está en
el controller de todo scope. Ninguna ruta generada apunta a él: se agrega a mano
en las rutas **públicas** del scope, con su throttle con prefijo propio (§ 3.19.2):

```php
Route::post('social/{provider}', [AuthController::class, 'socialLogin'])
    ->whereIn('provider', ['google', 'apple'])
    ->middleware('throttle:'.config('mk_director.auth.rate_limits.social', '10,1').',customer-social');
```

Body: `{id_token, nonce?}`. `nonce` es el valor **crudo** que generó el cliente
(sólo se mira con Apple, § 3.22.3).

| resultado | status | `__extraData.code` |
|---|---|---|
| sesión (o desafío de segundo factor, § 3.20) | 200 | — / `TWO_FACTOR_REQUIRED` |
| token inválido (firma, emisor, audiencia, vigencia, nonce) | 401 | `ERR_SOCIAL_TOKEN_INVALID` |
| proveedor apagado, sin client ids o desconocido | 403 | `ERR_SOCIAL_PROVIDER_DISABLED` |
| cuenta bloqueada / inactiva | 403 | `ERR_ACCOUNT_DISABLED` |
| identidad sin cuenta vinculada y sin alta | 404 | `ERR_SOCIAL_ACCOUNT_NOT_FOUND` |
| no se pudieron bajar las claves del proveedor | 503 | `ERR_SOCIAL_UNAVAILABLE` |

El 401 dice siempre lo mismo: el motivo real va al evento `auth.login.failed`
(`reason: social_invalid_token`, `detail`), no a la respuesta — detallarlo le
enseña a quien fabrica tokens qué parte ya le salió bien.

#### 3.22.2 Los client ids: `SocialProviderConfigResolver`

La audiencia (`aud`) del token es lo que impide que un token emitido para
**otra** app con el mismo proveedor sirva para entrar a la tuya. Los client ids
aceptados se piden **en cada login** a `Mk\Director\Auth\Social\SocialProviderConfigResolver`:

```php
public function clientIds(string $scope, string $provider): array; // [] = apagado
```

- **Google**: los client ids OAuth de web, iOS y Android que piden el token.
- **Apple**: el Services ID (web) y los bundle ids de las apps.

El default (`ConfigSocialProviderConfigResolver`) lee la config:

```php
// config/mk_director.php
'auth' => ['social' => ['providers' => [
    'google' => ['enabled' => true, 'client_ids' => 'web.apps.googleusercontent.com,ios…'], // array o CSV
    'apple'  => ['enabled' => true, 'client_ids' => ['com.ejemplo.web', 'com.ejemplo.app']],
]]],
```

Env: `MK_AUTH_SOCIAL_GOOGLE_ENABLED`, `MK_AUTH_SOCIAL_GOOGLE_CLIENT_IDS`,
`MK_AUTH_SOCIAL_APPLE_ENABLED`, `MK_AUTH_SOCIAL_APPLE_CLIENT_IDS`,
`MK_AUTH_RATE_LIMIT_SOCIAL`.

Un consumer que guarda las credenciales en su base y prende o apaga cada método
desde una consola bindea su propia implementación — el paquete la registra con
`bindIf`, así que la del consumer gana aunque su provider bootee antes:

```php
$this->app->bind(SocialProviderConfigResolver::class, DbSocialProviderConfigResolver::class);
```

🔴 **Nunca devuelvas un comodín ni «cualquier client id»**: sin la audiencia,
cualquier app del mundo con «Iniciar sesión con Google» consigue tokens que
entran a la tuya.

#### 3.22.3 Qué verifica `IdTokenVerifier`

`Mk\Director\Auth\Social\IdTokenVerifier`, sobre `firebase/php-jwt`:

1. `alg` = **RS256**. Rechaza `none` y `HS*` (con HS256 el atacante «firma» con
   la clave pública como si fuera un secreto).
2. `kid` presente en el JWKS del proveedor (Google:
   `https://www.googleapis.com/oauth2/v3/certs`; Apple:
   `https://appleid.apple.com/auth/keys`).
3. Firma RSA contra esa clave.
4. `exp` **obligatorio**; `exp`, `iat` y `nbf` con **60 s** de tolerancia de reloj.
5. `iss`: `https://accounts.google.com` o `accounts.google.com`; `https://appleid.apple.com`.
6. `aud` dentro de los client ids del resolver (string o array).
7. `sub` presente: es la identidad que se vincula.
8. **Apple con `nonce` en el body**: el claim `nonce` tiene que ser el
   **SHA-256 (hex)** del nonce crudo, como pide Apple — al SDK se le pasa el
   hash, al backend el crudo. Si el cliente no manda nonce, no se exige. A
   Google no se le mira el nonce.

`email_verified` llega como booleano (Google) o como `"true"` (Apple); se
normaliza a `SocialIdentity::$emailVerified`.

**JWKS**: se cachea con el `Cache` de la app según el `max-age` de la
respuesta (acotado a 60 s – 24 h; sin `Cache-Control`, 1 h). Un `kid` que no
está en la caché fuerza **una** re-descarga (el proveedor rotó la clave), con un
freno de 60 s por proveedor: una ráfaga de `kid` inventados no se convierte en
una ráfaga de requests a Google.

`firebase/php-jwt` mide el tiempo con estáticos globales (`JWT::$leeway`,
`JWT::$timestamp`): el verificador los pone para su llamada y los restaura.

#### 3.22.4 A quién pertenece la identidad: vínculo, alta y el riesgo del email

El vínculo vive en la tabla del paquete **`mk_social_identities`**
(migración `2026_09_26_000001`, cargada con `loadMigrationsFrom`: corré
`php artisan migrate` al actualizar), con clave única
`(auth_scope, provider, subject)`. Es por scope: la misma cuenta de Google puede
ser un comensal y un administrador, y son usuarios distintos. Borrar **de
verdad** al usuario (no soft delete) borra sus filas, igual que sus tokens y sus
roles (`AuthUser::forgetAccessOnDelete()`).

Orden de resolución:

1. **Vinculada** por `(scope, provider, sub)` → ese usuario.
2. Si no, `resolveSocialUser($request, $identity)`, que por defecto:
   - si `socialAutoLinkByEmail()` es `true` **y** el proveedor verificó el
     email → la cuenta del scope con ese `email`;
   - si no, `createSocialUser($request, $identity)` → **`null` por defecto** (404).
3. El usuario que devuelva el hook queda vinculado **en la misma transacción**
   que el alta, y se emite `auth.social.linked` `{scope, provider, user_id}`.

Después, lo mismo que `login()`: estado de la cuenta, **el segundo factor del
scope** (entrar con Google no lo saltea) y `issueSessionResponse()`.

El alta típica, en el `AuthController` del scope:

```php
use Mk\Director\Auth\Social\SocialIdentity;

protected function createSocialUser(Request $request, SocialIdentity $identity): ?Authenticatable
{
    if ($identity->email !== null && Customer::where('email', $identity->email)->exists()) {
        return null; // ese email ya tiene cuenta: que entre con contraseña y vincule desde su perfil
    }

    return Customer::create([
        'name' => $request->input('name') ?? $identity->claims['name'] ?? 'Cliente',
        'email' => $identity->email,
        'password' => Str::password(32),
        'email_verified_at' => $identity->emailVerified ? now() : null,
    ]);
}
```

Apple manda el nombre **sólo en la primera autorización y fuera del token**: si
el front lo reenvía, está en `$request`. Y puede entregar un email de relay
privado (`is_private_email`).

🔴 **`socialAutoLinkByEmail()` es `false` por defecto, y prenderlo es una
decisión de seguridad.** Vincular por email entrega la cuenta existente a quien
pruebe ese email ante el proveedor. El paquete sólo lo hace con
`email_verified = true`, pero eso vale lo que vale el proveedor: una cuenta de
Google Workspace de un dominio que cambió de dueño, o un email que la persona ya
no controla, lo cumplen igual. Prendelo sólo si las cuentas del scope se crearon
con el email **verificado por vos**. `findUserByVerifiedSocialEmail()` es el
único lugar del paquete que busca una cuenta por un email ajeno, y con
`email_verified` falso devuelve `null` siempre. Compara **sin mayúsculas**
(`LOWER()` de los dos lados, igual en pgsql, mysql y sqlite): el proveedor puede
mandar `Ana@Gmail.com` y el scope tenerlo guardado en minúsculas.

⚠️ Con el auto-vínculo apagado, a `createSocialUser()` puede llegar una
identidad cuyo email **ya** es de otra cuenta del scope: un `create()` a ciegas
choca con el `unique` y responde 500. Decidilo en el hook (como en el ejemplo).

#### 3.22.5 Apple: canjear el código y revocar al borrar la cuenta

Apple exige que una app que ofrece «Sign in with Apple» **revoque el acceso
cuando la persona borra su cuenta** (`POST https://appleid.apple.com/auth/revoke`).
Para revocar hace falta un token de Apple, y el ID token no sirve: sólo sale de
canjear el `authorization.code` que Apple entrega junto al ID token.

1. **El front manda el código.** `socialLogin` acepta `authorization_code`
   (opcional, hasta 2048) además de `id_token` y `nonce`, y `redirect_uri`: el
   `redirectURI` con el que abrió Apple (la web lo tiene; una app nativa no). 🔴
   Apple ata el código a ese URI y, si la autorización lo llevó, el canje sin
   él responde `invalid_grant`. Sólo se mira con Apple.
2. **El login lo canjea**, si el scope tiene la clave (`AppleSigningKeyResolver`
   devuelve un `AppleSigningKey`: Team ID, Key ID y el contenido del `.p8`).
   `AppleTokenClient::exchangeCode()` llama a `/auth/token` y el refresh token
   se guarda **cifrado** (`Crypt::encryptString`) en `mk_social_identities`,
   junto al `client_id` que lo emitió (el `aud` del ID token). 🔴 Nunca frena el
   login: sin clave, con una clave que no se puede leer, o si Apple no canjea,
   la persona entra igual y queda `mk.auth.apple.code_exchange_failed` en el
   log. ⚠️ Se canjea antes del segundo factor: un scope con 2FA guarda el token
   aunque la persona no complete el desafío.
3. **El borrado de la cuenta revoca.** El endpoint de borrar la cuenta lo
   escribe el consumer (el paquete no sabe si su borrado es lógico o físico) y
   llama a `$this->revokeSocialAccess($user)` desde su `AuthController`:
   - los vínculos de Apple con token van primero: se revocan y, si Apple dice
     que sí, se borran;
   - 🔴 si Apple falla (o falta la clave), devuelve `false` y no toca ningún
     otro vínculo: el de Apple queda con su token, el de Google queda como
     estaba, y queda `mk.auth.apple.revoke_failed` en el log. No tira: el
     consumer decide (lo esperable es no borrar la cuenta y responder 503, para
     que la persona lo intente de nuevo y siga entrando como antes);
   - los demás vínculos (Google, o Apple sin token) se borran, y devuelve `true`.

   No cierra las sesiones ni toca la cuenta: eso lo hace el consumer.

   ⚠️ Una cuenta que sólo entra con Google o Apple y se restaura desde la base
   después de revocar ya no tiene su vínculo: el próximo login social con el
   mismo correo es el 409 de siempre, y hay que volver a vincularla a mano.

Las dos llamadas a Apple se autentican con un `client_secret` ES256 de cinco
minutos (`iss` = Team ID, `kid` = Key ID, `sub` = el `client_id`, `aud` =
`https://appleid.apple.com`), firmado con `firebase/php-jwt`.

**De dónde sale la clave.** El default, `ConfigAppleSigningKeyResolver`, lee
`mk_director.auth.social.providers.apple.{team_id,key_id,private_key}`
(`MK_AUTH_SOCIAL_APPLE_TEAM_ID`, `_KEY_ID`, `_PRIVATE_KEY`). Sin las tres, no
hay clave: es el estado por defecto, y un scope que no la configura no cambia
en nada. Un consumer que guarda la clave en su base bindea el suyo:

```php
$this->app->bind(AppleSigningKeyResolver::class, DbAppleSigningKeyResolver::class);
```

Es un contrato aparte de `SocialProviderConfigResolver` para no romper a quien
ya lo implementa.

#### 3.22.6 Vincular Google o Apple a una cuenta que ya existe

Quien ya tiene cuenta con contraseña no puede entrar con Google si el scope no
vincula por email (el default, § 3.22.4): `socialLogin` cae en
`createSocialUser()` y el consumer no tiene a quién darle el acceso. Lo vincula
la persona misma, con la sesión abierta:

```php
Route::middleware('mk.auth:customer')->group(function () {
    Route::post('me/social/{provider}', [CustomerAuthController::class, 'linkSocialAccount'])
        ->whereIn('provider', ['google', 'apple'])
        ->middleware('throttle:5,10');
});
```

⚠️ El freno, como el de `password/change`: con un access token robado, el
endpoint contesta si la contraseña es la correcta.

- Body: `id_token`, `nonce`, y con Apple `authorization_code` y `redirect_uri`,
  igual que el login, más **una prueba de que la persona es la dueña**: un
  vínculo es una puerta nueva a la cuenta, y con un access token robado
  alcanzaría para dejar el Google del ladrón adentro para siempre. La prueba
  depende de la cuenta:
  - **Con contraseña**: `current_password`, como `changePassword`. Si no
    coincide, 422 (`errors.current_password`).
  - **Sin contraseña, con el correo que le garantizó un proveedor**: `code`, el que manda
    `requestSocialLinkCode` (abajo). Vencido 410 `ERR_CODE_EXPIRED`, sin
    intentos 423 `ERR_CODE_LOCKED`, otro 422 (`errors.code`). Un token malo del
    proveedor nuevo no gasta el código ni un intento, y el código se gasta en
    la misma transacción que guarda el vínculo.
  - **Sin contraseña y sin ese correo**: volver a entrar en el momento
    con un proveedor que ya tiene vinculado: `reauth_provider`,
    `reauth_id_token` y, con Apple, `reauth_nonce` (obligatorio). El token se
    verifica como en el login, tiene que ser de un acceso de **esta** cuenta, y
    su `iat` de hace 300 segundos o menos (`SOCIAL_REAUTH_MAX_AGE_SECONDS`).
    Si no, 422 (`errors.reauth_id_token`).
  - 🔴 Con ese correo, el código es **el** camino: volver a entrar no
    alcanza. Una prueba que no es la de la cuenta (p. ej. `current_password`
    en una cuenta sin clave) da 422 en el campo que tocaba, con el mensaje de
    qué prueba usar. Nada de esto le pone contraseña a la cuenta.
  - 🔴 El correo vale sólo si está verificado (`MustVerifyEmail::hasVerifiedEmail()`)
    **y** es el que Google o Apple dieron por verificado al vincular
    (`mk_social_identities.email`, que ahora guarda sólo ése). «Verificado» a
    secas no alcanza: si el perfil deja cambiar el correo, con un access token
    robado el ladrón pone el suyo, lo verifica con el enlace y se manda el
    código (2026-11-13, reproducido por un verificador). Si la persona cambió
    el correo, vuelve a entrar con su proveedor. `socialLinkProof($user)`
    (protected) dice qué prueba toca, para que el consumer se la mande al front.
- El token se verifica igual que en el login (401, 403 y 503 iguales).
- Una identidad que ya es de **otra** cuenta del scope da 409
  `ERR_SOCIAL_ALREADY_LINKED` y no se mueve. Si ya es de la misma, la respuesta
  es 200 y no se duplica. Si era de una cuenta que ya no existe, se reasigna.
  ⚠️ Entre buscar al dueño y guardar no hay candado: dos pedidos a la vez por
  la misma identidad SIN dueño los gana el último (`updateOrInsert`). Hace
  falta la contraseña de cada cuenta y un ID token válido de esa identidad.
- 🔴 El vínculo se guarda con la fila del usuario tomada y sólo si la sesión sigue
  abierta y la contraseña no cambió (`TokenIssuer::sessionStillOpen()`): un reset
  que se cruza no deja el vínculo, y contesta el mismo 422 que la prueba
  equivocada. Un vínculo hecho **antes** del reset sí queda.
- El email del proveedor no tiene que coincidir con el de la cuenta.
- Con Apple, el código se canjea y se guarda el refresh token como en el
  login (§ 3.22.5), para poder revocar al borrar la cuenta.
- Responde `{social_providers}`: los proveedores vinculados de la cuenta.
  `linkedSocialProviders($user)` (protected) devuelve lo mismo, para ponerlo en
  el perfil desde `customizeMePayload()`.

**El código para vincular** (`requestSocialLinkCode`), con la misma sesión:

```php
Route::post('me/social/{provider}/code', [CustomerAuthController::class, 'requestSocialLinkCode'])
    ->whereIn('provider', ['google', 'apple'])
    ->middleware('throttle:3,10'); // config mk_director.auth.rate_limits.social_link_code_request
```

- Sólo para una cuenta sin contraseña y con el correo verificado. Con
  contraseña, 409 `ERR_SOCIAL_HAS_PASSWORD`; sin correo verificado, 409
  `ERR_SOCIAL_NO_VERIFIED_EMAIL`; proveedor apagado, 403
  `ERR_SOCIAL_PROVIDER_DISABLED`; otro pedido dentro de la ventana, 429
  `ERR_THROTTLED`.
- Mismo `EmailOtpService`, TTL, intentos y ventana que el código de
  `password_change`, con `purpose` `social_link`.
- Emite `auth.social_link_code.requested` con `{scope, user_id, provider, code,
  expires_at, ip}`: el consumer manda el correo desde su listener, como con
  `auth.password_change_code.requested`. Responde `{expires_at}`.

**Desvincular** (`unlinkSocialAccount`), con la misma sesión y el mismo freno:

```php
Route::post('me/social/{provider}/unlink', [CustomerAuthController::class, 'unlinkSocialAccount'])
    ->whereIn('provider', ['google', 'apple'])
    ->middleware('throttle:5,10');
```

- Es `POST` y no `DELETE`: lleva la contraseña en el body, y el cliente de
  `@makroz/core` no manda body en un `DELETE` (la contraseña no va en la URL).
- Body: `current_password`. 🔴 **Pide la contraseña**, como vincular: con un
  access token robado no se le saca a la persona una forma de entrar. Y una
  cuenta **sin** contraseña no desvincula: 409 `ERR_SOCIAL_NO_PASSWORD`,
  porque se quedaría sin forma de entrar.
- Un proveedor que no está vinculado: 200 con la lista (idempotente).
- 🔴 **Si el consumer puede apagar el login con contraseña** (o un proveedor),
  la contraseña sola no garantiza la entrada: override
  `keepsSignInAfterUnlink($user, $provider)` (default `true`) y devolvé `false`
  cuando sin ese proveedor no le quede nada prendido. La respuesta es 409
  `ERR_SOCIAL_LAST_METHOD` y el vínculo queda. Se pregunta después de la
  contraseña y sólo si hay algo que sacar.
- 🔴 Apple con refresh token se **revoca primero**. Si Apple falla, o falta la
  clave, el vínculo queda con su token y la respuesta es 503
  `ERR_SOCIAL_UNAVAILABLE`, para reintentar: borrarlo dejaría el token vivo en
  Apple sin forma de revocarlo. Apple sin token y Google se borran sin más.
- Emite `auth.social.unlinked` y responde `{social_providers}`: lo que le queda.

Al borrar la cuenta, `revokeSocialAccess` se lleva todos los vínculos, o ninguno si Apple no revoca (§ 3.22.5).

#### 3.22.7 Qué NO hace

- **Ningún otro proveedor** ni el flujo OAuth con redirect: sólo ID tokens de
  Google y Apple. El `code` de Apple se canjea para poder revocar (§ 3.22.5),
  no para iniciar la sesión.
- No agrega la ruta sola, ni al scaffolder: un scope ya generado y uno nuevo se
  prenden igual, con la línea de § 3.22.1.

#### 3.22.8 Qué se mide, y cómo

`tests/Feature/Auth/SocialLoginTest.php`, con la cadena HTTP real y **sin red**:
las claves RSA se generan en el test y el JWKS sale de `Http::fake()`. Cada
guarda del verificador y del controller se reinyectó (se sacó el chequeo, el
test se puso en rojo, se restauró). El chequeo propio de `alg` se mide por el
motivo del evento: `firebase/php-jwt` también rechaza `none` y `HS256`, así que
mirando sólo el 401 sacarlo dejaba el test en verde.

El canje y la revocación de Apple se miden en el mismo archivo, con `/auth/token`
y `/auth/revoke` de `Http::fake()` y una clave EC P-256 generada en el test: el
`client_secret` se verifica con la pública. Reinyectado: guardar el token sin
cifrar y borrar el vínculo aunque Apple no revoque ponen la suite en rojo.

### 3.23 La sesión larga: TTL y rotación del refresh por scope, y detección de reutilización

Hallazgo 73 de Mozzo (2026-09-26), armando la sesión de 90 días del comensal.
Tres defectos y dos de arrastre, medidos por HTTP en
`tests/Feature/Auth/RefreshSessionTest.php`:

#### 3.23.1 `rotate_on_refresh = true` no rotaba

La config castea `MK_AUTH_REFRESH_ROTATE_ON_REFRESH` con `FILTER_VALIDATE_BOOLEAN`
y guarda un **booleano**; `TokenIssuer` lo leía con `readConfigInt()`, que sólo
acepta `is_int()` y cae al default `0`. Resultado: con el interruptor en `true`
no rotaba nunca, sin error; sólo el entero `1` rotaba. Ahora se lee con
`FILTER_VALIDATE_BOOLEAN`: rotan `true`, `1`, `'1'`, `'true'`, `'yes'`, `'on'`;
no rotan `false`, `0`, `'false'`, `null`, `''`.

#### 3.23.2 TTL y rotación por scope

Como `twoFactorPolicy()` o `loginField()`, lo declara el controller del scope. No
hay un mapa `auth.scopes.{scope}` en la config: obligaría al paquete a conocer
los nombres de los scopes del consumer.

```php
class CustomerAuthController extends BaseAuthController
{
    protected function refreshTtlSeconds(): ?int
    {
        return (int) config('app_propia.customer.refresh_ttl_days', 90) * 86400;
    }

    protected function rotatesRefreshTokens(): ?bool
    {
        return true;
    }
}
```

`null` (el default de los dos) = la config global (`auth.ttl.refresh_seconds`,
`auth.refresh.rotate_on_refresh`): un scope que no los declara se comporta
exactamente como antes. Con alguno declarado, `tokenIssuer()` arma un
`new TokenIssuer(refreshTtlSeconds:, rotateOnRefresh:)` para ese scope. El TTL
vale para el login, el `two-factor/challenge`, el login social y cada rotación
(ventana deslizante: el refresh nuevo vive el TTL completo).

⚠️ Si tu scope ya pisaba `tokenIssuer()` para pasar el TTL, pasá a
`refreshTtlSeconds()`: un `tokenIssuer()` propio ignora los dos hooks.

#### 3.23.3 Familia y detección de reutilización

Con rotación, un refresh usado da 401 — pero si el **ladrón** lo usa primero, se
queda él con la sesión y el que recibe el 401 es el dueño. La práctica (OAuth 2.0
Security BCP) es revocar la sesión entera cuando vuelve un refresh ya usado.

- Cada sesión (`issueTokenPair()`) lleva una ability `refresh_family:{f}` en su
  refresh y en cada access que emite. `f` es aleatorio; un refresh anterior a
  esta versión estrena la familia `token-{id}` en su primera rotación.
- Al rotar, el refresh viejo **no se borra**: queda como **lápida** (`refresh`
  se reemplaza por `refresh_rotated`, conserva el nombre `refresh` —así `mk.auth`
  lo sigue rechazando como Bearer— y su `expires_at` original).
- Si llega una lápida con el hash correcto, se borran **todos** los tokens de esa
  familia del mismo usuario (refresh vigente, lápidas y access) y responde
  **`401 ERR_REFRESH_REUSED`**. Las otras sesiones del usuario no se tocan. Va
  antes del chequeo de vencimiento: una lápida vencida sigue siendo una copia.
- Sin migración: la familia y la lápida viven en `abilities`
  (`personal_access_tokens` es de Sanctum). La familia se busca con un `LIKE`
  que incluye las comillas del JSON (`f1` no alcanza a `f10`).

⚠️ **Dos refresh simultáneos con el mismo token**: el segundo encuentra la
lápida y cierra la sesión. Los `MkAuthProvider` de web y mobile ya serializan el
refresh, el de web también entre pestañas (Web Locks). Las lápidas se acumulan hasta su vencimiento: `sanctum:prune-expired`
las limpia como a cualquier token vencido.

#### 3.23.4 Cambiar la clave ya no desloguea a quien la cambia

`revokeOtherTokens()` (password/change, el confirm del PIN y los endpoints del
segundo factor) conservaba sólo el access de la request: el refresh de esa misma
sesión moría y a los 15 minutos el usuario quedaba afuera (medido en Mozzo: 401
en el refresh propio después del cambio). Ahora conserva también el refresh
ligado (`refresh_token_id:`); las demás sesiones y las lápidas se van.

La regla está en `TokenIssuer::revokeOtherTokens($user, $actor)`: cierra las sesiones de `$user` menos la que usa
`$actor` en el pedido. La usa también el Service que genera `mk:make:auth-user`: ponerle una clave nueva a un usuario
con `PUT/PATCH /{scope}s/{id}` cierra todas sus sesiones, o las otras si es la propia. Una clave `null`, vacía o de
puros espacios no la cambia. ⚠️ Un Service generado antes no lo tiene: copiá esas líneas de `beforeUpdate()` y
`afterUpdate()` del stub, y el `use Mk\Director\Auth\Services\TokenIssuer;`. Esta puerta cierra siempre: no mira
`mk_director.auth.password_change.revoke_other_sessions`, que es de `password/change` y del código.

#### 3.23.5 El login cuesta lo mismo exista o no el correo

`login()` cortaba con `! $user || … || ! Hash::check(…)`: un correo inexistente
no pagaba el bcrypt y el reloj decía qué correos tienen cuenta. Ahora el
`Hash::check()` corre siempre; sin usuario (o sin clave, como una cuenta creada
por login social) compara contra un hash descartable hecho con el driver y el
costo configurados (`dummyPasswordHash()`).

Ese hash se **arma**, no se calcula: el encabezado de la config (`$2y$<rounds>$`, o
`$argon2id$v=19$m=…,t=…,p=…$`) más bytes al azar, porque un `check` cuesta lo que
dice el encabezado. Antes salía de un `Hash::make()` guardado en un `static`, y
PHP vacía los `static` al terminar cada request: cada correo inexistente pagaba
`make` + `check`, el doble que una clave mala (medido: 458 ms contra 251). Un
driver propio, que no sea `bcrypt`, `argon` ni `argon2id`, sigue usando `make`.

#### 3.23.6 «Equipo público»: el servidor corta a los 15 minutos sin uso

Un front puede cerrar la sesión por inactividad en el navegador, pero si la
pestaña se cierra sin logout el refresh sigue valiendo su TTL completo (7 días
por defecto) en el servidor. Para una computadora compartida, el pedido que abre
la sesión manda `public_device: true`:

```json
POST /api/{scope}/auth/login
{ "email": "…", "password": "…", "public_device": true }
```

- El refresh vence a `auth.ttl.public_device_idle_seconds` (env
  `MK_AUTH_TTL_PUBLIC_DEVICE_IDLE_SECONDS`, default **900**) **sin uso**, nunca
  después del TTL del scope. El access tampoco dura más que eso, y `expires_in`
  lo informa.
- **Cada uso lo extiende** a `ahora + inactividad`: cada pedido que pasa
  `mk.auth` con el access de esa sesión (después de todas las puertas: un pedido
  rechazado no cuenta) y cada `POST /auth/refresh`. Sin rotación se extiende el
  mismo refresh; con rotación el nuevo hereda la marca y la inactividad. Un
  refresh ya vencido no revive.
- La marca viaja en los tokens (`idle_seconds:{n}`, `TokenIssuer::idleSecondsOf()`),
  así que no hace falta migración. Una sesión sin la marca no escribe nada de más.
- Vale en el login, el `two-factor/challenge` (el cliente vuelve a mandar
  `public_device` en el segundo paso), el `two-factor/setup/confirm` y el login
  social. Cualquier scope la acepta: sólo acorta la sesión. Un valor que no es
  booleano da 422 antes de tocar nada: en el login, antes de comprobar la
  clave; en el 2FA, antes de gastar el código; en el enrolamiento, antes de
  confirmarlo; en el social, antes de vincular. Si la inactividad supera el TTL
  del refresh del scope, se recorta a ese TTL al abrir la sesión.
- Por qué contar los pedidos y no sólo el refresh: un front que refresca recién
  ante un 401 lo hace cada 15 minutos, y con un refresh que sólo se extendiera al
  refrescar echaría al usuario activo justo ahí.

Tests: `tests/Feature/Auth/RefreshSessionTest.php` (sección f) y el desafío en
`TwoFactorLoginChainTest.php`.

### 3.24 Tokens atados a la clave del cliente (DPoP, RFC 9449 adaptado)

Un access o refresh token copiado (XSS, una extensión, un log) sirve tal cual
desde otra máquina. Con DPoP el cliente genera un par de claves EC P-256 que no
sale de su dispositivo (WebCrypto, no exportable) y firma en **cada** pedido una
prueba corta: un JWT en el header `DPoP`. El token queda atado a la huella de
esa clave; sin la clave privada, el token copiado da 401.

**Apagado por defecto.** Con `scopes` vacío y sin pruebas, nada cambia: ningún
token sale atado y ningún pedido se verifica.

#### 3.24.1 Config (`mk_director.auth.dpop`)

| Clave | Env | Default | Qué hace |
|---|---|---|---|
| `scopes` | `MK_AUTH_DPOP_SCOPES` (`admin,operator`) | `[]` | Scopes que **exigen** la prueba en login, 2FA, login social, refresh y `mk.auth` |
| `max_age_seconds` | `MK_AUTH_DPOP_MAX_AGE_SECONDS` | `60` | Ventana del `iat`, en los dos sentidos: `\|ahora - iat\| <= max_age` |
| `cache_store` | `MK_AUTH_DPOP_CACHE_STORE` | `null` (el default) | Dónde se anotan los `jti` usados |

🔴 **La caché tiene que ser COMPARTIDA entre servidores** (base o Redis). Con
`array` o `file`, cada servidor acepta una vez la misma prueba: el anti-replay
se divide por la cantidad de servidores. Cada `jti` vive `2 × max_age`.

#### 3.24.2 Qué pasa en cada puerta

| Puerta | Token atado (`dpop_jkt:` en sus abilities) | Scope en `scopes`, token suelto | Scope fuera de `scopes`, token suelto |
|---|---|---|---|
| Login / `two-factor/challenge` / login social (`issueTokenPair()`) | — | prueba obligatoria (sin `ath`) → el par sale atado | si viene prueba, se verifica y el par sale atado; si no, suelto (como siempre) |
| `POST /auth/refresh` | prueba de **esa** clave (sin `ath`); el par nuevo hereda la huella | `401 ERR_DPOP_UNBOUND`: se vuelve a loguear una vez | como siempre |
| Rutas con `mk.auth:{scope}` | prueba de esa clave **con `ath`** | `401 ERR_DPOP_UNBOUND` | como siempre |

- **La exigencia sale del TOKEN, no de la config.** Un token atado exige su
  prueba aunque se saque el scope de `scopes`. Por eso el token sigue viajando
  como `Authorization: Bearer` (no con el esquema `DPoP` del RFC, para no tocar
  Sanctum): mandarlo como Bearer sin prueba no es un downgrade posible.
- **El refresh valida la clave ANTES de tocar el token.** Sin la clave no se
  rota, no se marca lápida, no se revoca la familia (§ 3.23.3) ni se borra por
  cuenta bloqueada: si no, un ladrón con el refresh copiado le cerraría la sesión
  al dueño. Con la clave, la reutilización de una lápida revoca la familia igual
  que siempre. El refresh se prueba **sin** `ath`: no viaja como Bearer.
- Una prueba presente en el login se verifica aunque el scope no la exija: quien
  la manda espera un token atado, y emitirlo suelto en silencio sería el
  downgrade.
- `issueTokenPair($user, $request)` y `rotateRefreshToken($token, $scope, $request)`
  reciben el pedido como último parámetro opcional. Sin pedido, la sesión sale
  suelta; si el scope exige DPoP, `DpopProofException` (`ERR_DPOP_REQUIRED`).
- Una sesión por cookie (Sanctum stateful, `TransientToken`) cuenta como suelta.

#### 3.24.3 Qué verifica `DpopProofVerifier`

Exactamente un header `DPoP`; JOSE `typ = dpop+jwt`, `alg = ES256` (nada más:
ni `none` ni `HS256`), `jwk` pública EC P-256 **sin** `d`; la firma con esa
`jwk`; `htm` = el método real del pedido; la **ruta** de `htu`; `iat` dentro de
la ventana; `jti` no visto (`Cache::add`); `ath` = base64url(SHA-256 del token
tal cual vino en el `Authorization`) cuando hay access token; y que la huella
(RFC 7638) sea la del token. El `jti` se anota al final: sólo una prueba
aceptada lo consume.

**`htu` se compara sólo por la ruta.** Detrás de un proxy (TLS terminado, host
interno) la URL que ve el servidor no es la que firmó el cliente; la ruta sí se
conserva. Esquema, host, query y fragmento se ignoran. Un proxy que **reescribe**
la ruta (quita un prefijo) rompe la comparación.

#### 3.24.4 Códigos de error (todos 401)

| `__extraData.code` | Cuándo |
|---|---|
| `ERR_DPOP_REQUIRED` | No vino el header `DPoP` y hacía falta |
| `ERR_DPOP_INVALID` | La prueba no vale; `__extraData.reason` dice por qué (`multiple`, `malformed`, `typ`, `alg`, `jwk`, `jwk_private`, `signature`, `htm`, `htu`, `iat`, `ath`, `key_mismatch`, `replayed`) |
| `ERR_DPOP_UNBOUND` | El scope exige DPoP y el token no está atado (una sesión de antes): volver a loguear |

Con `reason: iat` el 401 trae además `__extraData.server_time` (unix, segundos):
el cliente corrige el desfase de su reloj y reintenta **una** vez.

#### 3.24.5 Lo que tiene que hacer el cliente

- Una clave por sesión (nueva en cada login), borrada en el logout.
- Una prueba **nueva** en cada pedido, también en el reintento después de un
  refresh: el `jti` no se puede repetir y el `ath` cambia con el access nuevo.
- Las descargas y cualquier `fetch` propio que vaya a una ruta con `mk.auth`
  necesitan su prueba.

⚠️ **Rutas del paquete con middleware configurable** (`export.route_middleware`,
`push.route_middleware`, `storage.routes.scopes.*.middleware`,
`help.routes.scopes.*.middleware`, `openapi.middleware`): la prueba la exige
`mk.auth`. Si un consumidor las protege con `auth:sanctum` en vez de
`mk.auth:{scope}`, un token atado pasa ahí sin prueba.

`mk-studio:perf` crea su propio token (`PerfAdmin`), sin clave: pide las pantallas
dentro del proceso. Para esa corrida apaga la exigencia (`dpop.scopes` vacío),
porque mide consultas sobre una copia descartable, no la autenticación.

## 🔍 4. ListManager: El Motor de Búsquedas (Guía para Frontend)

Tanto para **Next.js** como para **React Native**, el consumo de listas es estandarizado mediante parámetros URL:

### 4.1 Paginación
Controlada por `page` y `per_page` (o `cursor` en modo Cursor Pagination).

**Por cursor** (`'features' => ['pagination_type' => 'cursor']`): la respuesta trae `per_page`, `next_cursor` y
`prev_cursor`, sin total; `next_cursor` va tal cual en `?cursor=`.

- `afterList()` recibe en `$total` la cantidad de filas de la página: un cursor no cuenta nada. Los cursores salen de
  las filas como se leyeron, así que el hook puede cambiar las filas, o sacarles el campo ordenado, sin mover la lista.
- Las filas sin valor en el campo ordenado salen igual, donde las pone la base: después de todo valor en PostgreSQL,
  antes en MySQL, MariaDB y SQLite (al revés con `desc`).
- Un cursor vale para el `sort` con el que se hizo: al cambiar el orden se vuelve a pedir la primera página.
- Un orden propio por otra cosa que los campos que ordenan (4.4: una expresión, un alias, la columna de un join) lo
  resuelve el `cursorPaginate()` de Laravel, que sí pierde las filas sin valor.
- 🔴 El cursor se lee: es base64, y lleva el valor del campo ordenado. `?sort=` no toma un campo oculto, pero sí lo
  entregan dos cosas que hace el módulo: un orden propio por ese campo (en `beforeSearch()`), y taparlo recién en
  `afterList()` o en el Resource. Un valor que el cliente no puede ver va en `$hidden`.
- Con un accessor o un cast propio sobre el campo ordenado, el cursor lleva lo que muestra el modelo. Si eso no ordena
  como la columna, la lista pierde o repite filas: no lo ofrezcas como orden en un listado por cursor.

### 4.2 Filtrado Dinámico
Usa el parámetro `filter[columna][operador]=valor`.
- **Filtro exacto**: `/api/surveys?filter[status]=A`
- **Operadores**:
  - `neq`: Not Equal (ej: `filter[status][neq]=D`)
  - `gt` / `gte`: Greater than (ej: `filter[price][gt]=100`)
  - `lt` / `lte`: Less than
  - `in`: Lista de valores (ej: `filter[category_id][in]=1,2,3`)

Un valor que la columna no admite (`filter[status]=abc` en una numérica, un uuid o una fecha mal escritos) es un **422** en
`errors.filter`. Lo rechaza PostgreSQL; MySQL y SQLite comparan igual y responden la lista que salga.

Un filtro mal escrito también es un **422** en `errors.filter`, en todos los motores: un operador que no existe
(`filter[status][]=1`, `filter[age][gt3]=18`) o una lista como valor (`filter[status][in][]=1`; `in` va separado por comas).

Un operador sin valor (`filter[price][gt]=`) compara con un texto vacío, así que en una columna numérica es el **422** del
valor que no corresponde. `eq` y `neq` sin valor piden las filas sin valor (`IS NULL`) o con valor (`IS NOT NULL`).

#### 🔴 `allowed_filters` es una WHITELIST, y lo que no declarás DESAPARECE

```php
protected $mkConfig = [
    'features' => [
        'allowed_filters' => ['status', 'guard'],   // ← si no está acá, NO existe
    ],
];
```

`ListManager::applyFilters()` hace `continue` sobre todo campo que no esté en
la lista: **sin 422, sin log**. Y si `allowed_filters` está vacío o ausente,
descarta **todos** los filtros.

Medido contra la API corriendo, con 5 roles y un `RoleController` recién
scaffoldeado (que sale **sin** `allowed_filters`):

```
GET /api/admin/roles?per_page=100                        -> 5 filas
GET /api/admin/roles?per_page=100&filter[guard]=admin    -> 5 filas
GET /api/admin/roles?per_page=100&filter[guard]=noexiste -> 5 filas   ← ⚠️
```

El tercero es el que lo delata: un filtro que **no puede** matchear nada
devuelve todo, con `success: true`. Si sólo mirás los dos primeros, "funciona".

⚠️ **Asimetría que confunde**: un **operador** desconocido
(`filter[age][gt3]=18`) responde 422; un **campo**
desconocido se evapora. Ver el operador fallar ruidosamente no te dice nada
sobre el campo.

**Regla operativa**: cada filtro nuevo del front necesita su columna en
`allowed_filters`. Si un filtro "no hace nada", ese es el primer lugar donde
mirar — no el front.

### 4.2.1 🔴 BC — `?restore_state=1` para restaurar los filtros guardados

Con `'remember_state' => true` (default de los controllers scaffoldeados), el
paquete guarda el `q` / `filter` / `sort` del último pedido por usuario y por
tabla. **Ya no se los re-inyecta solo** a un pedido que no los traiga: hay que
pedirlo.

```
GET /api/admins?q=Jefe                        ->  1 fila
GET /api/admins?per_page=100                  -> 10 filas   (antes devolvía 1)
GET /api/admins?per_page=100&restore_state=1  ->  1 fila
```

**La regla**: un pedido que no manda `q` está pidiendo la lista SIN buscar. Eso
es una **instrucción**, no una omisión.

El nombre del parámetro sale de `mk_director.features.remember_state_param`. Se
lee con `filter_var(..., FILTER_VALIDATE_BOOLEAN)`, así que `?restore_state=0`
y `?restore_state=false` significan lo que parecen (`(bool) 'false'` es `true`
en PHP, y el paquete ya pagó ese footgun).

**Migración**: la pantalla que dependía de la restauración implícita agrega el
parámetro en su primera carga. Es un break del lado seguro: sin él, lo peor que
pasa es que la pantalla abra sin filtros; antes devolvía datos equivocados
afirmando éxito (`200`, `success: true`, y un `total` que confirmaba el número
equivocado). Ver `CHANGELOG.md` § `[UNRELEASED] — BC: restaurar filtros`.

**Lo restaurado es lo visible.** Sólo guarda la lista misma: un pedido con
`restore_state` o con `save_state=1` (`useMkList` lo manda en todos los pedidos de
una lista que pide `restore_state`); un selector a la misma tabla no toca el
estado. Lo guardado es exactamente lo que aplicó ese pedido: una clave ausente
cuenta como limpia (el cliente no manda las vacías). Un pedido con `restore_state=1` completa sólo las claves que no trajo y
devuelve lo aplicado en `__extraData.list_state`:

```json
"__extraData": { "pagination": { ... }, "list_state": { "filter": { "status": "1" }, "sort": "-created_at" } }
```

`useMkList` de `@makroz/web` lo copia a sus `params`; un selector se deriva de
`params.filter`. El `sort` va en notación `-campo`; los valores del filtro, como
strings.

### 4.3 Búsqueda Global (`q=`)
Realiza una búsqueda tipo "LIKE" en todos los campos definidos en la configuración `'searchable'` del controlador.
- Ejemplo: `/api/surveys?q=encuesta`

### 4.4 Ordenamiento (`sort`)
- **Ascendente**: `?sort=title&dir=asc` (sin `dir`, el orden es descendente)
- **Descendente**: `?sort=-title`
- **Múltiple**: `?sort=-created_at,title&dir=asc`

Ordenan los campos de `$fillable`, la clave, `created_at` y `updated_at`. Un campo oculto (`$hidden`, o fuera de
`$visible`) o `hashed` no ordena: se ignora, como uno que no existe. Su valor saldría en el cursor, y el orden solo ya dice
qué fila lo tiene mayor.

---

## 🔌 5. Sistema de Plugins (Extensibilidad)

Puedes interceptar cualquier flujo del controlador sin modificar el core.

### 5.1 Crear un Plugin:
Crea una clase que implemente `Mk\Director\Contracts\MkPluginInterface`.

```php
namespace App\MkPlugins;

use Mk\Director\Contracts\MkPluginInterface;

class AuditPlugin implements MkPluginInterface
{
    public function boot(): void { /* ... */ }
    
    public function beforeQuery($query, $request): void {
        // Ejemplo: Forzar filtrado por un tenant_id global
        // $query->where('tenant_id', Auth::user()->tenant_id);
    }

    public function beforeSave($request, array &$data, string $mode): void {
        if ($mode === 'create') {
            // Lógica solo para nuevos registros
        }
    }

    public function afterSave($model, $request, string $mode): void {
        // ...
    }

    public function beforeDelete($model, $request): void { }
    public function afterDelete($model, $request): void { }

    public function afterResponse(&$responseData): void {
        // Modificar el JSON final antes de enviarlo
        if (is_array($responseData) && isset($responseData['__extraData'])) {
            // Post-R-PKG-032 v1.8.0: la paginación está agrupada bajo
            // '__extraData.pagination' — no interfiere con custom keys flat
            // como 'audit_checked'. El caller puede mergear extras custom
            // aquí sin tocar la shape canónica del envelope.
            $responseData['__extraData']['audit_checked'] = true;
        }
    }
}
```

### 5.2 Registrarlo Globalmente (`config/mk_director.php`):
```php
'plugins' => [
    \App\MkPlugins\AuditPlugin::class,
],
```

### 5.3 Registrarlo Localmente (Solo en un Controlador):
Puedes habilitar plugins específicamente para un controlador añadiéndolos a su `$mkConfig`. Esto es ideal para validaciones o auditorías que solo aplican a un recurso.

```php
protected array $mkConfig = [
    'model'   => Survey::class,
    'plugins' => [
        \App\MkPlugins\SpecialValidationPlugin::class,
    ],
];
```

### 5.4 Plugins Disponibles en el Core:

#### `FileStoragePlugin` (R-PKG-045)

Maneja automáticamente la subida de archivos (multipart) y la conversión de rutas
a URLs completas en la respuesta. **Hook = `beforeSave`** — corre ANTES del
`Model::create` / `Model::update`. El path se escribe en `$data[$column]`
que Eloquent luego persiste en la columna del modelo. **NO** se ejecuta
después del insert (`afterCreate` — drift pre-R-PKG-045, F8-B02).

**R-PKG-045 D1 — Mapeo explícito `request field → column`** (BC-safe):

```php
// BC-safe (array plano): identity map. Request field ES el column name.
'fields' => ['photo'],  // request 'photo' → column 'photo'

// NEW (asociativo): rename. Request field ≠ column name.
'fields' => ['photo' => 'photo_path'],  // request 'photo' → column 'photo_path'

// Mixto válido:
'fields' => ['photo', 'avatar' => 'avatar_path'],  // identity + rename
```

PHP `foreach` sobre array plano da keys integer (0, 1, 2...) — el plugin
detecta con `is_int($requestField)` y auto-normaliza como identity map. Consumers
con `'fields' => ['photo']` (pre-R-PKG-045) ZERO migración.

**R-PKG-045 D2 — Auto-register por default**: el plugin se carga automáticamente
vía `MkServiceProvider::registerPlugins()`. **Ya NO necesitas pinearlo en `plugins`**.
Opt-out via `'features.file_storage_plugin' => false` en config (env: `MK_FILE_STORAGE_PLUGIN=false`).

```php
// config/mk_director.php (publicado)
'features' => [
    // ...
    'file_storage_plugin' => env('MK_FILE_STORAGE_PLUGIN', true),  // R-PKG-045 D2
],
```

Si pineas el plugin explícito en `plugins: [FileStoragePlugin::class, ...]`,
**dedup** lo respeta — no se duplica.

**R-PKG-045 D3 — Audit levels**: `mk:status` ahora diferencia tres niveles:
- `key missing` → **error** (rojo) — falta config requerida.
- `key empty` (`fields: []` pineado a propósito) → **info** (gris) — decisión intencional.
- `key set` → sin finding.

Pre-R-PKG-045, ambos "missing" y "empty" generaban `warning` (amarillo) — falso
positivo que distraía al dev (FEEDBACK8 F8-B04).

**Configuración completa en Controlador:**
```php
'plugins_config' => [
    'file_storage' => [
        'fields'   => [
            // BC-safe (array plano): identity map
            'image', 'avatar',  // request field ES el column name

            // NEW (asociativo): rename request field → column
            'photo' => 'photo_path',  // request 'photo' → column 'photo_path'
        ],
        // 'disk' => 'r2_public',          // Opcional: sin él, el disk del rol `public` (MkStorage)
        'path'     => 'surveys/images',     // Carpeta destino
        'auto_url' => true,                 // Convertir path a URL en afterResponse
    ]
]
```

**Configuración global** (alternativa a per-controller):
```php
// config/mk_director.php — config merge default del paquete
'plugins_config' => [
    'file_storage' => [
        'fields' => [],
        'path'   => 'uploads/files',
        'auto_url' => true,
    ],
],
```

**Notas operacionales**:
- Hook = `beforeSave` (corre ANTES del `Model::create`/`update`). El path
  se escribe en `$data[$column]` para que Eloquent lo persista al insertar.
- `afterResponse` (si `auto_url=true`) convierte el path almacenado a URL
  completa vía `MkStorage::url($disk, $path)`: link plano en un disk público,
  firmado y con vencimiento en uno privado. Roles y disks: README § Storage.
- **YAGNI hasta que un consumer lo pida**: organizar archivos por ID del modelo
  (`uploads/{id}/file.jpg`) NO está soportado por este plugin (FEEDBACK8 F8-B02
  backlog deferred). Implementación requeriría hook `afterCreate` con modelo ya
  persistido.
- **Cleanup on delete**: `beforeDelete` / `afterDelete` están vacíos
  intencionalmente (R-PKG-034 R1 MEDIUM). Ver § 6.1 para workaround con
  Model Observer si necesitás cleanup automático.
- **Anti-pattern**: NO pinees `fields` como `[]` y luego hagas el upload a mano
  en un Service (FEEDBACK8 F8-S01 deuda). Post-R-PKG-045, el plugin resuelve
  el rename vía D1 — refactor a 5 LOC declarativas en vez de 50 LOC imperativas.
- **F10-B02 (RETO corrida 10, fijo)**: `plugins` y `plugins_config` son DOS
  keys separadas con roles distintos — no las mezcles. `plugins` es SIEMPRE una
  lista de **nombres de clase** (`CRUDSmart::getPluginManager()` la registra
  per-controller así); un array asociativo de config ahí es silenciosamente
  skippeado por `PluginManager::registerPlugins()`. `plugins_config` es donde
  va la config real, keyed por nombre de plugin (`file_storage`), que cada
  plugin lee vía `getConfigValue('plugins_config.<name>')`. El scaffolder
  `mk:make:auth-user --profile-fields="avatar:file"` llegó a emitir la config
  bajo `plugins` (shape `['file_storage' => [...]]`) en vez de `plugins_config`
  — la subida se rompía en silencio (el tmp path del `UploadedFile` quedaba
  persistido tal cual). Fijo: el stub emite `'plugins' =>
  [\Mk\Director\Plugins\FileStoragePlugin::class]` + `'plugins_config' =>
  ['file_storage' => [...]]` correctamente.

---

---

## ⚠️ 6. Limitaciones Conocidas (R-PKG-034)

> **Sección nueva (2026-06-29)**: Pineada como parte del sprint R-PKG-034 (code review 4R).
> Tabla de hallazgos del code review que **NO se aplicaron como fix en el sprint**,
> con la razón documentada. Para cada uno, ver `CHANGELOG.md` § v1.8.2-rc0 + las
> reglas binding (`R-MK-001`, `R-PKG-024`, `R-PKG-032`).

### 6.1 `FileStoragePlugin::beforeDelete()` y `afterDelete()` están vacíos

**Hallazgo**: R1 MEDIUM (4R review). Cuando un modelo con file fields se elimina,
los archivos quedan huérfanos en disk/S3.

**Por qué NO se fixea en este sprint**:

- **BC-break potencial**: implementar cleanup automático borra archivos que
  consumers pinean en otros lugares (S3 multi-tenant, shared uploads entre
  modelos, etc.). La heurística de "qué archivos son seguros de borrar" no es
  genérica — depende de la estrategia del consumer.
- **Por diseño**: el plugin pineó `beforeSave()` para upload automático, pero
  deja la limpieza como responsabilidad del consumer (extensibilidad explícita
  sobre acoplamiento implícito).

**Workaround recomendado**:

```php
// En tu AppServiceProvider o model observer, manejar el cleanup manualmente:
class YourModelObserver
{
    public function deleted(YourModel $model): void
    {
        $disk = 'public';
        foreach (config('mk_director.plugins_config.file_storage.fields', []) as $field) {
            if ($model->{$field}) {
                Storage::disk($disk)->delete($model->{$field});
            }
        }
    }
}

// Registrar en App\Providers\AppServiceProvider::boot():
YourModel::observe(YourModelObserver::class);
```

**Backlog**: track en `mk-director-issues` § "FileStoragePlugin cleanup". Se
reevaluará cuando un consumer reporte el problema concreto (R-G-033: dogfooding-first).

### 6.2 `MkBelongsToMany` reflection fragility (332 líneas)

**Hallazgo**: R3 HIGH (4R review). La clase usa reflection para copiar
properties internas de Laravel `BelongsToMany`. Si Laravel cambia internals en
un major version, puede romperse silenciosamente.

**Por qué NO se fixea en este sprint**:

- **Refactor de alto costo**: `BelongsToMany::__construct()` toma 8 argumentos
  (query, parent, table, foreignPivotKey, relatedPivotKey, parentKey, relatedKey,
  relationName). Calcular todos manualmente es frágil y duplica lógica interna
  de Laravel.
- **Defense-in-depth pineado**: el código actual tiene guards (`isInitialized`,
  `hasType()`, `isBuiltin()` checks) que skip properties conflictivas. Si Laravel
  agrega una property typed incompatible, el código la skipea en vez de crashear.
- **Trade-off documentado en source**: el docblock de `MkBelongsToMany` líneas
  14-73 explica por qué se hizo así, qué cubre (`attach`, `sync`, `toggle`,
  etc.), y cómo opt-out (`override roles() sin retornar MkBelongsToMany`).

**Backlog**: refactor a delegate-only cuando Laravel rompa BC. Pin tested
Laravel version range explícitamente en `composer.json` (`^13.0`, OK).
Agregar smoke test que asserte `BelongsToMany::$using` exists cuando
Laravel 14 salga.

### 6.3 `CRUDSmart.php` 506-line god trait

**Hallazgo**: R2 HIGH (4R review). El trait contiene `index/show/store/update/destroy`
+ 17 helper methods. Excede el "300-line comfort zone".

**Por qué NO se fixea en este sprint**:

- **Cohesivo al ciclo CRUD**: todos los métodos son parte de index/show/store/update/destroy.
  Refactor a 2-3 traits (`CRUDIndex`, `CRUDMutate`, `CRUDConfig`) introduce
  overhead de composición sin valor inmediato para el consumer.
- **R-G-030 KISS**: la solución más simple que resuelve el problema es la actual.
  Sobre-ingeniería prematura (YAGNI).

**Backlog**: extraer trait `CRUDConfig` con los helpers de configuración
(`getModel`, `getCacheTTL`, `getCacheTags`, `getDTOClass`, `getEnumMap`) si un
consumer necesita override parcial de la lógica CRUD sin override todo el trait.
Threshold para actuar: cuando un segundo consumer pida override parcial.

### 6.4 `MakeAuthUserCommand` sin transactional rollback

**Hallazgo**: R3 HIGH (4R review). El scaffolder genera 17+ archivos en una sola
ejecución. Si un file write falla a mitad, queda un módulo parcial.

**Por qué NO se fixea en este sprint**:

- **Scaffolder es dev-time, no runtime**: el escenario "disk full a mitad de
  scaffoldear 17 archivos" es rarísimo y el developer lo resuelve manualmente
  (`rm -rf app/Modules/NewScope` + retry).
- **`--dry-run` ya pineado (R-PKG-021)**: el flag existe para preview antes de
  escribir. Si se necesita, agregar un check pre-flight de disk space + permisos.
- **Alternative rechazada**: "escribir a temp dir y mover atómicamente" introduce
  complejidad significativa (atomic move cross-filesystem, permissions handling,
  symlinks) para un caso de uso edge.

**Backlog**: agregar check pre-flight (disk space + permissions) + warning
post-generation con conteo de archivos generados vs esperados. Track cuando
un developer reporte pérdida de trabajo.

### 6.5 `HasAbilities/HasRoles` `pivotExtras/abilityPivotExtras` DRY violation

**Hallazgo**: R2 MEDIUM + R4 MEDIUM (4R review). Las dos traits contienen
lógica similar (static cache + `Schema::hasColumn` + payload construction).

**Por qué NO se fixea en este sprint**:

- **Divergencias sutiles**: `pivotExtras()` (HasRoles) usa tabla `role_user`,
  `abilityPivotExtras()` (HasAbilities) usa tabla `ability_user`. El payload
  es idéntico (`['user_type' => static::class]`), pero el cache keying es
  table-specific. Extraer a un trait compartido requiere pasar `$table` por
  parámetro, lo que pierde el cache estático elegante.
- **Tests ya pinean el contrato**: ambos métodos tienen tests que assertean
  el payload correcto. Refactorizar requiere reescribir tests + validar no
  regresión.

**Backlog**: extraer a `PivotExtrasTrait` con método abstracto `pivotTableName()`.
Track cuando un tercer pivot use case aparezca (e.g., `team_user` para multi-team).

### 6.6 `LintBoundariesCommand` regex-only detection (no AST)

**Hallazgo**: R5 MEDIUM (4R review). La regla de MME parsea `use` statements
via regex. No detecta aliased imports (`use Foo\Bar as BarModel`) ni dynamic
imports dentro de closures.

**Por qué NO se fixea en este sprint**:

- **Symfony AST parsing es dependency mayor**: agrega nikic/php-parser o
  symfony/php-parser como dependencia obligatoria del paquete. Trade-off
  vs. el costo del lint imperfecto.
- **Tasa de bypass real = 0**: en RETO (single consumer dogfooding), 0
  developers han reportado bypass del lint en 5 sprints.

**Workaround si necesitás stricter enforcement**:

```bash
# Agregar como lint step custom en tu CI:
nikic/php-parser-based script que detecte use Foo\Bar as BarModel
```

**Backlog**: AST parsing si bypass incidents ocurren en producción (≥ 1 report).
Threshold: 2 incidents en 2 sprints consecutivos.

### 6.7 `MkDTO::detectEnums()` + `DTOFactory::detectEnums()` DRY violation

**Hallazgo**: R4 MEDIUM (4R review). Dos clases tienen `detectEnums()` con
lógica similar pero NO idéntica.

**Por qué NO se fixea en este sprint**:

- **Lógicas divergentes**:
  - `MkDTO::detectEnums()` (línea 89) usa namespace-prefix matching
    (`App\Modules\{Module}\Enums`).
  - `DTOFactory::detectEnums()` (línea 178) usa dirname-based resolution
    (`dirname($modelDir) . '/Enums'`) + custom resolver config
    (`mk_director.enum_namespace_resolver`).
- **No 1-a-1 refactorable** sin perder features (DTOFactory tiene config override).

**Backlog**: extraer a `EnumDetector` utility class con dos métodos
(`detectByNamespace()`, `detectByDirname()`) que ambos callers delegan. Track
cuando un tercer use case pida enum detection.

### 6.8 `OpenApiController::docs()` hardcoded Swagger CDN version

**Hallazgo**: R4 LOW (4R review). Línea 67-71 hardcoded `swagger-ui-dist@5.11.0`.

**Por qué NO se fixea en este sprint**:

- **`spec()` SÍ usa config** (`mk_director.openapi.cache_ttl`, línea 42). Solo
  `docs()` no usa config — es una inconsistencia cosmética, no un bug.
- **Upgrade path claro**: si necesitás cambiar la versión, override el método
  `docs()` en tu controller subclass.

**Backlog**: agregar `mk_director.openapi.cdn_version` config con default
`5.11.0`. Track cuando un consumer pida self-hosted Swagger UI assets.

### 6.9 Hallazgos que fueron FALSO POSITIVO del reviewer

Para referencia, estos hallazgos del 4R review **NO eran bugs reales** — el
código actual ya pineaba el patrón descrito:

| Hallazgo | Sev | Por qué es falso positivo |
|---|---|---|
| `DiscoverAbilitiesCommand` hardcoded `users.*` pattern | LOW R1 | Las abilities se generan con `"{$scope}.{$resource}.{$verb}"` (línea 658), donde scope y resource derivan del module name + model FQCN. NO pinea `users.*` hardcoded. |
| `BaseController::autoTransform()` lacks null-safe operator | MEDIUM R3 | Línea 205-208 ya tiene `if ($first && isset($first->apiResource))` — la guarda null-safe está pineada. |
| `MakeAuthUserCommand` --scope no propaga | HIGH R5 | El scope SÍ propaga a nombres de archivos generados (`{$scope}Controller.php`, etc., líneas 932-968). Los nombres de stubs internos son convención sin impacto en runtime. |
| `MkDTO::detectEnums()` couples to filesystem sin logging | MEDIUM R3 | El código actual (líneas 89-118) tiene try/catch robusto + config resolver (`mk_director.enum_namespace_resolver`). |
| `CacheManager::flush()` crashes sin recovery | MEDIUM R3 | Decisión arquitectónica pineada en R-PKG-024 (rc13): fail-fast con mensaje accionable es preferible a "nuke" con `$cache->clear()` que borra TODO el cache. La scaffolder avisa al consumer sobre la config requerida. |

### 6.10 🔴 Testear endpoints con `mk.auth:{scope}` tiene dos trampas

Las dos producen **tests verdes que no miden nada**, que es la peor clase de
resultado que un test puede dar.

**a) `actingAs()` y `Sanctum::actingAs()` NO sirven.**
`AuthScopeResolver::resolve()` exige que `currentAccessToken()` sea un
`PersonalAccessToken` **real**. `$this->actingAs($user, 'admin')` no tiene
token; `Sanctum::actingAs(...)` da un `TransientToken`. Los dos caen en la rama
`no_token` y devuelven **401 `ERR_SCOPE_MISMATCH`** — un mensaje que se lee
como "el token es de otro scope" cuando el problema real es "no hay token", y
que te manda a depurar el scope equivocado.

Hay que emitir un token de verdad, con el mismo servicio que usa el login:

```php
use Mk\Director\Auth\Services\TokenIssuer;

protected function bearerFor(Authenticatable $user): array
{
    $token = app(TokenIssuer::class)->issueAccessToken($user);

    return ['Authorization' => 'Bearer '.$token->plainTextToken];
}
```

**b) Dos requests autenticados en un mismo test se autentican como el
primero.** No es un bug del paquete —los guards viven en el container,
`RequestGuard::user()` memoiza, y entre dos requests de un mismo test el
container no se reconstruye— pero **con tokens reales la trampa es
invisible**: el segundo request lleva otro `Authorization`, el router lo enruta
bien, y `$request->user()` devuelve el usuario del primero con sus relaciones
ya cargadas.

Lo que produce:

- *"A no ve lo de B"* corre las dos veces como A. Verde, sin haber probado
  jamás el aislamiento.
- *"sin la ability 403, con la ability 200"* da 403 las dos veces, porque
  `MkAuthenticate` hizo su `loadMissing(['roles.abilities', 'directAbilities'])`
  una sola vez, **antes** del `giveAbilityTo()`. El 403 legítimo y el espurio
  son idénticos.

El fix va en el `TestCase` **base**, no en cada test: la regla la tendría que
recordar quien escribe el test siguiente, y olvidarla **no da error, da un
verde**.

```php
// tests/TestCase.php
protected function call($method, $uri, $parameters = [], $cookies = [],
                       $files = [], $server = [], $content = null)
{
    $this->app?->make('auth')->forgetGuards();

    return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
}
```

Un guard olvidado no le cuesta nada al test: `mk.auth` lo vuelve a resolver del
token en cada request, que es justo lo que se quiere medir.

**Lo que le falta al paquete**: un trait de testing que traiga `bearerFor()`
**y** el reset del guard. Hoy cada consumer descubre las dos cosas por
separado, y la segunda sólo se descubre cuando un test miente.

### 6.11 `MK_AUTO_DISCOVER_ABILITIES` prendido contamina la suite

```xml
<!-- phpunit.xml -->
<env name="MK_AUTO_DISCOVER_ABILITIES" value="false"/>
```

El default del paquete ya es `false`, así que esto sólo hace falta si tu `.env`
lo prende — **y si lo prendiste, prendelo con esta línea puesta**. Con
auto-discovery activo, el provider escanea atributos y escribe en la tabla
`abilities` en **cada boot**: filas que ningún test creó, y asserts que pasan
por datos que aparecieron solos.

---

## 🛡️ 7. Diagnóstico y Estándares de Calidad

MK-Director incluye un ecosistema de validación proactiva para evitar errores de configuración comunes.

### 7.1 El Comando `mk:status`
Este comando audita todos tus controladores `SmartController` y verifica:
- **Integridad de Clases**: Existencia de Modelos, Servicios y Enums configurados.
- **Base de Datos**: Verifica que los campos en `'searchable'` existan en la tabla física.
- **Plugins**: Valida que el modelo tenga los campos necesarios (`getRequirements()`).

**Uso:**
```bash
php artisan mk:status
```

### 7.2 Creación de Plugins con Requerimientos
Para que un plugin sea compatible con el sistema de diagnóstico, debe implementar `getRequirements()`:

```php
public function getRequirements(array $config): array {
    return [
        'fields' => $config['fields'] ?? [], // Campos requeridos en el modelo
        'config' => ['disk', 'path']         // Llaves requeridas en plugins_config
    ];
}
```

---

## 🚀 8. Integración con el Frontend (Guía Rápida)

MK-Director estandariza la comunicación mediante un protocolo de URL predefinido:

- **Búsqueda Global**: `?q=termino`
- **Filtros**: `?filter[campo][operador]=valor` (ej: `filter[status]=A`)
- **Ordenamiento**: `?sort=-created_at` (el prefijo `-` indica descendente)
- **Paginación**: `?page=2&per_page=15`

Toda respuesta exitosa (200 OK) garantiza la presencia de la llave `data` y, en colecciones, la llave `__extraData` (sibling top-level de `data`). Post-R-PKG-024 v1.7.0 GA — single-level envelope OBLIGATORIO. Post-R-PKG-032 v1.8.0 MAJOR — pagination metadata se agrupa bajo `__extraData.pagination` (5 LengthAware keys o 3 Cursor keys); custom keys (audit_checked, request_id, etc.) siguen planas. Ver [`docs/UPGRADE_1.7_1.8.md`](../UPGRADE_1.7_1.8.md) para el migration guide completo al bumpear de v1.7.x → v1.8.0+.

---

## 💡 Consideraciones de Performance y Seguridad

1.  **`allowedIncludes`**: Siempre define qué relaciones puede pedir el frontend para evitar fugas de información.
2.  **`auto_cache`**: Úsalo para tablas con mucha lectura y poca escritura. MK-Director invalidará los tags de caché automáticamente.
3.  **`MK_DIRECTOR_DEBUG`**: Manténlo en `true` solo en local para ver el análisis de queries y tiempos de ejecución. Vive en `mk_director.debug.enabled`; en código leelo con `MkDebugConfig::enabled()`, **nunca** como `config('mk_director.debug')` en contexto booleano — esa llave es un **array**, y un array no vacío siempre es truthy (ver CHANGELOG `[UNRELEASED]`: la llave duplicada que dejaba el switch inerte).
