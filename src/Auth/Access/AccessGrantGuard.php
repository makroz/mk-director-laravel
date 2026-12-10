<?php

declare(strict_types=1);

namespace Mk\Director\Auth\Access;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Mk\Director\Auth\Enums\FixedStatus;
use Mk\Director\Auth\Models\Ability;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Auth\Models\Role;
use Mk\Director\Auth\Services\AbilityResolver;
use Mk\Director\Tenancy\TenantContext;
use Mk\Director\Tenancy\TenantMembershipGate;

/**
 * Frena la escalada de privilegios por el CRUD de usuarios.
 *
 * 🔴 Medido en el piloto NetPizza, por la cadena HTTP real: un encargado cuya
 * ÚNICA ability era `admin.admins.update` hizo
 * `POST /api/admins/{su propio id}/abilities` con abilities que no tenía → 200,
 * y las tuvo. Las rutas de acceso generadas (`/{id}/access`, `/roles`,
 * `/abilities`) sólo exigían `update`. Tener `update` sobre usuarios no puede
 * significar poder darse cualquier permiso.
 *
 * ── LAS REGLAS ─────────────────────────────────────────────────────────────
 *
 * Aplican cuando actor y usuario objetivo son del MISMO scope de auth:
 *
 *  1. Nadie cambia SU PROPIO acceso (roles, abilities directas ni `status`)
 *     ni borra su propia cuenta por el CRUD → `ERR_SELF_ACCESS_CHANGE`.
 *     Tampoco quien tiene `*`: un super-admin que se quita el rol (o se
 *     borra) por error queda afuera.
 *  2. Nadie actúa (editar, bloquear, borrar, cambiar acceso) sobre un usuario
 *     con MÁS acceso que él: si las abilities efectivas del objetivo no están
 *     todas cubiertas por las del actor → `ERR_TARGET_OUTRANKS_ACTOR`. Si no, un
 *     encargado bloquea al dueño o le cambia el email.
 *  3. Sólo se concede o QUITA lo que el actor tiene: cada ability directa que
 *     cambia, y cada ability de cada rol que se agrega o se saca, tiene que
 *     estar cubierta por el actor → `ERR_ACCESS_NOT_HELD`. Quitar también
 *     cuenta: si no, un encargado desarma a quien tiene más. `*` cubre todo.
 *
 * "Covered" is the package's one wildcard rule, {@see AbilityResolver::matches()}:
 * `*`, the exact name, or the FIRST-segment wildcard (`admin.*`). Se mira lo
 * que el actor tiene por roles y grants directos, no las abilities de su token.
 *
 * Actor of ANOTHER scope (the managed resource: an admin managing waiters).
 * Rules 1 and 3 still apply; rule 2 (outrank) does not. What rule 3 skips is
 * only the names of the TARGET's scope (`mesero.*` given by an admin to a
 * waiter): that is the target's own namespace, and what the manager may do
 * there is decided by `mk.ability:{manager}.{resource}.*` on the route. A name
 * without a known scope prefix (`kitchen.send`, `cash.charge`), `*` and a name
 * of a THIRD known scope (`crew.*` given to a waiter) are NOT that namespace:
 * they are checked exactly as in the same scope.
 *
 * 🔴 Measured in a consumer: before this, with only `admin.meseros.update`
 * (or `admin.roles.update` for a waiter role) an admin handed a waiter shared
 * abilities it did not hold, and even `*` — the cross-scope path returned
 * before checking anything.
 *
 * Fuera de las reglas, a propósito:
 *  - Sin actor autenticado (consola, seeders): no hay cuenta que escale.
 *
 * Uso (el scaffolder ya lo cablea en el controller y el Service generados):
 *
 *     app(AccessGrantGuard::class)->assertCanChangeAccess($request->user(), $target, $roleNames, $abilityNames);
 *     app(AccessGrantGuard::class)->assertCanUpdate($request->user(), $target, $input);
 *     app(AccessGrantGuard::class)->assertCanDelete($request->user(), $target);
 *     app(AccessGrantGuard::class)->assertCanChangeRole($request->user(), $role, $abilityNames);
 *     app(AccessGrantGuard::class)->assertCanChangeAbility($request->user(), $ability, $newName);
 *     app(AccessGrantGuard::class)->assertCanDeleteAbility($request->user(), $ability);
 *
 * Cada `assert*` tira {@see AccessGrantDeniedException}, que se renderiza 403.
 */
