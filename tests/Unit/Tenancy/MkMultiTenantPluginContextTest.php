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
 * `MkMultiTenantPlugin` reads the tenant from the {@see TenantContext} first.
 *
 * The context holds the X-Tenant-ID header already resolved by
 * `TenantResolver` and checked against the user by `TenantMembershipGate`
 * (403 ERR_TENANT_MISMATCH before the controller runs). Only when the context
 * is empty does the plugin fall back to the user's tenant (`getTenantId()`,
 * then the legacy column). Without an authenticated user it still resolves
 * nothing, so its 401s stay as they were.
 */
uses(MkLaravelTestCase::class);

afterEach(fn () => Mockery::close());

/** A user whose tenant comes from `getTenantId()` (HasTenantMembership). */
function contextPluginUser(string|int|null $tenantId): object
{
    return new class($tenantId)
    {
        public function __construct(private string|int|null $tenantId) {}

        public function getTenantId(): string|int|null
        {
            return $this->tenantId;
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

test('beforeSave prefers the context tenant over the user tenant when both exist', function () {
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser('t-user')), $data, 'create');

    expect($data['client_id'])->toBe('t-header');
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

test('a super-admin without tenant (getTenantId() null) gets the context tenant', function () {
    contextPluginSetTenant('t-header');
    $data = ['name' => 'x'];

    (new MkMultiTenantPlugin(['column' => 'tenant_id']))
        ->beforeSave(contextPluginRequest(contextPluginUser(null)), $data, 'create');

    expect($data['tenant_id'])->toBe('t-header');
});

test('beforeDelete compares the row against the context tenant', function () {
    contextPluginSetTenant('t-header');
    $model = new \stdClass;
    $model->client_id = 't-user';

    expect(fn () => (new MkMultiTenantPlugin(['column' => 'client_id']))
        ->beforeDelete($model, contextPluginRequest(contextPluginUser('t-user'), 'DELETE')))
        ->toThrow(UnauthorizedHttpException::class);
});

test('beforeQuery filters by the context tenant', function () {
    contextPluginSetTenant('t-header');

    $model = new class extends Model
    {
        protected $table = 'foos';
    };
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('getModel')->andReturn($model);
    $query->shouldReceive('where')->once()->with('foos.client_id', 't-header')->andReturnSelf();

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
