<?php

declare(strict_types=1);

namespace Mk\Director\Managers;

use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * ListManager - Manejo de paginación, filtros y sorting
 *
 * Encapsula toda la lógica de list management para reutilizar en cualquier controller.
 */
class ListManager
{
    /** Request attribute where `restoreState()` leaves what a restoring request applied. */
    private const LIST_STATE_ATTRIBUTE = 'mk_list_state';

    /**
     * Query flag every request of a remembering list carries (`@makroz/web`
     * `useMkList` sends it for a list whose `initialParams` ask for
     * `restore_state`). Only a request with it, or with `restore_state`,
     * saves the list state.
     */
    public const SAVE_STATE_PARAM = 'save_state';

    public static function apply(Request $request, Model $model, array $searchable = [], array $allowedIncludes = [], array $allowedWithCount = [], array $features = []): Builder
    {
        $useRemember = $features['remember_state'] ?? config('mk_director.features.remember_state', false);
        if ($useRemember) {
            self::restoreState($request, $model);
        }

        $query = $model->newQuery();

        // 1. Columns selection
        $query = self::applyColumns($request, $query, $model);

        // 2. Joins (if enabled globally - this is internal not frontend param)
        if (config('mk_director.features.dynamic_joins', false)) {
            $query = self::applyJoins($request, $query, $features['allowed_joins'] ?? []);
        }

        // 3. Includes (Dynamic Eager Loading)
        $useIncludes = $features['dynamic_includes'] ?? config('mk_director.features.dynamic_includes', true);
        if ($useIncludes) {
            $query = self::applyIncludes($request, $query, $allowedIncludes, $allowedWithCount);
        }

        // 4. Filters
        $useFilters = $features['filters'] ?? config('mk_director.features.filters', true);
        if ($useFilters) {
            $query = self::applyFilters($request, $query, $features['allowed_filters'] ?? []);
        }

        // 5. Sorting
        $useSorting = $features['sorting'] ?? config('mk_director.features.sorting', true);
        if ($useSorting) {
            $query = self::applySorting($request, $query, $model);
        } else {
            // LAR-13 (2026-07-03 audit): use $model->getKeyName() instead
            // of literal 'id' so consumers with custom primary-key column
            // names (UUID tables, `uuid`/`code`/`slug` keys) get the
            // correct default ordering.
            $query->orderBy($model->getKeyName(), 'desc');
        }

        // 6. Search
        $useSearch = $features['search'] ?? config('mk_director.features.search', true);
        if ($useSearch) {
            $query = self::applySearch($request, $query, $searchable);
        }

        return $query;
    }

    /**
     * Paginate the query results
     */
    public static function paginate(Builder $query, Request $request): LengthAwarePaginator
    {
        $page = (int) $request->query('page', 1);
        $perPage = self::getPerPage($request);

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Apply column selection
     */
    protected static function applyColumns(Request $request, Builder $query, Model $model): Builder
    {
        $cols = $request->query('cols');

        if (! $cols) {
            return $query;
        }

        $columns = self::texts($cols);

        // Validar que las columnas existan en el modelo
        $fillable = $model->getFillable();
        $validColumns = array_filter($columns, function ($col) use ($model, $fillable) {
            // LAR-13 (2026-07-03 audit): accept the model's actual primary
            // key column name (default 'id', but consumer models may
            // override to e.g. 'uuid'/'code'/'slug'). The literal 'id'
            // check was a footgun for non-id PK models.
            return in_array($col, $fillable) || $col === $model->getKeyName();
        });

        if (! empty($validColumns)) {
            return $query->select($validColumns);
        }

        return $query;
    }

    /**
     * Agrega al SELECT las claves que necesitan las relaciones a cargar.
     *
     * 🔴 `applyColumns()` corre ANTES de que el controller agregue su `with`,
     * así que con `?cols=name` y `'with' => ['category']` el `category_id` no
     * viajaba: el eager load no tenía con qué emparejar y cada fila salía con
     * `category: null` — 200, sin error. Con un HasMany faltaba el PK del padre
     * y los hijos salían `[]`. Por eso esto se llama al FINAL, con todos los
     * `with` ya puestos (los del controller, los de `?include=`, los de un
     * `beforeSearch` o un plugin).
     *
     * Sólo actúa con una lista explícita de columnas: sin `cols` el SELECT es
     * `*` y no hay nada que agregar. `withCount` no lo necesita (su subquery se
     * correlaciona contra la tabla, no contra una columna del SELECT).
     *
     * ⚠️ Las claves agregadas aparecen en la respuesta aunque no estén en `cols`.
     */
    public static function keepRelationKeys(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            return $query;
        }

        $needed = [$query->getModel()->getKeyName()];
        $relations = array_unique(array_map(
            static fn (string $name): string => explode('.', $name)[0],
            array_keys($query->getEagerLoads()),
        ));

        foreach ($relations as $name) {
            $relation = $query->getRelation($name);

            // MorphTo hereda de BelongsTo (y MorphToMany de BelongsToMany):
            // el orden de los `instanceof` importa. Una relación propia que no
            // calza en ninguno se queda con el PK, que siempre va.
            $needed = [...$needed, ...match (true) {
                $relation instanceof MorphTo => [$relation->getForeignKeyName(), $relation->getMorphType()],
                $relation instanceof BelongsTo => [$relation->getForeignKeyName()],
                $relation instanceof BelongsToMany => [$relation->getParentKeyName()],
                $relation instanceof HasOneOrMany, $relation instanceof HasOneOrManyThrough => [$relation->getLocalKeyName()],
                default => [],
            }];
        }

        return self::select($query, $needed);
    }

