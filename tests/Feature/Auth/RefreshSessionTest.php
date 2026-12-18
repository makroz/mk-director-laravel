<?php

declare(strict_types=1);

use Illuminate\Foundation\Providers\FoundationServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Mk\Director\Auth\Controllers\BaseAuthController;
use Mk\Director\Auth\Enums\ScopeStatus;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Auth\Services\TokenIssuer;
use Mk\Director\Auth\Support\MorphPivot;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * HALLAZGO 73 (Mozzo, 2026-09-26): LA SESIÓN LARGA, medida por HTTP.
 *
 *  a) `MK_AUTH_REFRESH_ROTATE_ON_REFRESH=true` no rotaba: la config guarda un
 *     booleano y el `TokenIssuer` lo leía con `readConfigInt()`, que sólo
 *     acepta enteros. Sólo el entero `1` rotaba.
 *  b) El TTL y la rotación del refresh eran globales; ahora los declara el
 *     controller del scope (`refreshTtlSeconds()`, `rotatesRefreshTokens()`).
 *  c) Sin detección de reutilización: si el ladrón refrescaba primero, se
 *     quedaba con la sesión. Ahora un refresh ya rotado cierra la familia.
 *  d) `password/change` borraba el refresh de la PROPIA sesión: quien cambiaba
 *     la clave quedaba deslogueado cuando vencía su access.
 *  e) El login sin usuario no pagaba el bcrypt: oráculo por el reloj.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

final class RefreshSessionAdmin extends AuthUser
{
    protected $table = 'refresh_session_admins';

    protected $guarded = [];

    protected $casts = ['status' => ScopeStatus::class];

    public function getAuthScope(): string
    {
        return 'admin';
    }
}

final class RefreshSessionAuthController extends BaseAuthController
{
    public static ?int $ttl = null;

    public static ?bool $rotate = null;

    protected function refreshTtlSeconds(): ?int
    {
        return self::$ttl;
    }

    protected function rotatesRefreshTokens(): ?bool
    {
        return self::$rotate;
    }

    protected function authModelClass(): string
    {
        return RefreshSessionAdmin::class;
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

/** Cuenta los `check()` del hasher; lo demás pasa derecho. */
final class RefreshSessionCountingHasher
{
    public int $checks = 0;

    public int $makes = 0;

    /** @var list<string> */
    public array $checked = [];

    public function __construct(private readonly object $inner) {}

    public function check(mixed ...$args): bool
    {
        $this->checks++;
        $this->checked[] = (string) $args[1];

        return $this->inner->check(...$args);
    }

    public function make(mixed ...$args): string
    {
        $this->makes++;

        return $this->inner->make(...$args);
    }

    public function __call(string $method, array $args): mixed
    {
        return $this->inner->{$method}(...$args);
    }
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 26, 12, 0, 0));
    RefreshSessionAuthController::$ttl = null;
    RefreshSessionAuthController::$rotate = null;

    $this->bootHttpApp(RefreshSessionAdmin::class, ['tenant' => ['enabled' => false]]);
    config(['hashing' => ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 4]]]);
    config(['mk_director.auth.refresh.rotate_on_refresh' => false]);
    $this->httpApp->register(FoundationServiceProvider::class);

    Schema::create('refresh_session_admins', function ($t) {
        $t->uuid('id')->primary();
        $t->string('name');
        $t->string('email');
        $t->string('password');
        $t->string('auth_scope')->default('admin');
        $t->unsignedTinyInteger('status')->default(ScopeStatus::Active->value);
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
            $t->uuid('refresh_session_admin_id')->nullable();
            $t->string('user_type')->nullable();
            $t->timestamps();
        });
    }
    Schema::create('ability_role', function ($t) {
        $t->uuid('ability_id');
        $t->uuid('role_id');
    });

    Route::middleware(['api'])->group(function () {
        Route::post('api/admin/auth/login', [RefreshSessionAuthController::class, 'login']);
        Route::post('api/admin/auth/refresh', [RefreshSessionAuthController::class, 'refresh']);
    });
    Route::middleware(['api', 'mk.auth:admin'])->group(function () {
        Route::get('api/admin/auth/me', [RefreshSessionAuthController::class, 'me']);
        Route::post('api/admin/auth/password/change', [RefreshSessionAuthController::class, 'changePassword']);
    });

    $this->admin = RefreshSessionAdmin::create([
        'name' => 'Admin',
        'email' => 'admin@refresh.local',
        'password' => Hash::make('secret-123'),
        'auth_scope' => 'admin',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    RefreshSessionAuthController::$ttl = null;
    RefreshSessionAuthController::$rotate = null;
    MorphPivot::flushSchemaCache();
    $this->tearDownHttpApp();
});

