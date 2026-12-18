<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mk\Director\Auth\Access\AccessGrantDeniedException;
use Mk\Director\Auth\Access\AccessGrantGuard;
use Mk\Director\Auth\Models\Ability;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Auth\Models\Role;
use Mk\Director\Auth\Pivots\MkAbilityUserPivot;
use Mk\Director\Auth\Pivots\MkPivot;
use Mk\Director\Auth\Pivots\MkRoleUserPivot;
use Mk\Director\Auth\Support\MorphPivot;
use Mk\Director\Database\Eloquent\Relations\MkBelongsToMany;
use Mk\Director\Tenancy\TenantContext;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * `AccessGrantGuard`: nadie se da a sí mismo lo que no tiene, ni se lo saca a
 * quien tiene más que él.
 *
 * Medido en el piloto NetPizza, por la cadena HTTP real: un encargado cuya
 * ÚNICA ability era `admin.admins.update` hizo
 * `POST /api/admins/{su propio id}/abilities {abilities: ['admin.branches.viewAll', 'admin.admins.delete']}`
 * → 200, y `canMk('admin.branches.viewAll')` pasó a true. El endpoint generado
 * lo gateaba sólo con `update`, y su propio comentario decía «puede escalar
 * privilegios si no se gatea explícitamente».
 *
 * Contra sqlite real, con las migraciones de RBAC del paquete: las abilities
 * efectivas salen de roles y grants directos de verdad, no de un mock.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

afterEach(function () {
    $this->tearDownHttpApp();
    // Las migraciones de RBAC del paquete crean las pivots CON `user_type`, y
    // esa detección se cachea por proceso: sin limpiarla, el archivo siguiente
    // (con pivots sin la columna) escribe `user_type` y revienta.
    MorphPivot::flushSchemaCache();
    MkPivot::clearUserTypeCache();
});

/** Los overrides de pivots que el scaffolder emite en todo modelo de scope. */
trait GuardTestPivots
{
    public function roles(): BelongsToMany
    {
        return MkBelongsToMany::from(
            $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id')
                ->using(MkRoleUserPivot::class)
                ->wherePivot('user_type', static::class)
                ->withTimestamps()
        );
    }

    public function directAbilities(): BelongsToMany
    {
        return MkBelongsToMany::from(
            $this->belongsToMany(Ability::class, 'ability_user', 'user_id', 'ability_id')
                ->using(MkAbilityUserPivot::class)
                ->wherePivot('user_type', static::class)
                ->withTimestamps()
        );
    }
}

final class GuardAdmin extends AuthUser
{
    use GuardTestPivots;

    protected $table = 'guard_admins';

    protected $guarded = [];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->setAuthScope('admin');
    }
}

final class GuardMesero extends AuthUser
{
    use GuardTestPivots;

    protected $table = 'guard_meseros';

    protected $guarded = [];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->setAuthScope('mesero');
    }
}

function bootGuardWorld(object $test): void
{
    $test->bootHttpApp(GuardAdmin::class);
    // `mesero` is a real scope (a guard whose model extends `AuthUser`), as in
    // any app with a managed resource: that is what makes `mesero.*` names
    // "another known scope" for the guard.
    config([
        'auth.guards.mesero' => ['driver' => 'sanctum', 'provider' => 'meseros'],
        'auth.providers.meseros' => ['driver' => 'eloquent', 'model' => GuardMesero::class],
    ]);
    foreach (glob(dirname(__DIR__, 3).'/src/Auth/Database/Migrations/*.php') ?: [] as $migration) {
        (require $migration)->up();
    }
    foreach (['guard_admins', 'guard_meseros'] as $table) {
        Schema::create($table, function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('auth_scope')->nullable();
            $t->unsignedTinyInteger('status')->default(1);
            $t->timestamps();
        });
    }
}

/** @param  array<int, string>  $abilities  grants directos */
function guardUser(string $class, string $name, array $abilities = [], array $roles = []): AuthUser
{
    /** @var AuthUser $user */
    $user = $class::create(['name' => $name, 'password' => 'x']);
    foreach ($abilities as $ability) {
        $user->giveAbilityTo($ability);
    }
    foreach ($roles as $role) {
        $user->assignRole($role);
    }

    return $user->fresh(['roles.abilities', 'directAbilities']);
}