    /**
     * Adds columns to a SELECT with an explicit list; a `*` already has them.
     *
     * @param  list<string>  $needed
     */
    private static function select(Builder $query, array $needed): Builder
    {
        $columns = $query->getQuery()->columns;
        $table = $query->getModel()->getTable();

        if ($columns === null || in_array('*', $columns, true) || in_array($table.'.*', $columns, true)) {
            return $query;
        }

        foreach (array_unique($needed) as $column) {
            if (! in_array($column, $columns, true) && ! in_array($table.'.'.$column, $columns, true)) {
                $query->addSelect($table.'.'.$column);
            }
        }

        return $query;
    }

    /**
     * Apply dynamic joins
     */
    protected static function applyJoins(Request $request, Builder $query, array $allowedJoins = []): Builder
    {
        $joins = $request->query('joins');

        if (empty($joins) || empty($allowedJoins)) {
            return $query;
        }

        $joinParts = explode('|', $joins);
        $table = $query->getModel()->getTable();

        foreach ($joinParts as $join) {
            $relation = trim($join);

            if (! in_array($relation, $allowedJoins, true)) {
                continue;
            }

            // Simplified: assumes hasOne/belongsTo relationship
            // Real implementation would inspect relationships
            $foreignKey = $table.'.'.Str::singular($relation).'_id';
            $query->leftJoin($relation, $foreignKey, '=', $relation.'.id');
        }

        return $query;
    }

