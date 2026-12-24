<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Providers\FoundationServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Mk\Director\Auth\Controllers\BaseAuthController;
use Mk\Director\Auth\Enums\ScopeStatus;
use Mk\Director\Auth\Enums\TwoFactorPolicy;
use Mk\Director\Auth\Exceptions\StaleCredentialsException;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Auth\Services\TokenIssuer;
use Mk\Director\Auth\Services\TotpService;
use Mk\Director\Auth\Support\MorphPivot;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * Ninguna sesión sobrevive a un reset de contraseña, tampoco la que se estaba
 * abriendo cuando el reset pasó.
 *
 * Cómo se cruza un reset sin dos procesos: `beforeStartingTransaction` corre el
 * reset justo antes de que el pedido abra su transacción, que es el último
 * momento en que otro pedido puede ganarle la fila del usuario. `crossAt($n)`
 * elige cuál de las transacciones del pedido: un flujo con dos se prueba con el
 * reset delante de cada una.
 *
 * Lo que SQLite no puede mostrar es la espera por el bloqueo. Acá se mide que la
 * fila se PIDE bloqueada (la gramática que anota los `lockForUpdate`); la espera
 * de verdad, con dos conexiones a PostgreSQL, la mide el script
 * `session-race.mjs` de `packages/mk-conformance` en el monorepo.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

final class CrossedAdmin extends AuthUser
{
    protected $table = 'crossed_admins';

    protected $guarded = [];

    protected $casts = [
        'status' => ScopeStatus::class,
        'password' => 'hashed',
        'two_factor_secret' => 'encrypted',
        'two_factor_recovery_codes' => 'array',
        'two_factor_confirmed_at' => 'datetime',
        'two_factor_last_step' => 'integer',
    ];

    public function getAuthScope(): string
    {
        return 'admin';
    }
}

final class CrossedAuthController extends BaseAuthController
{
    public static TwoFactorPolicy $policy = TwoFactorPolicy::Optional;

    protected function twoFactorPolicy(): TwoFactorPolicy
    {
        return self::$policy;
    }

    protected function authModelClass(): string
    {
        return CrossedAdmin::class;
    }

    protected function authScope(): string
    {
        return 'admin';
    }

    protected function loginField(): string
    {
        return 'email';
    }

    protected function passwordResetTable(): string
    {
        return 'admin_password_reset_tokens';
    }
}

final class CrossedPerson extends Model
{
    protected $table = 'crossed_people';

    protected $guarded = [];

    public $timestamps = false;
}

/** Un usuario que entra sin contraseña: su tabla no tiene la columna. */
final class CrossedGuest extends AuthUser
{
    protected $table = 'crossed_guests';

    protected $fillable = ['auth_scope'];

    protected $guarded = [];

    protected $casts = [];

    public $timestamps = false;
}

/** Un usuario que se borra con papelera. */
final class CrossedTrashable extends AuthUser
{
    use SoftDeletes;

    protected $table = 'crossed_trashables';

    protected $fillable = ['auth_scope', 'password'];

    protected $guarded = [];

    protected $casts = [];

    public $timestamps = false;
}

/** Un usuario cuya clave vive en otra tabla: la lee y la escribe por los dos métodos del paquete. */
final class CrossedCustomer extends AuthUser
{
    protected $table = 'crossed_customers';

    protected $fillable = ['auth_scope', 'person_id'];

    protected $guarded = [];

    protected $casts = [];

    public $timestamps = false;

    public function person(): BelongsTo
    {
        return $this->belongsTo(CrossedPerson::class, 'person_id');
    }

    public function getAuthPassword(): string
    {
        return (string) $this->person?->password;
    }

    public function setAuthPassword(string $password): void
    {
        $this->person->update(['password' => Hash::make($password)]);
    }
}

/** SQLite no tiene `FOR UPDATE`: esta gramática anota de qué tabla se pidió. */
final class LockRecordingGrammar extends SQLiteGrammar
{
    /** @var array<int, string> */
    public static array $locked = [];

