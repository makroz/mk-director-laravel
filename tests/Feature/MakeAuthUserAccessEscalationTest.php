<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\NewAccessToken;
use Mk\Director\Auth\Access\AccessGrantDeniedException;
use Mk\Director\Auth\Access\AccessGrantGuard;
use Mk\Director\Auth\Models\Ability;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Auth\Models\Role;
use Mk\Director\Auth\Pivots\MkPivot;
use Mk\Director\Auth\Services\TokenIssuer;
use Mk\Director\Auth\Support\MorphPivot;
use Mk\Director\Managers\PluginManager;
use Mk\Director\Plugins\Enterprise\MkMultiTenantPlugin;
use Mk\Director\Tenancy\TenantContext;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\Concerns\RunsAuthUserScaffolder;
use Mk\Director\Tests\MkLaravelTestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * El CRUD GENERADO no deja escalar privilegios.
 *
 * Medido en el piloto NetPizza, por la cadena HTTP real: un admin cuya ÚNICA
 * ability era `admin.admins.update` hizo
 * `POST /api/admins/{su propio id}/abilities {abilities: ['admin.branches.viewAll', 'admin.admins.delete']}`
 * → 200, y las tuvo. Y nada impedía que ese mismo encargado bloqueara o borrara
 * al dueño (`PUT /api/admins/{dueño}` con `status=3`, o `DELETE`).
 *
 * Se ejecuta el código GENERADO — el controller, sus FormRequests y el Service —
 * sobre sqlite real con la migración generada. Un test sobre el guard solo
 * pasaría en verde con el controller sin llamarlo, que era exactamente el bug.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class, RunsAuthUserScaffolder::class);

afterEach(function () {
    $this->tearDownHttpApp();
    // Las migraciones de RBAC del paquete crean las pivots CON `user_type`, y
    // esa detección se cachea por proceso: sin limpiarla, el archivo siguiente
    // (con pivots sin la columna) escribe `user_type` y revienta.
    MorphPivot::flushSchemaCache();
    MkPivot::clearUserTypeCache();
    $this->cleanScaffolderTempDirs();
});

function bootGeneratedCrew(object $test): void
{
    [$exit, $output, $base] = $test->runScaffolderInTempDir(['scope' => 'Crew']);
    expect($exit)->toBe(0, $output);

    $module = "{$base}/app/Modules/Crew";
    foreach (array_merge(glob(dirname(__DIR__, 2).'/src/Auth/Database/Migrations/*.php') ?: [], glob("{$module}/Database/Migrations/*.php") ?: []) as $migration) {
        (require $migration)->up();
    }

    foreach ([
        'Enums/CrewStatus.php', 'Models/Crew.php', 'Repositories/Contracts/CrewRepositoryInterface.php',
        'Repositories/CrewRepository.php', 'Services/CrewService.php', 'Http/Requests/AssignAccessRequest.php',
        'Http/Requests/AssignRolesRequest.php', 'Http/Requests/UpdateCrewRequest.php', 'Http/Requests/AssignDirectAbilitiesRequest.php', 'Http/Resources/CrewResource.php', 'Http/Controllers/CrewController.php',
        'Http/Resources/RoleResource.php', 'Http/Resources/AbilityResource.php', 'Http/Controllers/RoleController.php', 'Http/Controllers/AbilityController.php', 'Http/Requests/SyncRoleAbilitiesRequest.php',
    ] as $file) {
        if (! class_exists('App\\Modules\\Crew\\'.str_replace(['/', '.php'], ['\\', ''], $file), false)
            && ! interface_exists('App\\Modules\\Crew\\'.str_replace(['/', '.php'], ['\\', ''], $file), false)
            && ! enum_exists('App\\Modules\\Crew\\'.str_replace(['/', '.php'], ['\\', ''], $file), false)) {
            require "{$module}/{$file}";
        }
    }

    // `$request->validate()` es una macro que en un consumer registra
    // `FoundationServiceProvider`; el kernel pelado de `BootsHttpApp` no la trae.
    Request::macro('validate', function (array $rules, ...$params) {
        return validator()->validate($this->all(), $rules, ...$params);
    });

    // Lo que hace el ServiceProvider generado: sin esto el controller no resuelve el Service.
    app()->bind('App\\Modules\\Crew\\Repositories\\Contracts\\CrewRepositoryInterface', 'App\\Modules\\Crew\\Repositories\\CrewRepository');

    foreach (['crew.crews.update', 'crew.crews.delete', 'crew.branches.viewAll', 'crew.roles.update', 'crew.roles.delete', '*'] as $name) {
        Ability::query()->firstOrCreate(['name' => $name]);
    }
}