/** @return array{access_token: string, refresh_token: string} */
function sessionLogin(object $test, string $password = 'secret-123'): array
{
    $response = $test->httpPost('/api/admin/auth/login', ['email' => 'admin@refresh.local', 'password' => $password]);
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());

    return json_decode((string) $response->getContent(), true)['data'];
}

/** @return array{0: int, 1: array<string, mixed>} */
function sessionRefresh(object $test, string $refreshToken): array
{
    $response = $test->httpPost('/api/admin/auth/refresh', ['refresh_token' => $refreshToken]);

    return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
}

function sessionMe(object $test, string $accessToken): int
{
    return $test->httpGet('/api/admin/auth/me', ['HTTP_AUTHORIZATION' => 'Bearer '.$accessToken])->getStatusCode();
}

// ─── a) el interruptor global, con los valores que escribe un .env ─────────

test('a) rotate_on_refresh rota con cualquier «verdadero»', function (mixed $value) {
    config(['mk_director.auth.refresh.rotate_on_refresh' => $value]);
    $tokens = sessionLogin($this);

    [$status, $body] = sessionRefresh($this, $tokens['refresh_token']);

    expect($status)->toBe(200, json_encode($body));
    expect($body['data']['refresh_token'])->not->toBe($tokens['refresh_token']);
})->with([
    'bool true' => [true],
    'int 1' => [1],
    'string true' => ['true'],
    'string 1' => ['1'],
]);

test('a) rotate_on_refresh NO rota con un «falso»', function (mixed $value) {
    config(['mk_director.auth.refresh.rotate_on_refresh' => $value]);
    $tokens = sessionLogin($this);

    [$status, $body] = sessionRefresh($this, $tokens['refresh_token']);

    expect($status)->toBe(200);
    expect($body['data']['refresh_token'])->toBe($tokens['refresh_token']);
})->with([
    'bool false' => [false],
    'string false' => ['false'],
    'int 0' => [0],
    'null' => [null],
]);

// ─── b) por scope, con la global como default ───────────────────────────────

test('b) el scope prende la rotación aunque la global esté apagada, y la apaga aunque esté prendida', function () {
    RefreshSessionAuthController::$rotate = true;
    $tokens = sessionLogin($this);
    [, $body] = sessionRefresh($this, $tokens['refresh_token']);
    expect($body['data']['refresh_token'])->not->toBe($tokens['refresh_token']);

    config(['mk_director.auth.refresh.rotate_on_refresh' => true]);
    RefreshSessionAuthController::$rotate = false;
    $tokens = sessionLogin($this);
    [, $body] = sessionRefresh($this, $tokens['refresh_token']);
    expect($body['data']['refresh_token'])->toBe($tokens['refresh_token']);
});

test('b) el TTL del refresh es el del scope, en el login y en cada rotación; sin override, el global', function () {
    RefreshSessionAuthController::$ttl = 90 * 86400;
    RefreshSessionAuthController::$rotate = true;

    $tokens = sessionLogin($this);
    $expiresOf = fn (string $plain) => PersonalAccessToken::findToken($plain)->expires_at->getTimestamp();
    expect($expiresOf($tokens['refresh_token']))->toBe(now()->addDays(90)->getTimestamp());

    Carbon::setTestNow(now()->addDays(10));
    [, $body] = sessionRefresh($this, $tokens['refresh_token']);
    expect($expiresOf($body['data']['refresh_token']))->toBe(now()->addDays(90)->getTimestamp());

    // Control: sin override, los 7 días globales.
    RefreshSessionAuthController::$ttl = null;
    $tokens = sessionLogin($this);
    expect($expiresOf($tokens['refresh_token']))->toBe(now()->addDays(7)->getTimestamp());
});

// ─── c) reutilización ───────────────────────────────────────────────────────