class AccessGrantGuard
{
    public const ERR_SELF_ACCESS_CHANGE = 'ERR_SELF_ACCESS_CHANGE';

    public const ERR_TARGET_OUTRANKS_ACTOR = 'ERR_TARGET_OUTRANKS_ACTOR';

    public const ERR_ACCESS_NOT_HELD = 'ERR_ACCESS_NOT_HELD';

    public const ERR_FIXED_ROLE = 'ERR_FIXED_ROLE';

    public const ERR_FIXED_ABILITY = 'ERR_FIXED_ABILITY';

    /** Con `roles_per_tenant`: un rol que no es del tenant del contexto. */
    public const ERR_PLATFORM_ROLE = 'ERR_PLATFORM_ROLE';

    /**
     * Con `roles_per_tenant`: el catálogo de abilities es de la plataforma.
     * También: la ability de cruzar tenants no se otorga con un tenant en el
     * contexto (S6b, {@see assertMayChangeCrossTenantAbility()}).
     */
    public const ERR_PLATFORM_ABILITY = 'ERR_PLATFORM_ABILITY';

    /**
     * Antes de sincronizar roles y/o abilities directas de `$target`.
     *
     * @param  array<int, string>|null  $roleNames  El conjunto COMPLETO que va a quedar; null = no se tocan roles.
     * @param  array<int, string>|null  $abilityNames  Idem para abilities directas; null = no se tocan.
     *
     * @throws AccessGrantDeniedException
     */
    public function assertCanChangeAccess(?Authenticatable $actor, AuthUser $target, ?array $roleNames, ?array $abilityNames): void
    {
        if (! $actor instanceof AuthUser) {
            return;
        }

        if ($this->isSameAccount($actor, $target)) {
            throw new AccessGrantDeniedException('No puede cambiar su propio acceso.', self::ERR_SELF_ACCESS_CHANGE);
        }

        $sameScope = $this->isSameScope($actor, $target);

        if ($sameScope) {
            $this->assertDoesNotOutrank($actor, $target);
        }

        // Another scope: its own names are gated by the route; the rest is checked.
        $checked = fn (array $names): array => $sameScope ? $names : $this->outsideScope($names, $target->getAuthScope());

        if ($roleNames !== null) {
            $current = $target->roles->pluck('name')->all();
            $changed = $this->symmetricDifference($current, $roleNames);

            $roles = Role::query()
                ->where('guard', $target->getAuthScope())
                ->whereIn('name', $changed)
                ->with('abilities')
                ->get();

            foreach ($roles as $role) {
                $this->assertMayChangeCrossTenantAbility($actor, $role->abilities->pluck('name')->all());
                $this->assertHoldsAll($actor, $checked($role->abilities->pluck('name')->all()));
            }
        }

        if ($abilityNames !== null) {
            $current = $target->directAbilities->pluck('name')->all();
            $changed = $this->symmetricDifference($current, $abilityNames);
            $this->assertMayChangeCrossTenantAbility($actor, $changed);
            $this->assertHoldsAll($actor, $checked($changed));
        }
    }

    /**
     * Antes de actualizar `$target` por el CRUD.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws AccessGrantDeniedException
     */
    public function assertCanUpdate(?Authenticatable $actor, AuthUser $target, array $input): void
    {
        if (! $actor instanceof AuthUser) {
            return;
        }

        if ($this->isSameAccount($actor, $target)) {
            // Mandar su propio status SIN cambiarlo es válido: un formulario de
            // edición manda el objeto entero.
            if (array_key_exists('status', $input) && $this->scalar($input['status']) !== $this->scalar($target->getAttribute('status'))) {
                throw new AccessGrantDeniedException('No puede cambiar su propio estado.', self::ERR_SELF_ACCESS_CHANGE);
            }

            return;
        }

        if ($this->isSameScope($actor, $target)) {
            $this->assertDoesNotOutrank($actor, $target);
        }
    }