/** @param  array<int, string>  $abilities */
function crewUser(string $name, array $abilities): AuthUser
{
    $class = 'App\\Modules\\Crew\\Models\\Crew';
    /** @var AuthUser $user */
    $user = $class::create(['name' => $name, 'email' => "{$name}@crew.test", 'password' => 'secreto123']);
    foreach ($abilities as $ability) {
        $user->giveAbilityTo($ability);
    }

    return $user->fresh(['roles.abilities', 'directAbilities']);
}

/** FormRequest generado, resuelto y validado como lo hace Laravel, con `$actor` autenticado. */
function crewFormRequest(string $class, array $data, AuthUser $actor): Request
{
    $request = ('App\\Modules\\Crew\\Http\\Requests\\'.$class)::create('/', 'POST', $data);
    $request->setContainer(app());
    // El Resource de la respuesta arma URLs: necesita la request en el container.
    // 🔴 ANTES del user resolver: al RE-bindear `request`, el AuthServiceProvider
    // le pisa el resolver con el del guard por defecto (que acá no autenticó a
    // nadie). Puesto al revés, desde la segunda request `user()` daba null y el
    // guard veía "sin actor": un verde que no medía nada.
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $actor);
    $request->validateResolved();

    return $request;
}

function crewDenial(Closure $fn): ?string
{
    try {
        $fn();
    } catch (AccessGrantDeniedException $e) {
        return $e->errorCode;
    }

    return null;
}

test('el caso medido: con sólo `update`, POST /{propio id}/abilities es 403 y no gana nada', function () {
    bootGeneratedCrew($this);
    $manager = crewUser('encargado', ['crew.crews.update']);
    $controller = new ('App\\Modules\\Crew\\Http\\Controllers\\CrewController');

    $request = crewFormRequest('AssignDirectAbilitiesRequest', ['abilities' => ['crew.branches.viewAll', 'crew.crews.delete']], $manager);

    expect(crewDenial(fn () => $controller->assignDirectAbilities((string) $manager->getKey(), $request)))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
    expect($manager->fresh(['roles.abilities', 'directAbilities'])->getEffectiveAbilities())->toBe(['crew.crews.update']);
});

test('/access y /roles sobre sí mismo también son 403', function () {
    bootGeneratedCrew($this);
    $manager = crewUser('encargado', ['crew.crews.update']);
    $controller = new ('App\\Modules\\Crew\\Http\\Controllers\\CrewController');
    Role::query()->create(['name' => 'super-admin', 'guard' => 'crew']);

    $access = crewFormRequest('AssignAccessRequest', ['roles' => ['super-admin'], 'abilities' => ['crew.branches.viewAll']], $manager);
    expect(crewDenial(fn () => $controller->assignAccess((string) $manager->getKey(), $access)))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);

    $roles = crewFormRequest('AssignRolesRequest', ['roles' => ['super-admin']], $manager);
    expect(crewDenial(fn () => $controller->assignRoles((string) $manager->getKey(), $roles)))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
});

test('a OTRO: conceder lo que no tiene es 403; lo que tiene pasa (contraprueba)', function () {
    bootGeneratedCrew($this);
    $manager = crewUser('encargado', ['crew.crews.update']);
    $staff = crewUser('mozo', []);
    $controller = new ('App\\Modules\\Crew\\Http\\Controllers\\CrewController');

    $escalate = crewFormRequest('AssignDirectAbilitiesRequest', ['abilities' => ['crew.branches.viewAll']], $manager);
    expect(crewDenial(fn () => $controller->assignDirectAbilities((string) $staff->getKey(), $escalate)))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);

    $held = crewFormRequest('AssignDirectAbilitiesRequest', ['abilities' => ['crew.crews.update']], $manager);
    expect($controller->assignDirectAbilities((string) $staff->getKey(), $held)->getStatusCode())->toBe(200);
    expect($staff->fresh(['roles.abilities', 'directAbilities'])->getEffectiveAbilities())->toBe(['crew.crews.update']);
});