test('🔴 c) un refresh ya rotado que vuelve: 401 y la sesión ENTERA muere (el refresh nuevo y su access también)', function () {
    RefreshSessionAuthController::$rotate = true;
    $old = sessionLogin($this);

    [$status, $body] = sessionRefresh($this, $old['refresh_token']);
    expect($status)->toBe(200);
    $new = $body['data'];
    expect(sessionMe($this, $new['access_token']))->toBe(200);

    // El replay del viejo.
    [$status, $body] = sessionRefresh($this, $old['refresh_token']);
    expect($status)->toBe(401);
    expect($body['__extraData']['code'] ?? null)->toBe('ERR_REFRESH_REUSED');

    [$status] = sessionRefresh($this, $new['refresh_token']);
    expect($status)->toBe(401);
    expect(sessionMe($this, $new['access_token']))->toBe(401);
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

test('c) la revocación alcanza SÓLO a la familia: otra sesión del mismo usuario sigue viva', function () {
    RefreshSessionAuthController::$rotate = true;
    $stolen = sessionLogin($this);
    $other = sessionLogin($this);

    sessionRefresh($this, $stolen['refresh_token']);
    [$status] = sessionRefresh($this, $stolen['refresh_token']);
    expect($status)->toBe(401);

    [$status] = sessionRefresh($this, $other['refresh_token']);
    expect($status)->toBe(200);
});

test('c) CONTROL: la cadena normal de rotaciones no dispara nada', function () {
    RefreshSessionAuthController::$rotate = true;
    $tokens = sessionLogin($this);

    foreach (range(1, 3) as $_) {
        [$status, $body] = sessionRefresh($this, $tokens['refresh_token']);
        expect($status)->toBe(200, json_encode($body));
        $tokens = $body['data'];
    }

    expect(sessionMe($this, $tokens['access_token']))->toBe(200);
});

test('c) la lápida no sirve como Bearer', function () {
    RefreshSessionAuthController::$rotate = true;
    $old = sessionLogin($this);
    sessionRefresh($this, $old['refresh_token']);

    expect(sessionMe($this, $old['refresh_token']))->toBe(401);
});

test('c) un refresh anterior a las familias (sin ability de familia) rota y también detecta el replay', function () {
    RefreshSessionAuthController::$rotate = true;
    $legacy = app(TokenIssuer::class)->issueRefreshToken($this->admin);

    [$status, $body] = sessionRefresh($this, $legacy);
    expect($status)->toBe(200);
    $new = $body['data'];

    [$status] = sessionRefresh($this, $legacy);
    expect($status)->toBe(401);
    [$status] = sessionRefresh($this, $new['refresh_token']);
    expect($status)->toBe(401);
});

// ─── d) cambiar la clave no desloguea a quien la cambia ─────────────────────

test('🔴 d) password/change conserva la sesión propia (access Y refresh) y cierra las demás', function () {
    $mine = sessionLogin($this);
    $other = sessionLogin($this);

    $response = $this->httpPost('/api/admin/auth/password/change', [
        'current_password' => 'secret-123',
        'password' => 'new-secret-456',
        'password_confirmation' => 'new-secret-456',
    ], ['HTTP_AUTHORIZATION' => 'Bearer '.$mine['access_token']]);
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());

    expect(sessionMe($this, $mine['access_token']))->toBe(200);
    [$status] = sessionRefresh($this, $mine['refresh_token']);
    expect($status)->toBe(200);

    expect(sessionMe($this, $other['access_token']))->toBe(401);
    [$status] = sessionRefresh($this, $other['refresh_token']);
    expect($status)->toBe(401);
});

test('🔴 d) password/change frena a quien adivina la clave actual, por cuenta y no por sesión', function () {
    $tokens = [sessionLogin($this)['access_token'], sessionLogin($this)['access_token']];
    $change = fn (string $current, string $token, string $ip = '10.0.0.1') => $this->httpPost('/api/admin/auth/password/change', [
        'current_password' => $current,
        'password' => 'new-secret-456',
        'password_confirmation' => 'new-secret-456',
    ], ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'REMOTE_ADDR' => $ip]);

    // Cinco intentos, repartidos entre dos sesiones y dos direcciones.
    foreach (range(0, 4) as $i) {
        expect($change('guess-'.$i, $tokens[$i % 2], '10.0.0.'.($i % 2))->getStatusCode())->toBe(422);
    }

    // El sexto ya no mira la clave: ni con la correcta.
    $refused = $change('secret-123', $tokens[0]);
    expect($refused->getStatusCode())->toBe(429);
    expect(json_decode((string) $refused->getContent(), true)['message'])->toBe('Too Many Attempts.');
    expect((int) $refused->headers->get('Retry-After'))->toBe(600);
    expect(Hash::check('secret-123', $this->admin->fresh()->password))->toBeTrue();

    // Otra cuenta no paga por ésta.
    $other = RefreshSessionAdmin::create(['name' => 'Otra', 'email' => 'otra@refresh.local', 'password' => Hash::make('secret-123'), 'auth_scope' => 'admin']);
    expect($change('guess', app(TokenIssuer::class)->issueAccessToken($other)->plainTextToken)->getStatusCode())->toBe(422);

    // Pasada la ventana, la dueña entra.
    Carbon::setTestNow(now()->addSeconds(601));
    expect($change('secret-123', $tokens[0])->getStatusCode())->toBe(200);
});