    /**
     * Antes de borrar `$target` por el CRUD.
     *
     * 🔴 Nobody deletes their OWN account → `ERR_SELF_ACCESS_CHANGE`, not even
     * with `*`: deleting yourself is the extreme form of changing your own
     * access. Before, the own account left through the early `return`, and an
     * admin deleted themselves through the generic CRUD `DELETE` (200), locked
     * out for good.
     *
     * @throws AccessGrantDeniedException
     */
    public function assertCanDelete(?Authenticatable $actor, AuthUser $target): void
    {
        if (! $actor instanceof AuthUser) {
            return;
        }

        if ($this->isSameAccount($actor, $target)) {
            throw new AccessGrantDeniedException('No puede borrar su propia cuenta.', self::ERR_SELF_ACCESS_CHANGE);
        }

        if (! $this->isSameScope($actor, $target)) {
            return;
        }

        $this->assertDoesNotOutrank($actor, $target);
    }

    /**
     * Antes de editar, borrar o sincronizar las abilities de `$role` por el CRUD
     * de roles. Las mismas reglas, llevadas al rol: cambiarle las abilities a un
     * rol es cambiárselas a TODOS los que lo tienen.
     *
     * 🔴 Medido en RETO: con sólo `{scope}.roles.update`, un encargado le
     * agregaba abilities a su PROPIO rol por `PUT /roles/{id}/abilities` y las
     * tenía (200). Las reglas de arriba cubrían el CRUD de usuarios, no este.
     *
     *  - Un rol FIJO (`is_fixed`) es del sistema: no se toca, ni con `*`
     *    → `ERR_FIXED_ROLE`.
     *  - Nadie cambia las abilities de un rol que TIENE → `ERR_SELF_ACCESS_CHANGE`.
     *  - Nadie toca un rol que tiene alguien con MÁS acceso: editarlo (el
     *    `guard`) o borrarlo también le cambia el acceso → `ERR_TARGET_OUTRANKS_ACTOR`.
     *  - Sólo se agrega o se quita lo que el actor tiene → `ERR_ACCESS_NOT_HELD`.
     *
     * Fuera, como en las otras reglas: sin actor y quien tiene `*`.
     *
     * A role of ANOTHER scope than the actor's (an admin building the waiters'
     * roles) only gets the last rule, and only for the names outside that other
     * scope: shared names (`kitchen.send`) and `*` that change have to be held.
     * Self-role and outrank do not apply across scopes.
     *
     * @param  array<int, string>|null  $nextAbilities  El conjunto COMPLETO que va a quedar; null = no se tocan (editar). Borrar es `[]`.
     *
     * @throws AccessGrantDeniedException
     */
    public function assertCanChangeRole(?Authenticatable $actor, Role $role, ?array $nextAbilities): void
    {
        if ($role->is_fixed === FixedStatus::Fixed) {
            throw new AccessGrantDeniedException('Es un rol del sistema: no se modifica desde aquí.', self::ERR_FIXED_ROLE);
        }

        $this->assertRoleBelongsToActingTenant($role);

        // Antes del atajo de `*`: el dueño de un tenant tiene `*` y no otorga
        // la ability de cruzar tenants (S6b).
        if ($nextAbilities !== null) {
            $this->assertMayChangeCrossTenantAbility($actor, $this->symmetricDifference($role->abilities()->pluck('name')->all(), $nextAbilities));
        }

        if (! $actor instanceof AuthUser || $this->holds($actor, '*')) {
            return;
        }

        if ($actor->getAuthScope() !== $role->guard) {
            if ($nextAbilities !== null) {
                $this->assertHoldsAll($actor, $this->outsideScope($this->symmetricDifference($role->abilities()->pluck('name')->all(), $nextAbilities), $role->guard));
            }

            return;
        }

        if ($nextAbilities !== null && $actor->roles()->whereKey($role->getKey())->exists()) {
            throw new AccessGrantDeniedException('No puede cambiar las abilities de un rol que tiene.', self::ERR_SELF_ACCESS_CHANGE);
        }

        $holders = $actor::query()->whereHas('roles', fn ($q) => $q->whereKey($role->getKey()))->get();
        foreach ($holders as $holder) {
            $this->assertDoesNotOutrank($actor, $holder);
        }

        if ($nextAbilities !== null) {
            $this->assertHoldsAll($actor, $this->symmetricDifference($role->abilities()->pluck('name')->all(), $nextAbilities));
        }
    }