test('Service generado: bloquear o borrar al dueño es 403; su propio status también', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    $manager = crewUser('encargado', ['crew.crews.update', 'crew.crews.delete']);
    $service = new ('App\\Modules\\Crew\\Services\\CrewService')(new ('App\\Modules\\Crew\\Repositories\\CrewRepository'));
    $asManager = Request::create('/', 'PUT');
    $asManager->setUserResolver(fn () => $manager);

    expect(crewDenial(fn () => $service->beforeUpdate($asManager, (string) $owner->getKey(), ['status' => 3])))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
    expect(crewDenial(fn () => $service->beforeDelete($asManager, $owner, (string) $owner->getKey())))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
    expect(crewDenial(fn () => $service->beforeUpdate($asManager, (string) $manager->getKey(), ['status' => 3])))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);

    // Contraprueba: el dueño sí bloquea al encargado, y el encargado edita su nombre.
    $asOwner = Request::create('/', 'PUT');
    $asOwner->setUserResolver(fn () => $owner);
    expect(crewDenial(fn () => $service->beforeUpdate($asOwner, (string) $manager->getKey(), ['status' => 3])))->toBeNull();
    expect(crewDenial(fn () => $service->beforeUpdate($asManager, (string) $manager->getKey(), ['name' => 'Nuevo'])))->toBeNull();
});

/**
 * 🔴 El Service de usuarios corría también para roles y abilities.
 *
 * `RoleController` y `AbilityController` generados declaraban el MISMO
 * `'service' => CrewService::class`, así que `PUT /roles/{id}` llegaba a
 * `CrewService::beforeUpdate()` con el id de un ROL y hacía
 * `Crew::find($id)`: buscaba un uuid con un entero. En Postgres eso es
 * `SQLSTATE[22P02]` → 500 en toda edición de un rol o una ability (medido en
 * RETO). En sqlite/MySQL no revienta, devuelve null — por eso se mide la
 * CONSULTA, que es la causa, y no el 500, que depende del motor.
 */
test('editar un rol NO busca un usuario con su id', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    $role = Role::query()->create(['name' => 'mesero', 'guard' => 'crew']);

    $queries = [];
    DB::listen(function ($q) use (&$queries) {
        $queries[] = $q->sql;
    });

    foreach ([
        ['RoleController', (string) $role->getKey(), ['name' => 'mozo', 'guard' => 'crew']],
    ] as [$class, $id, $data]) {
        $request = Request::create('/', 'PUT', $data);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $owner);

        $queries = [];
        $response = (new ('App\\Modules\\Crew\\Http\\Controllers\\'.$class))->update($request, $id);

        expect($response->getStatusCode())->toBe(200, $class);
        expect(array_filter($queries, fn (string $sql) => preg_match('/from ["`]?crews["`]?/i', $sql) === 1))
            ->toBe([], "{$class}::update consultó la tabla de usuarios");
    }

    expect($role->fresh()->name)->toBe('mozo');
});

test('la guarda sigue viva en el CRUD de USUARIOS: editar al dueño por el controller es 403', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    $manager = crewUser('encargado', ['crew.crews.update']);

    $request = Request::create('/', 'PUT', ['status' => 3]);
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $manager);

    $controller = new ('App\\Modules\\Crew\\Http\\Controllers\\CrewController');
    expect(crewDenial(fn () => $controller->update($request, (string) $owner->getKey())))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
});

/**
 * 🔴 Ponerle una clave nueva a un usuario desde el CRUD dejaba vivas sus sesiones.
 *
 * `password/change`, `password/reset` y los códigos las cierran; el `PUT
 * /crews/{id}` generado, no: quien estaba adentro con la clave vieja seguía
 * adentro (medido en un piloto, por HTTP).
 *
 * @return array{access: NewAccessToken, refresh: string}
 */
function crewSession(AuthUser $user): array
{
    if (! Schema::hasTable('personal_access_tokens')) {
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->uuidMorphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
    }

    return (new TokenIssuer)->issueTokenPair($user);
}

/** El PUT del CRUD de usuarios generado, con `$actor` autenticado por su token `$session`. */
function crewUserUpdate(array $data, AuthUser $actor, array $session, AuthUser $target): int
{
    $actor->withAccessToken($session['access']->accessToken);

    return (new ('App\\Modules\\Crew\\Http\\Controllers\\CrewController'))->update(crewPut($data, $actor), (string) $target->getKey())->getStatusCode();
}