function guardRole(string $name, string $guard, array $abilities): Role
{
    $role = Role::query()->create(['name' => $name, 'guard' => $guard]);
    foreach ($abilities as $ability) {
        $id = Ability::query()->firstOrCreate(['name' => $ability])->id;
        DB::table('ability_role')->insert(['role_id' => $role->id, 'ability_id' => $id]);
    }

    return $role;
}

/** Corre `$fn` y devuelve el código del rechazo, o null si pasó. */
function guardDenial(Closure $fn): ?string
{
    try {
        $fn();
    } catch (AccessGrantDeniedException $e) {
        return $e->errorCode;
    }

    return null;
}

test('el caso medido: con sólo `admin.admins.update`, no se da a sí mismo abilities', function () {
    bootGuardWorld($this);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.admins.update']);

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($manager, $manager, null, ['admin.branches.viewAll', 'admin.admins.delete'])))
        ->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
});

test('a OTRO: sólo concede abilities que tiene; lo que tiene sí', function () {
    bootGuardWorld($this);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.admins.update', 'admin.orders.view']);
    $staff = guardUser(GuardAdmin::class, 'mozo');
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($manager, $staff, null, ['admin.branches.viewAll'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($manager, $staff, null, ['admin.orders.view'])))->toBeNull();
});

test('roles: concede un rol sólo si tiene TODAS sus abilities; `*` sólo lo da quien tiene `*`', function () {
    bootGuardWorld($this);
    guardRole('cajero', 'admin', ['admin.orders.view']);
    guardRole('gerente', 'admin', ['admin.orders.view', 'admin.branches.viewAll']);
    guardRole('super-admin', 'admin', ['*']);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.orders.view']);
    $staff = guardUser(GuardAdmin::class, 'mozo');
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($manager, $staff, ['cajero'], null)))->toBeNull();
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($manager, $staff, ['gerente'], null)))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($manager, $staff, ['super-admin'], null)))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
});

test('quitar lo que el actor no tiene también está prohibido (no desarma a quien tiene más)', function () {
    bootGuardWorld($this);
    guardRole('gerente', 'admin', ['admin.branches.viewAll']);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.orders.view', 'admin.admins.update']);
    // El target tiene sólo lo que el actor tiene (así no lo "supera") más un
    // grant directo del actor; quitarle ese grant sí se puede.
    $staff = guardUser(GuardAdmin::class, 'mozo', ['admin.orders.view']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($manager, $staff, null, [])))->toBeNull();

    // Un target con algo que el actor no tiene: el actor no puede tocarlo.
    $boss = guardUser(GuardAdmin::class, 'jefe', [], ['gerente']);
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($manager, $boss, [], null)))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
});

test('quien tiene `*` concede cualquier cosa (a otros)', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $staff = guardUser(GuardAdmin::class, 'mozo');
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($owner, $staff, ['super-admin'], ['admin.branches.viewAll'])))->toBeNull();
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($owner, $owner, [], null)))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
});

test('editar o borrar a quien tiene MÁS acceso: prohibido; a un par, permitido', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.admins.update', 'admin.admins.delete']);
    $peer = guardUser(GuardAdmin::class, 'par', ['admin.admins.update']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanUpdate($manager, $owner, ['status' => 3])))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
    expect(guardDenial(fn () => $guard->assertCanDelete($manager, $owner)))->toBe(AccessGrantGuard::ERR_TARGET_OUTRANKS_ACTOR);
    expect(guardDenial(fn () => $guard->assertCanUpdate($manager, $peer, ['status' => 3])))->toBeNull();
    expect(guardDenial(fn () => $guard->assertCanDelete($manager, $peer)))->toBeNull();
    expect(guardDenial(fn () => $guard->assertCanUpdate($owner, $manager, ['status' => 3])))->toBeNull();
});

test('nadie borra su propia cuenta, ni con `*`', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.admins.delete']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanDelete($owner, $owner)))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
    expect(guardDenial(fn () => $guard->assertCanDelete($manager, $manager)))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
    // Borrar a OTRO sigue igual; y sin actor (consola) no hay regla.
    expect(guardDenial(fn () => $guard->assertCanDelete($owner, $manager)))->toBeNull();
    expect(guardDenial(fn () => $guard->assertCanDelete(null, $owner)))->toBeNull();
});