    /**
     * Recordar el estado del listado (búsqueda, filtros, orden) y devolverlo
     * cuando el cliente lo pida.
     *
     * 🔴 ANTES RE-INYECTABA EL ESTADO EN CUALQUIER PEDIDO QUE NO LO TRAJERA, Y
     * ESO HACÍA QUE UN LISTADO DEVOLVIERA LA RESPUESTA DE OTRA CONSULTA.
     *
     * Medido contra una API real con 83 filas en `abilities`:
     *
     *     GET /abilities?q=branches    -> 7 filas    (correcto)
     *     GET /abilities?per_page=500  -> 7 filas    ❌ total: 7, success: true
     *     php artisan cache:clear
     *     GET /abilities?per_page=500  -> 83 filas   ✅
     *
     * El segundo pedido no traía `q`, así que caía en el `elseif` de abajo y
     * se le metía el `branches` del anterior. La pantalla mostraba
     * `Sin resultados` con las 83 filas intactas en la base.
     *
     * Es el peor tipo de bug que hay: no tira error, no loguea, responde 200 y
     * confirma el número equivocado en `total`. El consumer no tiene forma de
     * distinguirlo de "no hay datos".
     *
     * ⚠️ EL SÍNTOMA APUNTABA AL CACHÉ Y NO ERA EL CACHÉ. Como el estado vive
     * en el caché, un `cache:clear` lo "arreglaba", y el diagnóstico natural
     * —"la clave de caché no mira los parámetros"— es FALSO: la clave de
     * `CRUDSmart::index()` ya se arma con `toSql() + bindings + page + cursor +
     * perPage`. Lo prueba `tests/Feature/Listing/ListStateLeaksBetweenQueriesTest.php`,
     * que deja el arrastre en rojo CON el caché apagado.
     *
     * ── LA REGLA ────────────────────────────────────────────────────────────
     *
     * Un pedido que no manda `q` está pidiendo la lista SIN buscar. Eso es una
     * instrucción, no una omisión, y la respuesta tiene que corresponderle a la
     * consulta que el cliente hizo — siempre.
     *
     * Guardar el estado se mantiene: es lo que permite volver a una pantalla y
     * encontrar la búsqueda donde la dejaste. Lo que cambia es QUIÉN decide
     * aplicarlo — ahora el cliente, con `?restore_state=1` (configurable por
     * `mk_director.features.remember_state_param`).
     *
     * BC: un front que dependía de la restauración implícita tiene que agregar
     * el parámetro en la primera carga de la pantalla. Es un break a propósito
     * y del lado seguro: lo peor que pasa sin el parámetro es que la pantalla
     * abra sin filtros; lo que pasaba antes era mostrar datos equivocados
     * afirmando éxito.
     *
     * ── WHAT IS SAVED IS WHAT WAS APPLIED, AND THE CLIENT IS TOLD ───────────
     *
     * 🔴 A REMOVED FILTER CAME BACK. The client drops empty keys from the
     * query string, so clearing a filter sends NO `filter` at all — and this
     * method only overwrote the keys that were present, so the old filter
     * stayed saved and the next `restore_state=1` brought it back. On top of
     * that the restored values never reached the client: the screen showed
     * "all" while the list was filtered, with no way to remove the filter.
     *
     * Now:
     *
     * - The saved state is exactly what the request applied. An absent key
     *   counts as cleared, the same as an empty one.
     * - A restoring request fills only the keys it did not send, and the
     *   result goes back as `__extraData.list_state` (`restoredState()`), so
     *   the client can seed its params with what is really applied.
     * - `sort` is saved in the `-field` notation with each direction spelled
     *   out, so restoring it does not depend on `dir`.
     *
     * - Only the list itself saves: a request with `restore_state` or with
     *   `save_state` (`SAVE_STATE_PARAM`, which `useMkList` sends on every
     *   request of a list that asks for `restore_state`). A picker or a name
     *   lookup to the same table does not touch the saved state — with
     *   "absent = cleared" it would have wiped the screen's filter.
     *
     * BC: a front that never sends `save_state` (`@makroz/web` before it)
     * still gets its saved state restored, and saves only on the
     * `restore_state` load; its later requests no longer write.
     */
    protected static function restoreState(Request $request, Model $model): void
    {
        // ¿El cliente PIDIÓ que se le devuelva lo último que había elegido?
        // Sólo entonces se re-inyecta. Sin esto, un pedido sin `q` recibía la
        // búsqueda de otro pedido y nadie se enteraba.
        $restaurar = self::clientAskedToRestore($request);

        // Only the remembering list itself writes the state: `restore_state`
        // on its first load, `save_state` on every other request. Any other
        // request to the same table (a picker, a name lookup) leaves it alone
        // — it is not what the user chose on that screen.
        if (! $restaurar && ! self::flagIsOn($request, self::SAVE_STATE_PARAM)) {
            return;
        }

        // R2-012: hash the storage key with the app secret so user A
        // cannot guess user B's state key. Also namespace by user id
        // so two authenticated users do not share cached state.
        $userId = null;
        if (method_exists($request, 'user')) {
            $user = $request->user();
            if ($user !== null && method_exists($user, 'getAuthIdentifier')) {
                $userId = (string) $user->getAuthIdentifier();
            }
        }

        $baseKey = 'mk_list_state_'.$model->getTable();
        $secret = (string) config('app.key', 'fallback-secret-key');
        $userSegment = $userId !== null ? '_u'.hash('sha256', $userId) : '_anon';
        $storageKey = $baseKey.$userSegment;
        $hashedStorageKey = hash_hmac('sha256', $storageKey, $secret);

        // Read state from session/cache using the hashed key.
        $state = [];
        if ($request->hasSession()) {
            // Sessions are per-user by Laravel default; we still hash to
            // avoid leaking the storage layout.
            $state = $request->session()->get($hashedStorageKey, []);
        } elseif ($userId !== null) {
            $state = Cache::get($hashedStorageKey, []);
        } else {
            return;
        }

        // R2-012: the stored value may have been tampered with — sanitize it
        // against the same whitelists before re-injecting any of it.
        $saved = self::sanitizeState(is_array($state) ? $state : [], $model);

        // Lo que ESTE pedido termina aplicando. Una clave ausente cuenta como
        // limpia: es lo que el cliente pidió, y es lo que se guarda.
        $applied = [];

        // 1. Search
        if ($request->has('q') || $request->has('search')) {
            $q = $request->query('q', $request->query('search'));
            if (is_string($q) && $q !== '') {
                $applied['q'] = $q;
            }
        } elseif ($restaurar && isset($saved['q'])) {
            $request->query->set('q', $saved['q']);
            $applied['q'] = $saved['q'];
        }

        // 2. Filters
        if ($request->has('filter') || $request->has('filters')) {
            $filters = $request->query('filter', $request->query('filters'));
            if (! empty($filters) && $filters !== 'null') {
                $applied['filter'] = $filters;
            }
        } elseif ($restaurar && isset($saved['filter'])) {
            $request->query->set('filter', $saved['filter']);
            $applied['filter'] = $saved['filter'];
        }

        // 3. Sorting — kept in the `-field` notation with the direction of
        // EVERY field spelled out, so `dir` is no longer needed to read it.
        // `sort=name` without `dir` is DESCENDING in `applySorting()`; saving
        // the bare `name` restored it the other way around.
        if ($request->has('sort')) {
            $sort = $request->query('sort');
            if (is_string($sort) && $sort !== '') {
                $applied['sort'] = self::sanitizeSortState($sort, $model, self::direction($request));
            }
        } elseif ($restaurar && isset($saved['sort'])) {
            $request->query->set('sort', $saved['sort']);
            $request->query->set('dir', 'asc');
            $applied['sort'] = $saved['sort'];
        }

        $applied = self::sanitizeState($applied, $model);

        if ($restaurar) {
            $request->attributes->set(self::LIST_STATE_ATTRIBUTE, $applied);
        }

        if ($applied !== $state) {
            if ($request->hasSession()) {
                $request->session()->put($hashedStorageKey, $applied);
            } elseif ($userId !== null) {
                Cache::put($hashedStorageKey, $applied, 86400);
            }
        }
    }