    protected function compileLock(Builder $query, $value): string
    {
        if ($value === true) {
            self::$locked[] = (string) $query->from;
        }

        return '';
    }
}

beforeEach(function () {
    // Un código TOTP vale un paso de 30 segundos: con el reloj suelto, el borde
    // puede caer en medio del test.
    Carbon::setTestNow(Carbon::create(2026, 9, 15, 12, 0, 5));
    CrossedAuthController::$policy = TwoFactorPolicy::Optional;

    $this->bootHttpApp(CrossedAdmin::class, ['tenant' => ['enabled' => false]]);
    config(['hashing' => ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 4]]]);
    $this->httpApp->register(FoundationServiceProvider::class);

    Schema::create('crossed_admins', function ($t) {
        $t->uuid('id')->primary();
        $t->string('name');
        $t->string('email');
        $t->string('password');
        $t->string('auth_scope')->default('admin');
        $t->unsignedTinyInteger('status')->default(ScopeStatus::Active->value);
        $t->text('two_factor_secret')->nullable();
        $t->text('two_factor_recovery_codes')->nullable();
        $t->timestamp('two_factor_confirmed_at')->nullable();
        $t->unsignedBigInteger('two_factor_last_step')->nullable();
        $t->timestamps();
    });
    Schema::create('personal_access_tokens', function ($t) {
        $t->id();
        $t->morphs('tokenable');
        $t->string('name');
        $t->string('token', 64)->unique();
        $t->text('abilities')->nullable();
        $t->timestamp('last_used_at')->nullable();
        $t->timestamp('expires_at')->nullable();
        $t->timestamps();
    });
    Schema::create('verification_codes', function ($t) {
        $t->uuid('id')->primary();
        $t->string('auth_scope');
        $t->string('purpose');
        $t->string('identifier');
        $t->string('code_hash');
        $t->unsignedTinyInteger('attempts')->default(0);
        $t->unsignedTinyInteger('max_attempts');
        $t->timestamp('expires_at');
        $t->timestamp('consumed_at')->nullable();
        $t->timestamp('created_at')->nullable();
    });
    foreach (['roles', 'abilities'] as $name) {
        Schema::create($name, function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->timestamps();
        });
    }
    foreach (['role_user' => 'role_id', 'ability_user' => 'ability_id'] as $pivot => $fk) {
        Schema::create($pivot, function ($t) use ($fk) {
            $t->uuid($fk);
            $t->uuid('user_id')->nullable();
            $t->uuid('crossed_admin_id')->nullable();
            $t->string('user_type')->nullable();
            $t->timestamps();
        });
    }
    Schema::create('ability_role', function ($t) {
        $t->uuid('ability_id');
        $t->uuid('role_id');
    });

    Route::middleware(['api'])->prefix('api/admin/auth')->group(function () {
        Route::post('login', [CrossedAuthController::class, 'login']);
        Route::post('refresh', [CrossedAuthController::class, 'refresh']);
        Route::post('two-factor/challenge', [CrossedAuthController::class, 'confirmTwoFactorChallenge']);
        Route::post('two-factor/setup/confirm', [CrossedAuthController::class, 'confirmTwoFactorSetup']);
        Route::middleware('mk.auth:admin')->group(function () {
            Route::post('logout', [CrossedAuthController::class, 'logout']);
            Route::post('logout-all', [CrossedAuthController::class, 'logoutAll']);
            Route::post('password/change', [CrossedAuthController::class, 'changePassword']);
            Route::post('two-factor/enable', [CrossedAuthController::class, 'enableTwoFactor']);
            Route::post('two-factor/confirm', [CrossedAuthController::class, 'confirmTwoFactor']);
            Route::post('two-factor/recovery-codes', [CrossedAuthController::class, 'regenerateTwoFactorRecoveryCodes']);
            Route::post('two-factor/disable', [CrossedAuthController::class, 'disableTwoFactor']);
        });
    });

    CrossedAdmin::create([
        'name' => 'Operadora',
        'email' => 'ops@netpizza.test',
        'password' => Hash::make('old-secret'),
        'auth_scope' => 'admin',
    ]);

    LockRecordingGrammar::$locked = [];
    DB::connection()->setQueryGrammar(new LockRecordingGrammar(DB::connection()));
});

