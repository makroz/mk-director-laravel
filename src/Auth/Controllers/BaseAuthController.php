<?php

declare(strict_types=1);

namespace Mk\Director\Auth\Controllers;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Mk\Director\Auth\Attributes\Ability;
use Mk\Director\Auth\Enums\TwoFactorPolicy;
use Mk\Director\Auth\Events\AuthEvent;
use Mk\Director\Auth\Exceptions\DpopProofException;
use Mk\Director\Auth\Exceptions\StaleCredentialsException;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Auth\Rules\NoNullCharacter;
use Mk\Director\Auth\Services\AccountStatus;
use Mk\Director\Auth\Services\EmailOtpService;
use Mk\Director\Auth\Services\InvalidRefreshTokenException;
use Mk\Director\Auth\Services\OtpVerifyResult;
use Mk\Director\Auth\Services\TokenIssuer;
use Mk\Director\Auth\Services\TotpService;
use Mk\Director\Auth\Social\AppleSigningKeyResolver;
use Mk\Director\Auth\Social\AppleTokenClient;
use Mk\Director\Auth\Social\IdTokenVerifier;
use Mk\Director\Auth\Social\SocialIdentity;
use Mk\Director\Auth\Social\SocialLoginException;
use Mk\Director\Auth\Social\SocialProviderConfigResolver;
use Mk\Director\Controllers\BaseController;

/**
 * BaseAuthController — controller abstract canónico para TODOS los scopes auth
 * de mk-director (Admin, Member, Custom, etc.).
 *
 * ============================================================
 *  Patrón R-PKG-038 + R-PKG-047 D1
 * ============================================================
 *
 * Antes de R-PKG-047, cada scope scaffoldeado por `mk:make:auth-user` emitía
 * un `AuthController` de ~500 LOC con copy-paste del 90% del código (login,
 * refresh, logout, me, forgot, reset, etc.). Bugs se fijaban en cada scope por
 * separado y el scaffolder pineaba placeholders condicionales (`{{rbacAudit*}}`,
 * `{{verifyEmailMethods}}`) que creaban N variantes distintas del mismo controller.
 *
 * R-PKG-047 colapsa este código duplicado en UNA clase abstract canónica
 * (este archivo). Cada scope scaffoldeado ahora extiende BaseAuthController y
 * solo override los 4 abstract methods + opcionalmente hooks — total ~30 LOC.
 *
 * Decisiones arquitectónicas pineadas en R-PKG-047 D1..D8:
 *   - D1: BaseAuthController canónico abstract (este archivo) + AuthController
 *         scaffoldeado per-scope = @deprecated thin wrapper (~30 LOC).
 *   - D2: Scaffolder 6 flags → 3 (login-field obligatorio + profile-fields +
 *         --verify-email opt-in). CRUD/RBAC/Status default ON.
 *   - D3: Auto-wire FileStoragePlugin via suffix :file en --profile-fields.
 *   - D4: ScopeStatus enum reemplaza is_active boolean (Active/Inactive/
 *         Suspended/Pending).
 *   - D5: login-field pineado en los artifacts del scope (StoreRequest,
 *         UpdateRequest, Resource, Data, FilterData, Migration). LoginRequest y
 *         MeRequest ya no se generan: login()/me() validan inline acá.
 *   - D6: 30 tests source-parsing + e2e SQLite in-memory (per HALLAZGO-NEW-03).
 *   - D7: Triple code review (auto judgment-day + self-review + Mario sign-off).
 *   - D8: R-G-032 sync 16+ locations (código en paquete, docs+skills+CHANGELOG
 *         en monorepo+agency cross-stack).
 *
 * ============================================================
 *  Contrato para subclases (lo que cada scope override)
 * ============================================================
 *
 * # Abstract methods (4) — pineá en la subclase:
 *
 *   protected function authModelClass(): string;       // FQCN del modelo del scope
 *   protected function authScope(): string;            // 'admin', 'member', 'tenant', etc.
 *   protected function loginField(): string;           // 'email', 'ci', 'phone', etc.
 *   protected function passwordResetTable(): string;   // 'admin_password_reset_tokens'
 *
 * # Hook methods (6) — opcionalmente override en la subclase:
 *
 *   protected function beforeLogin(Request $r, array $c): ?array
 *       Modifica las credentials antes del lookup. Si retorna `null`, rechaza el login.
 *       Default: retorna `$credentials` sin modificar.
 *
 *   protected function afterLogin(Request $r, Authenticatable $u, array $t): void
 *       Hook post-emisión de tokens (e.g. emitir audit event, analytics, etc.).
 *       Default: no-op.
 *
 *   protected function customizeLoginValidationRules(): array
 *       Reglas adicionales para el endpoint /login (e.g. `['ci' => 'regex:/^[0-9]+$/']`).
 *       Default: [].
 *
 *   protected function customizeMePayload(Authenticatable $u): array
 *       Campos adicionales a mergear dentro de `data` del /me response.
 *       Default: [].
 *
 *   protected function shouldSendResetNotification(Authenticatable $u, string $token): bool
 *       Gate pre-emisión de email de reset (test mode lo desactiva típicamente).
 *       Default: true.
 *
 *   protected function issueSessionResponse(Request $r, Authenticatable $u, ...): JsonResponse
 *       El paso único antes de emitir la sesión (login, social y 2FA, con la
 *       identidad ya probada). Override, decidí, y llamá al padre: una
 *       condición más que mira el request. Lo que depende sólo de la cuenta y
 *       tiene que cortar también los tokens vivos va en `account_checks`.
 *
 * ============================================================
 *  Compat / BC notes
 * ============================================================
 *
 * - **Envelope canónico R-PKG-024**: respuestas siguen
 *   `{success, message, data, debugMsg}` vía `BaseController::sendResponse()`.
 *
 * - **Errores canónicos R-PKG-044**: errores siguen envelope single-level con
 *   `__extraData.code` (e.g. `ERR_UNAUTHENTICATED`, `ERR_VALIDATION`) vía
 *   `BaseController::sendError()`.
 *
 * - **Sanctum v4 token parsing** (R-PKG-014 BUG-07 + R-PKG-018 BUG-NEW-26):
 *   refresh tokens tienen formato `<id>|<plaintext>`; TokenIssuer hashea solo
 *   el plaintext con SHA256 (NO bcrypt). `rotateRefreshToken()` valida scope.
 *
 * - **Anti scope-mismatch** (R-PKG-046 F9-B11): el middleware `mk.auth:{scope}`
 *   ya valida el scope; este controller como defense-in-depth re-chequea
 *   `$user->getAuthScope() === $this->authScope()` para no emitir tokens a
 *   user de otro scope.
 *
 * - **Capacidades (R-PKG-007)**: cada método público declara
 *   `#[Ability('{scope}.auth.{action}')]`. Es CATÁLOGO: `mk:discover-abilities`
 *   las siembra en la tabla de abilities, pero ninguna ruta de auth las exige
 *   —las rutas generadas no llevan `mk.ability`—. Las líneas «Ability:» de cada
 *   método nombran esa entrada del catálogo, no un check.
 *
 * - **Per-route middleware** (R-PKG-046 F9-B10): el constructor queda vacío.
 *   Las rutas protegidas pinean `mk.auth:{scope}`; las públicas, su `throttle:`.
 *   No pinear `mk.auth:{scope}` en el constructor para evitar doble-auth cuando
 *   el controller es invocado desde un managed-routes provider.
 *
 * - **`is_active` deprecated** (R-PKG-047 D4): pre-D4 `is_active` boolean se
 *   se chequeaba via `Schema::hasColumn`. Post-D4 se prefiere `ScopeStatus` enum.
 *   `userHasValidStatus()` delega en `AccountStatus` (la misma regla que
 *   aplican `mk.auth` y el refresh); sin enum ni `is_active`, deja pasar
 *   (BC para scopes que aún no migraron).
 *
 * - **No BC bridge for AuthController scaffoldeado**: el scaffolder emite
 *   thin wrappers (~30 LOC) por scope nuevo. Consumers pre-R-PKG-047 con
 *   AuthControllers ~500 LOC siguen funcionando sin cambios (los métodos
 *   heredan comportamiento idéntico). Solo NO pinean hooks nuevos.
 */
abstract class BaseAuthController extends BaseController
{
    // ============================================================
    //  4 Abstract methods — cada subclase DEBE implementar
    // ============================================================

    /**
     * FQCN del modelo del scope (e.g. `App\Modules\Admin\Models\Admin`).
     *
     * Constraint: la clase DEBE extender `Mk\Director\Auth\Models\AuthUser`
     * para que `getAuthScope()`, `getLoginField()`, `safeLogoutCurrentToken()`
     * estén disponibles.
     */
    abstract protected function authModelClass(): string;

    /**
     * Consulta para resolver la IDENTIDAD de alguien que todavía no está
     * autenticado, SIN el scope de tenant.
     *
     * 🔴 CON `tenant.fail_closed` PRENDIDO, LA BÚSQUEDA NORMAL NO ENCONTRABA A
     * NADIE: NI LOGIN, NI RECUPERACIÓN, NI PIN, NI SEGUNDO FACTOR.
     *
     * Si el modelo del scope lleva `HasTenantScope` —que es lo que aísla sus
     * LISTADOS—, `authModelClass()::query()` corre con el scope puesto y **sin
     * contexto**: en estas rutas no hay usuario del que sacar el tenant, porque
     * el tenant es justamente lo que se quiere averiguar. Con `fail_closed` el
     * scope sin contexto agrega `where 1 = 0`, o sea cero filas.
     *
     * Medido en el piloto, con el flag en `true`:
     *
     *     POST /auth/login con credenciales válidas  -> 422 «Credenciales inválidas»
     *     POST /auth/password/forgot                 -> el token no se guarda
     *     POST /auth/password/reset/code/request     -> el PIN no se encola
     *
     * 🔴 Sin error ni log: la anti-enumeración responde igual exista o no el
     * usuario, así que «no se encontró por el scope» y «no existe» son
     * indistinguibles — el peor modo de fallar que hay para depurar.
     *
     * Y hay un usuario para el que anclar el contexto no alcanza NUNCA: el
     * super-admin que crea `mk:auth:create-super-admin`, con el tenant nulo.
     *
     * ── Por qué sacar el scope es correcto y no un agujero ──────────────────
     *
     * «Quién es» es anterior a «qué puede ver». Es el mismo criterio que ya
     * obliga a resolver el `tokenable` de Sanctum fuera del scope: el guard
     * también tiene que poder contestar de quién es un token antes de saber en
     * qué tenant está.
     *
     * Y el campo de login del paquete es único GLOBALMENTE, no por tenant: el
     * `FormRequest` que emite el scaffolder valida con
     * `unique:{scopePlural},{loginField}` a secas. Un campo de login repetido
     * entre tenants ya estaba fuera del contrato antes de este cambio.
     *
     * ⚠️ Lo que este método NO afecta: todo lo que pasa DESPUÉS de autenticar.
     * El aislamiento de los listados, del CRUD y de las relaciones sigue siendo
     * el global scope, intacto. Acá se saca sólo para la pregunta «¿existe este
     * usuario?», y el `getAuthScope() !== $scope` + el hash de la contraseña
     * siguen decidiendo si entra.
     *
     * `withoutGlobalScope()` sobre un modelo que no registró el scope es un
     * no-op, así que un consumidor sin tenancy no cambia en nada.
     *
     * @return Builder<covariant \Illuminate\Database\Eloquent\Model>
     */
    protected function identityQuery()
    {
        return $this->authModelClass()::query()->withoutGlobalScope('tenant');
    }

    /**
     * Scope string para auth + middleware (e.g. 'admin', 'member', 'tenant').
     *
     * Usado por:
     *   - Capability check `#[Ability('{scope}.auth.{action}')]`.
     *   - Defense-in-depth scope validation en login/refresh/forgot/reset.
     *   - Anti scope-mismatch lookup (`$user->getAuthScope() === $scope`).
     *   - TokenIssuer::rotateRefreshToken() (segundo param `$expectedScope`).
     */
    abstract protected function authScope(): string;

    /**
     * Campo usado para login (e.g. 'email', 'ci', 'phone', 'documento').
     *
     * Default expectation: subclases con `email` se validan con `email` rule;
     * subclases con otros campos se validan con `string` rule (consumer puede
     * override vía `customizeLoginValidationRules`).
     */
    abstract protected function loginField(): string;

    /**
     * Tabla donde se persisten los tokens de password reset del scope
     * (e.g. 'admin_password_reset_tokens', 'member_password_reset_tokens').
     *
     * Convention: `{moduleNameLower}_password_reset_tokens`. La migration
     * scaffoldeada crea esta tabla con columnas `{loginField}` (UNIQUE),
     * `token` (bcrypt-hash), `created_at`. El scope la referencia vía
     * DB facade — `Schema::hasTable()` runtime check pineable.
     */
    abstract protected function passwordResetTable(): string;

    // ============================================================
    //  5 Hook methods — opcionalmente override en subclase
    // ============================================================

    /**
     * Modifica credentials antes del lookup en login().
     *
     * Casos de uso típicos:
     *   - Trim + lowercase del loginField (`trim(strtolower($c['email']))`)
     *   - Resolver username alias (`$c['username'] = $c['login'] ?? null`)
     *   - Aplicar normalización custom (e.g. E.164 para phone)
     *
     * Retorna el array `$credentials` modificado (las keys DEBEN matchear
     * el `loginField()`). Si retorna `null`, se rechaza el login con
     * 422 sin emitir audit event (failure pre-lookup).
     */
    protected function beforeLogin(Request $request, array $credentials): ?array
    {
        return $credentials;
    }

    /**
     * Hook post-emisión de tokens en login() exitoso.
     *
     * `$tokens` shape: `['access_token' => string, 'refresh_token' => string,
     *                       'user_id' => string, 'expires_in' => int]`.
     *
     * NO toca el response (ya enviado). Útil para:
     *   - Emitir audit event custom (`AuthEvent::dispatch(...)`)
     *   - Invalidate session cache pre-existente
     *   - Notificar al consumer downstream (websocket, analytics)
     */
    protected function afterLogin(Request $request, Authenticatable $user, array $tokens): void
    {
        // no-op default
    }

    /**
     * Validation rules adicionales para /login. Se mergean con el rule
     * base del loginField (string o email según tipo).
     *
     * Ejemplo override en subclase:
     *   protected function customizeLoginValidationRules(): array {
     *       return ['ci' => ['regex:/^[0-9]{6,10}$/']];  // Bolivia CI: 6-10 dígitos
     *   }
     */
    protected function customizeLoginValidationRules(): array
    {
        return [];
    }

    /**
     * Campos adicionales a mergear dentro de `data` del response /me, y del
     * usuario que devuelve el login (`issueSessionResponse`): el usuario de la
     * sesión tiene UNA forma, salga de donde salga.
     *
     * El scaffold default retorna:
     *   data: {
     *     id, name, loginField, profileFields...,  // BaseAuthController::me() default
     *     abilities: [...],                        // getEffectiveAbilities() (F7-B02)
     *     ...customizeMePayload($user),            // hook
     *   }
     *
     * Ejemplo override en subclase:
     *   protected function customizeMePayload(Authenticatable $user): array {
     *       return ['tenant_id' => $user->tenant_id ?? null];
     *   }
     */
    protected function customizeMePayload(Authenticatable $user): array
    {
        return [];
    }