    /**
     * Antes de crear (`$ability` null) o editar una ability por el CRUD de
     * abilities. Roles y grants la apuntan por id: renombrarla es cambiarles el
     * permiso a todos los que la tienen.
     *
     * 🔴 Medido en RETO: con `{scope}.abilities.update`, un admin renombró una
     * ability suya a `{scope}.*` (200) y tuvo el scope entero.
     *
     *  - Una ability FIJA no se edita, ni con `*` → `ERR_FIXED_ABILITY`.
     *  - Crear pide tener el nombre nuevo; renombrar, el viejo Y el nuevo →
     *    `ERR_ACCESS_NOT_HELD`. Mandar el mismo `name` (un formulario manda el
     *    objeto entero) no es renombrar. Renombrar no se prohíbe: se valida.
     *
     * @param  string|null  $newName  El `name` que llega en el body; null = no viene.
     *
     * @throws AccessGrantDeniedException
     */
    public function assertCanChangeAbility(?Authenticatable $actor, ?Ability $ability, ?string $newName): void
    {
        $this->assertAbilityCatalogIsWritable();

        if ($ability !== null) {
            $this->assertAbilityNotFixed($ability);
        }

        if ($newName === null || $newName === $ability?->name) {
            return;
        }

        $names = array_filter([$ability?->name, $newName], 'is_string');
        $this->assertMayChangeCrossTenantAbility($actor, $names);
        $this->assertHoldsAbilityNames($actor, $names);
    }

    /**
     * Antes de borrar una ability por el CRUD: borrarla se la saca a todos los
     * que la tienen, así que sólo la borra quien la tiene. Una fija no se borra.
     *
     * @throws AccessGrantDeniedException
     */
    public function assertCanDeleteAbility(?Authenticatable $actor, Ability $ability): void
    {
        $this->assertAbilityCatalogIsWritable();
        $this->assertAbilityNotFixed($ability);
        $this->assertMayChangeCrossTenantAbility($actor, [$ability->name]);
        $this->assertHoldsAbilityNames($actor, [$ability->name]);
    }

    /**
     * S6b: la ability de cruzar tenants (`mk_director.tenant.cross_tenant_ability`,
     * default `tenancy.any`) la otorga, la quita, la mete o la saca de un rol, la
     * crea, la renombra o la borra SÓLO quien la tiene por NOMBRE EXACTO, y nunca
     * con un tenant en el contexto.
     *
     * 🔴 POR QUÉ NO ALCANZA `holds()`. `holds()` acepta `*`, y con roles por
     * tenant el dueño de un tenant tiene `*` dentro de SU tenant: le daba
     * `tenancy.any` a cualquiera de los suyos, que pasaba a navegar todos los
     * tenants. El chequeo exacto es el mismo del gate
     * ({@see TenantMembershipGate::holdsCrossTenantAbility()}), no una copia.
     *
     * Sin actor (consola, seeders, `mk:auth:grant`) pasa: es el camino del
     * operador para darla la primera vez, y no hay cuenta que escale.
     *
     * @param  array<int, string>  $names  Los nombres que cambian.
     *
     * @throws AccessGrantDeniedException
     */
    private function assertMayChangeCrossTenantAbility(?Authenticatable $actor, array $names): void
    {
        $ability = TenantMembershipGate::crossTenantAbility();

        if ($ability === null || ! $actor instanceof AuthUser || ! $this->namesCrossTenantAbility($ability, $names)) {
            return;
        }

        if (app()->bound(TenantContext::class) && app(TenantContext::class)->current() !== null) {
            throw new AccessGrantDeniedException(
                'Cruzar de tenant lo otorga la plataforma: no se concede desde un tenant.',
                self::ERR_PLATFORM_ABILITY,
            );
        }

        if (! TenantMembershipGate::holdsCrossTenantAbility($actor)) {
            throw new AccessGrantDeniedException("No puede conceder ni quitar un acceso que no tiene: {$ability}.", self::ERR_ACCESS_NOT_HELD);
        }
    }

