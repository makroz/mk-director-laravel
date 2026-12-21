<?php

declare(strict_types=1);

namespace Mk\Director\Tests\Unit\Tenancy;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Mk\Director\Tenancy\TenantMembershipGate;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * Crossing tenants (S6b): a user with `getTenantId()` acts in the request
 * tenant T when
 *   1. T is the user's own tenant, or
 *   2. `belongsToTenant(T)` says so (a project reads its membership table), or
 *   3. the user holds the cross-tenant ability BY EXACT NAME
 *      (`mk_director.tenant.cross_tenant_ability`, default `tenancy.any`).
 * Anything else is 403, also for a user WITHOUT tenant (it passed silently
 * before). `*` does not count: the owner of a tenant holds `*` inside it.
 */
uses(MkLaravelTestCase::class);

beforeEach(function () {
    // A real Laravel app aliases the contract; the bare test container does not.
    app()->alias('config', \Illuminate\Contracts\Config\Repository::class);
    config([
        'mk_director.tenant.enabled' => true,
        'mk_director.tenant.strict' => true,
    ]);
});

/** A user with HasTenantMembership-like accessors and the given abilities. */
function crossTenantUser(string|int|null $tenantId, array $abilities = []): object
{
    return new class($tenantId, $abilities) extends GenericUser
    {
        public function __construct(private string|int|null $tenantId, private array $abilities)
        {
            parent::__construct([]);
        }

        public function getTenantId(): string|int|null
        {
            return $this->tenantId;
        }

        public function getEffectiveAbilities(): array
        {
            return $this->abilities;
        }
    };
}

/** A user whose project overrides `belongsToTenant()` with its own table. */
function crossTenantMember(string|int|null $tenantId, array $memberOf): object
{
    return new class($tenantId, $memberOf) extends GenericUser
    {
        public function __construct(private string|int|null $tenantId, private array $memberOf)
        {
            parent::__construct([]);
        }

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
            return [];
        }
    };
}

function crossTenantCheck(?GenericUser $user, string|int|null $tenantId, string $path = 'api/admin/orders'): ?array
{
    $response = app(TenantMembershipGate::class)->check(Request::create('/'.$path), $user, $tenantId);

    return $response === null ? null : [$response->getStatusCode(), $response->getData(true)['__extraData']['code']];
}

test('same tenant passes', function () {
    expect(crossTenantCheck(crossTenantUser('t-a'), 't-a'))->toBeNull();
});

test('same tenant passes across string and int ids', function () {
    expect(crossTenantCheck(crossTenantUser(7), '7'))->toBeNull();
});