    /**
     * Gate pre-emisión de email de reset en forgotPassword(). Default true.
     *
     * Útil para tests: el consumer puede override para return false e
     * inspeccionar el token generado sin enviar email real.
     *
     * El token se persiste SIEMPRE en `passwordResetTable()` antes de
     * llamar este hook — el hook controla SOLO si se emite el evento
     * `auth.password_reset.requested` que el listener de email consume.
     */
    protected function shouldSendResetNotification(Authenticatable $user, string $token): bool
    {
        return true;
    }

    // ============================================================
    //  10 Métodos públicos — los endpoints reales
    // ============================================================

    /**
     * POST /api/{scope}/auth/login
     *
     * Body: `{loginField: <value>, password: <string>}`.
     *
     * Auth: público (sin middleware mk.auth).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.login`.
     *
     * Pipeline:
     *   1. Validate loginField + password (con `customizeLoginValidationRules`).
     *   2. `beforeLogin()` hook — modificar credentials / abort.
     *   3. User lookup por `where(loginField, value).first()`.
     *   4. Defense-in-depth: `getAuthScope() === authScope()`.
     *   5. `Hash::check(password, user->password)`. Falla 3-5 → 422 genérico.
     *   6. `userHasValidStatus()` → 403 `ERR_ACCOUNT_DISABLED` con el motivo de
     *      `AccountStatus::denialReason()`. Va DESPUÉS de la contraseña: antes
     *      sería un oráculo de qué cuentas están bloqueadas.
     *   7. TokenIssuer::issueTokenPair (access ligado a su refresh, para que logout revoque ambos).
     *   8. `afterLogin()` hook.
     *   9. Return envelope canónico con tokens + user payload (incl. abilities, F7-B02).
     */
    #[Ability('{scope}.auth.login', 'Iniciar sesión en el scope {scope}')]
    public function login(Request $request): JsonResponse
    {
        $loginField = $this->loginField();
        $scope = $this->authScope();

        $baseRules = [
            $loginField => $loginField === 'email'
                ? ['required', 'email', 'max:255']
                : ['required', 'string', 'max:255'],
            'password' => ['required', 'string', new NoNullCharacter],
            // «Equipo público» (§ 3.23): el refresh vence a los 15 min sin uso.
            // Se valida acá, ANTES de la clave: un 422 después diría que acertó.
            TokenIssuer::PUBLIC_DEVICE_FIELD => ['sometimes', 'boolean'],
        ];

        $credentials = $request->validate(array_merge($baseRules, $this->customizeLoginValidationRules()));

        $credentials = $this->beforeLogin($request, $credentials);
        if ($credentials === null) {
            return $this->sendError('Credenciales inválidas.', [$loginField => []], 422, 'ERR_VALIDATION');
        }

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()
            ->where($loginField, $credentials[$loginField])
            ->first();

        // 🔴 EL BCRYPT CORRE SIEMPRE, exista o no el usuario. Antes el `||`
        // cortaba antes del `Hash::check` cuando no había usuario: un correo
        // inexistente respondía sin pagar el hash, y el reloj decía qué correos
        // tienen cuenta. Sin usuario (o sin clave, como una cuenta social) se
        // compara contra un hash descartable del mismo costo.
        $storedHash = $user ? (string) $user->getAuthPassword() : '';
        $passwordMatches = Hash::check($credentials['password'], $storedHash !== '' ? $storedHash : $this->dummyPasswordHash())
            && $storedHash !== '';

        // Defense-in-depth: user existe, scope coincide, password OK.
        if (! $user
            || $user->getAuthScope() !== $scope
            || ! $passwordMatches
        ) {
            return $this->wrongCredentialsResponse($request, $credentials[$loginField] ?? null);
        }

        // 🔴 EL ESTADO SE MIRA DESPUÉS DE LA CONTRASEÑA, Y ENTONCES SE DICE.
        // Antes corría antes del `Hash::check` y caía en el mismo «Credenciales
        // inválidas»: el dueño de un restaurante suspendido creía que se le había
        // roto la cuenta. Decir el motivo ANTES de verificar la contraseña sería
        // un oráculo (cualquiera sabría qué cuentas están bloqueadas); después,
        // quien pregunta ya probó que la cuenta es suya. Y ahora el bcrypt corre
        // también para la cuenta bloqueada: antes respondía más rápido, que era
        // el mismo oráculo por el reloj.
        if (! $this->userHasValidStatus($user)) {
            $this->dispatchAuthEventSafe('auth.login.failed', [
                'scope' => $scope,
                'login_field_value' => $credentials[$loginField] ?? null,
                'ip' => $request->ip(),
                'reason' => 'account_disabled',
            ]);

            return $this->accountDeniedResponse($user);
        }

        // 🔴 EL ÚNICO PUNTO entre «las credenciales son buenas» y «se emiten
        // tokens». Antes no existía: cualquier segunda prueba de identidad había
        // que cablearla reescribiendo `login()` entero en cada scope, y un scope
        // que se olvidara de hacerlo no daba ninguna señal.
        //
        // Devuelve null cuando el scope no pide segundo factor (la política
        // default, `off`): el login sigue exactamente como antes.
        if ($gate = $this->twoFactorGate($request, $user)) {
            return $gate;
        }

        try {
            return $this->issueSessionResponse($request, $user);
        } catch (StaleCredentialsException) {
            // La clave que se probó dejó de ser la de la cuenta mientras se la
            // verificaba (un reset que se cruzó).
            return $this->wrongCredentialsResponse($request, $credentials[$loginField] ?? null);
        }
    }

    private function wrongCredentialsResponse(Request $request, mixed $loginFieldValue): JsonResponse
    {
        $this->dispatchAuthEventSafe('auth.login.failed', [
            'scope' => $this->authScope(),
            'login_field_value' => $loginFieldValue,
            'ip' => $request->ip(),
        ]);

        return $this->sendError(
            'Credenciales inválidas.',
            [$this->loginField() => ['Credenciales inválidas.']],
            422,
            'ERR_VALIDATION',
        );
    }

    /**
     * La cuenta no autentica, con la contraseña ya probada: el motivo, y el
     * código y el estado que declaró quien negó (`AccountStatus::denial()`).
     *
     * `null` de `denial()` pasa cuando la subclase override
     * `userHasValidStatus()` y niega por su cuenta: sale el genérico.
     */
    private function accountDeniedResponse(Authenticatable $user): JsonResponse
    {
        $denial = AccountStatus::denial($user);

        return $this->sendError(
            $denial?->message ?? AccountStatus::DEFAULT_DENIAL,
            [],
            $denial?->status ?? 403,
            $denial?->code ?? AccountStatus::DEFAULT_CODE,
        );
    }

    /**
     * Emite la sesión (par de tokens) y arma el sobre del login.
     *
     * Vive aparte porque hay DOS caminos que terminan en la misma sesión: el
     * login directo y el `two-factor/challenge`. Duplicar esto dejaría al
     * segundo sin `afterLogin()`, sin el evento de auditoría o con otra forma de
     * respuesta — y un front que funciona sin 2FA y se rompe con 2FA prendido no
     * apunta a ninguna de las dos.
     *
     * 🔴 ES TAMBIÉN EL GANCHO «UNA CONDICIÓN MÁS ANTES DE EMITIR». Por acá pasan
     * el login, el login social y el desafío de 2FA, siempre DESPUÉS de probar
     * la identidad. Una subclase que necesita mirar el request además de la
     * cuenta (de qué dispositivo entra, por ejemplo) lo override, decide, y
     * llama al padre. Si la condición es sólo de la cuenta y tiene que cortar
     * también los tokens vivos, va en `mk_director.auth.account_checks`.
     *
     * @param  array<string, mixed>  $extraPayload  campos extra dentro de `data`
     * @param  array<string, mixed>  $extraData  campos para `__extraData`
     *
     * @throws StaleCredentialsException la contraseña cambió después de que el
     *                                   pedido probó quién es: cada entrada la
     *                                   traduce a su respuesta.
     */
    protected function issueSessionResponse(
        Request $request,
        Authenticatable $user,
        string $message = 'Login exitoso',
        array $extraPayload = [],
        array $extraData = [],
    ): JsonResponse {
        $scope = $this->authScope();

        // Eager-load relaciones (R-PKG-014 BUG-06 fix).
        if (method_exists($user, 'loadMissing')) {
            $user->loadMissing(['roles', 'directAbilities']);
        }

        // DPoP (§ 3.24): el par sale atado a la clave de la prueba de ESTE
        // pedido. Si el scope la exige y falta o no vale, 401 y no hay sesión.
        try {
            ['access' => $accessToken, 'refresh' => $refreshToken] = $this->tokenIssuer()->issueTokenPair($user, $request);
        } catch (DpopProofException $e) {
            return $this->dpopErrorResponse($e);
        }

        $expiresIn = $this->tokenIssuer()->accessTtlFor(TokenIssuer::idleSecondsOf($accessToken->accessToken->abilities ?? []));

        $tokens = [
            'access_token' => $accessToken->plainTextToken,
            'refresh_token' => $refreshToken,
            'user_id' => (string) $user->getAuthIdentifier(),
            'expires_in' => $expiresIn,
        ];

        $this->dispatchAuthEventSafe('auth.login.success', [
            'scope' => $scope,
            'user_id' => $tokens['user_id'],
            'ip' => $request->ip(),
        ]);

        $this->afterLogin($request, $user, $tokens);

        // PKG-NEW-15 fix (RETO fase 10b 2026-06-28): envelope canónico con
        // Resource scaffoldeado via autoTransform(). F7-B02 pinea abilities
        // flat top-level para parity con useMkAuth().hasAbility().
        $userPayload = $user->toArray();
        $userPayload['abilities'] = method_exists($user, 'getEffectiveAbilities')
            ? $user->getEffectiveAbilities()
            : [];

        // The session user is ONE shape, whichever endpoint hands it out: what the consumer adds to `me` comes with the
        // login too. Without it a front that stores the user from this response lacked those fields until it asked
        // `me` again (in a consumer: the admin's store name showed up only after a reload).
        $customized = $this->customizeMePayload($user);
        if (is_array($customized) && $customized !== []) {
            $userPayload = array_merge($userPayload, $customized);
        }

        return $this->sendResponse(array_merge([
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => 'Bearer',
            'expires_in' => $tokens['expires_in'],
            $scope => $userPayload,
        ], $extraPayload), $message, 200, $extraData);
    }