afterEach(function () {
    Carbon::setTestNow();
    MorphPivot::flushSchemaCache();
    $this->tearDownHttpApp();
});

/** @return array{0:int, 1:array<string,mixed>} */
function crossPost(object $test, string $path, array $body = [], ?string $bearer = null): array
{
    $headers = $bearer !== null ? ['HTTP_AUTHORIZATION' => 'Bearer '.$bearer] : [];
    $response = $test->httpPost('/api/admin/auth/'.$path, $body, $headers);

    return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
}

/** @return array<string,mixed> lo que contestó el login en `data` */
function crossLogin(object $test, string $password = 'old-secret'): array
{
    [$status, $body] = crossPost($test, 'login', ['email' => 'ops@netpizza.test', 'password' => $password]);
    expect($status)->toBe(200);

    return $body['data'];
}

function crossUser(): CrossedAdmin
{
    return CrossedAdmin::query()->firstOrFail();
}

/** Lo que deja un reset: la clave nueva y ninguna sesión. */
function crossReset(): void
{
    crossUser()->setAuthPassword('new-secret');
    PersonalAccessToken::query()->delete();
}

/** Corre `$other` justo antes de la transacción número `$nth` de lo que sigue. */
function crossAt(int $nth, Closure $other): object
{
    $run = (object) ['transactions' => 0, 'crossed' => false];
    DB::connection()->beforeStartingTransaction(function ($connection) use ($run, $nth, $other): void {
        if ($run->crossed || $connection->transactionLevel() > 0 || ++$run->transactions !== $nth) {
            return;
        }
        $run->crossed = true;
        $other();
    });

    return $run;
}

function crossCode(string $secret): string
{
    $totp = new TotpService;

    return $totp->codeAt($secret, $totp->currentStep());
}

