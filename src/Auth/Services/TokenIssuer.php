<?php

declare(strict_types=1);

namespace Mk\Director\Auth\Services;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Mk\Director\Auth\Enums\DpopFailure;
use Mk\Director\Auth\Exceptions\DpopProofException;
use Mk\Director\Auth\Exceptions\StaleCredentialsException;

/**
 * TokenIssuer — emite access + refresh tokens Sanctum.
 *
 * Spec: MK-LAR-1.0.2 / MK-LAR-1.0.4.
 *
 * API:
 *  - issueAccessToken(user, abilities): emite solo el access token.
 *  - issueRefreshToken(user): emite solo el refresh token.
 *  - rotateRefreshToken(refreshToken, expectedScope): valida + rota refresh (R-PKG-014).
 *
 * - Access token: TTL corto (15 min por defecto), lleva `auth_scope` del
 *   usuario en su lista de abilities (JSON serializable) más las
 *   abilities explícitas que se quieran sumar.
 * - Refresh token: TTL largo (7 días por defecto), ability `refresh`.
 *   🔴 Sólo sirve para `/auth/refresh`: `mk.auth` lo rechaza como Bearer, y
 *   `rotateRefreshToken()` rechaza cualquier token sin la ability `refresh`.
 *   Si no, el refresh es una sesión de 7 días y el access se encadena para
 *   siempre (medido en el piloto NetPizza).
 * - Sesión: `issueTokenPair()` liga el access a su refresh con la ability
 *   `refresh_token_id:{id}`, para que logout revoque los dos.
 *
 * Configuración de TTLs (vía `mk_director.auth.ttl.*`):
 *  - `access_seconds`  → default 15 * 60
 *  - `refresh_seconds` → default 7 * 24 * 60 * 60
 *
 * Configuración de rotación (vía `mk_director.auth.refresh.*`):
 *  - `rotate_on_refresh` → default false. Si true, el refresh_token se
 *    invalida después de cada uso (más seguro, recomendado para B2B).
 *
 * El TTL del refresh y la rotación también se pasan por constructor: así los
 * fija cada scope (`BaseAuthController::refreshTtlSeconds()` y
 * `rotatesRefreshTokens()`), con la config global como default.
 *
 * Familia y detección de reutilización (DEVELOPER_GUIDE § 3.23): cada sesión
 * lleva una ability `refresh_family:{id}` en TODOS sus tokens. Con rotación,
 * el refresh usado no se borra: queda como LÁPIDA (`refresh_rotated` en vez
 * de `refresh`) hasta su vencimiento. Si una lápida vuelve a llegar, alguien
 * tiene una copia vieja del token —el ladrón o el dueño, no se sabe cuál— y
 * se revoca la familia entera: los dos vuelven a loguear.
 *
 * DPoP (DEVELOPER_GUIDE § 3.24): con una prueba en el pedido, o con el scope en
 * `mk_director.auth.dpop.scopes`, la sesión sale atada a la clave del cliente
 * (`dpop_jkt:{huella}` en el access Y en el refresh) y cada rotación la hereda.
 */
class TokenIssuer
{
    /**
     * Ability "virtual" que lleva el auth_scope del usuario.
     */
    public const SCOPE_ABILITY_PREFIX = 'auth_scope:';

    /**
     * Ability dedicada al refresh token.
     */
    public const REFRESH_ABILITY = 'refresh';

    /**
     * Ability del access token que apunta al refresh token de su sesión
     * (`refresh_token_id:42`). La lee `AuthUser::safeLogoutCurrentToken()`.
     */
    public const REFRESH_LINK_PREFIX = 'refresh_token_id:';

    /** Ability que marca la sesión (familia) a la que pertenece cada token. */
    public const FAMILY_PREFIX = 'refresh_family:';

    /**
     * Ability de un refresh ya rotado (la lápida). Reemplaza a `refresh`, así
     * que no vuelve a refrescar; el nombre sigue siendo `refresh`, así que
     * `mk.auth` lo sigue rechazando como Bearer.
     */
    public const ROTATED_ABILITY = 'refresh_rotated';

    /** Ability que ata un token a la clave DPoP del cliente (`dpop_jkt:{huella}`). */
    public const DPOP_JKT_PREFIX = 'dpop_jkt:';

    /**
     * Ability de una sesión de «equipo público» (`idle_seconds:900`): el
     * refresh vence a esos segundos sin uso y cada uso lo extiende (§ 3.23).
     * Va en el access Y en el refresh, y la rotación la hereda.
     */
    public const IDLE_PREFIX = 'idle_seconds:';

    /** El campo del login que pide una sesión de equipo público. */
    public const PUBLIC_DEVICE_FIELD = 'public_device';

    /**
     * Atributo del pedido (`$request->attributes`: el cliente no puede mandarlo) de
     * quien entró sin su contraseña, con Google o Apple. {@see issueTokenPair()} no
     * la compara: que haya cambiado en el medio no dice nada de esta sesión.
     */
    public const WITHOUT_PASSWORD_ATTRIBUTE = 'mk.auth.without_password';

