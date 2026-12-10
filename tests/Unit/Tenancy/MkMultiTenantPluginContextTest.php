<?php

declare(strict_types=1);

namespace Mk\Director\Tests\Unit\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Mk\Director\Plugins\Enterprise\MkMultiTenantPlugin;
use Mk\Director\Tenancy\TenantContext;
use Mk\Director\Tests\MkLaravelTestCase;
use Mockery;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * `MkMultiTenantPlugin` uses the user's own tenant (`getTenantId()`, then the
 * legacy column). It takes the {@see TenantContext} tenant instead only when
 * {@see \Mk\Director\Tenancy\TenantMembershipGate::allows()} lets the user act
 * there: `belongsToTenant()` or the cross-tenant ability (S6b).
 *
 * The context holds the raw X-Tenant-ID header: `TenantResolver` sets it before
 * authentication and only `mk.auth` (TenantMembershipGate) checks it against the
 * user. On a route authenticated another way, trusting it alone would let a
 * user of tenant A read and write tenant B. A user without tenant and without
 * the permission resolves nothing (strict: 401), as without a user.
 */
uses(MkLaravelTestCase::class);

// The plugin asks TenantMembershipGate (the shared rule); a real Laravel app
// aliases the config contract it needs, the bare test container does not.
beforeEach(fn () => app()->alias('config', \Illuminate\Contracts\Config\Repository::class));

afterEach(fn () => Mockery::close());

/**
 * A user whose tenant comes from `getTenantId()` (HasTenantMembership), with
 * its abilities and the tenants `belongsToTenant()` accepts.
 */
function contextPluginUser(string|int|null $tenantId, array $abilities = [], array $memberOf = []): object
{
    return new class($tenantId, $abilities, $memberOf)
    {
        public function __construct(private string|int|null $tenantId, private array $abilities, private array $memberOf) {}

        public function getTenantId(): string|int|null
        {
            return $this->tenantId;
        }

        public function belongsToTenant(string|int $tenantId): bool
        {
            return in_array((string) $tenantId, $this->memberOf, true);
        }

        public function getEffectiveAbilities(): array
        {
            return $this->abilities;
        }
    };
}

function contextPluginRequest(?object $user, string $method = 'POST'): Request
{
    $request = Request::create('/api/v1/foo', $method);
    $request->setUserResolver(fn () => $user);

    return $request;
}

function contextPluginSetTenant(string|int $tenantId): void
{
    $context = new TenantContext;
    $context->set($tenantId);
    app()->instance(TenantContext::class, $context);
}

test('beforeSave keeps the user tenant over a different context tenant', function () {
    // Off mk.auth routes nothing checks the header against the user, so a
    // user with a tenant never writes into the header's tenant.
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser('t-user')), $data, 'create');

    expect($data['client_id'])->toBe('t-user');
});

test('beforeSave falls back to the user tenant when the context is empty', function () {
    app()->instance(TenantContext::class, new TenantContext);
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser('t-user')), $data, 'create');

    expect($data['client_id'])->toBe('t-user');
});

test('beforeSave falls back to the legacy column when the context is not bound', function () {
    $user = new \stdClass;
    $user->client_id = 't-legacy';
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest($user), $data, 'create');

    expect($data['client_id'])->toBe('t-legacy');
});

test('beforeSave of a user with tenant and the cross-tenant ability uses the context tenant', function () {
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser('t-user', ['tenancy.any'])), $data, 'create');

    expect($data['client_id'])->toBe('t-header');
});

test('beforeSave of a user with tenant that belongsToTenant() the context uses the context tenant', function () {
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser('t-user', [], ['t-header'])), $data, 'create');

    expect($data['client_id'])->toBe('t-header');
});

test('🔴 the wildcard * does not take the plugin to the context tenant', function () {
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser('t-user', ['*'])), $data, 'create');

    expect($data['client_id'])->toBe('t-user');
});

test('a super-admin without tenant (getTenantId() null) with the cross-tenant ability gets the context tenant', function () {
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'tenant_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser(null, ['tenancy.any'])), $data, 'create');

    expect($data['tenant_id'])->toBe('t-header');
});

test('beforeDelete compares the row against the user tenant, not a different context tenant', function () {
    contextPluginSetTenant('t-header');
    $model = new \stdClass;
    $model->client_id = 't-header';

    expect(fn () => (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeDelete($model, contextPluginRequest(contextPluginUser('t-user'), 'DELETE')))
        ->toThrow(UnauthorizedHttpException::class);
});

test('beforeDelete of a user without tenant and with the permission compares the row against the context tenant', function () {
    contextPluginSetTenant('t-header');
    $model = new \stdClass;
    $model->client_id = 't-other';

    expect(fn () => (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeDelete($model, contextPluginRequest(contextPluginUser(null, ['tenancy.any']), 'DELETE')))
        ->toThrow(UnauthorizedHttpException::class);
});

test('beforeQuery of a user without tenant and with the permission filters by the context tenant', function () {
    contextPluginSetTenant('t-header');

    $model = new class extends Model
    {
        protected $table = 'foos';
    };
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('getModel')->andReturn($model);
    $query->shouldReceive('where')->once()->with('foos.client_id', 't-header')->andReturnSelf();

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeQuery($query, contextPluginRequest(contextPluginUser(null, ['tenancy.any']), 'GET'));

    expect(true)->toBeTrue();
});

test('beforeQuery of a user with tenant filters by the user tenant, not the context', function () {
    contextPluginSetTenant('t-header');

    $model = new class extends Model
    {
        protected $table = 'foos';
    };
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('getModel')->andReturn($model);
    $query->shouldReceive('where')->once()->with('foos.client_id', 't-user')->andReturnSelf();

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeQuery($query, contextPluginRequest(contextPluginUser('t-user'), 'GET'));

    expect(true)->toBeTrue();
});

test('strict 401 stays: no authenticated user resolves nothing even with a context tenant', function () {
    contextPluginSetTenant('t-header');
    config(['mk_director.plugins.multitenant.strict_mode' => true]);

    expect(fn () => (new MkMultiTenantPlugin)
        ->beforeQuery(Mockery::mock(Builder::class), contextPluginRequest(null, 'GET')))
        ->toThrow(UnauthorizedHttpException::class);
});

test('strict 401 stays: a user without tenant and an empty context', function () {
    app()->instance(TenantContext::class, new TenantContext);
    config(['mk_director.plugins.multitenant.strict_mode' => true]);

    expect(fn () => (new MkMultiTenantPlugin)
        ->beforeQuery(Mockery::mock(Builder::class), contextPluginRequest(contextPluginUser(null), 'GET')))
        ->toThrow(UnauthorizedHttpException::class);
});

test('🔴 strict 401: a user without tenant and without the permission does not get the context tenant', function () {
    contextPluginSetTenant('t-header');
    config(['mk_director.plugins.multitenant.strict_mode' => true]);

    expect(fn () => (new MkMultiTenantPlugin)
        ->beforeQuery(Mockery::mock(Builder::class), contextPluginRequest(contextPluginUser(null), 'GET')))
        ->toThrow(UnauthorizedHttpException::class);
});

test('beforeSave of a user without tenant and without the permission leaves the column alone', function () {
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser(null)), $data, 'create');

    expect($data)->not->toHaveKey('client_id');
});
