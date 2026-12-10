<?php

declare(strict_types=1);

namespace Mk\Director\Tests\Feature\Console;

use Mk\Director\Console\Commands\AuthCreateSuperAdminCommand;
use Mk\Director\Console\Commands\PruneAbilitiesCommand;
use Mk\Director\Tests\MkLaravelTestCase;
use ReflectionClass;

/**
 * S6b in the console: the cross-tenant ability
 * (`mk_director.tenant.cross_tenant_ability`, default `tenancy.any`) is
 * declared by no attribute and no route, so `mk:prune-abilities` must keep it
 * alive even with `--incluir-otorgadas` (which only widens the candidates,
 * never the alive names). And `mk:auth:create-super-admin --without-tenant`
 * must not promise that a user without tenant browses every tenant: it gets
 * 403 until it holds that ability.
 */
uses(MkLaravelTestCase::class);

function crossTenantAliveNames(): array
{
    $cmd = new PruneAbilitiesCommand;
    $method = (new ReflectionClass($cmd))->getMethod('nombresVivos');

    return $method->invokeArgs($cmd, [[], []]);
}

it('🔴 prune keeps the cross-tenant ability alive (so --incluir-otorgadas does not revoke it)', function () {
    expect(crossTenantAliveNames())->toContain('tenancy.any');
});

it('prune follows the configured name', function () {
    config()->set('mk_director.tenant.cross_tenant_ability', 'platform.browse');

    expect(crossTenantAliveNames())->toContain('platform.browse')
        ->and(crossTenantAliveNames())->not->toContain('tenancy.any');
});

it('prune adds nothing when the config key is empty', function () {
    config()->set('mk_director.tenant.cross_tenant_ability', '');

    expect(crossTenantAliveNames())->toBe(['*']);
});

it('🔴 create-super-admin --without-tenant says the user gets 403 until it holds the ability', function () {
    $description = (new AuthCreateSuperAdminCommand)->getDefinition()->getOption('without-tenant')->getDescription();

    expect($description)->toContain('403')
        ->and($description)->toContain('tenancy.any')
        ->and($description)->not->toContain('pasa el TenantMembershipGate');
});

it('create-super-admin no longer warns that a user without tenant sees every tenant', function () {
    $src = (string) file_get_contents(dirname(__DIR__, 3).'/src/Console/Commands/AuthCreateSuperAdminCommand.php');

    expect($src)->not->toContain('pasa el TenantMembershipGate con CUALQUIER')
        ->and($src)->not->toContain('Es un usuario que ve todos los tenants')
        ->and($src)->toContain('mk:auth:grant');
});