test('su propio status: cambiarlo no; mandar el mismo valor o editar el nombre sí', function () {
    bootGuardWorld($this);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.admins.update']);
    DB::table('guard_admins')->where('id', $manager->getKey())->update(['status' => 3]);
    $manager = $manager->fresh(['roles.abilities', 'directAbilities']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanUpdate($manager, $manager, ['status' => 1])))->toBe(AccessGrantGuard::ERR_SELF_ACCESS_CHANGE);
    expect(guardDenial(fn () => $guard->assertCanUpdate($manager, $manager, ['status' => 3, 'name' => 'Nuevo'])))->toBeNull();
    expect(guardDenial(fn () => $guard->assertCanUpdate($manager, $manager, ['name' => 'Nuevo'])))->toBeNull();
});

test('otro scope (recurso managed): lo gatea la ability del manager, el guard no compara namespaces distintos', function () {
    bootGuardWorld($this);
    $admin = guardUser(GuardAdmin::class, 'admin', ['admin.meseros.update']);
    $mesero = guardUser(GuardMesero::class, 'mesero', ['mesero.orders.create']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($admin, $mesero, null, ['mesero.orders.create', 'mesero.tables.view'])))->toBeNull();
    expect(guardDenial(fn () => $guard->assertCanUpdate($admin, $mesero, ['status' => 3])))->toBeNull();
});

test('another scope: a shared name (no known scope prefix) or `*` is checked like in the same scope', function () {
    bootGuardWorld($this);
    $admin = guardUser(GuardAdmin::class, 'admin', ['admin.meseros.update', 'printing.print']);
    $mesero = guardUser(GuardMesero::class, 'mesero', ['mesero.orders.create']);
    $guard = app(AccessGrantGuard::class);

    // The measured case: only `admin.meseros.update`, and it hands out what it lacks.
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($admin, $mesero, null, ['mesero.orders.create', 'kitchen.send'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($admin, $mesero, null, ['mesero.orders.create', '*'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    // A shared name the actor holds passes; so do the other scope's own names.
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($admin, $mesero, null, ['mesero.orders.create', 'printing.print', 'mesero.tables.view'])))->toBeNull();
});

test('another scope: taking away a shared name the actor lacks is denied too', function () {
    bootGuardWorld($this);
    $admin = guardUser(GuardAdmin::class, 'admin', ['admin.meseros.update']);
    $mesero = guardUser(GuardMesero::class, 'mesero', ['mesero.orders.create', 'cash.charge']);

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($admin, $mesero, null, ['mesero.orders.create'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
});

test('another scope: assigning a role checks its shared names, not its own-scope ones', function () {
    bootGuardWorld($this);
    guardRole('cocina', 'mesero', ['mesero.orders.create', 'kitchen.send']);
    guardRole('salon', 'mesero', ['mesero.orders.create', 'mesero.tables.view']);
    $admin = guardUser(GuardAdmin::class, 'admin', ['admin.meseros.update']);
    $mesero = guardUser(GuardMesero::class, 'mesero');
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($admin, $mesero, ['cocina'], null)))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($admin, $mesero, ['salon'], null)))->toBeNull();
});