    /**
     * @param  bool|null  $rotateOnRefresh  null = `mk_director.auth.refresh.rotate_on_refresh`
     */
    public function __construct(
        private readonly ?int $accessTtlSeconds = null,
        private readonly ?int $refreshTtlSeconds = null,
        private readonly ?bool $rotateOnRefresh = null,
    ) {}

    /**
     * Emite un access token (TTL corto) con `auth_scope` + abilities explícitas.
     *
     * @param  array<int,string>  $abilities  abilities extra a sumar
     */
    public function issueAccessToken(Authenticatable $user, array $abilities = []): NewAccessToken
    {
        $payloadAbilities = $this->buildAccessAbilities($user, $abilities);

        return $user->createToken(
            name: 'access',
            abilities: $payloadAbilities,
            expiresAt: now()->addSeconds($this->accessTtlFor(self::idleSecondsOf($abilities))),
        );
    }

    /**
     * El TTL del access de una sesión: el del scope, y en una de equipo
     * público nunca más que su inactividad. Es el `expires_in` que se informa.
     */
    public function accessTtlFor(?int $idleSeconds): int
    {
        return $idleSeconds !== null ? min($this->accessTtl(), $idleSeconds) : $this->accessTtl();
    }

    /**
     * La inactividad que pide el pedido que abre la sesión: los segundos de
     * `mk_director.auth.ttl.public_device_idle_seconds` (900) si trae
     * `public_device` verdadero, o null. La validación del campo la hace cada
     * entrada del controller ANTES de tocar nada (la clave, el código del 2FA,
     * el enrolamiento, el vínculo social).
     */
    public function publicDeviceIdleSeconds(?Request $request): ?int
    {
        if ($request === null || ! $request->boolean(self::PUBLIC_DEVICE_FIELD)) {
            return null;
        }

        return max(1, $this->readConfigInt('mk_director.auth.ttl.public_device_idle_seconds', 15 * 60));
    }