    /**
     * The `q` / `filter` / `sort` a restoring request ended up applying, or
     * `null` when the request did not ask to restore (or the list does not
     * remember state). It is what `CRUDSmart::index()` returns as
     * `__extraData.list_state`, so the client can show exactly what was
     * applied: a filter the server restored and the screen does not show is
     * a filter the user cannot remove.
     *
     * @return array{q?: string, filter?: array<string, mixed>, sort?: string}|null
     */
    public static function restoredState(Request $request): ?array
    {
        $state = $request->attributes->get(self::LIST_STATE_ATTRIBUTE);

        return is_array($state) ? $state : null;
    }

    /**
     * Drops what a list state cannot carry: a `q` that is not a string, a
     * `filter` outside the operator whitelist, a `sort` on an unknown column,
     * and any key left empty — an empty key is a cleared one.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected static function sanitizeState(array $state, Model $model): array
    {
        $clean = [];
        if (isset($state['q']) && is_string($state['q'])) {
            $clean['q'] = $state['q'];
        }
        if (isset($state['filter']) && is_array($state['filter'])) {
            $clean['filter'] = self::sanitizeFilterState($state['filter']);
        }
        if (isset($state['sort']) && is_string($state['sort'])) {
            $clean['sort'] = self::sanitizeSortState($state['sort'], $model);
        }

        return array_filter($clean, static fn ($value): bool => $value !== '' && $value !== []);
    }

    /**
     * ¿El cliente pidió explícitamente que se le restaure el último estado?
     *
     * Se lee con `filter_var`: `(bool) 'false'` es `true` en PHP, y el paquete
     * ya pagó ese footgun (LAR-05). Así `?restore_state=false` y
     * `?restore_state=0` significan lo que parecen.
     */
    protected static function clientAskedToRestore(Request $request): bool
    {
        return self::flagIsOn(
            $request,
            (string) config('mk_director.features.remember_state_param', 'restore_state'),
        );
    }

    /** A boolean query flag, read with `filter_var` for the reason above. */
    protected static function flagIsOn(Request $request, string $param): bool
    {
        if (! $request->has($param)) {
            return false;
        }

        return filter_var($request->query($param), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Sanitize a restored filter state against the model's fillable +
     * allowed operators. Anything outside the whitelist is dropped so
     * a tampered cache cannot inject new filter fields.
     */
    protected static function sanitizeFilterState(array $filters): array
    {
        $allowedOperators = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'like', 'in', 'not_in'];

        $clean = [];
        foreach ($filters as $field => $value) {
            if (! is_string($field) || $field === '') {
                continue;
            }
            // Reject column names that contain SQL-like characters.
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_\.]*$/', $field)) {
                continue;
            }
            if (is_array($value)) {
                $sub = [];
                foreach ($value as $op => $val) {
                    if (is_string($op) && in_array($op, $allowedOperators, true)) {
                        $sub[$op] = $val;
                    }
                }
                $clean[$field] = $sub;
            } else {
                $clean[$field] = $value;
            }
        }