test('another scope: syncing or deleting a role of that scope checks the shared names that change', function () {
    bootGuardWorld($this);
    $role = guardRole('mesero-base', 'mesero', ['mesero.orders.create']);
    $kitchen = guardRole('mesero-cocina', 'mesero', ['mesero.orders.create', 'orders.lines.cancelPrinted']);
    $admin = guardUser(GuardAdmin::class, 'admin', ['admin.roles.update', 'printing.print']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeRole($admin, $role, ['mesero.orders.create', 'kitchen.send'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeRole($admin, $role, ['mesero.orders.create', '*'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeRole($admin, $role, ['mesero.orders.create', 'mesero.tables.view', 'printing.print'])))->toBeNull();
    // Deleting is `[]`: it takes away a shared name the actor lacks.
    expect(guardDenial(fn () => $guard->assertCanChangeRole($admin, $kitchen, [])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    // Editing the role without touching its abilities stays out of the rule.
    expect(guardDenial(fn () => $guard->assertCanChangeRole($admin, $kitchen, null)))->toBeNull();
});

test('another scope: only the target scope is left to the route, a THIRD known scope is checked', function () {
    bootGuardWorld($this);
    // A third real scope: `crew.*` names are neither the actor's nor the target's.
    config([
        'auth.guards.crew' => ['driver' => 'sanctum', 'provider' => 'crews'],
        'auth.providers.crews' => ['driver' => 'eloquent', 'model' => GuardMesero::class],
    ]);
    $role = guardRole('mesero-base', 'mesero', ['mesero.orders.create']);
    $admin = guardUser(GuardAdmin::class, 'admin', ['admin.meseros.update', 'admin.roles.update']);
    $mesero = guardUser(GuardMesero::class, 'mesero', ['mesero.orders.create']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($admin, $mesero, null, ['mesero.orders.create', 'crew.shifts.close'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeRole($admin, $role, ['mesero.orders.create', 'crew.shifts.close'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);

    $crewManager = guardUser(GuardAdmin::class, 'admin-crew', ['admin.meseros.update', 'crew.shifts.close']);
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($crewManager, $mesero, null, ['mesero.orders.create', 'crew.shifts.close', 'mesero.tables.view'])))->toBeNull();
});

test('holds() uses the resolver rule: a multi-segment wildcard covers only itself', function () {
    bootGuardWorld($this);
    $guard = app(AccessGrantGuard::class);
    $actor = guardUser(GuardAdmin::class, 'encargado', ['admin.discounts.*', 'orders.*']);

    expect($guard->holds($actor, 'admin.discounts.view'))->toBeFalse();
    expect($guard->holds($actor, 'admin.discounts.*'))->toBeTrue();
    expect($guard->holds($actor, 'orders.lines.cancelPrinted'))->toBeTrue();
});

test('sin actor (consola, seeders) no hay escalada que frenar', function () {
    bootGuardWorld($this);
    $staff = guardUser(GuardAdmin::class, 'mozo');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess(null, $staff, ['cualquiera'], ['admin.*'])))->toBeNull();
});

test('el rechazo se renderiza como 403 con el sobre del paquete y el código específico', function () {
    bootGuardWorld($this);
    $manager = guardUser(GuardAdmin::class, 'encargado', ['admin.admins.update']);

    try {
        app(AccessGrantGuard::class)->assertCanChangeAccess($manager, $manager, null, ['admin.x']);
        $this->fail('tenía que rechazar');
    } catch (AccessGrantDeniedException $e) {
        $response = $e->render(Request::create('/'));
        expect($response->getStatusCode())->toBe(403);
        $body = json_decode((string) $response->getContent(), true);
        expect($body['success'])->toBeFalse();
        expect($body['__extraData']['code'])->toBe('ERR_SELF_ACCESS_CHANGE');
    }
});

// ── S6b: the cross-tenant ability is never handed out by a tenant owner ─────
//
// `TenantMembershipGate` lets a user act in another tenant with the ability
// `mk_director.tenant.cross_tenant_ability` (default `tenancy.any`) by EXACT
// name. A tenant owner holds `*` inside its tenant, and `*` covers every name
// in `holds()`: without these rules that owner hands `tenancy.any` to anyone of
// its tenant, who then browses every tenant. Granting it (direct grant, role,
// role sync, ability rename/create/delete) needs the actor to hold it by exact
// name, and is refused while a tenant is in context.

/** Sets the tenant the request is acting in. */
function guardActingTenant(string $tenantId): void
{
    app(TenantContext::class)->set($tenantId);
}

test('🔴 S6b: an owner with `*` cannot grant tenancy.any directly', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $staff = guardUser(GuardAdmin::class, 'mozo');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($owner, $staff, null, ['tenancy.any'])))
        ->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
});

test('🔴 S6b: a case or spacing variant of tenancy.any is the same name for the grant check', function () {
    // A case-insensitive collation (MariaDB/MySQL `utf8mb4_unicode_ci`) resolves
    // `TENANCY.ANY` to the `tenancy.any` row when the grant is stored.
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $cashier = guardRole('cajero', 'admin', ['admin.orders.view']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $staff = guardUser(GuardAdmin::class, 'mozo');
    $guard = app(AccessGrantGuard::class);

    foreach (['TENANCY.ANY', 'Tenancy.Any', ' tenancy.any '] as $variant) {
        expect(guardDenial(fn () => $guard->assertCanChangeAccess($owner, $staff, null, [$variant])))
            ->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
        expect(guardDenial(fn () => $guard->assertCanChangeRole($owner, $cashier, ['admin.orders.view', $variant])))
            ->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    }
});

test('S6b: whoever holds tenancy.any by exact name grants it, with no tenant in context', function () {
    bootGuardWorld($this);
    $platform = guardUser(GuardAdmin::class, 'plataforma', ['tenancy.any']);
    $staff = guardUser(GuardAdmin::class, 'soporte');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($platform, $staff, null, ['tenancy.any'])))->toBeNull();
});

test('🔴 S6b: with a tenant in context nobody grants tenancy.any, not even its holder', function () {
    bootGuardWorld($this);
    $platform = guardUser(GuardAdmin::class, 'plataforma', ['tenancy.any']);
    $staff = guardUser(GuardAdmin::class, 'soporte');
    guardActingTenant('t-a');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($platform, $staff, null, ['tenancy.any'])))
        ->toBe(AccessGrantGuard::ERR_PLATFORM_ABILITY);
});