test('clave nueva desde el CRUD: cierra todas las sesiones de ese usuario, y las de nadie más', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    $waiter = crewUser('mesero', []);
    $mine = crewSession($owner);
    crewSession($waiter);
    crewSession($waiter);

    expect(crewUserUpdate(['password' => 'clave-nueva-1'], $owner, $mine, $waiter))->toBe(200);

    expect($waiter->tokens()->count())->toBe(0)
        ->and($owner->tokens()->count())->toBe(2)
        ->and(Hash::check('clave-nueva-1', $waiter->fresh()->password))->toBeTrue();
});

test('la propia clave desde el CRUD: queda la sesión que hace el cambio, con su refresh; las otras se cierran', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    crewSession($owner);
    $mine = crewSession($owner);

    expect(crewUserUpdate(['password' => 'clave-nueva-1'], $owner, $mine, $owner))->toBe(200);

    expect($owner->tokens()->orderBy('id')->pluck('id')->all())
        ->toBe(collect([(int) $mine['refresh'], $mine['access']->accessToken->id])->sort()->values()->all());
});

test('editar sin clave, o con la clave vacía, no la cambia ni cierra sesiones', function (array $body) {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    $waiter = crewUser('mesero', []);
    $mine = crewSession($owner);
    crewSession($waiter);

    expect(crewUserUpdate(['name' => 'mozo'] + $body, $owner, $mine, $waiter))->toBe(200);

    expect($waiter->tokens()->count())->toBe(2)
        ->and($waiter->fresh()->name)->toBe('mozo')
        ->and(Hash::check('secreto123', $waiter->fresh()->password))->toBeTrue();
})->with(['sin clave' => [[]], 'null' => [['password' => null]], 'vacía' => [['password' => '']], 'sólo espacios' => [['password' => '         ']]]);

/**
 * 🔴 El CRUD de ROLES es otra puerta al mismo acceso.
 *
 * Editar las abilities de un rol es editárselas a TODOS los que lo tienen, y el
 * `RoleController` generado no pasaba por `AccessGrantGuard`: con sólo
 * `crew.roles.update`, un encargado le agregaba abilities a su PROPIO rol por
 * `PUT /roles/{id}/abilities` y las tenía (medido en RETO, #26).
 */
function crewRole(string $name, array $abilities, bool $fixed = false): Role
{
    $role = Role::query()->create(['name' => $name, 'guard' => 'crew', 'is_fixed' => $fixed ? 1 : 0]);
    $role->abilities()->sync(Ability::query()->whereIn('name', $abilities)->pluck('id'));

    return $role;
}

function crewRoleController(): object
{
    return new ('App\\Modules\\Crew\\Http\\Controllers\\RoleController');
}

function crewPut(array $data, AuthUser $actor, string $method = 'PUT'): Request
{
    $request = Request::create('/', $method, $data);
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $actor);

    return $request;
}

/** @return array<int, string> */
function roleAbilityNames(Role $role): array
{
    return $role->fresh()->abilities()->pluck('name')->sort()->values()->all();
}

test('rol: nadie cambia las abilities de un rol que TIENE — el caso medido', function () {
    bootGeneratedCrew($this);
    $role = crewRole('encargado', ['crew.roles.update', 'crew.crews.update']);
    $manager = crewUser('encargado', []);
    $manager->assignRole($role);
    $manager = $manager->fresh(['roles.abilities', 'directAbilities']);

    $request = crewFormRequest('SyncRoleAbilitiesRequest', ['abilities' => ['crew.roles.update', 'crew.crews.update', 'crew.crews.delete']], $manager);

    expect(crewDenial(fn () => crewRoleController()->syncAbilities((string) $role->getKey(), $request)))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
    expect(roleAbilityNames($role))->toBe(['crew.crews.update', 'crew.roles.update']);
});

test('rol: sólo se agrega o se quita lo que el actor tiene; lo que tiene pasa (contraprueba)', function () {
    bootGeneratedCrew($this);
    $manager = crewUser('encargado', ['crew.roles.update', 'crew.crews.update']);
    $waiter = crewRole('mesero', []);

    $escalate = crewFormRequest('SyncRoleAbilitiesRequest', ['abilities' => ['crew.branches.viewAll']], $manager);
    expect(crewDenial(fn () => crewRoleController()->syncAbilities((string) $waiter->getKey(), $escalate)))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(roleAbilityNames($waiter))->toBe([]);

    $held = crewFormRequest('SyncRoleAbilitiesRequest', ['abilities' => ['crew.crews.update']], $manager);
    expect(crewRoleController()->syncAbilities((string) $waiter->getKey(), $held)->getStatusCode())->toBe(200);
    expect(roleAbilityNames($waiter))->toBe(['crew.crews.update']);
});