/** @return array{secret: string, recovery: string} */
function crossEnroll(): array
{
    $totp = new TotpService;
    $secret = $totp->generateSecret();
    $recovery = $totp->generateRecoveryCodes();
    crossUser()->forceFill([
        'two_factor_secret' => $secret,
        'two_factor_recovery_codes' => $totp->hashRecoveryCodes($recovery),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return ['secret' => $secret, 'recovery' => $recovery[0]];
}

function expectNoSessionLeft(): void
{
    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and(Hash::check('new-secret', crossUser()->password))->toBeTrue();
}

// ─── Un reset que se cruza ──────────────────────────────────────────────────

test('🔴 un login que se cruza con un reset se rechaza y no abre ninguna sesión', function () {
    [, $wrongPassword] = crossPost($this, 'login', ['email' => 'ops@netpizza.test', 'password' => 'not-it']);
    $run = crossAt(1, crossReset(...));

    [$status, $body] = crossPost($this, 'login', ['email' => 'ops@netpizza.test', 'password' => 'old-secret']);

    expect($run->crossed)->toBeTrue()
        ->and($status)->toBe(422)
        ->and($body['message'])->toBe('Credenciales inválidas.')
        // Contesta lo mismo que una clave equivocada: no dice que hubo un reset.
        ->and($body)->toBe($wrongPassword);
    expectNoSessionLeft();
});

test('🔴 un login cuya cuenta se borra en el medio se rechaza', function () {
    crossAt(1, fn () => CrossedAdmin::query()->delete());

    [$status] = crossPost($this, 'login', ['email' => 'ops@netpizza.test', 'password' => 'old-secret']);

    expect($status)->toBe(422)->and(PersonalAccessToken::query()->count())->toBe(0);
});

test('🔴 un refresh que se cruza con un reset se rechaza y no abre ninguna sesión', function (bool $rotates) {
    config(['mk_director.auth.refresh.rotate_on_refresh' => $rotates]);
    $session = crossLogin($this);
    $run = crossAt(1, crossReset(...));

    [$status] = crossPost($this, 'refresh', ['refresh_token' => $session['refresh_token']]);

    expect($run->crossed)->toBeTrue()->and($status)->toBe(401);
    expectNoSessionLeft();
})->with(['con rotación' => true, 'sin rotación' => false]);

test('🔴 un cambio de contraseña que se cruza con un reset se rechaza y queda la clave del reset', function () {
    $session = crossLogin($this);
    $run = crossAt(1, crossReset(...));

    [$status, $body] = crossPost($this, 'password/change', [
        'current_password' => 'old-secret',
        'password' => 'mine-again',
        'password_confirmation' => 'mine-again',
    ], $session['access_token']);

    expect($run->crossed)->toBeTrue()
        ->and($status)->toBe(422)
        ->and($body['message'])->toBe('Contraseña actual incorrecta.');
    expectNoSessionLeft();
});

test('🔴 un desafío que se cruza con un reset no abre sesión, en ninguna de sus transacciones', function (int $nth, string $proof) {
    $factor = crossEnroll();
    $challenge = crossLogin($this)['challenge'];
    $run = crossAt($nth, crossReset(...));

    [$status, $body] = crossPost($this, 'two-factor/challenge', ['challenge' => $challenge] + ($proof === 'code'
        ? ['code' => crossCode($factor['secret'])]
        : ['recovery_code' => $factor['recovery']]));

    expect($run->crossed)->toBeTrue()
        ->and($status)->toBe(422)
        ->and($body['data'] ?? [])->not->toHaveKey('access_token');
    expectNoSessionLeft();
})->with([[1, 'code'], [2, 'code'], [1, 'recovery'], [2, 'recovery']]);

test('🔴 un enrolamiento del login que se cruza con un reset no enrola ni abre sesión', function (int $nth, bool $enrolled) {
    CrossedAuthController::$policy = TwoFactorPolicy::Required;
    $login = crossLogin($this);
    $run = crossAt($nth, crossReset(...));

    [$status, $body] = crossPost($this, 'two-factor/setup/confirm', [
        'setup' => $login['setup'],
        'code' => crossCode($login['secret']),
    ]);

    expect($run->crossed)->toBeTrue()
        ->and($status)->toBe(422)
        ->and($body['data'] ?? [])->not->toHaveKey('access_token')
        ->and(crossUser()->two_factor_confirmed_at !== null)->toBe($enrolled);
    expectNoSessionLeft();
})->with([
    'antes de sellar el código' => [1, false],
    'antes de enrolar' => [2, false],
    // Enroló con la clave que valía; el reset llegó después y sólo corta la sesión.
    'antes de abrir la sesión' => [3, true],
]);

test('🔴 confirmar el segundo factor con la sesión abierta, cruzado con un reset, no enrola el dispositivo', function (int $nth) {
    $session = crossLogin($this);
    [, $enabled] = crossPost($this, 'two-factor/enable', ['current_password' => 'old-secret'], $session['access_token']);
    $run = crossAt($nth, crossReset(...));

    [$status] = crossPost($this, 'two-factor/confirm', [
        'code' => crossCode($enabled['data']['secret']),
    ], $session['access_token']);

    expect($run->crossed)->toBeTrue()
        ->and($status)->not->toBe(200)
        ->and(crossUser()->two_factor_confirmed_at)->toBeNull();
    expectNoSessionLeft();
})->with([1, 2]);

test('🔴 una sesión que un reset cerró en el medio no cambia nada del segundo factor', function (string $path, int $nth, bool $enrolled) {
    $session = crossLogin($this);
    $factor = $enrolled ? crossEnroll() : null;
    $before = crossUser()->only(['two_factor_secret', 'two_factor_recovery_codes']);
    $run = crossAt($nth, crossReset(...));

    [$status] = crossPost($this, 'two-factor/'.$path, [
        'current_password' => 'old-secret',
        'code' => $factor ? crossCode($factor['secret']) : '123456',
    ], $session['access_token']);

    expect($run->crossed)->toBeTrue()
        ->and($status)->toBe($path === 'enable' ? 401 : 422)
        ->and(crossUser()->only(['two_factor_secret', 'two_factor_recovery_codes']))->toBe($before)
        ->and(crossUser()->two_factor_confirmed_at !== null)->toBe($enrolled);
    expectNoSessionLeft();
})->with([
    'empezar a enrolar' => ['enable', 1, false],
    'regenerar los códigos, antes de mirar el del autenticador' => ['recovery-codes', 1, true],
    'regenerar los códigos, después de mirarlo' => ['recovery-codes', 2, true],
    'apagarlo, antes de mirar el del autenticador' => ['disable', 1, true],
    'apagarlo, después de mirarlo' => ['disable', 2, true],
]);

test('🔴 una sesión cerrada sin tocar la clave tampoco regenera los códigos', function () {
    $session = crossLogin($this);
    $factor = crossEnroll();
    $before = crossUser()->two_factor_recovery_codes;
    crossAt(2, fn () => PersonalAccessToken::query()->delete());

    [$status] = crossPost($this, 'two-factor/recovery-codes', ['code' => crossCode($factor['secret'])], $session['access_token']);

    expect($status)->toBe(422)->and(crossUser()->two_factor_recovery_codes)->toBe($before);
});

test('🔴 empezar a enrolar no pisa el enrolamiento que otro pedido confirmó en el medio', function () {
    $session = crossLogin($this);
    $confirmed = null;
    crossAt(1, function () use (&$confirmed): void {
        $confirmed = crossEnroll()['secret'];
    });

    [$status, $body] = crossPost($this, 'two-factor/enable', ['current_password' => 'old-secret'], $session['access_token']);

    expect($status)->toBe(422)
        ->and($body['__extraData']['code'])->toBe('ERR_2FA_ALREADY_ENABLED')
        ->and(crossUser()->two_factor_secret)->toBe($confirmed);
});

// ─── Un reset que ya terminó: lo que quedó a medio camino ────────────────────

test('🔴 un desafío o un enrolamiento ganado con la clave vieja no sirve después del reset', function (TwoFactorPolicy $policy) {
    CrossedAuthController::$policy = $policy;
    $secret = $policy === TwoFactorPolicy::Optional ? crossEnroll()['secret'] : null;
    $login = crossLogin($this);

    crossReset();

    [$status, $body] = $policy === TwoFactorPolicy::Optional
        ? crossPost($this, 'two-factor/challenge', ['challenge' => $login['challenge'], 'code' => crossCode($secret)])
        : crossPost($this, 'two-factor/setup/confirm', ['setup' => $login['setup'], 'code' => crossCode($login['secret'])]);

    expect($status)->toBe(422)->and($body['message'])->toBe('Desafío inválido o expirado.');
    expectNoSessionLeft();
})->with([[TwoFactorPolicy::Optional], [TwoFactorPolicy::Required]]);

// ─── Cerrar una sesión que se estaba renovando ───────────────────────────────

test('🔴 cerrar la sesión se lleva también lo que emitió un refresh que se cruzó', function () {
    config(['mk_director.auth.refresh.rotate_on_refresh' => true]);
    $session = crossLogin($this);
    $other = crossLogin($this);
    $run = crossAt(1, fn () => app(TokenIssuer::class)->rotateRefreshToken($session['refresh_token'], 'admin'));

    [$status] = crossPost($this, 'logout', [], $session['access_token']);

    expect($run->crossed)->toBeTrue()
        ->and($status)->toBe(200)
        // Queda la otra sesión del usuario, entera, y nada de la que se cerró.
        ->and(PersonalAccessToken::query()->count())->toBe(2)
        ->and(PersonalAccessToken::findToken($other['access_token']))->not->toBeNull()
        ->and(PersonalAccessToken::findToken($other['refresh_token']))->not->toBeNull();
});

test('🔴 el mismo refresh usado dos veces a la vez: vale uno, y como cualquier reuso cierra la sesión entera', function () {
    config(['mk_director.auth.refresh.rotate_on_refresh' => true]);
    $session = crossLogin($this);
    $other = crossLogin($this);
    $run = crossAt(1, fn () => app(TokenIssuer::class)->rotateRefreshToken($session['refresh_token'], 'admin'));

    [$status, $body] = crossPost($this, 'refresh', ['refresh_token' => $session['refresh_token']]);

    expect($run->crossed)->toBeTrue()
        ->and($status)->toBe(401)
        ->and($body['__extraData']['code'] ?? null)->toBe('ERR_REFRESH_REUSED')
        ->and(PersonalAccessToken::query()->count())->toBe(2)
        ->and(PersonalAccessToken::findToken($other['refresh_token']))->not->toBeNull();
});

test('🔴 la contraseña correcta seguida de un nulo no entra', function () {
    [$status] = crossPost($this, 'login', ['email' => 'ops@netpizza.test', 'password' => "old-secret\0otra"]);

    expect($status)->toBe(422)->and(PersonalAccessToken::query()->count())->toBe(0);
});

test('🔴 elegir una contraseña con un nulo es un 422 en el campo', function () {
    $session = crossLogin($this);
    [$status, $body] = crossPost($this, 'password/change', [
        'current_password' => 'old-secret', 'password' => "nueva\0clave1", 'password_confirmation' => "nueva\0clave1",
    ], $session['access_token']);

    expect($status)->toBe(422)->and(json_encode($body))->toContain('caracteres que no se aceptan');
});

// ─── La fila se pide bloqueada ──────────────────────────────────────────────

test('🔴 todo lo que abre o cierra sesiones toma la fila del usuario', function (string $path, array $body) {
    $session = $path === 'login' ? [] : crossLogin($this);
    LockRecordingGrammar::$locked = [];

    [$status] = crossPost(
        $this,
        $path,
        $path === 'refresh' ? ['refresh_token' => $session['refresh_token']] : $body,
        $session['access_token'] ?? null,
    );

    expect($status)->toBe(200)->and(LockRecordingGrammar::$locked)->toContain('crossed_admins');
})->with([
    'login' => ['login', ['email' => 'ops@netpizza.test', 'password' => 'old-secret']],
    'refresh' => ['refresh', []],
    'logout' => ['logout', []],
    'logout-all' => ['logout-all', []],
    'cambio de clave' => ['password/change', [
        'current_password' => 'old-secret', 'password' => 'new-secret', 'password_confirmation' => 'new-secret',
    ]],
]);

test('🔴 un refresh reusado cierra la sesión con la fila del usuario tomada', function () {
    config(['mk_director.auth.refresh.rotate_on_refresh' => true]);
    $session = crossLogin($this);
    crossPost($this, 'refresh', ['refresh_token' => $session['refresh_token']]);
    LockRecordingGrammar::$locked = [];

    [$status] = crossPost($this, 'refresh', ['refresh_token' => $session['refresh_token']]);

    expect($status)->toBe(401)
        ->and(LockRecordingGrammar::$locked)->toBe(['crossed_admins'])
        ->and(PersonalAccessToken::query()->count())->toBe(0);
});

// ─── Quien llama a `TokenIssuer` por su cuenta ───────────────────────────────

test('🔴 `issueTokenPair()` con un usuario leído antes del reset tira StaleCredentialsException', function () {
    $user = crossUser();
    crossReset();

    expect(fn () => app(TokenIssuer::class)->issueTokenPair($user))->toThrow(StaleCredentialsException::class);
    expectNoSessionLeft();
});

test('🔴 una cuenta que fue a la papelera en el medio no abre sesión ni cambia cómo entra', function (bool $withoutPassword) {
    Schema::create('crossed_trashables', function ($t) {
        $t->uuid('id')->primary();
        $t->string('auth_scope')->default('trashable');
        $t->string('password');
        $t->softDeletes();
    });
    CrossedTrashable::create(['auth_scope' => 'trashable', 'password' => Hash::make('old-secret')]);
    $user = CrossedTrashable::query()->firstOrFail();
    $request = Request::create('/login', 'POST');
    $request->attributes->set(TokenIssuer::WITHOUT_PASSWORD_ATTRIBUTE, $withoutPassword);
    CrossedTrashable::query()->firstOrFail()->delete();

    expect(fn () => app(TokenIssuer::class)->issueTokenPair($user, $request))->toThrow(StaleCredentialsException::class)
        ->and(TokenIssuer::withUserLocked($user, fn (?Model $row): bool => TokenIssuer::sessionStillOpen($user, $row)))->toBeFalse()
        ->and(PersonalAccessToken::query()->count())->toBe(0);

    // Restaurada, entra como siempre.
    CrossedTrashable::onlyTrashed()->firstOrFail()->restore();
    expect(app(TokenIssuer::class)->issueTokenPair($user, $request))->toHaveKeys(['access', 'refresh']);
})->with(['con la contraseña' => [false], 'con Google o Apple' => [true]]);

test('un usuario leído sin la columna de la contraseña, o que acaba de cambiarla, abre su sesión como siempre', function () {
    $issuer = app(TokenIssuer::class);

    $partial = CrossedAdmin::query()->select(['id', 'auth_scope'])->firstOrFail();
    expect($issuer->issueTokenPair($partial))->toHaveKeys(['access', 'refresh']);

    $changed = crossUser();
    $changed->setAuthPassword('new-secret');
    expect($issuer->issueTokenPair($changed))->toHaveKeys(['access', 'refresh']);
});

test('🔴 si la clave vive en otra tabla, un reset que se cruza también se ve', function () {
    Schema::create('crossed_people', function ($t) {
        $t->id();
        $t->string('password');
    });
    Schema::create('crossed_customers', function ($t) {
        $t->uuid('id')->primary();
        $t->string('auth_scope')->default('customer');
        $t->foreignId('person_id');
    });
    $person = CrossedPerson::create(['password' => Hash::make('old-secret')]);
    CrossedCustomer::create(['auth_scope' => 'customer', 'person_id' => $person->getKey()]);
    $issuer = app(TokenIssuer::class);

    $user = CrossedCustomer::query()->firstOrFail();
    expect(Hash::check('old-secret', $user->getAuthPassword()))->toBeTrue()
        ->and($issuer->issueTokenPair($user))->toHaveKeys(['access', 'refresh']);

    CrossedCustomer::query()->firstOrFail()->setAuthPassword('new-secret');
    PersonalAccessToken::query()->delete();

    expect(fn () => $issuer->issueTokenPair($user))->toThrow(StaleCredentialsException::class)
        ->and(PersonalAccessToken::query()->count())->toBe(0);
});

test('🔴 tampoco se salva si la tabla conserva una columna de contraseña que nadie usa', function () {
    Schema::create('crossed_people', function ($t) {
        $t->id();
        $t->string('password');
    });
    Schema::create('crossed_customers', function ($t) {
        $t->uuid('id')->primary();
        $t->string('auth_scope')->default('customer');
        $t->foreignId('person_id');
        $t->string('password')->nullable();
    });
    $person = CrossedPerson::create(['password' => Hash::make('old-secret')]);
    CrossedCustomer::create(['auth_scope' => 'customer', 'person_id' => $person->getKey()]);

    $user = CrossedCustomer::query()->firstOrFail();
    expect(Hash::check('old-secret', $user->getAuthPassword()))->toBeTrue();
    CrossedCustomer::query()->firstOrFail()->setAuthPassword('new-secret');

    expect(fn () => app(TokenIssuer::class)->issueTokenPair($user))->toThrow(StaleCredentialsException::class)
        ->and(PersonalAccessToken::query()->count())->toBe(0);
});

test('una cuenta sin contraseña en ninguna tabla abre sesión también con el modo estricto de Eloquent', function () {
    Schema::create('crossed_guests', function ($t) {
        $t->uuid('id')->primary();
        $t->string('auth_scope')->default('guest');
    });
    CrossedGuest::create(['auth_scope' => 'guest']);
    $user = CrossedGuest::query()->firstOrFail();

    expect(Model::preventsAccessingMissingAttributes())->toBeTrue()
        ->and(app(TokenIssuer::class)->issueTokenPair($user))->toHaveKeys(['access', 'refresh'])
        ->and(TokenIssuer::passwordHashOf($user))->toBe('');
});