test('S6b: taking tenancy.any away needs the same (an owner with `*` cannot)', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $staff = guardUser(GuardAdmin::class, 'soporte', ['tenancy.any']);

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($owner, $staff, null, [])))
        ->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
});

test('🔴 S6b: assigning a role that carries tenancy.any needs it by exact name', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    guardRole('navegante', 'admin', ['tenancy.any']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $platform = guardUser(GuardAdmin::class, 'plataforma', ['tenancy.any']);
    $staff = guardUser(GuardAdmin::class, 'soporte');
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAccess($owner, $staff, ['navegante'], null)))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeAccess($platform, $staff, ['navegante'], null)))->toBeNull();
});

test('🔴 S6b: an owner with `*` cannot sync tenancy.any into a role (the `*` shortcut does not skip it)', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $cashier = guardRole('cajero', 'admin', ['admin.orders.view']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $platform = guardUser(GuardAdmin::class, 'plataforma', ['tenancy.any']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeRole($owner, $cashier, ['admin.orders.view', 'tenancy.any'])))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    // only the names that change are checked: the holder adds tenancy.any
    expect(guardDenial(fn () => $guard->assertCanChangeRole($platform, $cashier, ['admin.orders.view', 'tenancy.any'])))->toBeNull();
});

test('S6b: syncing tenancy.any into a role with a tenant in context is refused', function () {
    bootGuardWorld($this);
    $cashier = guardRole('cajero', 'admin', []);
    $platform = guardUser(GuardAdmin::class, 'plataforma', ['tenancy.any']);
    guardActingTenant('t-a');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeRole($platform, $cashier, ['tenancy.any'])))
        ->toBe(AccessGrantGuard::ERR_PLATFORM_ABILITY);
});

test('🔴 S6b: an owner with `*` cannot rename an ability to tenancy.any, create it, or delete it', function () {
    bootGuardWorld($this);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $view = Ability::query()->create(['name' => 'admin.orders.view']);
    $cross = Ability::query()->create(['name' => 'tenancy.any']);
    $guard = app(AccessGrantGuard::class);

    expect(guardDenial(fn () => $guard->assertCanChangeAbility($owner, $view, 'tenancy.any')))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanChangeAbility($owner, null, 'tenancy.any')))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    expect(guardDenial(fn () => $guard->assertCanDeleteAbility($owner, $cross)))->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
    // other names keep the `*` rule
    expect(guardDenial(fn () => $guard->assertCanChangeAbility($owner, null, 'admin.orders.export')))->toBeNull();
});

test('S6b: with the config key empty nobody crosses by permission, and the grant is an ordinary name', function () {
    bootGuardWorld($this);
    config(['mk_director.tenant.cross_tenant_ability' => '']);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $staff = guardUser(GuardAdmin::class, 'mozo');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($owner, $staff, null, ['tenancy.any'])))->toBeNull();
});

test('S6b: the name comes from mk_director.tenant.cross_tenant_ability', function () {
    bootGuardWorld($this);
    config(['mk_director.tenant.cross_tenant_ability' => 'platform.browse']);
    guardRole('super-admin', 'admin', ['*']);
    $owner = guardUser(GuardAdmin::class, 'dueño', [], ['super-admin']);
    $staff = guardUser(GuardAdmin::class, 'mozo');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess($owner, $staff, null, ['platform.browse'])))
        ->toBe(AccessGrantGuard::ERR_ACCESS_NOT_HELD);
});

test('S6b: without an actor (console, seeders) tenancy.any is granted: it is the operator path', function () {
    bootGuardWorld($this);
    $staff = guardUser(GuardAdmin::class, 'soporte');
    guardActingTenant('t-a');

    expect(guardDenial(fn () => app(AccessGrantGuard::class)->assertCanChangeAccess(null, $staff, null, ['tenancy.any'])))->toBeNull();
});