test('rol: nadie toca un rol que tiene alguien con MÁS acceso — ni sync, ni edición, ni borrado', function () {
    bootGeneratedCrew($this);
    $cashier = crewRole('caja', ['crew.crews.update']);
    $owner = crewUser('dueño', ['*']);
    $owner->assignRole($cashier);
    $manager = crewUser('encargado', ['crew.roles.update', 'crew.roles.delete', 'crew.crews.update']);

    // Un sync que no cambia nada: el rol es de alguien con más acceso, y eso ya alcanza.
    $sync = crewFormRequest('SyncRoleAbilitiesRequest', ['abilities' => ['crew.crews.update']], $manager);
    expect(crewDenial(fn () => crewRoleController()->syncAbilities((string) $cashier->getKey(), $sync)))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
    expect(crewDenial(fn () => crewRoleController()->update(crewPut(['name' => 'otra', 'guard' => 'crew'], $manager), (string) $cashier->getKey())))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
    expect(crewDenial(fn () => crewRoleController()->destroy(crewPut([], $manager, 'DELETE'), (string) $cashier->getKey())))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);

    expect(Role::query()->whereKey($cashier->getKey())->value('name'))->toBe('caja');
    expect(roleAbilityNames($cashier))->toBe(['crew.crews.update']);
});

test('rol FIJO: no se edita, sincroniza ni borra por el CRUD, ni con `*`', function () {
    bootGeneratedCrew($this);
    $superAdmin = crewRole('super-admin', ['*'], fixed: true);
    $owner = crewUser('dueño', ['*']);

    $sync = crewFormRequest('SyncRoleAbilitiesRequest', ['abilities' => ['crew.crews.update']], $owner);
    expect(crewDenial(fn () => crewRoleController()->syncAbilities((string) $superAdmin->getKey(), $sync)))->toBe(AccessGrantGuard::ERR_FIXED_ROLE);
    expect(crewDenial(fn () => crewRoleController()->update(crewPut(['name' => 'nadie', 'guard' => 'crew'], $owner), (string) $superAdmin->getKey())))->toBe(AccessGrantGuard::ERR_FIXED_ROLE);
    expect(crewDenial(fn () => crewRoleController()->destroy(crewPut([], $owner, 'DELETE'), (string) $superAdmin->getKey())))->toBe(AccessGrantGuard::ERR_FIXED_ROLE);

    expect(Role::query()->whereKey($superAdmin->getKey())->value('name'))->toBe('super-admin');
    expect(roleAbilityNames($superAdmin))->toBe(['*']);
});

test('rol: el CRUD no escribe `is_fixed`, ni en el alta ni en la edición', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    $waiter = crewRole('mesero', []);

    expect(crewRoleController()->store(crewPut(['name' => 'intocable', 'guard' => 'crew', 'is_fixed' => 1], $owner, 'POST'))->getStatusCode())->toBe(201);
    expect(crewRoleController()->update(crewPut(['name' => 'mesero', 'guard' => 'crew', 'is_fixed' => 1], $owner), (string) $waiter->getKey())->getStatusCode())->toBe(200);

    expect(Role::query()->where('name', 'intocable')->firstOrFail()->is_fixed->value)->toBe(0);
    expect($waiter->fresh()->is_fixed->value)->toBe(0);
});

/**
 * 🔴 The role's `guard` came from the body. Measured by QA on a pilot: with only
 * `admin.roles.create` and `admin.roles.update`, `POST /roles {"guard":"customer"}`
 * was a 201 with that guard, and the role then took `customer.*` abilities the
 * actor did not hold, because `AccessGrantGuard` reads a role of another scope as
 * a managed resource whose own names the route already gated. Without `guard`
 * the role was left with the column default (`web`), which is no scope at all.
 */