test('d) el tope de password/change se configura como los demás', function () {
    config(['mk_director.auth.rate_limits.password_change' => '1,3']);
    $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.sessionLogin($this)['access_token']];
    $body = ['current_password' => 'guess', 'password' => 'new-secret-456', 'password_confirmation' => 'new-secret-456'];

    expect($this->httpPost('/api/admin/auth/password/change', $body, $headers)->getStatusCode())->toBe(422);
    $refused = $this->httpPost('/api/admin/auth/password/change', $body, $headers);
    expect([$refused->getStatusCode(), (int) $refused->headers->get('Retry-After')])->toBe([429, 180]);
});

test('d) con la variable del tope vacía, password/change usa el tope por defecto', function () {
    config(['mk_director.auth.rate_limits.password_change' => '']);
    $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.sessionLogin($this)['access_token']];
    $body = ['current_password' => 'guess', 'password' => 'new-secret-456', 'password_confirmation' => 'new-secret-456'];

    $statuses = array_map(fn () => $this->httpPost('/api/admin/auth/password/change', $body, $headers)->getStatusCode(), range(1, 6));
    expect($statuses)->toBe([422, 422, 422, 422, 422, 429]);
});

// ─── e) el login cuesta lo mismo exista o no el correo ──────────────────────

test('🔴 e) el hasher corre también cuando el correo no existe', function (string $email) {
    $counting = new RefreshSessionCountingHasher($this->httpApp['hash']);
    Hash::swap($counting);

    $response = $this->httpPost('/api/admin/auth/login', ['email' => $email, 'password' => 'wrong-password']);

    expect($response->getStatusCode())->toBe(422);
    expect($counting->checks)->toBe(1);
    // 🔴 Y NADA MÁS QUE ESE `check`. El hash descartable vivía en un `static`, que
    // PHP vacía al terminar cada request: cada correo inexistente pagaba
    // `make` + `check`, el doble que una clave mala (medido: 458 ms contra 251).
    expect($counting->makes)->toBe(0);
    // Con el algoritmo y el costo de una clave real: si no, el reloj vuelve a hablar.
    expect(Hash::info($counting->checked[0]))->toEqual(Hash::info(Hash::make('any')));
})->with([
    'correo inexistente' => ['nobody@refresh.local'],
    'CONTROL: correo existente, clave mala' => ['admin@refresh.local'],
]);

test('e) el hash descartable de cada driver tiene el algoritmo y el costo de una clave real', function (array $hashing) {
    config(['hashing' => $hashing]);
    $this->httpApp['hash']->forgetDrivers();
    $counting = new RefreshSessionCountingHasher($this->httpApp['hash']);
    Hash::swap($counting);

    $response = $this->httpPost('/api/admin/auth/login', ['email' => 'nobody@refresh.local', 'password' => 'wrong-password']);

    expect($response->getStatusCode())->toBe(422);
    expect([$counting->checks, $counting->makes])->toBe([1, 0]);
    expect(Hash::info($counting->checked[0]))->toEqual(Hash::info(Hash::make('any')));
})->with([
    'bcrypt sin rounds en la config (default 12)' => [['driver' => 'bcrypt']],
    'argon' => [['driver' => 'argon', 'argon' => ['memory' => 8192, 'time' => 1, 'threads' => 1]]],
    'argon2id sin opciones (defaults del hasher)' => [['driver' => 'argon2id']],
]);

// ─── f) «Equipo público»: el servidor corta a los 15 minutos sin uso ────────
//
// Mozzo, 2026-11-22: el navegador ya cerraba la sesión de un equipo público,
// pero el refresh valía 7 días; una pestaña cerrada sin logout dejaba la sesión
// viva en el servidor. Con `public_device: true` el refresh vence a los 15
// minutos sin uso, y cada uso (un pedido con el access, o el refresh) lo extiende.

/** @return array<string, mixed> */
function publicLogin(object $test, mixed $flag = true): array
{
    $response = $test->httpPost('/api/admin/auth/login', [
        'email' => 'admin@refresh.local',
        'password' => 'secret-123',
        'public_device' => $flag,
    ]);
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());

    return json_decode((string) $response->getContent(), true)['data'];
}

function expiresOf(string $plain): int
{
    return PersonalAccessToken::findToken($plain)->expires_at->getTimestamp();
}

