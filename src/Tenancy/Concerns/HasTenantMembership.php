<?php

declare(strict_types=1);

namespace Mk\Director\Tenancy\Concerns;

/**
 * HasTenantMembership — single source of truth for "what is this user's
 * tenant id?" lookups.
 *
 * Spec: MK-LAR-1.0.6 + audit-2026-06-17-R2-004.
 *
 * Why this trait exists:
 *  - Before the 4R audit, TenantResolver, MkMultiTenantPlugin, and any
 *    consumer code each read the tenant id directly from `$user->client_id`
 *    with their own null/empty handling. Result: inconsistent behavior and
 *    a `'00000000-...' (string) vs 0 (int)` strict-comparison bug in
 *    MkMultiTenantPlugin (R2-018).
 *  - Centralizing the read here means future consumers opt in by adding
 *    the trait; the column name is overridable per-model for orgs that
 *    use `org_id`, `company_id`, etc.
 *
 * Resolution rules:
 *  - `getTenantId()` returns the value of the configured tenant column.
 *  - `null` is returned when the attribute is missing, empty string, or
 *    null — so consumers can write `if ($user->getTenantId() !== null)`.
 *  - `getTenantColumn()` defaults to `'client_id'` (the historical default
 *    in Mk-Director). Override per-model for non-client_id schemas.
 *
 * Pairing with {@see \Mk\Director\Tenancy\TenantResolver}: when the
 * resolver reads a tenant from the request header, it must compare against
 * `$user->getTenantId()`, not `$user->client_id` directly.
 */
trait HasTenantMembership
{
    /**
     * Return the tenant id stored on this model, or null when missing.
     *
     * String semantics: empty string and null both normalize to null so
     * the caller does not have to distinguish "absent" from "empty".
     *
     * A model whose table has no tenant column also returns null. It is asked
     * with `hasAttribute()` first because, under Eloquent strict mode
     * (`Model::preventAccessingMissingAttributes()`), reading a missing column
     * throws `MissingAttributeException` instead of returning null. Measured
     * in mozzo-api: 237 tests red on `CustomerAccount` and `Operator`.
     *
     * ⚠️ `hasAttribute()` cannot tell "the table has no such column" from "the
     * query did not select it". The callers read the authenticated user, which
     * is always loaded with every column, so here it means the former.
     */
    public function getTenantId(): string|int|null
    {
        $column = $this->getTenantColumn();

        if (! $this->hasAttribute($column)) {
            return null;
        }

        $value = $this->getAttribute($column);

        if ($value === null || $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * Is this user a member of `$tenantId`? {@see \Mk\Director\Tenancy\TenantMembershipGate}
     * lets the user act in another tenant than its own when this says yes.
     *
     * Default: only its own tenant (string comparison, so `7` and `'7'` match);
     * a user without tenant belongs to none. A project whose users work in
     * several tenants overrides it to read its own membership table, e.g.
     *
     *     public function belongsToTenant(string|int $tenantId): bool
     *     {
     *         return $this->memberships()->where('tenant_id', $tenantId)->exists();
     *     }
     *
     * A super-admin that browses every tenant does not go here: it holds the
     * cross-tenant ability (`mk_director.tenant.cross_tenant_ability`).
     */
    public function belongsToTenant(string|int $tenantId): bool
    {
        $own = $this->getTenantId();

        return $own !== null && (string) $own === (string) $tenantId;
    }

    /**
     * Name of the column on this model that holds the tenant id.
     *
     * Override in the model to use a non-default column. Default
     * 'client_id' preserves historical Mk-Director behavior.
     */
    public function getTenantColumn(): string
    {
        return 'client_id';
    }
}