    /**
     * Is any of `$names` the cross-tenant ability? Compared the way the
     * database will resolve it when the grant is stored: trimmed and without
     * case, and through the `abilities` table, because a case- and
     * accent-insensitive collation (MariaDB/MySQL `utf8mb4_unicode_ci`) maps
     * `TENANCY.ANY` or `tenancy.ány` onto the `tenancy.any` row.
     *
     * @param  array<int, string>  $names
     */
    private function namesCrossTenantAbility(string $ability, array $names): bool
    {
        $folded = mb_strtolower(trim($ability));

        foreach ($names as $name) {
            if (is_string($name) && mb_strtolower(trim($name)) === $folded) {
                return true;
            }
        }

        $names = array_values(array_filter($names, 'is_string'));

        return $names !== [] && in_array($ability, Ability::query()->whereIn('name', $names)->pluck('name')->all(), true);
    }

    /**
     * Does `$actor` hold `$ability` through its roles or direct grants? Same
     * rule as `canMk()` ({@see AbilityResolver::matches()}), without the token
     * shortcut.
     */
    public function holds(AuthUser $actor, string $ability): bool
    {
        return AbilityResolver::matches($actor->getEffectiveAbilities(), $ability);
    }

    /**
     * Con `roles_per_tenant`, desde un tenant sólo se tocan SUS roles. Va antes
     * del atajo de `*`: el dueño de un tenant tiene `*` dentro de SU tenant, y
     * un rol de la plataforma lo usan todos los demás.
     *
     * 🔴 Medido en NetPizza: el dueño de un restaurante (con `super-admin` y
     * `*`) vaciaba y borraba el rol que usaba otro restaurante, 200.
     */
    private function assertRoleBelongsToActingTenant(Role $role): void
    {
        $tenant = Role::actingTenant();

        if ($tenant === null || (string) $role->getAttribute('tenant_id') === (string) $tenant) {
            return;
        }

        throw new AccessGrantDeniedException(
            $role->getAttribute('tenant_id') === null
                ? 'Es un rol de la plataforma: no se modifica desde aquí.'
                : 'Ese rol es de otra organización.',
            self::ERR_PLATFORM_ROLE,
        );
    }

    /**
     * Con `roles_per_tenant`, las abilities son de la plataforma: el código las
     * declara y todos los tenants las comparten. Renombrar o borrar una desde un
     * tenant se la cambia a todos. Ni con `*`.
     */
    private function assertAbilityCatalogIsWritable(): void
    {
        if (Role::actingTenant() !== null) {
            throw new AccessGrantDeniedException(
                'Los permisos los define la plataforma: no se crean ni se modifican desde aquí.',
                self::ERR_PLATFORM_ABILITY,
            );
        }
    }

    private function assertDoesNotOutrank(AuthUser $actor, AuthUser $target): void
    {
        foreach ($target->getEffectiveAbilities() as $ability) {
            if (! $this->holds($actor, $ability)) {
                throw new AccessGrantDeniedException('No puede modificar a un usuario con más acceso que el suyo.', self::ERR_TARGET_OUTRANKS_ACTOR);
            }
        }
    }

    /** @param  array<int, string>  $abilities */
    private function assertHoldsAll(AuthUser $actor, array $abilities): void
    {
        foreach ($abilities as $ability) {
            if (! $this->holds($actor, $ability)) {
                throw new AccessGrantDeniedException("No puede conceder ni quitar un acceso que no tiene: {$ability}.", self::ERR_ACCESS_NOT_HELD);
            }
        }
    }