test('🔴 f) el login de equipo público emite un refresh de 15 minutos, y el access no dura más', function () {
    $tokens = publicLogin($this);

    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addMinutes(15)->getTimestamp());
    expect(expiresOf($tokens['access_token']))->toBeLessThanOrEqual(now()->addMinutes(15)->getTimestamp());
    expect($tokens['expires_in'])->toBeLessThanOrEqual(900);
});

test('f) CONTROL: sin la marca (o con false) el refresh sigue siendo el de siempre', function (mixed $flag) {
    $tokens = $flag === 'omitted' ? sessionLogin($this) : publicLogin($this, $flag);

    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addDays(7)->getTimestamp());
})->with([
    'sin el campo' => ['omitted'],
    'false' => [false],
    'cero' => [0],
]);

test('🔴 f) cada pedido con el access extiende el refresh: quien sigue trabajando no queda afuera', function () {
    $tokens = publicLogin($this);

    Carbon::setTestNow(now()->addMinutes(10));
    expect(sessionMe($this, $tokens['access_token']))->toBe(200);
    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addMinutes(15)->getTimestamp());

    // Minuto 20: el access ya venció, el refresh (extendido al 25) todavía sirve.
    Carbon::setTestNow(now()->addMinutes(10));
    expect(sessionMe($this, $tokens['access_token']))->toBe(401);
    [$status, $body] = sessionRefresh($this, $tokens['refresh_token']);
    expect($status)->toBe(200, json_encode($body));

    // Sin rotación el refresh es el mismo, y el refresh también es uso.
    expect($body['data']['refresh_token'])->toBe($tokens['refresh_token']);
    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addMinutes(15)->getTimestamp());
    expect($body['data']['expires_in'])->toBeLessThanOrEqual(900);

    // El access nuevo también lleva la marca: su uso sigue extendiendo.
    Carbon::setTestNow(now()->addMinutes(14));
    expect(sessionMe($this, $body['data']['access_token']))->toBe(200);
    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addMinutes(15)->getTimestamp());
});

test('🔴 f) 15 minutos sin uso: el refresh ya no sirve', function () {
    $tokens = publicLogin($this);

    Carbon::setTestNow(now()->addMinutes(15)->addSecond());
    [$status] = sessionRefresh($this, $tokens['refresh_token']);

    expect($status)->toBe(401);
});

test('f) con rotación, el refresh nuevo hereda los 15 minutos y la marca', function () {
    RefreshSessionAuthController::$rotate = true;
    $tokens = publicLogin($this);

    Carbon::setTestNow(now()->addMinutes(12));
    [$status, $body] = sessionRefresh($this, $tokens['refresh_token']);
    expect($status)->toBe(200);
    $refresh = $body['data']['refresh_token'];
    expect($refresh)->not->toBe($tokens['refresh_token']);
    expect(expiresOf($refresh))->toBe(now()->addMinutes(15)->getTimestamp());

    Carbon::setTestNow(now()->addMinutes(10));
    expect(sessionMe($this, $body['data']['access_token']))->toBe(200);
    expect(expiresOf($refresh))->toBe(now()->addMinutes(15)->getTimestamp());
});

test('f) los 15 minutos salen de la config', function () {
    config(['mk_director.auth.ttl.public_device_idle_seconds' => 600]);
    $tokens = publicLogin($this);

    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addMinutes(10)->getTimestamp());
});

test('f) un refresh del scope más corto que la inactividad no se alarga', function () {
    RefreshSessionAuthController::$ttl = 300;
    $tokens = publicLogin($this);

    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addMinutes(5)->getTimestamp());
});

test('f) una marca que no es booleana: 422 y no hay sesión', function () {
    $response = $this->httpPost('/api/admin/auth/login', [
        'email' => 'admin@refresh.local',
        'password' => 'secret-123',
        'public_device' => 'quizas',
    ]);

    expect($response->getStatusCode())->toBe(422);
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

test('f) el pedido de una sesión normal no toca su refresh', function () {
    $tokens = sessionLogin($this);

    Carbon::setTestNow(now()->addMinutes(10));
    expect(sessionMe($this, $tokens['access_token']))->toBe(200);

    expect(expiresOf($tokens['refresh_token']))->toBe(now()->subMinutes(10)->addDays(7)->getTimestamp());
});

test('🔴 f) cada pedido extiende, pero nunca más allá del refresh del scope', function () {
    RefreshSessionAuthController::$ttl = 300;
    $tokens = publicLogin($this);

    Carbon::setTestNow(now()->addMinute());
    expect(sessionMe($this, $tokens['access_token']))->toBe(200);

    expect(expiresOf($tokens['refresh_token']))->toBe(now()->addMinutes(5)->getTimestamp());
});