    /**
     * Cada pedido autenticado de una sesión de equipo público extiende su
     * refresh a `ahora + inactividad` (lo llama `mk.auth`). Un refresh ya
     * vencido no revive: el `where` lo deja afuera. Una sesión normal no
     * escribe nada.
     */
    public static function touchIdleSession(PersonalAccessToken $accessToken): void
    {
        $abilities = $accessToken->abilities ?? [];
        $idle = self::idleSecondsOf($abilities);
        $refreshId = self::linkedRefreshTokenId($abilities);

        if ($idle === null || $refreshId === null) {
            return;
        }

        self::tokenModelClass()::query()
            ->whereKey($refreshId)
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()->addSeconds($idle)]);
    }

    /**
     * Emite una sesión: refresh token + access token ligado a él.
     *
     * `$request` es el pedido que prueba la identidad (login, 2FA, social).
     * Con él se ata la sesión a la clave DPoP si el pedido trae prueba o el
     * scope la exige (sin `ath`: todavía no hay access token). Sin él, la
     * sesión sale suelta — salvo que el scope la exija: entonces
     * `DpopProofException` (`ERR_DPOP_REQUIRED`), porque un par suelto en ese
     * scope no lo acepta ni `mk.auth` ni el refresh.
     *
     * 🔴 SE EMITE CON LA FILA DEL USUARIO TOMADA ({@see withUserLocked()}) y sólo
     * si su contraseña sigue siendo la de `$user`, que es con la que el pedido
     * probó quién es. Sin eso, un login que leyó al usuario justo antes de un
     * reset insertaba sus tokens después de que el reset borrara las sesiones, y
     * quien tenía la clave vieja quedaba adentro. Un login con Google o Apple no
     * probó la contraseña ({@see WITHOUT_PASSWORD_ATTRIBUTE}): sólo se pide que la
     * cuenta siga estando.
     *
     * @return array{access: NewAccessToken, refresh: string}
     *
     * @throws DpopProofException
     * @throws StaleCredentialsException La contraseña cambió en el medio, o la cuenta se borró.
     */
    public function issueTokenPair(Authenticatable $user, ?Request $request = null): array
    {
        $jkt = $this->dpopBinding($user, $request);
        $idle = $this->publicDeviceIdleSeconds($request);
        // Recortada UNA vez acá: la marca la llevan los tokens y la usan la
        // rotación y `touchIdleSession()` (estática, no ve el TTL del scope).
        if ($idle !== null) {
            $idle = min($idle, $this->refreshTtl());
        }

        $withoutPassword = (bool) $request?->attributes->get(self::WITHOUT_PASSWORD_ATTRIBUTE, false);

        return self::withUserLocked($user, function (?Model $row) use ($user, $jkt, $idle, $withoutPassword): array {
            // Con la fila en la mano, sin contraseña que comparar, la cuenta está.
            if (! ($withoutPassword && $row !== null) && self::passwordChanged($user, $row)) {
                throw new StaleCredentialsException;
            }

            $family = Str::random(32);
            $refresh = $this->issueRefreshToken($user, $family, $jkt, $idle);

            return [
                'access' => $this->issueAccessToken($user, [
                    self::refreshLinkAbility($refresh),
                    self::FAMILY_PREFIX.$family,
                    ...($jkt !== null ? [self::DPOP_JKT_PREFIX.$jkt] : []),
                    ...($idle !== null ? [self::IDLE_PREFIX.$idle] : []),
                ]),
                'refresh' => $refresh,
            ];
        });
    }

    /**
     * Corre `$step` con la fila del usuario tomada (`FOR UPDATE`) en una
     * transacción, y le pasa esa fila recién leída (null si ya no está, o si fue
     * a la papelera: una cuenta borrada no abre sesión ni cambia cómo entra).
     *
     * 🔴 TODO LO QUE ABRE O CIERRA SESIONES PASA POR ACÁ: primero la fila del
     * usuario, después los tokens. Un reset de contraseña toma esa misma fila al
     * guardar la clave: o espera a la sesión que se está abriendo y la borra con
     * las demás, o va primero, y esa sesión ya no se abre. Un cierre que no la
     * toma no ve los tokens que otro pedido todavía no confirmó.
     *
     * Un usuario que no es un modelo guardado (un doble de test) no tiene fila
     * que tomar: corre el paso y nada más.
     *
     * @template TResult
     *
     * @param  Closure(Model|null): TResult  $step
     * @return TResult
     */
    public static function withUserLocked(Authenticatable $user, Closure $step): mixed
    {
        if (! $user instanceof Model || ! $user->exists) {
            return $step(null);
        }

        return $user->getConnection()->transaction(static function () use ($user, $step): mixed {
            $row = $user->newQueryWithoutScopes()->lockForUpdate()->find($user->getKey());

            return $step($row !== null && method_exists($row, 'trashed') && $row->trashed() ? null : $row);
        });
    }

    /**
     * ¿La sesión con la que llegó `$user` sigue abierta y es de la misma
     * contraseña? Con la fila tomada ({@see withUserLocked()}) y antes de cambiar
     * cómo entra: la que un reset cerró en el medio no cambia nada. Una sesión que
     * no es un token guardado (la cookie de Sanctum) sólo compara la contraseña.
     */
    public static function sessionStillOpen(Authenticatable $user, ?Model $row): bool
    {
        if (self::passwordChanged($user, $row)) {
            return false;
        }

        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        return ! $token instanceof PersonalAccessToken
            || ! $token->exists
            || self::tokenModelClass()::query()->whereKey($token->getKey())->exists();
    }

    /**
     * ¿La contraseña guardada en `$row` ya no es la que tiene cargada `$user`?
     * También `true` si la cuenta ya no está. Un `$user` leído sin la columna de
     * la contraseña no tiene con qué comparar: no cambió.
     */
    public static function passwordChanged(Authenticatable $user, ?Model $row): bool
    {
        if (! $user instanceof Model || ! $user->exists) {
            return false;
        }

        if ($row === null) {
            return true;
        }

        $column = $user->getAuthPasswordName();
        $loaded = $user->getRawOriginal();
        $stored = $row->getRawOriginal();

        // La tabla tiene la columna y `$user` se leyó sin ella: no hay con qué comparar.
        if (array_key_exists($column, $stored) && ! array_key_exists($column, $loaded)) {
            return false;
        }

        // La columna, y lo que el modelo da por `getAuthPassword()`: la clave puede
        // vivir en otra tabla, también si ésta conserva una columna que nadie usa.
        return (string) ($loaded[$column] ?? '') !== (string) ($stored[$column] ?? '')
            || self::passwordHashOf($user) !== self::passwordHashOf($row);
    }

    /**
     * El hash que el modelo da por `getAuthPassword()`, o vacío si no tiene. Una
     * tabla sin contraseña no da error con el modo estricto de Eloquent, que
     * tira `MissingAttributeException` al leer una columna que no está.
     */
    public static function passwordHashOf(Authenticatable $user): string
    {
        try {
            return (string) $user->getAuthPassword();
        } catch (MissingAttributeException) {
            return '';
        }
    }

    /**
     * La huella a la que se ata la sesión nueva, o null si sale suelta.
     *
     * Una prueba presente se verifica aunque el scope no la exija: quien la
     * manda espera un token atado, y emitirlo suelto en silencio sería el
     * downgrade.
     *
     * @throws DpopProofException
     */
    private function dpopBinding(Authenticatable $user, ?Request $request): ?string
    {
        $scope = substr($this->scopeAbilityFor($user), strlen(self::SCOPE_ABILITY_PREFIX));
        $required = DpopProofVerifier::requiredFor($scope);
        $present = $request !== null && $request->headers->has(DpopProofVerifier::HEADER);

        if (! $present) {
            if ($required) {
                throw new DpopProofException(DpopFailure::Missing, 'DPoP proof required.');
            }

            return null;
        }

        return app(DpopProofVerifier::class)->verify($request);
    }

    /**
     * Emite un refresh token (TTL largo) con ability `refresh`.
     * Devuelve el `plainTextToken` (string) listo para entregar al cliente.
     *
     * @param  string|null  $family  la sesión a la que pertenece; null = suelto
     *                               (la primera rotación le asigna una).
     * @param  string|null  $dpopJkt  la huella DPoP a la que queda atado; null = suelto.
     * @param  int|null  $idleSeconds  equipo público: vence a esos segundos sin uso
     *                                 (nunca después del TTL del scope); null = normal.
     */
    public function issueRefreshToken(Authenticatable $user, ?string $family = null, ?string $dpopJkt = null, ?int $idleSeconds = null): string
    {
        $abilities = [self::REFRESH_ABILITY, $this->scopeAbilityFor($user)];
        if ($family !== null) {
            $abilities[] = self::FAMILY_PREFIX.$family;
        }
        if ($dpopJkt !== null) {
            $abilities[] = self::DPOP_JKT_PREFIX.$dpopJkt;
        }
        if ($idleSeconds !== null) {
            $abilities[] = self::IDLE_PREFIX.$idleSeconds;
        }

        $token = $user->createToken(
            name: 'refresh',
            abilities: $abilities,
            expiresAt: now()->addSeconds($this->refreshTtlFor($idleSeconds)),
        );

        return $token->plainTextToken;
    }

    /**
     * Compone la lista final de abilities del access token.
     * `auth_scope` siempre presente, deduplicado. La ability `refresh` se
     * descarta: un access token nunca puede pasar por refresh token.
     *
     * @param  array<int,string>  $abilities
     * @return array<int,string>
     */
    public function buildAccessAbilities(Authenticatable $user, array $abilities): array
    {
        $scopeAbility = $this->scopeAbilityFor($user);

        $abilities = array_filter($abilities, static fn ($ability) => $ability !== self::REFRESH_ABILITY);

        return array_values(array_unique(array_merge([$scopeAbility], $abilities)));
    }

    /**
     * Convierte `auth_scope` del user en una ability (`auth_scope:admin`).
     * Si el user no tiene scope, devuelve `auth_scope:unknown` (señal
     * de mal creación; el login debe rechazarse en otra capa).
     */
    public function scopeAbilityFor(Authenticatable $user): string
    {
        $scope = null;

        // is_callable (no method_exists) para soportar Mockery y duck-typed users.
        if (is_callable([$user, 'getAuthScope'])) {
            $scope = $user->getAuthScope();
        }

        if (! is_string($scope) || $scope === '') {
            $scope = 'unknown';
        }

        return self::SCOPE_ABILITY_PREFIX.$scope;
    }

    /**
     * Extrae el scope a partir de un array de abilities.
     * Usado por AuthScopeResolver y por tests.
     *
     * **R-PKG-046 F9-B06 fix — soporta {key: bool} de Sanctum 4.x**:
     * Sanctum 4.x guarda abilities como objeto JSON `{key: bool}` en
     * `personal_access_tokens.abilities`. El formato pre-fix esperaba
     * flat array de strings:
     *
     *   ['refresh', 'auth_scope:admin', '*']  ← pre-fix OK
     *   ['refresh' => true, 'auth_scope:admin' => true]  ← Sanctum 4.x
     *
     * Con `{key: bool}`, `foreach` lee los **values** (true/false), no las
     * **keys**. El scope nunca se extraía con el formato nuevo.
     *
     * Post-fix: normalizar a un flat list de keys (si string) + values (si string)
     * antes de iterar. Production sigue funcionando porque `issueAccessToken`
     * pine array plano de strings. Solo se rompe el path de testing directo con
     * `createToken(['auth_scope:admin' => true])` — pine manual para tests.
     *
     * @param  array<int|string,mixed>  $abilities  Acepta flat array o assoc map.
     */
    public static function extractScopeFromAbilities(array $abilities): ?string
    {
        foreach (self::flattenAbilities($abilities) as $ability) {
            if (is_string($ability) && str_starts_with($ability, self::SCOPE_ABILITY_PREFIX)) {
                $value = substr($ability, strlen(self::SCOPE_ABILITY_PREFIX));

                return $value !== '' ? $value : null;
            }
        }

        return null;
    }

    /**
     * ¿Es un refresh token? Por la ability `refresh` O por el nombre
     * `refresh`: cualquiera de las dos marcas alcanza para que `mk.auth` lo
     * rechace como Bearer.
     */
    /**
     * El modelo de `personal_access_tokens` que el consumidor configuró, o la
     * clase base de Sanctum si no configuró ninguno.
     *
     * 🔴 EL REFRESH LEÍA EL TOKEN CON LA CLASE BASE A SECAS, Y ESO NO ES UN
     * DETALLE DE ESTILO.
     *
     * `Sanctum::usePersonalAccessTokenModel()` existe para que el consumidor
     * cambie esa clase, y el caso que lo obliga es el que más importa:
     * `$token->tokenable` es un `morphTo` pelado, así que le entran los global
     * scopes del modelo de usuario. Con el modelo del scope tenant-scoped, la
     * consulta que contesta «de quién es este token» sale filtrada por un tenant
     * que todavía no se validó contra nadie. El consumidor arregla eso en SU
     * modelo de token; el refresh, hardcodeando la clase base, se lo salteaba.
     *
     * Medido en el piloto con `fail_closed` prendido: un refresh token recién
     * emitido y válido daba 401 «Refresh token not found.», que el front lee como
     * sesión vencida y desloguea. Con el flag apagado andaba, así que nadie lo
     * vio.
     *
     * Es el mismo modelo que resuelve el guard de Sanctum: si acá se usa otro,
     * la autenticación y el refresh contestan distinto sobre la misma fila.
     *
     * @return class-string<PersonalAccessToken>
     */
    public static function tokenModelClass(): string
    {
        $configurado = Sanctum::personalAccessTokenModel();

        return is_string($configurado) && is_subclass_of($configurado, PersonalAccessToken::class)
            ? $configurado
            : PersonalAccessToken::class;
    }

    public static function isRefreshToken(PersonalAccessToken $token): bool
    {
        return $token->name === 'refresh'
            || in_array(self::REFRESH_ABILITY, self::flattenAbilities($token->abilities ?? []), true);
    }

    /**
     * Cierra las sesiones de `$user` menos la que está usando `$actor` en este
     * pedido. Si son la misma persona, sigue adentro donde hizo el cambio; si no,
     * se van todas: el token del actor no está entre los de `$user`.
     *
     * 🔴 LA SESIÓN PROPIA SON DOS TOKENS: el access y su refresh. Antes sólo se
     * conservaba el access, así que el refresh de quien cambió la clave moría
     * y a los 15 minutos (cuando vencía el access) quedaba deslogueado —medido
     * en Mozzo: el refresh de la misma sesión daba 401 después del cambio—.
     * Se conserva también el refresh ligado (`refresh_token_id:`); las lápidas
     * de rotaciones anteriores se van, que ya no sirven para refrescar.
     */
    public static function revokeOtherTokens(Authenticatable $user, ?Authenticatable $actor): void
    {
        if (! method_exists($user, 'tokens')) {
            return;
        }

        $current = $actor !== null && method_exists($actor, 'currentAccessToken')
            ? $actor->currentAccessToken()
            : null;

        $keep = array_filter([
            $current?->id,
            $current instanceof PersonalAccessToken
                ? self::linkedRefreshTokenId($current->abilities ?? [])
                : null,
        ], static fn ($id) => $id !== null);

        self::withUserLocked($user, static fn () => $user->tokens()->whereNotIn('id', $keep)->delete());
    }

    /**
     * Cierra TODAS las sesiones de `$user`. Devuelve cuántos tokens borró.
     */
    public static function revokeAllTokens(Authenticatable $user): int
    {
        if (! method_exists($user, 'tokens')) {
            return 0;
        }

        return self::withUserLocked($user, static fn (): int => (int) $user->tokens()->delete());
    }

    /**
     * Cierra la sesión de un access token: él, su refresh y todo lo que salió de
     * la misma sesión, incluido lo que haya emitido un refresh que se cruzó. Un
     * access anterior a las familias sólo conoce el refresh al que apunta.
     */
    public static function revokeSessionOf(Authenticatable $user, PersonalAccessToken $access): void
    {
        self::withUserLocked($user, static function () use ($access): void {
            $abilities = $access->abilities ?? [];
            $refreshId = self::linkedRefreshTokenId($abilities);
            if ($refreshId !== null) {
                self::tokensOfSameOwner($access)->whereKey($refreshId)->delete();
            }
            self::revokeFamily($access, self::familyOf($abilities));
            $access->delete();
        });
    }

    /**
     * Id del refresh token ligado a un access token, o null si el access se
     * emitió sin sesión (tokens anteriores a `issueTokenPair()`).
     *
     * @param  array<int|string,mixed>  $abilities
     */
    public static function linkedRefreshTokenId(array $abilities): ?int
    {
        foreach (self::flattenAbilities($abilities) as $ability) {
            if (str_starts_with($ability, self::REFRESH_LINK_PREFIX)) {
                $id = substr($ability, strlen(self::REFRESH_LINK_PREFIX));

                return ctype_digit($id) ? (int) $id : null;
            }
        }

        return null;
    }

    /**
     * La familia (sesión) de un token, o null si se emitió sin ella.
     *
     * @param  array<int|string,mixed>  $abilities
     */
    public static function familyOf(array $abilities): ?string
    {
        foreach (self::flattenAbilities($abilities) as $ability) {
            if (str_starts_with($ability, self::FAMILY_PREFIX)) {
                return substr($ability, strlen(self::FAMILY_PREFIX));
            }
        }

        return null;
    }

    /**
     * La huella DPoP a la que está atado un token, o null si está suelto.
     *
     * @param  array<int|string,mixed>  $abilities
     */
    public static function dpopJktOf(array $abilities): ?string
    {
        foreach (self::flattenAbilities($abilities) as $ability) {
            if (str_starts_with($ability, self::DPOP_JKT_PREFIX)) {
                return substr($ability, strlen(self::DPOP_JKT_PREFIX));
            }
        }

        return null;
    }

    /**
     * Los segundos de inactividad de una sesión de equipo público, o null si
     * es una sesión normal.
     *
     * @param  array<int|string,mixed>  $abilities
     */
    public static function idleSecondsOf(array $abilities): ?int
    {
        foreach (self::flattenAbilities($abilities) as $ability) {
            if (str_starts_with($ability, self::IDLE_PREFIX)) {
                $seconds = substr($ability, strlen(self::IDLE_PREFIX));

                return ctype_digit($seconds) && (int) $seconds > 0 ? (int) $seconds : null;
            }
        }

        return null;
    }

    /** `refresh_token_id:{id}` a partir del `<id>|<plaintext>` del refresh. */
    private static function refreshLinkAbility(string $refreshPlainText): string
    {
        return self::REFRESH_LINK_PREFIX.explode('|', $refreshPlainText, 2)[0];
    }

    /**
     * R-PKG-046 F9-B06 — normaliza `{key: bool}` (Sanctum 4.x) y la lista
     * plana de strings a una lista plana de strings.
     *
     * @param  array<int|string,mixed>  $abilities
     * @return array<int,string>
     */
    private static function flattenAbilities(array $abilities): array
    {
        $flat = [];
        foreach ($abilities as $key => $value) {
            // Si key es string (assoc array / Sanctum 4.x), tomar la key.
            if (is_string($key)) {
                $flat[] = $key;

                continue;
            }

            // Si key es int (flat array), tomar el value.
            if (is_string($value)) {
                $flat[] = $value;
            }
        }

        return $flat;
    }

    /**
     * Valida un refresh token y emite uno nuevo access token (con refresh opcional).
     *
     * R-PKG-014 BUG-07 fix: implementación completa con Sanctum v4 `id|plaintext` parsing.
     * R-PKG-018 BUG-NEW-26 fix: hash comparison usa `hash_equals(hash('sha256', ...), ...)`
     *                            (Sanctum v4.3.2 hashea tokens con SHA256, NO bcrypt).
     *
     * Pipeline:
     *   1. Parsear `<id>|<plaintext>` (RefreshTokenParser).
     *   2. Buscar `personal_access_tokens` por `id`.
     *   3. Hash comparar `plaintext` contra `token` (Sanctum v4.3.2 usa SHA256).
     *      Ver `vendor/laravel/sanctum/src/HasApiTokens.php:66` y
     *      `PersonalAccessToken.php:61,67`.
     *   4. DPoP: si el token está atado (`dpop_jkt:`), exigir una prueba de
     *      ESA clave (sin `ath`); si el scope exige DPoP y el token está suelto,
     *      rechazar. Va ANTES de la lápida, del vencimiento y del estado de la
     *      cuenta: quien no tiene la clave no puede quemar, revocar ni borrar
     *      nada — si no, un ladrón con el refresh copiado le cerraría la sesión
     *      al dueño.
     *   5. Si es una lápida (ya rotado), revocar la familia entera y rechazar
     *      (`ERR_REFRESH_REUSED`). Va antes del vencimiento y del scope: una
     *      lápida vencida sigue siendo una copia.
     *   6. Validar que ES un refresh token (ability `refresh`): un access
     *      token no refresca.
     *   7. Validar que el token no expiró.
     *   8. Validar que el scope del token coincide con `$expectedScope` (defense-in-depth).
     *   9. Cargar el `tokenable` (user).
     *   10. Re-chequear `AccountStatus`: si la cuenta ya no autentica, revocar
     *       este refresh token y rechazar (`ERR_ACCOUNT_DISABLED`).
     *   11. Si la rotación está prendida (constructor o
     *       `mk_director.auth.refresh.rotate_on_refresh`), dejar el viejo como
     *       lápida y emitir uno nuevo de la misma familia. Si no, mantener el viejo.
     *   12. Emitir nuevo access token ligado al refresh vigente.
     *
     * @param  string  $refreshToken  El `<id>|<plaintext>` recibido del cliente.
     * @param  string  $expectedScope  Scope que el AuthController declara para esta ruta
     *                                 (e.g. `admin`). Previene escalación de scope vía refresh.
     * @param  Request|null  $request  el pedido del refresh, de donde sale la prueba DPoP.
     * @return array{access_token: string, refresh_token: string, user_id: string, expires_in: int}
     *
     * @throws DpopProofException Si el token está atado y la prueba falta o no es de su clave,
     *                            o el scope exige DPoP y el token está suelto. El token
     *                            queda intacto.
     * @throws InvalidRefreshTokenException Si el token es malformado, no existe, no es
     *                                      refresh, expiró, el scope no coincide o la
     *                                      cuenta ya no puede autenticarse.
     */
    public function rotateRefreshToken(string $refreshToken, string $expectedScope, ?Request $request = null): array
    {
        $parser = new RefreshTokenParser;
        [$tokenId, $plaintext] = $parser->parse($refreshToken);

        $tokenModel = self::tokenModelClass()::query()->find($tokenId);
        if (! $tokenModel) {
            throw InvalidRefreshTokenException::notFound();
        }

        // Sanctum v4.3.2 hashea los tokens con **SHA256** (NO bcrypt),
        // verificado en:
        //   - vendor/laravel/sanctum/src/HasApiTokens.php:66
        //     `'token' => hash('sha256', $plainTextToken)`
        //   - vendor/laravel/sanctum/src/PersonalAccessToken.php:61,67
        //     usa `hash('sha256', ...)` y `hash_equals(..., hash('sha256', ...))`
        //
        // La columna `personal_access_tokens.token` guarda 64 chars hex (SHA256),
        // no 60 chars como un hash bcrypt.
        //
        // R-PKG-018 BUG-NEW-26 fix (causa raíz): el código previo usaba
        // `Hash::check()` (bcrypt) lo cual SIEMPRE lanzaba
        // `RuntimeException: This password does not use the Bcrypt algorithm`
        // porque el hash guardado es SHA256. El catch de R-PKG-017 BUG-NEW-23
        // mitigaba el 500 → 401, pero el refresh NUNCA funcionaba (incluso
        // con token recién emitido y válido).
        //
        // La fix correcta es `hash_equals` con SHA256, timing-safe y
        // consistente con la implementación interna de Sanctum v4.
        //
        // Defense-in-depth: el try/catch de R-PKG-017 queda en caso de que
        // Sanctum rote a otro algoritmo (bcrypt→argon2→sha512) en el futuro.
        // Hoy es unreachable con Sanctum v4.3.x, pero es un safety net barato.
        try {
            $hashMatches = hash_equals(
                $tokenModel->token,
                hash('sha256', $plaintext),
            );
        } catch (\RuntimeException $e) {
            // Algoritmo desconocido (futuro) → tratar como mismatch.
            // NO relanzar el RuntimeException — eso filtraría 500 al cliente.
            throw InvalidRefreshTokenException::hashMismatch();
        }

        if (! $hashMatches) {
            throw InvalidRefreshTokenException::hashMismatch();
        }

        $abilities = self::flattenAbilities($tokenModel->abilities ?? []);

        // 🔴 DPoP ANTES QUE NADA QUE TOQUE EL TOKEN. Sin la clave no se rota, no
        // se marca lápida, no se revoca la familia ni se borra por cuenta
        // bloqueada: un ladrón con el refresh copiado no puede cerrarle la sesión
        // al dueño. Sin `ath`: el refresh no viaja como Bearer.
        $jkt = self::dpopJktOf($abilities);
        if ($jkt !== null) {
            if ($request === null) {
                throw new DpopProofException(DpopFailure::Missing, 'DPoP proof required.');
            }
            app(DpopProofVerifier::class)->verify($request, expectedJkt: $jkt);
        } elseif (DpopProofVerifier::requiredFor($expectedScope)) {
            // Una sesión anterior a la exigencia: se vuelve a loguear una vez.
            throw new DpopProofException(DpopFailure::Unbound, 'This session is not bound to a DPoP key. Log in again.');
        }

        // 🔴 REUTILIZACIÓN: el token es auténtico (el hash coincide) pero ya se
        // rotó. Quien lo presenta tiene una copia vieja: si es el ladrón, el
        // dueño ya refrescó; si es el dueño, el ladrón refrescó primero. Sin
        // poder distinguirlos, se corta la sesión de los dos. Va antes del
        // vencimiento y del scope: una lápida vencida sigue siendo una copia.
        if (in_array(self::ROTATED_ABILITY, $abilities, true)) {
            $end = static fn () => self::revokeFamily($tokenModel, self::familyOf($abilities));
            $owner = $tokenModel->tokenable;
            $owner instanceof Authenticatable ? self::withUserLocked($owner, $end) : $end();

            throw InvalidRefreshTokenException::reused();
        }

        if (! in_array(self::REFRESH_ABILITY, $abilities, true)) {
            throw InvalidRefreshTokenException::notARefreshToken();
        }

        // Validar expiración.
        if ($tokenModel->expires_at !== null && $tokenModel->expires_at->isPast()) {
            throw InvalidRefreshTokenException::expired();
        }

        // Validar scope (defense-in-depth: el scope del token debe coincidir con el esperado).
        $tokenScope = self::extractScopeFromAbilities($tokenModel->abilities ?? []);
        if ($tokenScope !== $expectedScope) {
            throw InvalidRefreshTokenException::scopeMismatch($expectedScope, $tokenScope ?? 'null');
        }

        // Cargar el user asociado al token.
        $user = $tokenModel->tokenable;
        if (! $user) {
            throw InvalidRefreshTokenException::notFound();
        }

        $denial = AccountStatus::denial($user);
        if ($denial !== null) {
            $tokenModel->delete();

            throw InvalidRefreshTokenException::accountDisabled($denial->message, $denial->code, $denial->status);
        }

        // Un refresh anterior a las familias estrena una con su propio id.
        $family = self::familyOf($abilities) ?? 'token-'.$tokenModel->getKey();
        $idle = self::idleSecondsOf($abilities);

        $result = self::withUserLocked($user, function () use ($user, $tokenModel, $abilities, $family, $jkt, $idle, $refreshToken): ?array {
            // 🔴 Con la fila tomada, se vuelve a leer el refresh: un reset que se
            // cruzó ya cerró esta sesión, y lo que se emitiera acá la dejaría viva.
            $current = self::tokenModelClass()::query()->find($tokenModel->getKey());
            if (! $current) {
                throw InvalidRefreshTokenException::notFound();
            }

            // Otro pedido con el mismo refresh lo rotó mientras este esperaba la
            // fila: es el mismo reuso de arriba. Se avisa con null y se rechaza
            // afuera: una excepción acá desharía la revocación.
            if (in_array(self::ROTATED_ABILITY, self::flattenAbilities($current->abilities ?? []), true)) {
                self::revokeFamily($current, $family);

                return null;
            }

            return $this->renewSession($user, $tokenModel, $abilities, $family, $jkt, $idle, $refreshToken);
        });

        return $result ?? throw InvalidRefreshTokenException::reused();
    }

    /**
     * Lo que emite un refresh ya validado: el access nuevo y, con rotación, el
     * refresh nuevo. Corre con la fila del usuario tomada.
     *
     * @param  array<int,string>  $abilities  las del refresh presentado
     * @return array{access_token: string, refresh_token: string, user_id: string, expires_in: int}
     */
    private function renewSession(
        Authenticatable $user,
        PersonalAccessToken $tokenModel,
        array $abilities,
        string $family,
        ?string $jkt,
        ?int $idle,
        string $refreshToken,
    ): array {
        if ($this->rotatesOnRefresh()) {
            // Rotar: el viejo queda como lápida (no se borra, para reconocerlo
            // si vuelve) y se emite uno nuevo de la misma familia.
            $tombstone = array_values(array_diff($abilities, [self::REFRESH_ABILITY, self::FAMILY_PREFIX.$family]));
            $tokenModel->forceFill([
                'abilities' => [...$tombstone, self::ROTATED_ABILITY, self::FAMILY_PREFIX.$family],
            ])->save();
            $newRefreshPlaintext = $this->issueRefreshToken($user, $family, $jkt, $idle);
        } else {
            // Mantener el viejo (BC default). En equipo público el refresh
            // también es uso: se extiende igual que con un pedido.
            if ($idle !== null) {
                $tokenModel->forceFill(['expires_at' => now()->addSeconds($this->refreshTtlFor($idle))])->save();
            }
            $newRefreshPlaintext = $refreshToken;
        }

        // Emitir nuevo access token, ligado al refresh vigente (logout revoca los dos).
        $newAccess = $this->issueAccessToken($user, [
            self::refreshLinkAbility($newRefreshPlaintext),
            self::FAMILY_PREFIX.$family,
            ...($jkt !== null ? [self::DPOP_JKT_PREFIX.$jkt] : []),
            ...($idle !== null ? [self::IDLE_PREFIX.$idle] : []),
        ]);

        return [
            'access_token' => $newAccess->plainTextToken,
            'refresh_token' => $newRefreshPlaintext,
            'user_id' => (string) $user->getAuthIdentifier(),
            'expires_in' => $this->accessTtlFor($idle),
        ];
    }

    /**
     * Revoca TODOS los tokens de la familia (refresh vigente, lápidas y
     * access) del dueño del token. Sin familia (token suelto), sólo ese.
     *
     * Se busca por `tokenable_*` y no por `$token->tokenable`: el usuario
     * puede no resolverse (global scopes) y la sesión igual tiene que morir.
     * El LIKE lleva las comillas del JSON para que `f1` no alcance a `f10`.
     */
    private static function revokeFamily(PersonalAccessToken $token, ?string $family): void
    {
        if ($family === null) {
            $token->delete();

            return;
        }

        self::tokensOfSameOwner($token)
            ->where('abilities', 'like', '%"'.self::FAMILY_PREFIX.$family.'"%')
            ->delete();
    }

    /**
     * Los tokens del dueño de `$token`.
     *
     * @return Builder<PersonalAccessToken>
     */
    private static function tokensOfSameOwner(PersonalAccessToken $token): Builder
    {
        return self::tokenModelClass()::query()
            ->where('tokenable_type', $token->tokenable_type)
            ->where('tokenable_id', $token->tokenable_id);
    }

    /**
     * 🔴 NO SE LEE CON `readConfigInt()`. La config castea el env con
     * FILTER_VALIDATE_BOOLEAN y guarda un BOOLEANO; `readConfigInt()` sólo
     * acepta `is_int()`, así que `true` caía al default 0 y la rotación no se
     * prendía nunca, sin error (medido por HTTP en Mozzo: sólo el entero `1`
     * rotaba). Acá valen `true`, `1`, `'1'`, `'true'`, `'yes'`, `'on'`.
     */
    private function rotatesOnRefresh(): bool
    {
        if ($this->rotateOnRefresh !== null) {
            return $this->rotateOnRefresh;
        }

        if (! $this->containerHasConfig()) {
            return false;
        }

        return filter_var(Config::get('mk_director.auth.refresh.rotate_on_refresh', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function accessTtl(): int
    {
        if ($this->accessTtlSeconds !== null) {
            return $this->accessTtlSeconds;
        }

        return $this->readConfigInt('mk_director.auth.ttl.access_seconds', 15 * 60);
    }

    private function refreshTtl(): int
    {
        if ($this->refreshTtlSeconds !== null) {
            return $this->refreshTtlSeconds;
        }

        return $this->readConfigInt('mk_director.auth.ttl.refresh_seconds', 7 * 24 * 60 * 60);
    }

    private function refreshTtlFor(?int $idleSeconds): int
    {
        return $idleSeconds !== null ? min($this->refreshTtl(), $idleSeconds) : $this->refreshTtl();
    }

    private function readConfigInt(string $key, int $default): int
    {
        if (class_exists(Config::class) && function_exists('app') && $this->containerHasConfig()) {
            $value = Config::get($key);
            if (is_int($value)) {
                return $value;
            }
        }

        return $default;
    }

    private function containerHasConfig(): bool
    {
        try {
            return function_exists('app') && app()->bound('config');
        } catch (\Throwable) {
            return false;
        }
    }
}