        return $clean;
    }

    /**
     * Sanitize a sort value to known column names only, keeping each field's
     * direction as the `-field` prefix.
     *
     * `$dir` is the direction of an unprefixed field — the request's `dir`
     * (default `desc`, as in `applySorting()`), or `asc` for a value already
     * in this notation. It used to strip the `-` and lose the direction:
     * `-created_at` came back ascending.
     */
    protected static function sanitizeSortState(string $sort, Model $model, string $dir = 'asc'): string
    {
        $fields = explode(',', $sort);
        $allowed = self::sortable($model);
        $unprefixedDesc = strtolower(trim($dir)) !== 'asc';

        $clean = [];
        foreach ($fields as $field) {
            $field = trim((string) $field);
            $desc = str_starts_with($field, '-') || $unprefixedDesc;
            $field = ltrim($field, '-');
            if (in_array($field, $allowed, true)) {
                $clean[] = ($desc ? '-' : '').$field;
            }
        }

        return implode(',', $clean);
    }

    public static function applyIncludes(Request $request, Builder $query, array $allowedIncludes = [], array $allowedWithCount = []): Builder
    {
        $include = $request->query('include');
        if (! empty($include) && ! empty($allowedIncludes)) {
            $validIncludes = array_intersect(self::texts($include), $allowedIncludes);
            if (! empty($validIncludes)) {
                $query->with($validIncludes);
            }
        }

        $withCount = $request->query('with_count', $request->query('withCount'));
        if (! empty($withCount) && ! empty($allowedWithCount)) {
            $validCounts = array_intersect(self::texts($withCount), $allowedWithCount);
            if (! empty($validCounts)) {
                $query->withCount($validCounts);
            }
        }

        return $query;
    }

    /**
     * The names of a parameter written `a,b` or `x[]=a&x[]=b`. A list inside
     * the list (`x[][]=a`) is no name: it is left out. The keys of the client
     * (`x[k]=a`) are dropped: `with()` takes a key as the name of the relation.
     *
     * @return list<string>
     */
    private static function texts(mixed $value): array
    {
        $names = is_array($value) ? $value : explode(',', (string) $value);

        return array_map('trim', array_values(array_filter($names, 'is_string')));
    }

    /** The direction of a sort field without `-`: `desc` unless a text says otherwise (`dir[]=asc` is none). */
    private static function direction(Request $request): string
    {
        $dir = $request->query('dir', $request->query('orderBy', 'desc'));

        return is_string($dir) ? $dir : 'desc';
    }

    public static function applyFilters(Request $request, Builder $query, array $allowedFilters = []): Builder
    {
        $filters = $request->query('filter', $request->query('filters'));

        if (empty($filters) || ! is_array($filters) || empty($allowedFilters)) {
            return $query;
        }

        foreach ($filters as $field => $value) {
            if ($value === '' || $value === null) {
                continue;
            }

            if (! in_array($field, $allowedFilters, true)) {
                continue;
            }

            if (is_array($value)) {
                foreach ($value as $op => $val) {
                    self::applyFilterOperator($query, $field, (string) $op, $val);
                }
            } else {
                $query->where($field, '=', $value);
            }
        }

        return $query;
    }

    protected static function applyFilterOperator(Builder $query, string $field, string $op, $val)
    {
        // R3-007: explicit whitelist. Before this change, an unknown
        // operator silently fell back to '=' (effectively ignoring the
        // operator the consumer asked for). Now we throw so the
        // misconfiguration is loud, not silent.
        $operators = [
            'eq' => '=', 'neq' => '!=',
            'gt' => '>', 'gte' => '>=',
            'lt' => '<', 'lte' => '<=',
            'like' => 'like',
            'in' => 'in', 'not_in' => 'not in',
        ];

        if (! array_key_exists($op, $operators)) {
            throw new InvalidFilterException(sprintf(
                'ListManager: unknown filter operator "%s". Allowed: %s.',
                $op,
                implode(', ', array_keys($operators)),
            ));
        }

        if (is_array($val)) {
            throw new InvalidFilterException(sprintf('ListManager: the filter operator "%s" takes a single value, not a list.', $op));
        }

        // `filter[price][gt]=` arrives as null (Laravel empties the text), which
        // only `eq` and `neq` can compare: they ask for the rows without or with
        // a value. For the others it is the empty text the client sent.
        if ($val === null && $op !== 'eq' && $op !== 'neq') {
            $val = '';
        }

        $sqlOp = $operators[$op];

        if ($sqlOp === 'in') {
            $query->whereIn($field, explode(',', $val));
        } elseif ($sqlOp === 'not in') {
            $query->whereNotIn($field, explode(',', $val));
        } elseif ($sqlOp === 'like') {
            // R2-014: escape LIKE wildcards so the search term is treated
            // as a literal string. Without this, a user typing '50%'
            // would match every row that contains '50' because '%' is a
            // SQL LIKE wildcard.
            // whereLike(): case-insensitive on every engine (ILIKE on
            // PostgreSQL). A plain 'like' is case-sensitive on PostgreSQL,
            // so the same filter matched differently than on MySQL.
            $escaped = self::escapeLikeWildcards((string) $val);
            $query->whereLike($field, "%{$escaped}%");
        } else {
            $query->where($field, $sqlOp, $val);
        }
    }

    /**
     * Apply sorting
     */
    public static function applySorting(Request $request, Builder $query, Model $model): Builder
    {
        $sort = $request->query('sort', $request->query('sortBy'));
        $dir = self::direction($request);

        if (! $sort) {
            // LAR-13: use $model->getKeyName() for the same reason as in apply() above.
            return $query->orderBy($model->getKeyName(), 'desc');
        }

        $sortFields = self::texts($sort);
        $sortable = self::sortable($model);
        $lastDir = 'desc';
        $sorted = [];

        foreach ($sortFields as $field) {
            $currentDir = $dir;

            // Allow '-field' notation for desc
            if (str_starts_with($field, '-')) {
                $field = substr($field, 1);
                $currentDir = 'desc';
            }

            if (in_array($field, $sortable, true)) {
                $lastDir = strtolower($currentDir) === 'asc' ? 'asc' : 'desc';
                // Once: a repeated field orders nothing, and the condition of
                // `cursorPaginate()` grows with the order.
                if (! isset($sorted[$field])) {
                    $sorted[$field] = true;
                    $query->orderBy($field, $lastDir);
                }
            }
        }

        // Fallback si no hay órdenes válidos
        if (empty($query->getQuery()->orders)) {
            // LAR-13: same getKeyName() rationale as above.
            return $query->orderBy($model->getKeyName(), 'desc');
        }

        // Tie-breaker: `?sort=status` alone is not a total order. Rows that
        // tie on every sort column come back in whatever order the engine
        // picks for that execution, so with LIMIT/OFFSET the same row can
        // show up on two pages and another on none (PostgreSQL does this in
        // practice). Ending with the primary key makes the order total; it
        // follows the last column's direction so `cursorPaginate()` keeps
        // a single direction.
        $keyName = $model->getKeyName();
        $alreadyOrdered = collect($query->getQuery()->orders)
            ->contains(fn (array $order): bool => ($order['column'] ?? null) === $keyName);

        if (! $alreadyOrdered) {
            $query->orderBy($keyName, $lastDir);
        }

        return $query;
    }

    /**
     * The columns `?sort=` takes: the fillable ones, the key and the timestamps.
     *
     * 🔴 A hidden or `hashed` field is not one of them. The cursor of a list
     * carries the value of every sorted column, so `?sort=password` answered
     * the hash in `next_cursor`; and in a list by page the order alone tells
     * which row has the greater value.
     *
     * @return list<string>
     */
    public static function sortable(Model $model): array
    {
        $secret = static fn (string $field): bool => in_array($field, $model->getHidden(), true)
            || ($model->getVisible() !== [] && ! in_array($field, $model->getVisible(), true))
            || $model->hasCast($field, 'hashed');

        // LAR-13: the model's own key name, not a literal 'id'.
        return array_values(array_unique(array_merge(
            array_filter($model->getFillable(), static fn (string $field): bool => ! $secret($field)),
            [$model->getKeyName(), 'created_at', 'updated_at'],
        )));
    }

    /**
     * A page by cursor, with the cursors of Laravel's `cursorPaginate()`.
     *
     * 🔴 Laravel compares every sorted column with `>` or `<`, which no null
     * passes: a sort by a field some rows leave empty lost those rows, and
     * was a 500 when the page ended in one. Here a null goes where the
     * database puts it: above every value on PostgreSQL, below on the others.
     *
     * An order `applySorting()` does not write (an expression, an alias,
     * a column of a join, a union, no primary key) goes to Laravel's, as it is.
     */
    public static function cursorPaginate(Builder $query, int $perPage): CursorPaginator
    {
        $base = $query->getQuery();
        $key = $query->getModel()->getKeyName();
        $sortable = self::sortable($query->getModel());
        $columns = array_column($base->orders ?? [], 'column');
        $aliases = implode(',', array_filter($base->getColumns(), is_string(...)));

        $own = ! $base->unions
            && count($columns) === count($base->orders ?? [])
            && in_array($key, $columns, true)
            && collect($columns)->every(static fn ($column): bool => in_array($column, $sortable, true)
                && ! preg_match('/ as \W?'.preg_quote($column, '/').'\b/i', $aliases));

        if (! $own) {
            return $query->cursorPaginate($perPage);
        }

        self::select($query, $columns);

        $cursor = CursorPaginator::resolveCurrentCursor();
        if ($cursor?->pointsToPreviousItems()) {
            foreach ($base->orders as &$order) {
                $order['direction'] = $order['direction'] === 'asc' ? 'desc' : 'asc';
            }
            unset($order);
        }

        if ($cursor !== null) {
            $nullsAreGreatest = $query->getConnection()->getDriverName() === 'pgsql';
            $orders = $base->orders;

            // (a > x) or (a = x and b > y) or (a = x and b = y and c > z)
            $query->where(function (Builder $any) use ($orders, $cursor, $key, $nullsAreGreatest): void {
                foreach ($orders as $i => ['column' => $column, 'direction' => $direction]) {
                    $value = $cursor->parameter($column);
                    $nullsComeLast = $nullsAreGreatest === ($direction === 'asc');
                    if ($value === null && $nullsComeLast) {
                        continue; // Nothing comes after a null: only the next column tells its rows apart.
                    }

                    $any->orWhere(function (Builder $all) use ($orders, $cursor, $key, $i, $column, $direction, $value, $nullsComeLast): void {
                        foreach (array_slice($orders, 0, $i) as ['column' => $tied]) {
                            $all->where($tied, '=', $cursor->parameter($tied));
                        }
                        match (true) {
                            $value === null => $all->whereNotNull($column),
                            // The key has no nulls, and alone its range uses the index.
                            $nullsComeLast && $column !== $key => $all->where(
                                fn (Builder $after) => $after->where($column, $direction === 'asc' ? '>' : '<', $value)->orWhereNull($column)
                            ),
                            default => $all->where($column, $direction === 'asc' ? '>' : '<', $value),
                        };
                    });
                }
            });
        }

        return new CursorPaginator($query->limit($perPage + 1)->get(), $perPage, $cursor, [
            'path' => Paginator::resolveCurrentPath(),
            'cursorName' => 'cursor',
            'parameters' => $columns,
        ]);
    }

    /**
     * What the cursor of a page carries of a row: what each column stores, as
     * a native cast would move the next page (a date loses the fraction of its
     * second, an `encrypted` text its ciphertext).
     *
     * 🔴 Anyone can read a cursor. A value an accessor or a cast of the app
     * covers goes as the model shows it, even if the list then loses its place.
     *
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    public static function cursorRow(Model $row, array $columns): array
    {
        $values = $row->getRawOriginal();
        foreach ($columns as $column) {
            $column = Str::afterLast($column, '.');
            $cast = Str::before($row->getCasts()[$column] ?? '', ':');
            if ($row->hasAnyGetMutator($column) || is_subclass_of($cast, CastsAttributes::class) || is_subclass_of($cast, Castable::class)) {
                $values[$column] = $row->getAttribute($column);
            }
        }

        return $values;
    }

    protected static function applySearch(Request $request, Builder $query, array $searchable): Builder
    {
        $search = $request->query('q', $request->query('search'));

        // `?q[]=a` is an array: not a text to search, so the list is not filtered.
        if (! is_string($search) || empty($search) || empty($searchable)) {
            return $query;
        }

        $minChars = config('mk_director.search.min_chars', 3);
        if (strlen($search) < $minChars) {
            return $query;
        }

        // R2-014: cap the search term length so a 10k-character request
        // cannot push the LIKE pattern through expensive query plans.
        $maxLength = (int) config('mk_director.search.max_length', 256);
        $search = mb_substr((string) $search, 0, $maxLength);

        // R2-014: escape LIKE wildcards so the search term is treated
        // as a literal string. MySQL and PostgreSQL use the backslash as
        // the default LIKE escape character; SQLite has no default one,
        // so on SQLite (package tests only) the escape is not honored.
        //
        // whereLike()/orWhereLike() keep the search case-insensitive on
        // every engine: they compile to ILIKE on PostgreSQL, where a plain
        // 'like' is case-sensitive and "juan" never found "Juan".
        $escaped = self::escapeLikeWildcards($search);

        $query->where(function (Builder $q) use ($searchable, $escaped) {
            foreach ($searchable as $index => $field) {
                $isFirst = $index === 0;

                if (str_contains($field, '.')) {
                    $parts = explode('.', $field);
                    $relationColumn = array_pop($parts);
                    $relationName = implode('.', $parts);

                    $clause = function ($relQuery) use ($relationColumn, $escaped) {
                        $relQuery->whereLike($relationColumn, "%{$escaped}%");
                    };

                    if ($isFirst) {
                        $q->whereHas($relationName, $clause);
                    } else {
                        $q->orWhereHas($relationName, $clause);
                    }
                } else {
                    if ($isFirst) {
                        $q->whereLike($field, "%{$escaped}%");
                    } else {
                        $q->orWhereLike($field, "%{$escaped}%");
                    }
                }
            }
        });

        return $query;
    }

    /**
     * Escape LIKE wildcards (% and _) and the escape character itself
     * (\\) so a search term is matched as a literal string.
     *
     * Audit R2-014. Without this, a search for '50%' would match every
     * row that contains '50' because '%' is the SQL LIKE wildcard.
     */
    public static function escapeLikeWildcards(string $value): string
    {
        // Order matters: escape the escape char first, then the wildcards.
        return addcslashes($value, '\\%_');
    }

    /**
     * Get perPage with validation
     */
    public static function getPerPage(Request $request): int
    {
        $default = config('mk_director.list.default_per_page', 15);
        $max = config('mk_director.list.max_per_page', 100);

        $perPage = $request->query('per_page', $request->query('perPage', $request->query('limit', $default)));

        // Validar rango
        $perPage = max(1, min((int) $perPage, $max));

        return $perPage;
    }

    /**
     * Get total from paginator for extraData
     */
    /**
     * Pagination metadata for the `__extraData.pagination` grouped field (R-PKG-032).
     *
     * R-PKG-024 (v1.7.0 GA): snake_case keys match the @makroz/web
     * `useMkList` / `useMkInfiniteList` consumption shape and the
     *
     * @makroz/core `MkResponse<T>.__extraData` contract. Camel-case keys
     * (`page`, `perPage`, `lastPage`) are REMOVED — they were inconsistent
     * with the frontend and never read by any consumer.
     *
     * R-PKG-032 (v1.8.0 MAJOR) — PAGINATION ENVELOPE grouping.
     * The 5 snake_case pagination keys (current_page, last_page, per_page,
     * total, has_more_pages) are now grouped under a `pagination` sub-object
     * instead of being flat at top-level. Caller-supplied custom keys
     * (audit_checked, request_id, etc.) can be merged via the 2nd arg.
     *
     * Note: this method is RETAINED for BC (consumers may call it directly),
     * but `BaseController::sendResponse()` already auto-emits these fields
     * for paginator responses via `extractPaginationMetadata()` + the
     * `pagination` group wrapper. Most callers no longer need to invoke
     * this manually.
     *
     * @param  array<string, mixed>  $extras  Optional custom keys merged into
     *                                        `__extraData` (flat). Caller keys
     *                                        win on conflict (e.g., caller can
     *                                        override `pagination` sub-object
     *                                        entirely by passing `'pagination' => [...]`).
     * @return array{pagination: array{current_page: int, last_page: int, per_page: int, total: int, has_more_pages: bool}}
     */
    public static function getExtraData(LengthAwarePaginator $paginator, array $extras = []): array
    {
        return array_merge(
            ['pagination' => [
                // ⚠️ La alineación de estos `=>` NO es cosmética: hay un test
                // de source-parsing (`BaseControllerPaginationEnvelopeTest`)
                // que la matchea como string literal. `pint --dirty` sobre
                // este archivo la colapsa y lo pone en rojo. La brittleness es
                // del test, no de acá — pero mientras exista, esto se deja
                // como está.
                'current_page'   => $paginator->currentPage(),
                'last_page'      => $paginator->lastPage(),
                'per_page'       => $paginator->perPage(),
                'total'          => $paginator->total(),
                'has_more_pages' => $paginator->hasMorePages(),
            ]],
            $extras,
        );
    }
}