test('rol: el `guard` del alta es el del scope, mande lo que mande el body — también en lote', function () {
    bootGeneratedCrew($this);
    $manager = crewUser('encargado', ['crew.roles.update']);

    expect(crewRoleController()->store(crewPut(['name' => 'ajeno', 'guard' => 'customer'], $manager, 'POST'))->getStatusCode())->toBe(201);
    expect(crewRoleController()->store(crewPut(['name' => 'sin-guard'], $manager, 'POST'))->getStatusCode())->toBe(201);
    expect(crewRoleController()->store(crewPut([['name' => 'lote-a', 'guard' => 'platform'], ['name' => 'lote-b']], $manager, 'POST'))->getStatusCode())->toBe(201);

    expect(Role::query()->whereIn('name', ['ajeno', 'sin-guard', 'lote-a', 'lote-b'])->pluck('guard', 'name')->all())
        ->toEqualCanonicalizing(['ajeno' => 'crew', 'sin-guard' => 'crew', 'lote-a' => 'crew', 'lote-b' => 'crew'])
        ->toHaveCount(4);
});

test('rol: editar no cambia el `guard`; el resto del body sí se escribe (contraprueba)', function () {
    bootGeneratedCrew($this);
    $manager = crewUser('encargado', ['crew.roles.update']);
    $waiter = crewRole('mesero', []);

    expect(crewRoleController()->update(crewPut(['name' => 'mozo', 'guard' => 'customer'], $manager), (string) $waiter->getKey())->getStatusCode())->toBe(200);

    expect($waiter->fresh()->only(['name', 'guard']))->toBe(['name' => 'mozo', 'guard' => 'crew']);
});

/**
 * 🔴 The table `roles` is shared by every scope and the generated CRUD read it
 * whole. With `crew.roles.update`, a role of ANOTHER scope was reachable by id,
 * and `AccessGrantGuard` let its own scope's abilities through (it reads such a
 * role as a managed resource the route already gated). The generated controller
 * only sees the roles of its scope: another scope's role is a 404, even with `*`.
 */
test('🔴 rol de OTRO scope: no se lista, y ver, editar, sincronizar y borrar dan 404 sin escribir, ni con `*`', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    crewRole('mesero', []);
    $foreign = [
        Role::query()->create(['name' => 'cliente-vip', 'guard' => 'customer']),
        Role::query()->create(['name' => 'cliente', 'guard' => 'customer']),
    ];

    $all404 = ['update' => '404', 'sync' => '404', 'destroy' => '404'];
    expect(crewForeignOutcomes($owner, ...$foreign))->toBe(['cliente-vip' => $all404, 'cliente' => $all404]);
    expect(fn () => crewRoleController()->show(crewPut([], $owner, 'GET'), (string) $foreign[0]->getKey()))->toThrow(ModelNotFoundException::class);

    foreach ($foreign as $role) {
        expect($role->fresh()?->only(['name', 'guard']))->toBe(['name' => $role->name, 'guard' => 'customer'])
            ->and(roleAbilityNames($role))->toBe([]);
    }

    $listed = crewRoleController()->index(crewPut([], $owner, 'GET'))->getContent();
    expect($listed)->toContain('mesero')->not->toContain('cliente');
});

/**
 * A manager scope administers the roles of the scopes it declares in
 * `$roleGuards` (what `--managed-by` adds): those are listed, edited and
 * created with their own guard. Any other scope stays closed.
 */
test('rol: con un scope declarado en `$roleGuards`, sus roles se administran; los de un tercero siguen cerrados', function () {
    bootGeneratedCrew($this);
    if (! class_exists('CrewManagingCustomerRoleController', false)) {
        eval('class CrewManagingCustomerRoleController extends \\App\\Modules\\Crew\\Http\\Controllers\\RoleController { protected array $roleGuards = ["crew", "customer"]; }');
    }
    $controller = fn () => new CrewManagingCustomerRoleController;
    $owner = crewUser('dueño', ['*']);
    $customer = Role::query()->create(['name' => 'cliente-vip', 'guard' => 'customer']);
    $platform = Role::query()->create(['name' => 'soporte', 'guard' => 'platform']);

    expect($controller()->update(crewPut(['name' => 'cliente-oro', 'guard' => 'crew'], $owner), (string) $customer->getKey())->getStatusCode())->toBe(200);
    expect($customer->fresh()->only(['name', 'guard']))->toBe(['name' => 'cliente-oro', 'guard' => 'customer']);
    expect(fn () => $controller()->update(crewPut(['name' => 'tomado'], $owner), (string) $platform->getKey()))->toThrow(ModelNotFoundException::class);

    foreach (['customer' => 'customer', 'platform' => 'crew', '' => 'crew'] as $sent => $stored) {
        $name = 'nuevo-'.($sent ?: 'sin-guard');
        expect($controller()->store(crewPut(array_filter(['name' => $name, 'guard' => $sent ?: null]), $owner, 'POST'))->getStatusCode())->toBe(201);
        expect(Role::query()->where('name', $name)->value('guard'))->toBe($stored);
    }

    $listed = $controller()->index(crewPut([], $owner, 'GET'))->getContent();
    expect($listed)->toContain('cliente-oro')->not->toContain('soporte');
});