test('another tenant without membership or permission is 403 ERR_TENANT_MISMATCH', function () {
    expect(crossTenantCheck(crossTenantUser('t-a'), 't-b'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('another tenant passes when belongsToTenant() says the user is a member', function () {
    expect(crossTenantCheck(crossTenantMember('t-a', ['t-b']), 't-b'))->toBeNull();
});

test('belongsToTenant() false for that tenant is still 403', function () {
    expect(crossTenantCheck(crossTenantMember('t-a', ['t-c']), 't-b'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('another tenant passes with the cross-tenant ability', function () {
    expect(crossTenantCheck(crossTenantUser('t-a', ['tenancy.any']), 't-b'))->toBeNull();
});

test('🔴 the wildcard * does NOT cross tenants (a tenant owner holds * inside its tenant)', function () {
    expect(crossTenantCheck(crossTenantUser('t-a', ['*']), 't-b'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('the resource wildcard tenancy.* does NOT cross tenants either (exact name only)', function () {
    expect(crossTenantCheck(crossTenantUser('t-a', ['tenancy.*']), 't-b'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('the ability name comes from mk_director.tenant.cross_tenant_ability', function () {
    config(['mk_director.tenant.cross_tenant_ability' => 'platform.browse']);

    expect(crossTenantCheck(crossTenantUser('t-a', ['platform.browse']), 't-b'))->toBeNull();
    expect(crossTenantCheck(crossTenantUser('t-a', ['tenancy.any']), 't-b'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('🔴 a user WITHOUT tenant and without the permission is 403 (it passed before)', function () {
    expect(crossTenantCheck(crossTenantUser(null), 't-b'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('a user without tenant is 403 also on an allowlisted path (the allowlist is for users without the trait)', function () {
    expect(crossTenantCheck(crossTenantUser(null), 't-b', 'api/admin/auth/login'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('a user without tenant passes with the permission', function () {
    expect(crossTenantCheck(crossTenantUser(null, ['tenancy.any']), 't-b'))->toBeNull();
});

test('a user without tenant passes when belongsToTenant() says so', function () {
    expect(crossTenantCheck(crossTenantMember(null, ['t-b']), 't-b'))->toBeNull();
});

test('a user without getTenantId() keeps LAR-05: strict and not allowlisted is ERR_TENANT_MEMBERSHIP_REQUIRED', function () {
    expect(crossTenantCheck(new GenericUser([]), 't-b'))->toBe([403, 'ERR_TENANT_MEMBERSHIP_REQUIRED']);
});

test('a user without getTenantId() keeps LAR-05: an allowlisted path passes', function () {
    expect(crossTenantCheck(new GenericUser([]), 't-b', 'api/admin/auth/login'))->toBeNull();
});

test('a user without getTenantId() keeps LAR-05: non-strict passes', function () {
    config(['mk_director.tenant.strict' => false]);

    expect(crossTenantCheck(new GenericUser([]), 't-b'))->toBeNull();
});

test('no tenant in the request and no user still return null', function () {
    expect(crossTenantCheck(crossTenantUser('t-a'), null))->toBeNull();
    expect(crossTenantCheck(null, 't-b'))->toBeNull();
});

test('allows() is the shared rule: own tenant, membership, exact ability', function () {
    $gate = app(TenantMembershipGate::class);

    expect($gate->allows(crossTenantUser('t-a'), 't-a'))->toBeTrue()
        ->and($gate->allows(crossTenantUser('t-a'), 't-b'))->toBeFalse()
        ->and($gate->allows(crossTenantMember('t-a', ['t-b']), 't-b'))->toBeTrue()
        ->and($gate->allows(crossTenantUser(null, ['tenancy.any']), 't-b'))->toBeTrue()
        ->and($gate->allows(crossTenantUser(null, ['*']), 't-b'))->toBeFalse();
});

/*
 * A tenant model with a number as its key (`increments`): a header that is not
 * a number names no tenant. Before, the user with the cross-tenant ability went
 * through with it and PostgreSQL refused the query on the integer column: 500.
 * It is 403 ERR_TENANT_MISMATCH now, as in the Go and Rust runtimes.
 */
class NumberedGateTenant extends \Illuminate\Database\Eloquent\Model {}

class UuidGateTenant extends \Illuminate\Database\Eloquent\Model
{
    protected $keyType = 'string';

    public $incrementing = false;
}

test('🔴 with a numbered tenant model, a header that is not a number is 403 also with the cross-tenant ability', function () {
    config(['mk_director.tenant.model' => NumberedGateTenant::class]);

    expect(crossTenantCheck(crossTenantUser(null, ['tenancy.any']), 'abc'))->toBe([403, 'ERR_TENANT_MISMATCH'])
        ->and(crossTenantCheck(crossTenantUser(7, ['tenancy.any']), '7x'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('with a numbered tenant model, belongsToTenant() is not asked about a header that is not a number', function () {
    config(['mk_director.tenant.model' => NumberedGateTenant::class]);

    // A project's override reads its membership table: the database would refuse the text.
    expect(crossTenantCheck(crossTenantMember(7, ['abc']), 'abc'))->toBe([403, 'ERR_TENANT_MISMATCH']);
});

test('with a numbered tenant model, a number still crosses with the ability, as an int or a string', function () {
    config(['mk_director.tenant.model' => NumberedGateTenant::class]);

    expect(crossTenantCheck(crossTenantUser(null, ['tenancy.any']), 8))->toBeNull()
        ->and(crossTenantCheck(crossTenantUser(null, ['tenancy.any']), '8'))->toBeNull()
        ->and(crossTenantCheck(crossTenantUser(7), 7))->toBeNull();
});

test('a text header still crosses with a string-keyed tenant model or none configured', function () {
    config(['mk_director.tenant.model' => UuidGateTenant::class]);
    expect(crossTenantCheck(crossTenantUser(null, ['tenancy.any']), 't-b'))->toBeNull();

    config(['mk_director.tenant.model' => null]);
    expect(crossTenantCheck(crossTenantUser(null, ['tenancy.any']), 't-b'))->toBeNull();
});