    /**
     * 🔴 `*` va también por NOMBRE: la marca `is_fixed` la ponen el seeder y
     * `mk:auth:create-super-admin`, pero `giveAbilityTo('*')` crea la fila sin
     * ella, y borrar o renombrar `*` deja a todos los super-admins sin nada.
     */
    private function assertAbilityNotFixed(Ability $ability): void
    {
        if ($ability->is_fixed === FixedStatus::Fixed || $ability->name === '*') {
            throw new AccessGrantDeniedException('Es una ability del sistema: no se modifica desde aquí.', self::ERR_FIXED_ABILITY);
        }
    }

    /**
     * Cada nombre tiene que estar cubierto por el actor (`holds()`), salvo el de
     * OTRO scope conocido que el del actor (un admin armando las abilities de
     * los meseros: lo gatea `mk.ability` en la ruta). Un nombre sin scope
     * conocido (`kitchen.send`) NO queda afuera: se exige.
     *
     * @param  array<int, string>  $names
     */
    private function assertHoldsAbilityNames(?Authenticatable $actor, array $names): void
    {
        if (! $actor instanceof AuthUser) {
            return;
        }

        foreach ($this->outsideOtherScopes($actor, $names) as $name) {
            if (! $this->holds($actor, $name)) {
                throw new AccessGrantDeniedException("No puede crear, renombrar ni borrar un acceso que no tiene: {$name}.", self::ERR_ACCESS_NOT_HELD);
            }
        }
    }

    /**
     * The names the guard still checks when they belong to the target's side:
     * every name EXCEPT the ones of another known scope than the actor's. A name
     * without a known scope prefix (`kitchen.send`) and `*` stay in.
     *
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    private function outsideOtherScopes(AuthUser $actor, array $names): array
    {
        // Sin ningún scope configurado, ningún nombre queda afuera: falla cerrada.
        $scopes = AuthUser::configuredScopes();

        return array_values(array_filter($names, function (string $name) use ($actor, $scopes): bool {
            $scope = $this->scopeOf($name, $scopes);

            return $scope === null || $scope === $actor->getAuthScope();
        }));
    }

    /**
     * Across scopes: every name EXCEPT the target scope's own, which the route
     * gates. A name of a THIRD known scope is not the target's namespace, so it
     * stays in, like a shared name and `*`.
     *
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    private function outsideScope(array $names, ?string $scope): array
    {
        if ($scope === null) {
            return $names;
        }

        $scopes = AuthUser::configuredScopes();

        return array_values(array_filter($names, fn (string $name): bool => $this->scopeOf($name, $scopes) !== $scope));
    }

    /**
     * El scope es el primer segmento, en singular o plural (`crew.` o `crews.`);
     * null si no es un scope configurado.
     *
     * @param  array<int, string>  $scopes
     */
    private function scopeOf(string $name, array $scopes): ?string
    {
        $prefix = explode('.', $name, 2)[0];
        $singular = str_ends_with($prefix, 's') ? substr($prefix, 0, -1) : $prefix;

        return in_array($prefix, $scopes, true) ? $prefix : (in_array($singular, $scopes, true) ? $singular : null);
    }

    private function isSameAccount(AuthUser $actor, AuthUser $target): bool
    {
        return $actor::class === $target::class && (string) $actor->getKey() === (string) $target->getKey();
    }

    private function isSameScope(AuthUser $actor, AuthUser $target): bool
    {
        $scope = $actor->getAuthScope();

        return $scope !== null && $scope === $target->getAuthScope();
    }

    /**
     * @param  array<int, string>  $current
     * @param  array<int, string>  $next
     * @return array<int, string>
     */
    private function symmetricDifference(array $current, array $next): array
    {
        return array_values(array_unique(array_merge(array_diff($current, $next), array_diff($next, $current))));
    }

    private function scalar(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return $value === null ? null : (string) $value;
    }
}