/**
 * 🔴 Las abilities eran la tercera puerta al mismo acceso.
 *
 * Roles y grants apuntan a la ability por id: renombrarla es cambiarles el
 * permiso a todos los que la tienen, y borrarla es sacárselo. Medido en RETO
 * (#27): con `admin.abilities.update`, un admin renombró una ability suya a
 * `admin.*` y tuvo el scope entero. Ahora son del sistema
 * (`mk:discover-abilities`): el controller generado sólo lee, y escribir es 405
 * aunque alguien le agregue una ruta — ni con `*`.
 */
test('ability: el controller generado no crea, edita ni borra — ni con `*`', function () {
    bootGeneratedCrew($this);
    $owner = crewUser('dueño', ['*']);
    $ability = Ability::query()->where('name', 'crew.branches.viewAll')->firstOrFail();
    $controller = new ('App\\Modules\\Crew\\Http\\Controllers\\AbilityController');

    $status = function (Closure $fn): ?int {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }

        return null;
    };

    expect($status(fn () => $controller->store(crewPut(['name' => 'crew.reports.export'], $owner, 'POST'))))->toBe(405)
        ->and($status(fn () => $controller->update(crewPut(['name' => 'crew.*'], $owner), (string) $ability->getKey())))->toBe(405)
        ->and($status(fn () => $controller->destroy(crewPut([], $owner, 'DELETE'), (string) $ability->getKey())))->toBe(405);

    expect($ability->fresh()->name)->toBe('crew.branches.viewAll')
        ->and(Ability::query()->where('name', 'crew.reports.export')->exists())->toBeFalse();
});

/**
 * 🔴 Un rol de OTRO tenant tiene que dar 404, no la 403 de la guarda.
 *
 * `update()`, `destroy()` y `syncAbilities()` cargaban el rol con un
 * `Role::findOrFail()` pelado ANTES del lookup del CRUD, que es el que corre los
 * `beforeQuery` de los plugins (el filtro de `MkMultiTenantPlugin`). Con un
 * plugin de tenant, la guarda veía la fila ajena: un rol fijo daba
 * `ERR_FIXED_ROLE` (403, que confirma que existe y que es fijo) donde el CRUD
 * daba 404 — y el sync, que no pasa por el CRUD, ESCRIBÍA el rol del otro
 * tenant con quien tuviera `*`.
 */
function crewTenantRoles(): array
{
    Schema::table('roles', fn ($t) => $t->string('tenant_id')->nullable());
    $insert = fn (string $name, int $fixed) => Role::query()->withoutGlobalScopes()->findOrFail(
        DB::table('roles')->insertGetId(['name' => $name, 'guard' => 'crew', 'tenant_id' => 'roma', 'is_fixed' => $fixed])
    );

    return [$insert('ajeno-fijo', 1), $insert('ajeno', 0)];
}

/** Cada llamada, lo que salió: `404`, el código de la guarda, o el status HTTP. */
function crewForeignOutcomes(AuthUser $actor, Role $fixed, Role $plain): array
{
    $outcome = function (Closure $fn): string {
        try {
            return (string) $fn()->getStatusCode();
        } catch (ModelNotFoundException) {
            return '404';
        } catch (AccessGrantDeniedException $e) {
            return $e->errorCode;
        }
    };

    $out = [];
    foreach ([$fixed, $plain] as $role) {
        $id = (string) $role->getKey();
        $out[$role->name] = [
            'update' => $outcome(fn () => crewRoleController()->update(crewPut(['name' => 'tomado', 'guard' => 'crew'], $actor), $id)),
            'sync' => $outcome(fn () => crewRoleController()->syncAbilities($id, crewFormRequest('SyncRoleAbilitiesRequest', ['abilities' => ['crew.crews.update']], $actor))),
            'destroy' => $outcome(fn () => crewRoleController()->destroy(crewPut([], $actor, 'DELETE'), $id)),
        ];
    }

    return $out;
}