    /**
     * POST /api/{scope}/auth/refresh
     *
     * Body: `{refresh_token: <id|plaintext>}`.
     *
     * Auth: público (sin middleware mk.auth).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.refresh`.
     *
     * Sanctum v4 parsing + SHA256 hash (R-PKG-014 BUG-07 + R-PKG-018 BUG-NEW-26).
     * Anti scope-escalation: TokenIssuer::rotateRefreshToken($token, $scope).
     *
     * 401 `ERR_UNAUTHENTICATED` si el token no es un refresh token (un access
     * token no refresca) o es inválido; 401 `ERR_ACCOUNT_DISABLED` si la
     * cuenta ya no puede autenticarse (el refresh token queda revocado).
     * 401 `ERR_DPOP_REQUIRED`/`ERR_DPOP_INVALID`/`ERR_DPOP_UNBOUND` si el
     * refresh está atado a una clave y la prueba falta o es de otra (el token
     * queda intacto), o si el scope exige DPoP y el refresh está suelto (§ 3.24).
     */
    #[Ability('{scope}.auth.refresh', 'Rotar refresh token en el scope {scope}')]
    public function refresh(Request $request): JsonResponse
    {
        $scope = $this->authScope();

        $request->validate([
            'refresh_token' => ['required', 'string'],
        ]);

        $refreshToken = (string) $request->input('refresh_token');

        try {
            $result = $this->tokenIssuer()->rotateRefreshToken($refreshToken, $scope, $request);
        } catch (DpopProofException $e) {
            $this->dispatchAuthEventSafe('auth.refresh.failed', [
                'scope' => $scope,
                'ip' => $request->ip(),
                'reason' => $e->getMessage(),
            ]);

            return $this->dpopErrorResponse($e);
        } catch (InvalidRefreshTokenException $e) {
            // R-PKG-018 BUG-NEW-27 fix: capturar la excepción específica del
            // paquete ANTES del catch genérico para devolver el mensaje
            // detallado en vez del genérico.
            $this->dispatchAuthEventSafe('auth.refresh.failed', [
                'scope' => $scope,
                'ip' => $request->ip(),
                'reason' => $e->getMessage(),
            ]);

            return $this->sendError($e->getMessage(), [], $e->httpStatus ?? 401, $e->errorCode);
        }

        $this->dispatchAuthEventSafe('auth.refresh.success', [
            'scope' => $scope,
            'user_id' => $result['user_id'] ?? null,
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse([
            'access_token' => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'token_type' => 'Bearer',
            'expires_in' => $result['expires_in'],
        ], 'Refresh exitoso');
    }

    /**
     * El 401 de una prueba DPoP rechazada: el sobre de `sendError()` con
     * `__extraData.reason` (y `server_time` si falló el `iat`, para que el
     * cliente corrija su reloj). Mismo sobre que el de `mk.auth`.
     */
    private function dpopErrorResponse(DpopProofException $e): JsonResponse
    {
        $response = $this->sendError($e->getMessage(), [], 401, $e->errorCode());
        $payload = $response->getData(true);
        $payload['__extraData'] = array_merge((array) ($payload['__extraData'] ?? []), $e->extraData());

        return $response->setData($payload);
    }

    /**
     * GET /api/{scope}/auth/me
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.me`.
     *
     * F7-B02: pinea `abilities` flat top-level para parity cross-stack.
     * F2 (R-PKG-014 BUG-06): eager-load `roles` + `directAbilities` antes
     * del sendResponse para que `autoTransform()` los serialice correctamente.
     */
    #[Ability('{scope}.auth.me', 'Ver perfil autenticado en el scope {scope}')]
    public function me(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        if (method_exists($user, 'loadMissing')) {
            $user->loadMissing(['roles', 'directAbilities']);
        }

        $payload = $user->toArray();
        $payload['abilities'] = method_exists($user, 'getEffectiveAbilities')
            ? $user->getEffectiveAbilities()
            : [];

        // Estado del segundo factor, con los nombres que consume el front. El
        // secreto y los códigos de recuperación NUNCA salen: están en `$hidden`
        // del modelo base, así que `toArray()` ya no los trae, y acá se agregan
        // sólo estas dos claves. Un scope sin las columnas informa `false`/`null`,
        // que es la verdad.
        $payload['two_factor_enabled'] = $this->userHasConfirmedTwoFactor($user);
        $payload['two_factor_confirmed_at'] = $this->twoFactorConfirmedAtIso($user);

        $customized = $this->customizeMePayload($user);
        if (is_array($customized) && $customized !== []) {
            $payload = array_merge($payload, $customized);
        }

        return $this->sendResponse($payload);
    }

    /**
     * POST /api/{scope}/auth/logout
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.logout`.
     *
     * Revoca el access token actual y el refresh token de ESA sesión
     * (`safeLogoutCurrentToken()` con null-safety, R-PKG-027 PKG-NEW-08 +
     * R-PKG-014 BUG-01). Las otras sesiones del user siguen vivas.
     */
    #[Ability('{scope}.auth.logout', 'Cerrar sesión actual en el scope {scope}')]
    public function logout(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $revoked = method_exists($user, 'safeLogoutCurrentToken')
            ? $user->safeLogoutCurrentToken()
            : false;

        $this->dispatchAuthEventSafe('auth.logout', [
            'scope' => $this->authScope(),
            'user_id' => (string) $user->getAuthIdentifier(),
            'token_revoked' => $revoked,
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Sesión cerrada.');
    }

    /**
     * POST /api/{scope}/auth/logout-all
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.logout-all`.
     *
     * Revoca TODOS los tokens del user (`TokenIssuer::revokeAllTokens()`).
     * Defense-in-depth post password reset + uso multi-device.
     */
    #[Ability('{scope}.auth.logout-all', 'Cerrar todas las sesiones del usuario en {scope}')]
    public function logoutAll(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        TokenIssuer::revokeAllTokens($user);

        $this->dispatchAuthEventSafe('auth.logout_all', [
            'scope' => $this->authScope(),
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Todas las sesiones cerradas.');
    }

    /**
     * POST /api/{scope}/auth/password/forgot
     *
     * Auth: público.
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.password-forgot`.
     *
     * Anti-enumeración: si el user no existe o no es válido, retorna OK 200
     * sin hacer nada (R-PKG-027 PKG-NEW-05).
     *
     * Pipeline:
     *   1. Validate loginField.
     *   2. Lookup user.
     *   3. Validar status (ScopeStatus o `is_active` legacy).
     *   4. Generar token (Sanctum v4 formato: random 64-char string).
     *   5. Persistir en `passwordResetTable()` con `updateOrInsert`.
     *   6. Emitir evento `auth.password_reset.requested` (consumer-side
     *      listener registra el canal de notificación: email, SMS, etc.).
     */
    #[Ability('{scope}.auth.password-forgot', 'Solicitar reset de contraseña en {scope}')]
    public function forgotPassword(Request $request): JsonResponse
    {
        $loginField = $this->loginField();
        $scope = $this->authScope();
        $table = $this->passwordResetTable();

        $credentials = $request->validate([
            $loginField => $loginField === 'email'
                ? ['required', 'email', 'max:255']
                : ['required', 'string', 'max:255'],
        ]);

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()
            ->where($loginField, $credentials[$loginField])
            ->first();

        // Genera token (Sanctum v4 formato: random 64-char string).
        //
        // [SECURITY] El hash se paga ANTES de saber si la cuenta existe: pagado
        // sólo para una cuenta real, el reloj la delataba.
        $token = bin2hex(random_bytes(32));
        $tokenHash = Hash::make($token);

        // Anti-enumeración: si no existe o no es válido, retornar OK sin hacer nada.
        if (! $user
            || $user->getAuthScope() !== $scope
            || ! $this->userHasValidStatus($user)
        ) {
            return $this->sendResponse(
                null,
                "Si el {$loginField} existe, recibirá un enlace para reset.",
            );
        }

        if (Schema::hasTable($table)) {
            DB::table($table)->updateOrInsert(
                [$loginField => $credentials[$loginField]],
                [
                    'token' => $tokenHash,
                    'created_at' => now(),
                ],
            );
        }

        if ($this->shouldSendResetNotification($user, $token)) {
            $this->dispatchAuthEventSafe('auth.password_reset.requested', [
                'scope' => $scope,
                'user_id' => (string) $user->getAuthIdentifier(),
                'token' => $token,  // plaintext para que el listener lo envíe al canal
                'ip' => $request->ip(),
            ]);
        }

        return $this->sendResponse(
            null,
            "Si el {$loginField} existe, recibirá un enlace para reset.",
        );
    }

    /**
     * POST /api/{scope}/auth/password/reset
     *
     * Auth: público.
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.password-reset`.
     *
     * Pipeline:
     *   1. Validate loginField + token + password (confirmed, min 8).
     *   2. Lookup record en `passwordResetTable()`.
     *   3. Validar token (Hash::check) + exp (60 min default).
     *   4. Lookup user + validar status + scope.
     *   5. Transaction: delete record (si otra request ya lo borró, 422) + update password + delete all tokens.
     *   6. Emitir evento `auth.password_reset.success`.
     */
    #[Ability('{scope}.auth.password-reset', 'Aplicar reset de contraseña con token en {scope}')]
    public function resetPassword(Request $request): JsonResponse
    {
        $loginField = $this->loginField();
        $scope = $this->authScope();
        $table = $this->passwordResetTable();
        $tokenTtlSeconds = (int) config('mk_director.auth.password_reset.ttl_seconds', 3600);

        $data = $request->validate([
            $loginField => $loginField === 'email'
                ? ['required', 'email', 'max:255']
                : ['required', 'string', 'max:255'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', new NoNullCharacter, 'min:8', 'max:255', 'confirmed'],
        ]);

        if (! Schema::hasTable($table)) {
            return $this->sendError('Token inválido o expirado.', [], 422, 'ERR_VALIDATION');
        }

        $record = DB::table($table)
            ->where($loginField, $data[$loginField])
            ->first();

        // [SECURITY] El `check` corre también sin registro: si no, el reloj dice
        // qué cuentas pidieron un reset.
        $tokenMatches = Hash::check($data['token'], $record->token ?? $this->dummyPasswordHash());

        if (! $record
            || ! $tokenMatches
            || (time() - strtotime((string) $record->created_at)) > $tokenTtlSeconds
        ) {
            return $this->sendError('Token inválido o expirado.', [], 422, 'ERR_VALIDATION');
        }

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()
            ->where($loginField, $data[$loginField])
            ->first();

        if (! $user
            || $user->getAuthScope() !== $scope
            || ! $this->userHasValidStatus($user)
        ) {
            return $this->sendError('Token inválido o expirado.', [], 422, 'ERR_VALIDATION');
        }

        // [SECURITY] El borrado decide quién usa el token: dos requests
        // simultáneas lo leyeron válido, y sólo una borra la fila.
        $spent = DB::transaction(function () use ($user, $loginField, $data, $table, $record): bool {
            $deleted = DB::table($table)
                ->where($loginField, $data[$loginField])
                ->where('token', $record->token)
                ->delete();

            if ($deleted === 0) {
                return false;
            }

            $user->setAuthPassword((string) $data['password']);
            TokenIssuer::revokeAllTokens($user);

            return true;
        });

        if (! $spent) {
            return $this->sendError('Token inválido o expirado.', [], 422, 'ERR_VALIDATION');
        }

        $this->dispatchAuthEventSafe('auth.password_reset.success', [
            'scope' => $scope,
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Contraseña actualizada.');
    }

    /**
     * POST /api/{scope}/auth/password/change
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.password-change`.
     *
     * Cambia la contraseña del user autenticado verificando la contraseña actual
     * + opcionalmente invalida todos los tokens (config `password_change.revoke_other_sessions`,
     * default true).
     *
     * [SECURITY] Con un tope de intentos por CUENTA (`rate_limits.password_change`):
     * sin él, quien tiene un token robado adivina la clave actual sin freno y se
     * queda con la cuenta. Vive acá y no en la ruta para que cubra también a los
     * scopes ya generados. Responde el mismo 429 que las rutas con `throttle:`.
     */
    #[Ability('{scope}.auth.password-change', 'Cambiar contraseña del usuario autenticado en {scope}')]
    public function changePassword(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $this->throttlePasswordChange($user);

        $data = $request->validate([
            'current_password' => ['required', 'string', new NoNullCharacter],
            'password' => ['required', 'string', new NoNullCharacter, 'min:8', 'max:255', 'confirmed'],
        ]);

        $revokeOthers = (bool) config('mk_director.auth.password_change.revoke_other_sessions', true);

        // 🔴 La clave actual se prueba contra lo que el pedido leyó al entrar, y
        // se guarda la nueva sólo si con la fila tomada sigue siendo esa: si no,
        // un cambio que se cruza con un reset pisaba la clave del reset, y quien
        // tenía la vieja se quedaba con la cuenta.
        $changed = Hash::check($data['current_password'], (string) $user->getAuthPassword())
            && TokenIssuer::withUserLocked($user, function (?Model $row) use ($user, $data, $revokeOthers): bool {
                if (TokenIssuer::passwordChanged($user, $row)) {
                    return false;
                }

                $user->setAuthPassword((string) $data['password']);

                if ($revokeOthers) {
                    $this->revokeOtherTokens($user);
                }

                return true;
            });

        if (! $changed) {
            return $this->sendError(
                'Contraseña actual incorrecta.',
                ['current_password' => ['Contraseña actual incorrecta.']],
                422,
                'ERR_VALIDATION',
            );
        }

        $this->dispatchAuthEventSafe('auth.password_changed', [
            'scope' => $this->authScope(),
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Contraseña actualizada.');
    }

    /**
     * POST /api/{scope}/auth/password/code/request
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.password-code-request`.
     *
     * Spec: 2026-07-15-profile-edit-password-otp, ADR-2 + ADR-3 (design.md).
     *
     * Solicita un código OTP por email para cambiar la contraseña del user
     * autenticado (alternativa a `password/change`, que pide la contraseña
     * actual). Thin: delega TODA la mecánica de generar/hashear/persistir/
     * throttle a `EmailOtpService` — este método solo orquesta.
     *
     * `identifier` (R1, design.md): se usa `getAuthIdentifier()` (el id del
     * user), NO el valor de `loginField()`. Decisión pineada en esta tarea:
     * el endpoint YA está autenticado (no hace falta un lookup por
     * loginField como en `forgotPassword()`), y el id es estable aunque el
     * email cambie a mitad de flujo (ADR-5 widened profile permite editar
     * email) — evita que un cambio de email invalide un código en vuelo o
     * cause una colisión de identifier entre cuentas.
     *
     * Respuesta genérica (no filtra estado interno): 200 con `expires_at`
     * SIEMPRE que el user esté autenticado y no esté throttled.
     */
    #[Ability('{scope}.auth.password-code-request', 'Solicitar código de cambio de contraseña en {scope}')]
    public function requestPasswordCode(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $scope = $this->authScope();
        $identifier = (string) $user->getAuthIdentifier();

        if ($this->emailOtpService()->isRequestThrottled($scope, 'password_change', $identifier)) {
            return $this->sendError(
                'Demasiadas solicitudes. Espere antes de volver a intentar.',
                [],
                429,
                'ERR_THROTTLED',
            );
        }

        $result = $this->emailOtpService()->issue($scope, 'password_change', $identifier);

        $this->dispatchAuthEventSafe('auth.password_change_code.requested', [
            'scope' => $scope,
            'user_id' => (string) $user->getAuthIdentifier(),
            'code' => $result->plainCode,  // plaintext — SOLO viaja acá, el listener lo envía por email.
            'expires_at' => $result->expiresAt->toIso8601String(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(
            ['expires_at' => $result->expiresAt->toIso8601String()],
            'Código enviado.',
        );
    }

    /**
     * POST /api/{scope}/auth/password/code/confirm
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.password-code-confirm`.
     *
     * Spec: 2026-07-15-profile-edit-password-otp, ADR-2 + ADR-3 (design.md).
     *
     * Body: `{code, password, password_confirmation}`. NO pide
     * `current_password` — el PIN reemplaza esa prueba en este flujo.
     * `EmailOtpService::verify()` es el único lugar que decide el veredicto;
     * este método solo mapea el enum a códigos HTTP.
     */
    #[Ability('{scope}.auth.password-code-confirm', 'Confirmar código y cambiar contraseña en {scope}')]
    public function confirmPasswordCode(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $data = $request->validate([
            'code' => ['required', 'string'],
            'password' => ['required', 'string', new NoNullCharacter, 'min:8', 'max:255', 'confirmed'],
        ]);

        $scope = $this->authScope();
        $identifier = (string) $user->getAuthIdentifier();

        $verdict = $this->emailOtpService()->verify($scope, 'password_change', $identifier, $data['code']);

        if ($verdict !== OtpVerifyResult::Confirmed) {
            return match ($verdict) {
                OtpVerifyResult::Expired => $this->sendError(
                    'Código expirado.',
                    [],
                    410,
                    'ERR_CODE_EXPIRED',
                ),
                OtpVerifyResult::Locked => $this->sendError(
                    'Demasiados intentos. Solicite un nuevo código.',
                    [],
                    423,
                    'ERR_CODE_LOCKED',
                ),
                // Invalid | NotFound → mensaje genérico, sin distinguir el motivo
                // (anti-oracle: no filtrar si el código nunca existió, ya expiró
                // por otra vía, o fue consumido).
                default => $this->sendError(
                    'Código inválido.',
                    ['code' => ['Código inválido.']],
                    422,
                    'ERR_VALIDATION',
                ),
            };
        }

        $revokeOthers = (bool) config('mk_director.auth.password_change.revoke_other_sessions', true);

        DB::transaction(function () use ($user, $data, $revokeOthers) {
            $user->setAuthPassword((string) $data['password']);

            if ($revokeOthers) {
                $this->revokeOtherTokens($user);
            }
        });

        $this->dispatchAuthEventSafe('auth.password_changed', [
            'scope' => $scope,
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Contraseña actualizada.');
    }

    /**
     * POST /api/{scope}/auth/password/reset/code/request
     *
     * Auth: público (flujo NO autenticado — "olvidé mi contraseña").
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.password-reset-code-request`.
     *
     * Spec: 2026-07-15-profile-edit-password-otp, forgot-vía-OTP.
     *
     * Variante OTP del `forgotPassword()` clásico (que manda un token largo).
     * Reusa `EmailOtpService` con `purpose='password_reset'` para emitir un PIN
     * de 6 dígitos. A diferencia de `requestPasswordCode()` (autenticado, el
     * identifier sale del token), acá el user NO está autenticado: se resuelve
     * por `loginField()` y el `identifier` del OTP es su id estable.
     *
     * [SECURITY] Anti-enumeración: SIEMPRE responde 200 con el MISMO mensaje
     * genérico —exista o no el user, esté o no throttled a nivel servicio— para
     * no filtrar qué cuentas existen. El abuso por IP lo corta el `throttle:`
     * de ruta (que devuelve 429 por IP, sin distinguir cuenta).
     */
    #[Ability('{scope}.auth.password-reset-code-request', 'Solicitar código de reset de contraseña en {scope}')]
    public function requestPasswordResetCode(Request $request): JsonResponse
    {
        $loginField = $this->loginField();
        $scope = $this->authScope();

        $credentials = $request->validate([
            $loginField => $loginField === 'email'
                ? ['required', 'email', 'max:255']
                : ['required', 'string', 'max:255'],
        ]);

        $genericOk = fn (): JsonResponse => $this->sendResponse(
            null,
            "Si el {$loginField} existe, recibirá un código para restablecer su contraseña.",
        );

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()
            ->where($loginField, $credentials[$loginField])
            ->first();

        if (! $user
            || $user->getAuthScope() !== $scope
            || ! $this->userHasValidStatus($user)
        ) {
            $this->spendPasswordHash();

            return $genericOk();
        }

        $identifier = (string) $user->getAuthIdentifier();

        // Throttle silencioso: no filtra que la cuenta existe (no 429 acá).
        if ($this->emailOtpService()->isRequestThrottled($scope, 'password_reset', $identifier)) {
            $this->spendPasswordHash();

            return $genericOk();
        }

        $result = $this->emailOtpService()->issue($scope, 'password_reset', $identifier);

        $this->dispatchAuthEventSafe('auth.password_reset_code.requested', [
            'scope' => $scope,
            'user_id' => $identifier,
            'code' => $result->plainCode,  // plaintext — SOLO viaja acá, el listener lo envía por email.
            'expires_at' => $result->expiresAt->toIso8601String(),
            'ip' => $request->ip(),
        ]);

        return $genericOk();
    }

    /**
     * POST /api/{scope}/auth/password/reset/code/confirm
     *
     * Auth: público (flujo NO autenticado).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.password-reset-code-confirm`.
     *
     * Body: `{<loginField>, code, password, password_confirmation}`. Verifica el
     * PIN vía `EmailOtpService::verify(purpose='password_reset')` y, si es
     * válido, setea el nuevo password y revoca TODOS los tokens del user (es un
     * reset: cerrar sesión en todos lados). `verify()` es la única fuente del
     * veredicto; este método solo mapea a HTTP.
     *
     * [SECURITY] Anti-enumeración + anti-oracle: un user inexistente o inválido,
     * un código incorrecto, uno vencido y uno bloqueado por intentos dan el MISMO
     * 422, con el mismo mensaje y el mismo costo de hash. El 410 y el 423 de
     * `confirmPasswordCode()` acá no existen: sólo una cuenta real puede tener un
     * código vencido o bloqueado, así que la delataban.
     */
    #[Ability('{scope}.auth.password-reset-code-confirm', 'Confirmar código de reset y cambiar contraseña en {scope}')]
    public function confirmPasswordResetCode(Request $request): JsonResponse
    {
        $loginField = $this->loginField();
        $scope = $this->authScope();

        $data = $request->validate([
            $loginField => $loginField === 'email'
                ? ['required', 'email', 'max:255']
                : ['required', 'string', 'max:255'],
            'code' => ['required', 'string'],
            'password' => ['required', 'string', new NoNullCharacter, 'min:8', 'max:255', 'confirmed'],
        ]);

        $invalid = fn (): JsonResponse => $this->sendError(
            'Código inválido o expirado. Revise el código o solicite uno nuevo.',
            ['code' => ['Código inválido o expirado. Revise el código o solicite uno nuevo.']],
            422,
            'ERR_VALIDATION',
        );

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()
            ->where($loginField, $data[$loginField])
            ->first();

        if (! $user
            || $user->getAuthScope() !== $scope
            || ! $this->userHasValidStatus($user)
        ) {
            $this->spendPasswordHash();

            return $invalid();
        }

        $identifier = (string) $user->getAuthIdentifier();
        $verdict = $this->emailOtpService()->verify($scope, 'password_reset', $identifier, $data['code']);

        if ($verdict !== OtpVerifyResult::Confirmed) {
            // `Invalid` ya comparó el código; los demás veredictos no.
            if ($verdict !== OtpVerifyResult::Invalid) {
                $this->spendPasswordHash();
            }

            return $invalid();
        }

        DB::transaction(function () use ($user, $data) {
            $user->setAuthPassword((string) $data['password']);

            // Reset = cerrar sesión en TODOS lados (no hay currentAccessToken
            // en el flujo no-autenticado).
            TokenIssuer::revokeAllTokens($user);
        });

        $this->dispatchAuthEventSafe('auth.password_reset.success', [
            'scope' => $scope,
            'user_id' => $identifier,
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Contraseña actualizada.');
    }

    /**
     * GET /api/{scope}/auth/email/verify/{id}/{hash}
     *
     * Auth: signed URL (sin middleware mk.auth; verificación via `hasValidSignature()`).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.email-verify`.
     *
     * Solo aplicable cuando `loginField() === 'email'` (MustVerifyEmail interface).
     * Marcar `email_verified_at = now()` y refrescar user.
     */
    #[Ability('{scope}.auth.email-verify', 'Verificar email del usuario en {scope}')]
    public function verifyEmail(Request $request, string $id, string $hash): JsonResponse
    {
        if (! $request->hasValidSignature()) {
            return $this->sendError('Firma inválida.', [], 403, 'ERR_FORBIDDEN');
        }

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()->find($id);

        if (! $user || $user->getAuthScope() !== $this->authScope()) {
            return $this->sendError('Usuario no encontrado.', [], 404, 'ERR_NOT_FOUND');
        }

        if (! method_exists($user, 'getEmailForVerification')) {
            return $this->sendError(
                'Verificación de email no aplicable a este scope (loginField != email).',
                [],
                422,
                'ERR_VALIDATION',
            );
        }

        $expectedHash = sha1((string) $user->getEmailForVerification());
        if (! hash_equals($expectedHash, (string) $hash)) {
            return $this->sendError('Hash inválido.', [], 403, 'ERR_FORBIDDEN');
        }

        if (method_exists($user, 'markEmailAsVerified') && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return $this->sendResponse(true, 'Email verificado.');
    }

    /**
     * POST /api/{scope}/auth/email/resend
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.email-resend`.
     *
     * Reenvía el email de verificación. Rate limit aplicado per-route
     * (`throttle:3,1` default).
     */
    #[Ability('{scope}.auth.email-resend', 'Reenviar email de verificación en {scope}')]
    public function resendVerification(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        if (method_exists($user, 'hasVerifiedEmail') && $user->hasVerifiedEmail()) {
            return $this->sendError('El email ya fue verificado.', [], 422, 'ERR_VALIDATION');
        }

        if (! method_exists($user, 'sendEmailVerificationNotification')) {
            return $this->sendError(
                'Reenvío de verificación no aplicable a este scope (loginField != email).',
                [],
                422,
                'ERR_VALIDATION',
            );
        }

        $user->sendEmailVerificationNotification();

        $this->dispatchAuthEventSafe('auth.email_verification_resent', [
            'scope' => $this->authScope(),
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Email de verificación enviado.');
    }

    // ============================================================
    //  Login con Google y Apple (ID token) — DEVELOPER_GUIDE § 3.22
    // ============================================================

    /** Tabla del vínculo (provider, subject) → usuario del scope. */
    protected const SOCIAL_IDENTITIES_TABLE = 'mk_social_identities';

    /**
     * POST /api/{scope}/auth/social/{provider}   (`google` | `apple`)
     *
     * Body: `{id_token: <string>, nonce?: <string>}`. `nonce` es el valor
     * CRUDO que generó el cliente; sólo se mira con Apple (§ 3.22.3).
     *
     * 🔴 OPT-IN: ninguna ruta generada apunta acá. El scope la tiene sólo si el
     * consumer la agrega a sus rutas (receta en § 3.22.1).
     *
     * Pipeline:
     *   1. Client ids del proveedor para este scope, del
     *      {@see SocialProviderConfigResolver} (la base del consumer, o config).
     *      Vacío → 403 `ERR_SOCIAL_PROVIDER_DISABLED`, sin mirar el token.
     *   2. {@see IdTokenVerifier}: firma, emisor, audiencia, vigencia, nonce.
     *      Falla → 401 `ERR_SOCIAL_TOKEN_INVALID` (mensaje genérico; el motivo
     *      va al evento `auth.login.failed`). Sin claves del proveedor → 503.
     *   3. Usuario vinculado por `(scope, provider, sub)`. Si no hay,
     *      {@see resolveSocialUser()}: el consumer vincula o crea. Nadie → 404
     *      `ERR_SOCIAL_ACCOUNT_NOT_FOUND`.
     *   4. De acá en adelante, EXACTAMENTE el login con contraseña: estado de
     *      la cuenta (403), segundo factor del scope, y la misma sesión de
     *      {@see issueSessionResponse()}.
     */
    #[Ability('{scope}.auth.social-login', 'Iniciar sesión con Google o Apple en {scope}')]
    public function socialLogin(Request $request, string $provider): JsonResponse
    {
        $scope = $this->authScope();

        $data = $request->validate([
            'id_token' => ['required', 'string', 'max:8192'],
            'nonce' => ['nullable', 'string', 'max:255'],
            // Sólo Apple: el `authorization.code` de su respuesta. Con la clave
            // configurada se canjea para poder revocar al borrar la cuenta.
            'authorization_code' => ['nullable', 'string', 'max:2048'],
            // El `redirectURI` con el que el front abrió Apple: el código queda
            // atado a él y Apple lo pide de nuevo en el canje. Una app nativa no tiene.
            'redirect_uri' => ['nullable', 'string', 'url', 'max:2048'],
            // «Equipo público» (§ 3.23.6). Se valida acá, antes de vincular nada.
            TokenIssuer::PUBLIC_DEVICE_FIELD => ['sometimes', 'boolean'],
        ]);

        try {
            $identity = $this->idTokenVerifier()->verify(
                $provider,
                $data['id_token'],
                $this->socialProviderConfigResolver()->clientIds($scope, $provider),
                $data['nonce'] ?? null,
            );
        } catch (SocialLoginException $e) {
            return $this->socialLoginError($request, $provider, $e);
        }

        $user = $this->findLinkedSocialUser($identity)
            ?? DB::transaction(function () use ($request, $identity) {
                $user = $this->resolveSocialUser($request, $identity);
                if ($user !== null) {
                    $this->linkSocialIdentity($user, $identity);
                }

                return $user;
            });

        if ($user === null) {
            return $this->socialAccountNotFound();
        }

        if (! $this->userHasValidStatus($user)) {
            $this->dispatchAuthEventSafe('auth.login.failed', [
                'scope' => $scope,
                'provider' => $provider,
                'ip' => $request->ip(),
                'reason' => 'account_disabled',
            ]);

            return $this->accountDeniedResponse($user);
        }

        if ($provider === 'apple' && ($data['authorization_code'] ?? '') !== '') {
            $this->storeAppleRefreshToken($identity, $data['authorization_code'], $data['redirect_uri'] ?? null);
        }

        if ($gate = $this->twoFactorGate($request, $user)) {
            return $gate;
        }

        // El proveedor dijo quién es, no la contraseña: si cambió en el medio, entra igual.
        $request->attributes->set(TokenIssuer::WITHOUT_PASSWORD_ATTRIBUTE, true);

        try {
            return $this->issueSessionResponse($request, $user);
        } catch (StaleCredentialsException) {
            // La cuenta se borró mientras entraba.
            return $this->socialAccountNotFound();
        }
    }

    private function socialAccountNotFound(): JsonResponse
    {
        return $this->sendError('No hay una cuenta vinculada a este acceso.', [], 404, 'ERR_SOCIAL_ACCOUNT_NOT_FOUND');
    }

    /**
     * Canjea el código de Apple y guarda el refresh token, CIFRADO, en el
     * vínculo: sin ese token no hay cómo revocar al borrar la cuenta
     * ({@see revokeSocialAccess()}).
     *
     * 🔴 Nunca frena el login: si no hay clave, o Apple no canjea, la persona
     * entra igual y queda en el log. Lo que se pierde es poder revocar, no la
     * sesión.
     */
    private function storeAppleRefreshToken(SocialIdentity $identity, string $code, ?string $redirectUri): void
    {
        $clientId = $identity->claims['aud'] ?? null;

        try {
            // Adentro del try también la clave: una que no se puede descifrar
            // (la APP_KEY rotada) no puede convertir el login en un 500.
            $key = $this->appleSigningKeyResolver()->forScope($this->authScope());

            if ($key === null || ! is_string($clientId) || $clientId === '') {
                return;
            }

            $token = $this->appleTokenClient()->exchangeCode($key, $clientId, $code, $redirectUri);
        } catch (\Throwable $e) {
            Log::warning('mk.auth.apple.code_exchange_failed', ['scope' => $this->authScope(), 'error' => $e->getMessage()]);

            return;
        }

        DB::table(self::SOCIAL_IDENTITIES_TABLE)
            ->where('auth_scope', $this->authScope())
            ->where('provider', 'apple')
            ->where('subject', $identity->subject)
            ->update(['client_id' => $clientId, 'refresh_token' => Crypt::encryptString($token), 'updated_at' => now()]);
    }

    /**
     * VINCULAR Google o Apple a la cuenta de la sesión:
     * `POST {prefix}/me/social/{provider}` con `mk.auth:{scope}`.
     *
     * Para quien ya tiene cuenta y quiere entrar también con el proveedor: sin
     * esto, `socialLogin` con su correo cae en {@see createSocialUser()} y el
     * consumer no tiene a quién darle el acceso.
     *
     * Body: `{id_token, nonce?, authorization_code?, redirect_uri?}` más UNA
     * prueba de que la persona es la dueña. El token se verifica igual que en
     * {@see socialLogin()}.
     *
     * 🔴 POR QUÉ HAY PRUEBA: un vínculo es una puerta nueva a la cuenta, y con
     * un access token robado alcanzaría para dejar el Google del ladrón adentro
     * para siempre. La prueba depende de la cuenta ({@see socialLinkProof()}):
     *
     * - Con contraseña: `current_password`, como `changePassword`. Se mira
     *   ANTES del token, como siempre.
     * - Sin contraseña y con el correo VERIFICADO: `code`, el que mandó
     *   {@see requestSocialLinkCode()} a ese correo.
     * - Sin contraseña y sin correo verificado: volver a entrar en el momento
     *   con un proveedor que ya tiene vinculado (`reauth_provider`,
     *   `reauth_id_token`, y con Apple `reauth_nonce`), con un token de hace
     *   {@see SOCIAL_REAUTH_MAX_AGE_SECONDS} segundos o menos.
     *
     * Mario, 2026-11-13: «el codigo al correo, si no tiene, ya la otra opcion».
     * Con correo verificado el código es EL camino: volver a entrar no alcanza.
     * Una prueba que no es la de la cuenta → 422 `ERR_VALIDATION` que dice cuál.
     *
     * Sin contraseña, el token NUEVO se verifica antes que la prueba: un token
     * malo del proveedor nuevo no le cuesta un intento al código. El código se
     * gasta en la misma transacción que guarda el vínculo.
     *
     * Esto nunca pone una contraseña: la cuenta sigue sin clave.
     *
     * - Identidad de OTRA cuenta del scope → 409 `ERR_SOCIAL_ALREADY_LINKED`, sin
     *   moverla. De esta misma → 200 (idempotente). De una cuenta que ya no
     *   existe → se reasigna, como en el login.
     * - El email del proveedor no tiene que coincidir con el de la cuenta.
     * - Apple con `authorization_code` y la clave → se canjea y se guarda el
     *   refresh token, como en el login (§ 3.22.5).
     *
     * 🔴 OPT-IN: ninguna ruta generada apunta acá (DEVELOPER_GUIDE § 3.22.6).
     * Responde `{social_providers}`: los proveedores vinculados de la cuenta.
     */
    #[Ability('{scope}.auth.social-link', 'Vincular Google o Apple a la cuenta en {scope}')]
    public function linkSocialAccount(Request $request, string $provider): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $proof = $this->socialLinkProof($user);

        $data = $request->validate([
            'id_token' => ['required', 'string', 'max:8192'],
            'nonce' => ['nullable', 'string', 'max:255'],
            'authorization_code' => ['nullable', 'string', 'max:2048'],
            'redirect_uri' => ['nullable', 'string', 'url', 'max:2048'],
            'current_password' => [$proof === 'password' ? 'required' : 'nullable', 'string', new NoNullCharacter],
            'code' => ['nullable', 'string', 'max:32'],
            'reauth_provider' => ['nullable', 'string', 'max:32'],
            'reauth_id_token' => ['nullable', 'string', 'max:8192'],
            'reauth_nonce' => ['nullable', 'required_if:reauth_provider,apple', 'string', 'max:255'],
        ]);

        if ($proof === 'password' && ! Hash::check($data['current_password'], (string) $user->getAuthPassword())) {
            return $this->socialLinkProofRefused($proof);
        }

        $code = (string) ($data['code'] ?? '');
        if ($proof === 'code' && $code === '') {
            $message = 'Tu cuenta no tiene contraseña: pedí el código que te mandamos al correo para vincular.';

            return $this->sendError($message, ['code' => [$message]], 422, 'ERR_VALIDATION');
        }

        if ($proof === 'reauth' && (($data['reauth_provider'] ?? '') === '' || ($data['reauth_id_token'] ?? '') === '')) {
            return $this->invalidSocialReauth();
        }

        try {
            $identity = $this->idTokenVerifier()->verify(
                $provider,
                $data['id_token'],
                $this->socialProviderConfigResolver()->clientIds($this->authScope(), $provider),
                $data['nonce'] ?? null,
            );
        } catch (SocialLoginException $e) {
            return $this->socialLoginError($request, $provider, $e);
        }

        if ($proof === 'reauth' && ! $this->acceptsSocialReauth($user, $data)) {
            return $this->invalidSocialReauth();
        }

        $identifier = (string) $user->getAuthIdentifier();

        if ($proof === 'code') {
            $verdict = $this->emailOtpService()->reserveAttempt($this->authScope(), 'social_link', $identifier, $code);
            if ($verdict !== OtpVerifyResult::Confirmed) {
                return $this->socialLinkCodeVerdictResponse($verdict);
            }
        }

        $owner = $this->findLinkedSocialUser($identity);

        if ($owner !== null && (string) $owner->getAuthIdentifier() !== $identifier) {
            return $this->sendError(
                'Ese acceso ya está vinculado a otra cuenta.',
                [],
                409,
                'ERR_SOCIAL_ALREADY_LINKED',
            );
        }

        // 🔴 CON LA FILA DEL USUARIO TOMADA y la sesión todavía abierta: el vínculo es
        // otra forma de entrar, y un reset que se cruzó ya le sacó la suya a quien
        // tenía la contraseña vieja. Sin eso el vínculo quedaba, y con él la entrada.
        //
        // El código y el vínculo van juntos: si guardar el vínculo falla, el
        // código no queda gastado; si otra request ganó el código, no se vincula.
        $linked = TokenIssuer::withUserLocked($user, fn (?Model $row): bool => TokenIssuer::sessionStillOpen($user, $row) && DB::transaction(function () use ($proof, $identifier, $code, $owner, $user, $identity): bool {
            if ($proof === 'code' && ! $this->emailOtpService()->consume($this->authScope(), 'social_link', $identifier, $code)) {
                return false;
            }

            if ($owner === null) {
                $this->linkSocialIdentity($user, $identity);
            }

            return true;
        }));

        if (! $linked) {
            return $this->socialLinkProofRefused($proof);
        }

        if ($provider === 'apple' && ($data['authorization_code'] ?? '') !== '') {
            $this->storeAppleRefreshToken($identity, $data['authorization_code'], $data['redirect_uri'] ?? null);
        }

        return $this->sendResponse(['social_providers' => $this->linkedSocialProviders($user)], 'Listo, quedó vinculado.');
    }

    /**
     * Cuánto puede tener el token de «volver a entrar» ({@see linkSocialAccount()}):
     * su `iat` no puede ser de hace más que esto. Es lo que tarda alguien en
     * tocar «Entrar con Google» y después el proveedor nuevo; más que eso ya
     * no es «en el momento», es un token que estaba guardado en algún lado.
     */
    protected const SOCIAL_REAUTH_MAX_AGE_SECONDS = 300;

    /**
     * POST /api/{scope}/auth/me/social/{provider}/code   con `mk.auth:{scope}`.
     *
     * Manda al correo de la cuenta el código para {@see linkSocialAccount()}.
     * Sólo para una cuenta SIN contraseña cuyo correo GARANTIZÓ un proveedor
     * vinculado ({@see socialLinkProof()}):
     *
     * - Con contraseña → 409 `ERR_SOCIAL_HAS_PASSWORD`: vincula con ella.
     * - Sin ese correo → 409 `ERR_SOCIAL_NO_VERIFIED_EMAIL`: vuelve a entrar
     *   con un acceso vinculado.
     * - Proveedor apagado o desconocido → 403 `ERR_SOCIAL_PROVIDER_DISABLED`.
     * - Otro pedido dentro de la ventana → 429 `ERR_THROTTLED`.
     *
     * Mismo `EmailOtpService`, TTL, intentos y ventana que el código de
     * `password_change` ({@see requestPasswordCode()}), con `purpose`
     * `social_link` y el id de la cuenta como identifier. Emite
     * `auth.social_link_code.requested` con `{scope, user_id, provider, code,
     * expires_at, ip}`: el consumer manda el correo desde su listener.
     *
     * 🔴 OPT-IN, como vincular (DEVELOPER_GUIDE § 3.22.6).
     */
    #[Ability('{scope}.auth.social-link-code', 'Pedir el código para vincular Google o Apple en {scope}')]
    public function requestSocialLinkCode(Request $request, string $provider): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $proof = $this->socialLinkProof($user);

        if ($proof === 'password') {
            return $this->sendError('Tu cuenta tiene contraseña: usala para vincular.', [], 409, 'ERR_SOCIAL_HAS_PASSWORD');
        }

        if ($proof === 'reauth') {
            return $this->sendError(
                'Tu correo no es el que te verificó Google o Apple: para vincular, volvé a entrar con un acceso que ya tengas vinculado.',
                [],
                409,
                'ERR_SOCIAL_NO_VERIFIED_EMAIL',
            );
        }

        if ($this->socialProviderConfigResolver()->clientIds($this->authScope(), $provider) === []) {
            return $this->sendError('Este acceso no está disponible.', [], 403, 'ERR_SOCIAL_PROVIDER_DISABLED');
        }

        $scope = $this->authScope();
        $identifier = (string) $user->getAuthIdentifier();

        if ($this->emailOtpService()->isRequestThrottled($scope, 'social_link', $identifier)) {
            return $this->sendError(
                'Demasiadas solicitudes. Espere antes de volver a intentar.',
                [],
                429,
                'ERR_THROTTLED',
            );
        }

        $result = $this->emailOtpService()->issue($scope, 'social_link', $identifier);

        $this->dispatchAuthEventSafe('auth.social_link_code.requested', [
            'scope' => $scope,
            'user_id' => $identifier,
            'provider' => $provider,
            'code' => $result->plainCode,  // plaintext — SOLO viaja acá, el listener lo envía por email.
            'expires_at' => $result->expiresAt->toIso8601String(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(
            ['expires_at' => $result->expiresAt->toIso8601String()],
            'Código enviado.',
        );
    }

    /**
     * Qué prueba pide vincular a esta cuenta: `password` (tiene contraseña),
     * `code` (no tiene, y su correo es uno que GARANTIZÓ un proveedor ya
     * vinculado) o `reauth` (volver a entrar con un acceso vinculado).
     *
     * 🔴 «Verificado» NO alcanza (2026-11-13, un verificador lo reprodujo): una
     * cuenta social cambia su correo en el perfil sin prueba y verifica el
     * nuevo con el enlace firmado, así que con un access token robado el
     * ladrón pondría su correo, lo verificaría y se mandaría el código. Sólo
     * vale el correo que Google o Apple dieron por verificado al vincular
     * ({@see linkSocialIdentity()} guarda sólo ése); si la persona lo cambió,
     * vuelve a entrar con su proveedor.
     *
     * @return 'password'|'code'|'reauth'
     */
    protected function socialLinkProof(Authenticatable $user): string
    {
        if ((string) $user->getAuthPassword() !== '') {
            return 'password';
        }

        $email = $user instanceof MustVerifyEmail && $user->hasVerifiedEmail() ? mb_strtolower(trim((string) $user->getEmailForVerification())) : '';

        $vouched = $email !== '' && DB::table(self::SOCIAL_IDENTITIES_TABLE)
            ->where('auth_scope', $this->authScope())
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->whereRaw('lower(email) = ?', [$email])
            ->exists();

        return $vouched ? 'code' : 'reauth';
    }

    /**
     * ¿El token de «volver a entrar» prueba que la persona es la dueña? Tiene
     * que verificar como en el login, ser de un acceso vinculado a ESTA cuenta,
     * y ser de hace {@see SOCIAL_REAUTH_MAX_AGE_SECONDS} segundos o menos.
     *
     * @param  array<string, mixed>  $data
     */
    private function acceptsSocialReauth(Authenticatable $user, array $data): bool
    {
        $reauthProvider = (string) $data['reauth_provider'];

        try {
            $reauth = $this->idTokenVerifier()->verify(
                $reauthProvider,
                (string) $data['reauth_id_token'],
                $this->socialProviderConfigResolver()->clientIds($this->authScope(), $reauthProvider),
                $data['reauth_nonce'] ?? null,
            );
        } catch (SocialLoginException) {
            return false;
        }

        $issuedAt = $reauth->claims['iat'] ?? null;
        if (! is_int($issuedAt) || now()->getTimestamp() - $issuedAt > self::SOCIAL_REAUTH_MAX_AGE_SECONDS) {
            return false;
        }

        $owner = $this->findLinkedSocialUser($reauth);

        return $owner !== null && (string) $owner->getAuthIdentifier() === (string) $user->getAuthIdentifier();
    }

    /**
     * La prueba no alcanzó, o dejó de valer mientras se vinculaba: la misma
     * respuesta, que no dice que hubo un reset.
     *
     * @param  'password'|'code'|'reauth'  $proof
     */
    private function socialLinkProofRefused(string $proof): JsonResponse
    {
        return match ($proof) {
            'password' => $this->sendError(
                'Contraseña actual incorrecta.',
                ['current_password' => ['Contraseña actual incorrecta.']],
                422,
                'ERR_VALIDATION',
            ),
            'code' => $this->socialLinkCodeVerdictResponse(OtpVerifyResult::NotFound),
            'reauth' => $this->invalidSocialReauth(),
        };
    }

    private function invalidSocialReauth(): JsonResponse
    {
        $message = 'Tu cuenta no tiene contraseña ni correo verificado: para vincular, volvé a entrar ahora con un acceso que ya tengas vinculado.';

        return $this->sendError($message, ['reauth_id_token' => [$message]], 422, 'ERR_VALIDATION');
    }

    /** Los veredictos del código de vincular, como {@see confirmPasswordCode()}. */
    private function socialLinkCodeVerdictResponse(OtpVerifyResult $verdict): JsonResponse
    {
        return match ($verdict) {
            OtpVerifyResult::Expired => $this->sendError('Código expirado.', [], 410, 'ERR_CODE_EXPIRED'),
            OtpVerifyResult::Locked => $this->sendError('Demasiados intentos. Solicite un nuevo código.', [], 423, 'ERR_CODE_LOCKED'),
            // Anti-oracle: no dice si nunca existió, si venció por otra vía o si ya se usó.
            default => $this->sendError('Código inválido.', ['code' => ['Código inválido.']], 422, 'ERR_VALIDATION'),
        };
    }

    /**
     * Los proveedores vinculados a `$user` en el scope, ordenados y sin
     * repetir. Para el perfil del consumer (p. ej. en {@see customizeMePayload()}).
     *
     * @return list<string>
     */
    protected function linkedSocialProviders(Authenticatable $user): array
    {
        return DB::table(self::SOCIAL_IDENTITIES_TABLE)
            ->where('auth_scope', $this->authScope())
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->distinct()
            ->orderBy('provider')
            ->pluck('provider')
            ->all();
    }

    /**
     * Para el endpoint de BORRAR LA CUENTA del consumer: revoca en Apple el
     * acceso de `$user` y borra sus vínculos sociales del scope. Apple exige
     * revocar al borrar una cuenta que entró con Apple.
     *
     * - Los vínculos de Apple con token van PRIMERO: se revocan y, si Apple
     *   dice que sí, se borran.
     * - 🔴 Si Apple falla (o no hay clave), devuelve `false` y no toca nada
     *   más: ese vínculo queda con su token y los que faltan (Google) quedan
     *   como estaban, para que la cuenta que el consumer NO borra siga
     *   entrando igual que antes. Queda `mk.auth.apple.revoke_failed` en el log.
     * - Los demás (Google, o Apple sin token): no hay nada que revocar; se borran.
     *
     * El consumer decide qué hacer con un `false` (no borrar la cuenta y
     * responder 503, por ejemplo). No toca las sesiones ni la cuenta: eso lo
     * hace el consumer, que sabe si su borrado es lógico o físico.
     */
    protected function revokeSocialAccess(Authenticatable $user): bool
    {
        $rows = DB::table(self::SOCIAL_IDENTITIES_TABLE)
            ->where('auth_scope', $this->authScope())
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->get(['id', 'provider', 'client_id', 'refresh_token'])
            ->sortBy(static fn (object $row): int => $row->provider === 'apple' && $row->refresh_token !== null ? 0 : 1);

        foreach ($rows as $row) {
            if (! $this->revokeAndDeleteIdentity($row)) {
                return false;
            }
        }

        return true;
    }

    /**
     * DESVINCULAR Google o Apple de la cuenta de la sesión:
     * `POST {prefix}/me/social/{provider}/unlink` con `mk.auth:{scope}`.
     *
     * Es POST y no DELETE porque lleva la contraseña en el body: el cliente
     * HTTP de `@makroz/core` no manda body en un DELETE, y la contraseña no va
     * en la URL.
     *
     * Body: `{current_password}`.
     *
     * 🔴 PIDE LA CONTRASEÑA ACTUAL, como vincular: con un access token robado
     * no se le saca a la persona una forma de entrar. Y por lo mismo una cuenta
     * SIN contraseña no desvincula (409 `ERR_SOCIAL_NO_PASSWORD`): se quedaría
     * sin forma de entrar. Con contraseña, siempre le queda la contraseña.
     *
     * - Un proveedor que no está vinculado → 200 con la lista (idempotente).
     * - Si no le queda otra forma de entrar ({@see keepsSignInAfterUnlink()},
     *   p. ej. el consumer apagó el login con contraseña) → 409
     *   `ERR_SOCIAL_LAST_METHOD`, sin tocar el vínculo.
     * - Apple con refresh token: se revoca primero. 🔴 Si Apple falla (o falta
     *   la clave), el vínculo queda con su token y responde 503
     *   `ERR_SOCIAL_UNAVAILABLE`: borrarlo dejaría el token vivo en Apple sin
     *   forma de revocarlo después. Apple sin token y Google: se borra sin más.
     *
     * 🔴 OPT-IN: ninguna ruta generada apunta acá (DEVELOPER_GUIDE § 3.22.6).
     * Responde `{social_providers}`: lo que le queda vinculado a la cuenta.
     */
    #[Ability('{scope}.auth.social-unlink', 'Desvincular Google o Apple de la cuenta en {scope}')]
    public function unlinkSocialAccount(Request $request, string $provider): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        if ((string) $user->getAuthPassword() === '') {
            return $this->sendError(
                'Tu cuenta no tiene contraseña: si sacás este acceso no podrías volver a entrar.',
                [],
                409,
                'ERR_SOCIAL_NO_PASSWORD',
            );
        }

        $data = $request->validate([
            'current_password' => ['required', 'string', new NoNullCharacter],
        ]);

        if (! Hash::check($data['current_password'], (string) $user->getAuthPassword())) {
            return $this->sendError(
                'Contraseña actual incorrecta.',
                ['current_password' => ['Contraseña actual incorrecta.']],
                422,
                'ERR_VALIDATION',
            );
        }

        $rows = DB::table(self::SOCIAL_IDENTITIES_TABLE)
            ->where('auth_scope', $this->authScope())
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->where('provider', $provider)
            ->get(['id', 'provider', 'client_id', 'refresh_token']);

        if ($rows->isNotEmpty() && ! $this->keepsSignInAfterUnlink($user, $provider)) {
            return $this->sendError(
                'Si sacás este acceso no te queda otra forma de entrar.',
                [],
                409,
                'ERR_SOCIAL_LAST_METHOD',
            );
        }

        foreach ($rows as $row) {
            if (! $this->revokeAndDeleteIdentity($row)) {
                return $this->sendError('No se pudo desvincular en este momento. Probá de nuevo más tarde.', [], 503, 'ERR_SOCIAL_UNAVAILABLE');
            }
        }

        if ($rows->isNotEmpty()) {
            $this->dispatchAuthEventSafe('auth.social.unlinked', [
                'scope' => $this->authScope(),
                'provider' => $provider,
                'user_id' => (string) $user->getAuthIdentifier(),
            ]);
        }

        return $this->sendResponse(['social_providers' => $this->linkedSocialProviders($user)], 'Listo, quedó desvinculado.');
    }

    /**
     * ¿A `$user` le queda una forma de entrar si se le saca `$provider`? Se
     * pregunta DESPUÉS de verificar la contraseña y sólo si hay algo que sacar.
     *
     * Default `true`: a esta altura la cuenta tiene contraseña. 🔴 Override si
     * el consumer puede APAGAR el login con contraseña (o un proveedor): con
     * eso apagado, la contraseña no abre nada y sacar el último proveedor
     * prendido deja la cuenta con su sesión actual y nada más. `false` → 409
     * `ERR_SOCIAL_LAST_METHOD`, sin tocar el vínculo.
     */
    protected function keepsSignInAfterUnlink(Authenticatable $user, string $provider): bool
    {
        return true;
    }

    /**
     * Borra un vínculo social. Uno de Apple con refresh token se revoca antes y,
     * si Apple no lo revoca, queda (con su token, para reintentar): devuelve
     * `false`. Google y Apple sin token no tienen nada que revocar.
     */
    private function revokeAndDeleteIdentity(object $row): bool
    {
        if ($row->provider === 'apple' && $row->refresh_token !== null && ! $this->revokeAppleToken($row)) {
            return false;
        }

        DB::table(self::SOCIAL_IDENTITIES_TABLE)->where('id', $row->id)->delete();

        return true;
    }

    private function revokeAppleToken(object $row): bool
    {
        $key = $this->appleSigningKeyResolver()->forScope($this->authScope());

        try {
            if ($key === null) {
                throw new \RuntimeException('Sin la clave de Apple configurada.');
            }

            $this->appleTokenClient()->revoke($key, (string) $row->client_id, Crypt::decryptString($row->refresh_token));

            return true;
        } catch (\Throwable $e) {
            Log::warning('mk.auth.apple.revoke_failed', ['scope' => $this->authScope(), 'identity_id' => $row->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Qué hacer con una identidad verificada que todavía no está vinculada a
     * nadie del scope. Devolvé el usuario (existente o recién creado) y el
     * paquete guarda el vínculo en la misma transacción; `null` = 404.
     *
     * Default: vincula por email SÓLO si {@see socialAutoLinkByEmail()} está
     * prendido y el proveedor verificó el email; si no, delega en
     * {@see createSocialUser()}, que por defecto no crea a nadie.
     *
     * Override esto entero sólo si necesitás otra regla: el caso normal es
     * override de `createSocialUser()` (alta) y, con cuidado,
     * `socialAutoLinkByEmail()`.
     */
    protected function resolveSocialUser(Request $request, SocialIdentity $identity): ?Authenticatable
    {
        if ($this->socialAutoLinkByEmail()) {
            $existing = $this->findUserByVerifiedSocialEmail($identity);
            if ($existing !== null) {
                return $existing;
            }
        }

        return $this->createSocialUser($request, $identity);
    }

    /**
     * ¿Una identidad nueva se vincula a la cuenta que ya tiene ese email?
     *
     * 🔴 DEFAULT `false`, Y PRENDERLO ES UNA DECISIÓN DE SEGURIDAD. Vincular por
     * email es entregar la cuenta existente a quien pruebe ese email ante el
     * proveedor. El paquete sólo lo hace si el proveedor dice
     * `email_verified = true`, pero eso vale lo que vale el proveedor: una
     * cuenta de Google Workspace de un dominio que cambió de dueño, o un email
     * que la persona ya no controla, lo cumplen igual. Prendelo sólo si las
     * cuentas del scope se crearon con el email verificado por vos.
     */
    protected function socialAutoLinkByEmail(): bool
    {
        return false;
    }

    /**
     * Alta de un usuario nuevo desde una identidad verificada. Default: nadie
     * (el login responde 404 y el front ofrece registrarse).
     *
     * Corre dentro de la transacción del vínculo: si el alta falla, no queda
     * un vínculo huérfano, y si el vínculo falla, no queda un usuario suelto.
     *
     * ⚠️ Con `socialAutoLinkByEmail()` apagado, acá puede llegar una identidad
     * cuyo email YA es de otra cuenta del scope. Decidí qué pasa (devolver
     * `null`, crear sin email…): un `create()` a ciegas choca con el `unique`.
     *
     * Apple manda el nombre SÓLO en la primera autorización y fuera del token:
     * si el front lo reenvía, está en `$request`.
     */
    protected function createSocialUser(Request $request, SocialIdentity $identity): ?Authenticatable
    {
        return null;
    }

    /**
     * El usuario del scope cuyo email coincide con uno que el proveedor
     * VERIFICÓ. Con `email_verified` falso o sin email, `null` siempre: es el
     * único lugar del paquete que busca una cuenta por email ajeno.
     *
     * Busca en la columna `email`, que todo scope generado tiene (es parte
     * del perfil base), aunque el scope loguee por otro campo.
     */
    protected function findUserByVerifiedSocialEmail(SocialIdentity $identity): ?Authenticatable
    {
        if (! $identity->emailVerified || $identity->email === null) {
            return null;
        }

        // Sin distinguir mayúsculas: el proveedor puede mandar `Ana@Gmail.com`
        // y el consumer haberlo guardado en minúsculas. `LOWER()` de los dos
        // lados es igual en pgsql, mysql y sqlite.
        $query = $this->identityQuery();
        $column = $query->getQuery()->getGrammar()->wrap('email');

        /** @var Authenticatable|null $user */
        $user = $query
            ->whereRaw("LOWER({$column}) = ?", [mb_strtolower($identity->email)])
            ->first();

        return $user !== null && $user->getAuthScope() === $this->authScope() ? $user : null;
    }

    /** El usuario ya vinculado a `(scope, provider, sub)`, o `null`. */
    protected function findLinkedSocialUser(SocialIdentity $identity): ?Authenticatable
    {
        $userId = DB::table(self::SOCIAL_IDENTITIES_TABLE)
            ->where('auth_scope', $this->authScope())
            ->where('provider', $identity->provider)
            ->where('subject', $identity->subject)
            ->value('user_id');

        if ($userId === null) {
            return null;
        }

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()->whereKey($userId)->first();

        // Defense-in-depth, como en login(): el vínculo es del scope, pero el
        // usuario tiene que seguir siéndolo.
        return $user !== null && $user->getAuthScope() === $this->authScope() ? $user : null;
    }

    /**
     * Guarda el vínculo. `updateOrInsert` porque un vínculo cuyo usuario se
     * borró se reasigna en vez de chocar con el `unique`.
     */
    protected function linkSocialIdentity(Authenticatable $user, SocialIdentity $identity): void
    {
        DB::table(self::SOCIAL_IDENTITIES_TABLE)->updateOrInsert(
            [
                'auth_scope' => $this->authScope(),
                'provider' => $identity->provider,
                'subject' => $identity->subject,
            ],
            [
                'user_id' => (string) $user->getAuthIdentifier(),
                // 🔴 Sólo el correo que el proveedor VERIFICÓ: es el que habilita el código de {@see socialLinkProof()}.
                'email' => $identity->emailVerified ? $identity->email : null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        $this->dispatchAuthEventSafe('auth.social.linked', [
            'scope' => $this->authScope(),
            'provider' => $identity->provider,
            'user_id' => (string) $user->getAuthIdentifier(),
        ]);
    }

    private function socialLoginError(Request $request, string $provider, SocialLoginException $e): JsonResponse
    {
        $this->dispatchAuthEventSafe('auth.login.failed', [
            'scope' => $this->authScope(),
            'provider' => $provider,
            'ip' => $request->ip(),
            'reason' => 'social_'.$e->reason,
            'detail' => $e->getMessage(),
        ]);

        return match ($e->reason) {
            SocialLoginException::PROVIDER_DISABLED => $this->sendError(
                'Este método de acceso no está habilitado.', [], 403, 'ERR_SOCIAL_PROVIDER_DISABLED'),
            SocialLoginException::KEYS_UNAVAILABLE => $this->sendError(
                'No se pudo verificar el acceso en este momento.', [], 503, 'ERR_SOCIAL_UNAVAILABLE'),
            default => $this->sendError(
                'El acceso no es válido.', [], 401, 'ERR_SOCIAL_TOKEN_INVALID'),
        };
    }

    /** Subclase puede override para inyectar un verificador custom (e.g. tests). */
    protected function idTokenVerifier(): IdTokenVerifier
    {
        return app(IdTokenVerifier::class);
    }

    protected function socialProviderConfigResolver(): SocialProviderConfigResolver
    {
        return app(SocialProviderConfigResolver::class);
    }

    protected function appleSigningKeyResolver(): AppleSigningKeyResolver
    {
        return app(AppleSigningKeyResolver::class);
    }

    protected function appleTokenClient(): AppleTokenClient
    {
        return app(AppleTokenClient::class);
    }

    // ============================================================
    //  Verificación en dos pasos (TOTP) — DEVELOPER_GUIDE § 3.20
    // ============================================================

    /**
     * `purpose` de la credencial que reemplaza a la sesión mientras falta el
     * segundo factor. El nombre lo reservaba el docblock de `EmailOtpService`
     * desde que se escribió la tabla.
     */
    protected const TWO_FACTOR_CHALLENGE_PURPOSE = 'login_2fa';

    /** `purpose` de la credencial que SÓLO habilita el enrolamiento. */
    protected const TWO_FACTOR_SETUP_PURPOSE = 'login_2fa_setup';

    /**
     * Qué exige este scope como segundo factor. Default `off`: todo scope ya
     * generado sigue logueando igual que antes.
     *
     * Se override en el `AuthController` del scope, como `loginField()` — el
     * scaffolder lo emite con `--two-factor=optional|required`:
     *
     *     protected function twoFactorPolicy(): TwoFactorPolicy
     *     {
     *         return TwoFactorPolicy::Required;
     *     }
     */
    protected function twoFactorPolicy(): TwoFactorPolicy
    {
        return TwoFactorPolicy::default();
    }

    /**
     * POST /api/{scope}/auth/two-factor/challenge
     *
     * Auth: público, con el DESAFÍO que devolvió el login (no es un token: no
     * autentica ninguna ruta y no se puede refrescar).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.two-factor-challenge`.
     *
     * Body: `{challenge, code}` o `{challenge, recovery_code}`.
     * Éxito: EXACTAMENTE el mismo sobre que habría devuelto el login.
     *
     * El desafío sobrevive a un código equivocado —si no, un dígito mal tipeado
     * mandaría a loguearse de nuevo y el tope de intentos no contaría nada— pero
     * cada intento se reserva de forma atómica, así que a los N intentos el
     * desafío queda bloqueado (`423`) y hay que volver a empezar.
     */
    #[Ability('{scope}.auth.two-factor-challenge', 'Completar el segundo factor del login en {scope}')]
    public function confirmTwoFactorChallenge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['required_without:recovery_code', 'nullable', 'string'],
            'recovery_code' => ['required_without:code', 'nullable', 'string'],
            // «Equipo público» (§ 3.23.6): antes de gastar el código.
            TokenIssuer::PUBLIC_DEVICE_FIELD => ['sometimes', 'boolean'],
        ]);

        [$user, $secret] = $this->resolveTwoFactorCredential(
            (string) $data['challenge'],
            self::TWO_FACTOR_CHALLENGE_PURPOSE,
        );

        if ($user === null) {
            return $this->invalidTwoFactorChallenge();
        }

        $identifier = (string) $user->getAuthIdentifier();
        $verdict = $this->emailOtpService()->reserveAttempt(
            $this->authScope(),
            self::TWO_FACTOR_CHALLENGE_PURPOSE,
            $identifier,
            $secret,
        );

        if ($response = $this->twoFactorVerdictResponse($verdict)) {
            return $response;
        }

        $recoveryCode = (string) ($data['recovery_code'] ?? '');
        $usedRecoveryCode = $recoveryCode !== '';

        $accepted = $usedRecoveryCode
            ? $this->consumeTwoFactorRecoveryCode($user, $recoveryCode)
            : $this->acceptTwoFactorCode($user, (string) ($data['code'] ?? ''));

        if (! $accepted) {
            $this->dispatchAuthEventSafe('auth.two_factor.challenge_failed', [
                'scope' => $this->authScope(),
                'user_id' => $identifier,
                'via' => $usedRecoveryCode ? 'recovery_code' : 'totp',
                'ip' => $request->ip(),
            ]);

            return $this->sendError(
                'Código inválido.',
                ['code' => ['Código inválido.']],
                422,
                'ERR_VALIDATION',
            );
        }

        // El desafío se gasta recién acá: una vez que el segundo factor entró.
        $this->emailOtpService()->consume(
            $this->authScope(),
            self::TWO_FACTOR_CHALLENGE_PURPOSE,
            $identifier,
            $secret,
        );

        if ($usedRecoveryCode) {
            $this->dispatchAuthEventSafe('auth.two_factor.recovery_code_used', [
                'scope' => $this->authScope(),
                'user_id' => $identifier,
                'remaining' => count($this->twoFactorRecoveryHashes($user)),
                'ip' => $request->ip(),
            ]);
        }

        try {
            return $this->issueSessionResponse($request, $user);
        } catch (StaleCredentialsException) {
            return $this->invalidTwoFactorChallenge();
        }
    }

    /**
     * POST /api/{scope}/auth/two-factor/setup/confirm
     *
     * Auth: público, con la credencial de ENROLAMIENTO que devolvió el login
     * cuando la política es `required` y el usuario no tenía segundo factor.
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.two-factor-setup-confirm`.
     *
     * Body: `{setup, code}`. Éxito: el sobre del login + `recovery_codes`, que
     * es la ÚNICA vez que esos códigos existen en claro.
     */
    #[Ability('{scope}.auth.two-factor-setup-confirm', 'Confirmar el enrolamiento obligatorio de dos factores en {scope}')]
    public function confirmTwoFactorSetup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'setup' => ['required', 'string'],
            'code' => ['required', 'string'],
            // «Equipo público» (§ 3.23.6): antes de confirmar el enrolamiento.
            TokenIssuer::PUBLIC_DEVICE_FIELD => ['sometimes', 'boolean'],
        ]);

        [$user, $secret] = $this->resolveTwoFactorCredential(
            (string) $data['setup'],
            self::TWO_FACTOR_SETUP_PURPOSE,
        );

        if ($user === null) {
            return $this->invalidTwoFactorChallenge();
        }

        $identifier = (string) $user->getAuthIdentifier();
        $verdict = $this->emailOtpService()->reserveAttempt(
            $this->authScope(),
            self::TWO_FACTOR_SETUP_PURPOSE,
            $identifier,
            $secret,
        );

        if ($response = $this->twoFactorVerdictResponse($verdict)) {
            return $response;
        }

        if (! $this->acceptTwoFactorCode($user, (string) $data['code'])) {
            $this->dispatchAuthEventSafe('auth.two_factor.challenge_failed', [
                'scope' => $this->authScope(),
                'user_id' => $identifier,
                'via' => 'setup',
                'ip' => $request->ip(),
            ]);

            return $this->sendError('Código inválido.', ['code' => ['Código inválido.']], 422, 'ERR_VALIDATION');
        }

        try {
            $recoveryCodes = $this->completeTwoFactorEnrollment($request, $user);

            $this->emailOtpService()->consume(
                $this->authScope(),
                self::TWO_FACTOR_SETUP_PURPOSE,
                $identifier,
                $secret,
            );

            return $this->issueSessionResponse(
                $request,
                $user,
                'Verificación en dos pasos activada.',
                ['recovery_codes' => $recoveryCodes],
            );
        } catch (StaleCredentialsException) {
            return $this->invalidTwoFactorChallenge();
        }
    }

    /**
     * POST /api/{scope}/auth/two-factor/enable
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.two-factor-enable`.
     *
     * Body: `{current_password}` cuando la política es `optional` — un token
     * robado no puede enrolar el dispositivo del atacante.
     *
     * Devuelve el secreto y la URI `otpauth://` (el front dibuja el QR). El
     * secreto queda guardado SIN confirmar: hasta el `confirm`, el login no
     * pide nada.
     */
    #[Ability('{scope}.auth.two-factor-enable', 'Iniciar el enrolamiento de dos factores en {scope}')]
    public function enableTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $policy = $this->twoFactorPolicy();

        // Prender un segundo factor que el login va a ignorar es peor que no
        // poder prenderlo: el usuario cree que su cuenta está protegida.
        if ($policy === TwoFactorPolicy::Off) {
            return $this->sendError(
                'Este acceso no usa verificación en dos pasos.',
                [],
                403,
                'ERR_2FA_DISABLED_BY_SCOPE',
            );
        }

        if ($policy->requiresPasswordToEnable()) {
            $data = $request->validate(['current_password' => ['required', 'string', new NoNullCharacter]]);

            if (! Hash::check($data['current_password'], (string) $user->getAuthPassword())) {
                return $this->sendError(
                    'Contraseña actual incorrecta.',
                    ['current_password' => ['Contraseña actual incorrecta.']],
                    422,
                    'ERR_VALIDATION',
                );
            }
        }

        if ($this->userHasConfirmedTwoFactor($user)) {
            return $this->sendError(
                'La verificación en dos pasos ya está activa.',
                [],
                422,
                'ERR_2FA_ALREADY_ENABLED',
            );
        }

        // Con la fila tomada: un reset pudo cerrar esta sesión, y otro pedido
        // confirmar el enrolamiento, desde que se leyó la cuenta.
        $secret = null;
        $open = $this->withLockedUser($user, function () use ($user, &$secret): bool {
            $secret = $this->userHasConfirmedTwoFactor($user) ? null : $this->startTwoFactorEnrollment($user);

            return true;
        });

        if (! $open) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        if ($secret === null) {
            return $this->sendError('La verificación en dos pasos ya está activa.', [], 422, 'ERR_2FA_ALREADY_ENABLED');
        }

        return $this->sendResponse(
            $this->twoFactorEnrollmentPayload($user, $secret),
            'Escanee el código y confirme con los seis dígitos.',
        );
    }

    /**
     * POST /api/{scope}/auth/two-factor/confirm
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.two-factor-confirm`.
     *
     * Body: `{code}`. Confirma el secreto pendiente, devuelve los códigos de
     * recuperación (la única vez que se ven) y cierra las OTRAS sesiones.
     */
    #[Ability('{scope}.auth.two-factor-confirm', 'Confirmar el enrolamiento de dos factores en {scope}')]
    public function confirmTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $request->validate(['code' => ['required', 'string']]);

        if ($this->userHasConfirmedTwoFactor($user)) {
            return $this->sendError('La verificación en dos pasos ya está activa.', [], 422, 'ERR_2FA_ALREADY_ENABLED');
        }

        if (! $this->hasPendingTwoFactorSecret($user)) {
            return $this->sendError(
                'No hay un enrolamiento en curso. Empiece por `two-factor/enable`.',
                [],
                422,
                'ERR_2FA_NOT_ENABLED',
            );
        }

        if (! $this->acceptTwoFactorCode($user, (string) $request->input('code'))) {
            return $this->sendError('Código inválido.', ['code' => ['Código inválido.']], 422, 'ERR_VALIDATION');
        }

        try {
            $recoveryCodes = $this->completeTwoFactorEnrollment($request, $user);
        } catch (StaleCredentialsException) {
            // La contraseña cambió en el medio, y con ella se fue esta sesión.
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        return $this->sendResponse(
            ['recovery_codes' => $recoveryCodes],
            'Verificación en dos pasos activada.',
        );
    }

    /**
     * POST /api/{scope}/auth/two-factor/recovery-codes
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.two-factor-recovery-codes`.
     *
     * Body: `{code}` — un código del autenticador. Sin esa prueba, cualquiera
     * con el token podría pedir una tanda nueva de códigos y llevarse ocho
     * llaves de la cuenta.
     */
    #[Ability('{scope}.auth.two-factor-recovery-codes', 'Regenerar los códigos de recuperación en {scope}')]
    public function regenerateTwoFactorRecoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        $request->validate(['code' => ['required', 'string']]);

        if (! $this->userHasConfirmedTwoFactor($user)) {
            return $this->sendError(
                'La verificación en dos pasos no está activa.',
                [],
                422,
                'ERR_2FA_NOT_ENABLED',
            );
        }

        if (! $this->acceptTwoFactorCode($user, (string) $request->input('code'))) {
            return $this->sendError('Código inválido.', ['code' => ['Código inválido.']], 422, 'ERR_VALIDATION');
        }

        $plain = $this->totpService()->generateRecoveryCodes();

        // Se vuelve a mirar con la fila tomada: la sesión que un reset cerró
        // después del código no se lleva una tanda nueva de llaves.
        $saved = $this->withLockedUser($user, function () use ($user, $plain): bool {
            if (! $this->userHasConfirmedTwoFactor($user)) {
                return false;
            }

            $user->setAttribute('two_factor_recovery_codes', $this->totpService()->hashRecoveryCodes($plain));

            return $user->save();
        });

        if (! $saved) {
            return $this->sendError('Código inválido.', ['code' => ['Código inválido.']], 422, 'ERR_VALIDATION');
        }

        return $this->sendResponse(['recovery_codes' => $plain], 'Códigos de recuperación regenerados.');
    }

    /**
     * POST /api/{scope}/auth/two-factor/disable
     *
     * Auth: `mk.auth:{scope}` (per-route).
     * Ability (catálogo, la ruta no la exige): `{scope}.auth.two-factor-disable`.
     *
     * Body: `{current_password, code}` — las dos pruebas. Con la política
     * `required` responde 403: el scope lo exige, y sacárselo es decisión de un
     * administrador (`php artisan mk:auth:two-factor-reset`).
     */
    #[Ability('{scope}.auth.two-factor-disable', 'Apagar la verificación en dos pasos en {scope}')]
    public function disableTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->sendError('No autenticado.', [], 401, 'ERR_UNAUTHENTICATED');
        }

        if (! $this->twoFactorPolicy()->allowsDisabling()) {
            return $this->sendError(
                'Este acceso exige verificación en dos pasos: no se puede apagar.',
                [],
                403,
                'ERR_2FA_REQUIRED_BY_SCOPE',
            );
        }

        $data = $request->validate([
            'current_password' => ['required', 'string', new NoNullCharacter],
            'code' => ['required', 'string'],
        ]);

        if (! Hash::check($data['current_password'], (string) $user->getAuthPassword())) {
            return $this->sendError(
                'Contraseña actual incorrecta.',
                ['current_password' => ['Contraseña actual incorrecta.']],
                422,
                'ERR_VALIDATION',
            );
        }

        if (! $this->userHasConfirmedTwoFactor($user)) {
            return $this->sendError('La verificación en dos pasos no está activa.', [], 422, 'ERR_2FA_NOT_ENABLED');
        }

        if (! $this->acceptTwoFactorCode($user, (string) $data['code'])) {
            return $this->sendError('Código inválido.', ['code' => ['Código inválido.']], 422, 'ERR_VALIDATION');
        }

        $disabled = $this->withLockedUser($user, function () use ($user): bool {
            if (method_exists($user, 'forgetTwoFactor')) {
                $user->forgetTwoFactor();
            }

            $this->revokeOtherTokens($user);

            return true;
        });

        if (! $disabled) {
            return $this->sendError('Código inválido.', ['code' => ['Código inválido.']], 422, 'ERR_VALIDATION');
        }

        $this->dispatchAuthEventSafe('auth.two_factor.disabled', [
            'scope' => $this->authScope(),
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return $this->sendResponse(true, 'Verificación en dos pasos desactivada.');
    }

    // ============================================================
    //  Segundo factor — mecánica compartida
    // ============================================================

    /**
     * La decisión del login: `null` = seguí, emití tokens.
     *
     * Las dos ramas devuelven 200 (las credenciales ERAN buenas; falta el
     * segundo paso) con `data.two_factor` diciendo cuál es ese paso y el mismo
     * dato en `__extraData.code`, para que un front pueda ramificar por donde ya
     * ramifica los errores.
     *
     * 🔴 Ninguna de las dos credenciales es un token: no llevan
     * `auth_scope:{scope}`, así que `mk.auth` no las mira, y no tienen la
     * ability `refresh`, así que `/auth/refresh` tampoco. Viven en
     * `verification_codes` con su vencimiento y su tope de intentos.
     */
    protected function twoFactorGate(Request $request, Authenticatable $user): ?JsonResponse
    {
        $policy = $this->twoFactorPolicy();
        $confirmed = $this->userHasConfirmedTwoFactor($user);

        if ($policy->requiresChallenge($confirmed)) {
            $ttl = $this->twoFactorConfigInt('challenge_ttl_seconds', 300);

            return $this->sendResponse([
                'two_factor' => 'challenge',
                'challenge' => $this->issueTwoFactorCredential($user, self::TWO_FACTOR_CHALLENGE_PURPOSE, $ttl),
                'expires_in' => $ttl,
            ], 'Ingrese el código de su app de autenticación.', 200, ['code' => 'TWO_FACTOR_REQUIRED']);
        }

        if ($policy->requiresEnrollment($confirmed)) {
            $ttl = $this->twoFactorConfigInt('setup_ttl_seconds', 900);
            $secret = $this->startTwoFactorEnrollment($user);

            return $this->sendResponse(array_merge([
                'two_factor' => 'setup',
                'setup' => $this->issueTwoFactorCredential($user, self::TWO_FACTOR_SETUP_PURPOSE, $ttl),
                'expires_in' => $ttl,
            ], $this->twoFactorEnrollmentPayload($user, $secret)),
                'Este acceso exige verificación en dos pasos. Escanee el código y confirme.',
                200,
                ['code' => 'TWO_FACTOR_SETUP_REQUIRED'],
            );
        }

        return null;
    }

    /**
     * Emite la credencial de un solo uso y devuelve lo que viaja al cliente:
     * `{identificador}.{secreto}`.
     *
     * El identificador va adelante porque el cliente NO está autenticado: sin
     * él no hay forma de saber de qué fila hablamos. Es el id del usuario, el
     * mismo que el login exitoso devuelve en el sobre — no agrega nada que la
     * respuesta de al lado no diga.
     *
     * 🔴 LO QUE SE GUARDA ES EL SECRETO ATADO A LA CONTRASEÑA con la que se ganó
     * la credencial ({@see boundTwoFactorSecret()}): cuando la cuenta cambia de
     * clave, los desafíos y enrolamientos en vuelo dejan de ser de nadie, sin que
     * ningún flujo que toque la clave tenga que acordarse de borrarlos.
     */
    protected function issueTwoFactorCredential(Authenticatable $user, string $purpose, int $ttlSeconds): string
    {
        $identifier = (string) $user->getAuthIdentifier();
        $secret = bin2hex(random_bytes(32));

        $this->emailOtpService()->issue(
            $this->authScope(),
            $purpose,
            $identifier,
            plainCode: $this->boundTwoFactorSecret($user, $secret),
            ttlSeconds: $ttlSeconds,
            maxAttempts: $this->twoFactorConfigInt('max_attempts', 5),
        );

        return $identifier.'.'.$secret;
    }

    private function boundTwoFactorSecret(Authenticatable $user, string $secret): string
    {
        return hash_hmac('sha256', $secret, TokenIssuer::passwordHashOf($user));
    }

    /**
     * Parte la credencial y resuelve al usuario con las MISMAS puertas que el
     * login: scope correcto y cuenta habilitada. Un usuario bloqueado entre el
     * login y el segundo paso no termina de entrar. El secreto sale ya atado a la
     * contraseña de ahora: así lo compara `EmailOtpService`.
     *
     * @return array{0: Authenticatable|null, 1: string}
     */
    protected function resolveTwoFactorCredential(string $credential, string $purpose): array
    {
        $parts = explode('.', $credential, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return [null, ''];
        }

        [$identifier, $secret] = $parts;

        /** @var Authenticatable|null $user */
        $user = $this->identityQuery()->whereKey($identifier)->first();

        if (! $user
            || $user->getAuthScope() !== $this->authScope()
            || ! $this->userHasValidStatus($user)
        ) {
            return [null, ''];
        }

        return [$user, $this->boundTwoFactorSecret($user, $secret)];
    }

    /**
     * Arranca (o reinicia) el enrolamiento: secreto nuevo SIN confirmar, y la
     * tanda anterior de códigos de recuperación y el último paso aceptado a
     * cero — son de un secreto que ya no existe.
     */
    protected function startTwoFactorEnrollment(Authenticatable $user): string
    {
        $secret = $this->totpService()->generateSecret();

        $user->setAttribute('two_factor_secret', $secret);
        $user->setAttribute('two_factor_recovery_codes', null);
        $user->setAttribute('two_factor_confirmed_at', null);
        $user->setAttribute('two_factor_last_step', null);
        $user->save();

        return $secret;
    }

    /**
     * Cierra el enrolamiento: lo marca confirmado, emite los códigos de
     * recuperación y cierra las OTRAS sesiones (si alguien más estaba adentro
     * con esta cuenta, prender el segundo factor no puede dejarlo adentro).
     *
     * @return array<int, string> los códigos EN CLARO, que se muestran una vez
     *
     * @throws StaleCredentialsException la contraseña cambió en el medio: quien
     *                                   tenía la vieja no enrola su dispositivo.
     */
    protected function completeTwoFactorEnrollment(Request $request, Authenticatable $user): array
    {
        $plain = $this->totpService()->generateRecoveryCodes();

        $enrolled = $this->withLockedUser($user, function () use ($user, $plain): bool {
            $user->setAttribute('two_factor_recovery_codes', $this->totpService()->hashRecoveryCodes($plain));
            $user->setAttribute('two_factor_confirmed_at', now());
            $user->save();

            $this->revokeOtherTokens($user);

            return true;
        });

        if (! $enrolled) {
            throw new StaleCredentialsException;
        }

        $this->dispatchAuthEventSafe('auth.two_factor.enabled', [
            'scope' => $this->authScope(),
            'user_id' => (string) $user->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return $plain;
    }

    /**
     * Valida el código del autenticador Y sella el paso aceptado.
     *
     * Las dos cosas van juntas a propósito: si el sellado quedara del lado del
     * caller, un endpoint nuevo que se olvidara de hacerlo dejaría el mismo
     * código sirviendo durante toda su ventana.
     */
    protected function acceptTwoFactorCode(Authenticatable $user, string $code): bool
    {
        return $this->withLockedUser($user, function () use ($user, $code): bool {
            $secret = $this->twoFactorAttribute($user, 'two_factor_secret');
            if (! is_string($secret) || trim($secret) === '') {
                return false;
            }

            $lastStep = $this->twoFactorAttribute($user, 'two_factor_last_step');
            $step = $this->totpService()->verify(
                $secret,
                trim($code),
                $lastStep === null ? null : (int) $lastStep,
            );

            if ($step === null) {
                return false;
            }

            $user->setAttribute('two_factor_last_step', $step);
            $user->save();

            return true;
        });
    }

    /**
     * Gasta un código de recuperación. La lista se guarda sin el que se usó
     * ANTES de emitir la sesión y con la fila bloqueada: si no, dos requests con
     * el mismo código entrarían las dos.
     */
    protected function consumeTwoFactorRecoveryCode(Authenticatable $user, string $candidate): bool
    {
        return $this->withLockedUser($user, function () use ($user, $candidate): bool {
            $remaining = $this->totpService()->consumeRecoveryCode(
                $this->twoFactorRecoveryHashes($user),
                trim($candidate),
            );

            if ($remaining === null) {
                return false;
            }

            $user->setAttribute('two_factor_recovery_codes', $remaining);
            $user->save();

            return true;
        });
    }

    /**
     * Corre `$step` con la fila del usuario bloqueada y `$user` recién releído.
     *
     * 🔴 Una prueba del segundo factor sirve UNA vez. Con lo que el request leyó
     * al entrar, dos POST simultáneos ven los dos el código sin gastar y entran
     * los dos: hay que decidir sobre la fila bloqueada, no sobre la copia.
     *
     * No corre el paso (`false`) si la contraseña ya no es la que `$user` traía:
     * al releerlo se perdería con cuál entró este pedido, y la sesión se abriría
     * con una clave que ya no vale.
     * Tampoco si la sesión del pedido se cerró en el medio: un reset no deja que
     * una sesión que ya terminó cambie cómo se entra.
     *
     * @param  Closure(): bool  $step
     */
    protected function withLockedUser(Authenticatable $user, Closure $step): bool
    {
        return TokenIssuer::withUserLocked($user, function (?Model $row) use ($user, $step): bool {
            if ($row === null || ! TokenIssuer::sessionStillOpen($user, $row)) {
                return false;
            }

            $user->setRawAttributes($row->getAttributes(), true);

            return $step();
        });
    }

    /**
     * Traduce el veredicto de la credencial a HTTP. `null` = seguí.
     *
     * Mismo mapeo que el PIN de email (§ 3.18): `Invalid` y `NotFound` colapsan
     * al mismo 422 genérico — no se distingue «nunca existió» de «no es el
     * valor correcto».
     */
    protected function twoFactorVerdictResponse(OtpVerifyResult $verdict): ?JsonResponse
    {
        return match ($verdict) {
            OtpVerifyResult::Confirmed => null,
            OtpVerifyResult::Expired => $this->sendError(
                'El desafío expiró. Vuelva a iniciar sesión.',
                [],
                410,
                'ERR_CODE_EXPIRED',
            ),
            OtpVerifyResult::Locked => $this->sendError(
                'Demasiados intentos. Vuelva a iniciar sesión.',
                [],
                423,
                'ERR_CODE_LOCKED',
            ),
            default => $this->invalidTwoFactorChallenge(),
        };
    }

    /**
     * El 422 genérico del desafío: no dice si el usuario existe, si la
     * credencial venció o si nunca hubo una.
     */
    protected function invalidTwoFactorChallenge(): JsonResponse
    {
        return $this->sendError(
            'Desafío inválido o expirado.',
            ['challenge' => ['Desafío inválido o expirado.']],
            422,
            'ERR_VALIDATION',
        );
    }

    /**
     * El secreto + la URI del QR. El secreto sale en claro a propósito: es lo
     * que el usuario tipea a mano cuando el lector de QR no lee.
     *
     * @return array<string, string>
     */
    protected function twoFactorEnrollmentPayload(Authenticatable $user, string $secret): array
    {
        $label = (string) ($user->getAttribute($this->loginField()) ?? $user->getAuthIdentifier());

        return [
            'secret' => $secret,
            'otpauth_uri' => $this->totpService()->otpauthUri($secret, $label, $this->twoFactorIssuer()),
        ];
    }

    /**
     * El nombre con el que la cuenta aparece en la app del usuario. Sin
     * configurar, el nombre de la aplicación: «MK Director» en la pantalla del
     * teléfono no le dice nada a nadie.
     */
    protected function twoFactorIssuer(): ?string
    {
        $issuer = config('mk_director.auth.two_factor.issuer');

        if (is_string($issuer) && trim($issuer) !== '') {
            return $issuer;
        }

        $appName = config('app.name');

        return is_string($appName) && trim($appName) !== '' ? $appName : null;
    }

    /** ¿Hay un secreto emitido y todavía sin confirmar? */
    protected function hasPendingTwoFactorSecret(Authenticatable $user): bool
    {
        $secret = $this->twoFactorAttribute($user, 'two_factor_secret');

        return is_string($secret) && trim($secret) !== '';
    }

    /**
     * Delega en el modelo. Un modelo que no extiende `AuthUser` (o un scope sin
     * las columnas) informa «no»: el 2FA queda apagado, que es el default.
     */
    protected function userHasConfirmedTwoFactor(Authenticatable $user): bool
    {
        return method_exists($user, 'hasConfirmedTwoFactor') && $user->hasConfirmedTwoFactor();
    }

    /** @return array<int, string> */
    protected function twoFactorRecoveryHashes(Authenticatable $user): array
    {
        $hashes = $this->twoFactorAttribute($user, 'two_factor_recovery_codes');

        return is_array($hashes) ? array_values(array_filter($hashes, 'is_string')) : [];
    }

    protected function twoFactorConfirmedAtIso(Authenticatable $user): ?string
    {
        $value = $this->twoFactorAttribute($user, 'two_factor_confirmed_at');

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Lee un atributo del segundo factor tolerando que la columna no exista
     * (scope generado sin `--two-factor`) y que el modelo no sea un Eloquent.
     *
     * ⚠️ Con `hasAttribute()` y no sólo `getAttribute()`: con el modo estricto
     * de Eloquent una columna ausente tira en vez de devolver null. Ver
     * {@see AuthUser::hasConfirmedTwoFactor()}.
     */
    protected function twoFactorAttribute(Authenticatable $user, string $column): mixed
    {
        if (method_exists($user, 'hasAttribute') && ! $user->hasAttribute($column)) {
            return null;
        }

        return method_exists($user, 'getAttribute') ? $user->getAttribute($column) : null;
    }

    protected function twoFactorConfigInt(string $key, int $default): int
    {
        $value = config("mk_director.auth.two_factor.{$key}", $default);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    /**
     * Resuelve el servicio TOTP desde el container (singleton,
     * `AuthServiceProvider`). Mismo patrón que `tokenIssuer()`.
     */
    protected function totpService(): TotpService
    {
        return app(TotpService::class);
    }

    // ============================================================
    //  Helpers privados
    // ============================================================

    /**
     * Cierra TODAS las sesiones del usuario menos la que hizo esta request.
     *
     * Estaba escrito igual en `changePassword()` y en `confirmPasswordCode()`;
     * lo necesitan además los tres endpoints que tocan el segundo factor. Un
     * cuarto copiado es un cuarto lugar donde olvidarse del `!= currentToken` y
     * desloguear al que acaba de hacer el cambio.
     *
     * La regla está en `TokenIssuer::revokeOtherTokens()`, que también usa el
     * Service generado del CRUD de usuarios.
     */
    protected function revokeOtherTokens(Authenticatable $user): void
    {
        TokenIssuer::revokeOtherTokens($user, $user);
    }

    /**
     * Cuenta un pedido de cambio de contraseña de la cuenta, y pasado el tope lo
     * corta con el 429 del `throttle:` de Laravel.
     *
     * 🔴 Se cuenta ANTES de mirar la clave y se decide con el número que devuelve
     * `hit()`: preguntar `tooManyAttempts()` primero deja pasar a todas las
     * requests paralelas que leyeron el contador a la vez.
     *
     * Cuenta cada pedido, igual que el `throttle:` de `password/code/confirm`.
     */
    protected function throttlePasswordChange(Authenticatable $user): void
    {
        $limit = (string) (config('mk_director.auth.rate_limits.password_change') ?: '5,10');
        [$max, $minutes] = array_pad(array_map(intval(...), explode(',', $limit)), 2, 1);
        $key = 'mk-password-change|'.$this->authScope().'|'.$user->getAuthIdentifier();

        if (RateLimiter::hit($key, max(1, $minutes) * 60) > $max) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => (string) RateLimiter::availableIn($key),
            ]);
        }
    }

    /**
     * Paga un `Hash::check` que no decide nada, en la salida temprana de una ruta
     * pública: sin él, la respuesta que no comparó ningún hash llega antes y dice
     * si la cuenta existe.
     */
    protected function spendPasswordHash(): void
    {
        Hash::check('', $this->dummyPasswordHash());
    }

    /**
     * Hash descartable para el login sin usuario, del driver y el costo
     * configurados (un hash fijo de otro costo volvería a delatar por el reloj).
     *
     * 🔴 SE ARMA, NO SE CALCULA. Antes salía de `Hash::make()` guardado en un
     * `static`, pero PHP vacía los `static` al terminar cada request (FPM,
     * `artisan serve`): cada correo inexistente pagaba `make` + `check`, el doble
     * que una clave mala. Medido: 458 ms contra 251. Un `check` cuesta lo que
     * dice el encabezado del hash (algoritmo y costo), no lo que hay después, así
     * que alcanza con el encabezado de la config y bytes al azar.
     *
     * Los defaults son los de `BcryptHasher` y `ArgonHasher` cuando la config no
     * trae la clave. Un driver propio cae al `make` de siempre.
     */
    protected function dummyPasswordHash(): string
    {
        $driver = Hash::getDefaultDriver();
        $random = static fn (int $bytes): string => rtrim(base64_encode(random_bytes($bytes)), '=');

        return match ($driver) {
            // El alfabeto de bcrypt es el de base64 con `.` en vez de `+`.
            'bcrypt' => sprintf('$2y$%02d$', (int) (config('hashing.bcrypt.rounds') ?? 12))
                .substr(strtr($random(40), '+', '.'), 0, 53),
            'argon', 'argon2id' => sprintf(
                '$%s$v=19$m=%d,t=%d,p=%d$%s$%s',
                $driver === 'argon' ? 'argon2i' : 'argon2id',
                (int) (config('hashing.argon.memory') ?? 1024),
                (int) (config('hashing.argon.time') ?? 2),
                // `ArgonHasher::threads()`: con sodium, PHP sólo hace un hilo.
                defined('PASSWORD_ARGON2_PROVIDER') && PASSWORD_ARGON2_PROVIDER === 'sodium'
                    ? 1
                    : (int) (config('hashing.argon.threads') ?? 2),
                $random(16),
                $random(32),
            ),
            default => Hash::make(Str::random(40)),
        };
    }

    /**
     * Resolve TokenIssuer desde container (singleton, R-PKG-014 AuthServiceProvider),
     * o uno propio del scope si declara {@see refreshTtlSeconds()} o
     * {@see rotatesRefreshTokens()}.
     *
     * Subclase puede override para inyectar TokenIssuer custom (e.g. tests).
     */
    protected function tokenIssuer(): TokenIssuer
    {
        $ttl = $this->refreshTtlSeconds();
        $rotate = $this->rotatesRefreshTokens();

        if ($ttl === null && $rotate === null) {
            return app(TokenIssuer::class);
        }

        return new TokenIssuer(refreshTtlSeconds: $ttl, rotateOnRefresh: $rotate);
    }

    /**
     * Vida del refresh token de ESTE scope, en segundos. `null` = la global
     * (`mk_director.auth.ttl.refresh_seconds`, 7 días).
     *
     * Por scope y en el controller, como {@see TwoFactorPolicy()}: un comensal
     * necesita 90 días y un operador 7, y un mapa global de config obligaría al
     * paquete a conocer los nombres de los scopes del consumer.
     */
    protected function refreshTtlSeconds(): ?int
    {
        return null;
    }

    /**
     * ¿El refresh de ESTE scope rota en cada uso? `null` = la global
     * (`mk_director.auth.refresh.rotate_on_refresh`, apagada).
     *
     * Rotar prende también la detección de reutilización (DEVELOPER_GUIDE
     * § 3.23): un refresh viejo que vuelve cierra la sesión entera.
     */
    protected function rotatesRefreshTokens(): ?bool
    {
        return null;
    }

    /**
     * Resolve EmailOtpService desde container (singleton, AuthServiceProvider).
     *
     * Spec: 2026-07-15-profile-edit-password-otp, ADR-2 (design.md) —
     * mirrors `tokenIssuer()`. Subclase puede override para inyectar un
     * service custom (e.g. tests).
     */
    protected function emailOtpService(): EmailOtpService
    {
        return app(EmailOtpService::class);
    }

    /**
     * ¿Este user puede autenticarse? Delega en {@see AccountStatus}, la regla
     * única que también aplican `mk.auth` y `TokenIssuer::rotateRefreshToken()`.
     *
     * Se conserva como método protegido por BC. Override acá sólo afecta a
     * login/forgot/reset: para cambiar qué estados autentican en TODAS las
     * puertas, override `canAuthenticate()` en el enum del scope.
     */
    protected function userHasValidStatus(Authenticatable $user): bool
    {
        return AccountStatus::allowsAuthentication($user);
    }

    /**
     * Wrapper seguro sobre `AuthEvent::dispatch()` — si la clase no existe
     * en un entorno minimalista (test setup sin package), swallow el error.
     *
     * 🔴 Una falla del listener no rompe el login, pero se REPORTA. Antes se
     * tragaba sin rastro, y el listener es el que manda el mail de
     * recuperación: medido en mozzo-api con el modo estricto de Eloquent, el
     * mail dejaba de salir, `forgot` respondía 200 y el log quedaba vacío.
     */
    private function dispatchAuthEventSafe(string $eventName, array $payload = []): void
    {
        if (! class_exists(AuthEvent::class)) {
            return;
        }

        try {
            AuthEvent::dispatch($eventName, $payload);
        } catch (\Throwable $e) {
            // Defense-in-depth: nunca romper login por un audit event faltante.
            report($e);
        }
    }
}