test('🔴 rol de otro tenant con un plugin de tenant: 404 en editar, sincronizar y borrar, y no se escribe', function () {
    bootGeneratedCrew($this);
    [$fixed, $plain] = crewTenantRoles();
    app()->bind(MkMultiTenantPlugin::class, fn () => new MkMultiTenantPlugin(['column' => 'tenant_id']));
    app(PluginManager::class)->registerPlugin(MkMultiTenantPlugin::class);

    $owner = crewUser('dueño', ['*']);
    $owner->setAttribute('client_id', 'napoli'); // lo que lee el plugin (`getTenantId()`)

    $all404 = ['update' => '404', 'sync' => '404', 'destroy' => '404'];
    expect(crewForeignOutcomes($owner, $fixed, $plain))->toBe(['ajeno-fijo' => $all404, 'ajeno' => $all404]);

    foreach ([$fixed, $plain] as $role) {
        $row = Role::query()->withoutGlobalScopes()->find($role->getKey());
        expect($row?->name)->toBe($role->name)->and(roleAbilityNames($row))->toBe([]);
    }
});

test('rol de otro tenant con `roles_per_tenant`: 404 en editar, sincronizar y borrar', function () {
    bootGeneratedCrew($this);
    [$fixed, $plain] = crewTenantRoles();
    config(['mk_director.tenant.roles_per_tenant' => true]);
    app(TenantContext::class)->set('napoli');

    $owner = crewUser('dueño', ['*']);
    $all404 = ['update' => '404', 'sync' => '404', 'destroy' => '404'];

    try {
        expect(crewForeignOutcomes($owner, $fixed, $plain))->toBe(['ajeno-fijo' => $all404, 'ajeno' => $all404]);
    } finally {
        app(TenantContext::class)->flush();
    }

    expect(Role::query()->withoutGlobalScopes()->whereIn('id', [$fixed->getKey(), $plain->getKey()])->pluck('name')->sort()->values()->all())
        ->toBe(['ajeno', 'ajeno-fijo']);
});

test('🔴 usuario de otro tenant con un plugin de tenant: /access, /roles y /abilities dan 404 y no se escribe', function () {
    bootGeneratedCrew($this);
    Schema::table('crews', fn ($t) => $t->string('client_id')->nullable());
    app(PluginManager::class)->registerPlugin(MkMultiTenantPlugin::class);

    $owner = crewUser('dueño', ['*']);
    $foreign = crewUser('ajeno', []);
    DB::table('crews')->where('id', $owner->getKey())->update(['client_id' => 'napoli']);
    DB::table('crews')->where('id', $foreign->getKey())->update(['client_id' => 'roma']);
    $owner = $owner->fresh(['roles.abilities', 'directAbilities']);
    Role::query()->create(['name' => 'mesero', 'guard' => 'crew']);

    $controller = new ('App\\Modules\\Crew\\Http\\Controllers\\CrewController');
    $id = (string) $foreign->getKey();
    $outcome = function (Closure $fn): string {
        try {
            return (string) $fn()->getStatusCode();
        } catch (ModelNotFoundException) {
            return '404';
        }
    };

    expect([
        'access' => $outcome(fn () => $controller->assignAccess($id, crewFormRequest('AssignAccessRequest', ['roles' => ['mesero'], 'abilities' => ['crew.crews.update']], $owner))),
        'roles' => $outcome(fn () => $controller->assignRoles($id, crewFormRequest('AssignRolesRequest', ['roles' => ['mesero']], $owner))),
        'abilities' => $outcome(fn () => $controller->assignDirectAbilities($id, crewFormRequest('AssignDirectAbilitiesRequest', ['abilities' => ['crew.crews.update']], $owner))),
    ])->toBe(['access' => '404', 'roles' => '404', 'abilities' => '404']);

    expect($foreign->fresh(['roles.abilities', 'directAbilities'])->getEffectiveAbilities())->toBe([])
        ->and($foreign->fresh()->roles()->count())->toBe(0);
});
