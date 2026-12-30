<?php

declare(strict_types=1);

namespace Mk\Director\Traits;

use Carbon\Carbon;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Contracts\MkModuleServiceInterface;
use Mk\Director\DTOs\DTOFactory;
use Mk\Director\Export\AsyncExportManager;
use Mk\Director\Export\Concerns\ExportaListados;
use Mk\Director\Export\ExportTooLargeException;
use Mk\Director\Managers\CacheManager;
use Mk\Director\Managers\InvalidFilterException;
use Mk\Director\Managers\ListManager;
use Mk\Director\Managers\PluginManager;
use Mk\Director\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;

/**
 * CRUDSmart Trait - Lógica CRUD automática basada en configuración
 *
 * Este trait proporciona métodos automáticos de CRUD que leen la configuración
 * del controller y ejecutan automáticamente el flujo completo.
 */
trait CRUDSmart
{
    // El enganche del export: `?_export=pdf|xlsx|csv` en el listado responde
    // 202 y encola el archivo. Un módulo sin `ExportConfig` registrado no
    // cambia en nada — el trait devuelve `null` y el listado sigue de largo.
    use ExportaListados;

    /**
     * Configuración del módulo - debe definirse en el controller
     */
    protected array $mkConfig = [];

    /**
     * Obtener el modelo desde configuración
     */
    protected function getModel(): string
    {
        return $this->mkConfig['model'] ?? Model::class;
    }

    /**
     * Obtener el service desde configuración.
     *
     * FEEDBACK10 (F10-B03): pre-fix, esto solo resolvía cuando
     * `app()->bound($serviceClass)` era true — pero el scaffolder pinea
     * `'service' => {Scope}Service::class` en `$mkConfig` SIN bindearlo
     * nunca en el ServiceProvider (concrete class auto-resolvible, no
     * necesita bind explícito). Resultado: `bound()` es SIEMPRE false
     * out-of-the-box → `getService()` retorna `null` SIEMPRE → TODOS los
     * hooks (`beforeSearch`, `beforeShow`, `beforeCreate`, `setExtraData`,
     * etc.) quedan muertos silenciosamente, sin error visible.
     *
     * Fix: además de un binding explícito (`bound()`), resolver también
     * clases concretas auto-resolvibles (`class_exists()`) vía
     * `app()->make()` — el container de Laravel ya sabe instanciar
     * concrete classes con dependencias resolvibles sin bind explícito.
     *
     * 🔴 Y UN `service` DECLARADO QUE NO SE PUEDE RESOLVER AHORA EXPLOTA.
     *
     * Antes devolvía `null`, igual que el `service` ausente. Y como cada hook
     * está guardado con `if ($service && method_exists(...))`, un FQCN mal
     * formado apagaba TODOS los hooks del módulo sin una sola línea de log.
     *
     * La forma fácil de conseguirlo no es un typo: es un `Foo::class` SIN su
     * `use`. PHP lo resuelve contra el namespace del archivo actual, así que un
     * service que vive en `App\Modules\Admin\Services` se pinea como
     * `App\Modules\Admin\Http\Controllers\FooService` y nadie se queja.
     *
     * 🔴 El síntoma es indistinguible de «el fix no funciona»: así se encontró,
     * cableando un filtro por scope. El endpoint siguió respondiendo 200 con los
     * datos sin filtrar — exactamente la misma respuesta que antes del arreglo—,
     * o sea que el bug se buscó en el hook, que era el único lugar donde no
     * estaba.
     *
     * El `return null` de abajo sigue siendo lo correcto para
     * `$mkConfig['service']` AUSENTE, que sí es opcional.
     */
    /**
     * Deja constancia de las claves que un HOOK escribió y el filtro de
     * `$fillable` está por descartar.
     *
     * 🔴 EL PATRÓN MÁS NATURAL DEL PAQUETE NO FUNCIONABA, Y NO AVISABA.
     *
     * `CRUDSmart` corre `beforeCreate`/`beforeUpdate` y DESPUÉS filtra `$input`
     * contra el `$fillable` del modelo. Así que la defensa obvia para un campo que
     * no puede llegar del body —sacarlo del `$fillable` y escribirlo desde el
     * Service, que es donde vive el usuario autenticado— se descarta sola: el hook
     * lo pone y el filtro lo saca.
     *
     * ⚠️ Y SON DOS FILTROS, NO UNO. El obvio es el `array_intersect_key()` de abajo,
     * pero `applyDTOValidation()` corre ANTES y, cuando el modelo no declara un DTO
     * explícito, `DTOFactory::makeAuto()` hace su propio
     * `array_intersect_key($data, array_flip($fillable))`. Medido acá: con el aviso
     * puesto después de `applyDTOValidation()` no salía nunca, porque la clave ya no
     * estaba. Por eso el aviso va ANTES de las dos — y por eso el orden de esas dos
     * líneas no es cosmético.
     *
     * Medido en el piloto con `announcements`, y los dos síntomas son muy distintos:
     *
     *   | campo                  | síntoma                        | qué se ve |
     *   |------------------------|--------------------------------|-----------|
     *   | `tenant_id` (NOT NULL) | `SQLSTATE[23502]`              | ruidoso   |
     *   | `author_id` (nullable) | la fila se crea con autor NULL | **nada**  |
     *
     * El segundo es el caro: un comunicado sin autor se lee como «dato viejo», no
     * como «el pipeline tiró lo que el Service escribió». Y la defensa que uno creía
     * haber puesto —«el autor sale del token»— no está puesta, mientras el código
     * dice que sí.
     *
     * Las combinaciones que SÍ sirven, que conviene tener escritas porque no son
     * simétricas:
     *
     *  - **fillable + pisado por el hook**: el hook sobrescribe lo que vino del body
     *    sin mirarlo. Funciona.
     *  - **no-fillable + escrito por el MODELO** (`creating`): el `$fillable` no
     *    interviene porque no es mass assignment. Funciona, y además vale para
     *    seeders y jobs, no sólo para el request.
     *  - **no-fillable + escrito por el hook**: NO EXISTE. Es la que uno escribe
     *    primero.
     *
     * ── 🔴 POR QUÉ SÓLO LAS CLAVES QUE EL HOOK AGREGÓ ───────────────────────
     *
     * Las claves que manda el CLIENTE y no son `fillable` las descarta el mismo
     * filtro, y ahí el silencio es CORRECTO: es la lista blanca haciendo su trabajo.
     * Avisar de ésas llenaría el log en cada request y enterraría el caso que
     * importa. Lo que no puede pasar callado es una clave que NO venía en el
     * request: ésa sólo pudo ponerla un hook o un plugin, o sea el consumidor, a
     * propósito.
     *
     * ── Por qué un log y no una excepción ───────────────────────────────────
     *
     * Tirar acá cambiaría un 200 con un dato faltante por un 500, y hay consumidores
     * cuyos hooks agregan claves de trabajo a propósito sabiendo que el filtro las
     * saca. El aviso nombra las claves, la operación y el controller, que es todo lo
     * que hace falta para ubicarlo; convertirlo en error es decisión del consumidor.
     *
     * @param  array<string, mixed>  $antesDeLosHooks
     * @param  array<string, mixed>  $despuesDeLosHooks
     * @param  array<int, string>  $fillable
     */
    protected function warnAboutHookKeysDiscardedByFillable(
        array $antesDeLosHooks,
        array $despuesDeLosHooks,
        array $fillable,
        string $operacion,
    ): void {
        $descartadas = array_values(array_diff(
            array_keys($despuesDeLosHooks),
            $fillable,
            array_keys($antesDeLosHooks),
        ));

        if ($descartadas === []) {
            return;
        }

        // El aviso no puede ser el problema nuevo: sin logger disponible, esto no
        // puede tirar abajo una escritura que de por sí iba a funcionar.
        try {
            Log::warning(
                'mk-director: un hook escribió claves que el filtro de $fillable descarta, '
                .'así que no llegan a la base. Ponelas en $fillable y pisalas en el hook, '
                .'o escribilas desde el modelo (evento `creating`).',
                [
                    'keys' => $descartadas,
                    'operation' => $operacion,
                    'controller' => static::class,
                    'model' => $this->getModel(),
                ],
            );
        } catch (\Throwable) {
            // Sin logger no hay nada más que hacer.
        }
    }

    protected function getService(): ?MkModuleServiceInterface
    {
        $serviceClass = $this->mkConfig['service'] ?? null;

        if (! $serviceClass) {
            return null;
        }

        // Si es un string, resolver del container: bindeado explícito O
        // clase concreta auto-resolvible.
        if (is_string($serviceClass)) {
            if (app()->bound($serviceClass) || class_exists($serviceClass)) {
                return app()->make($serviceClass);
            }

            throw new LogicException(sprintf(
                'El `service` declarado en $mkConfig de %s no existe: `%s`. '
                .'Si el FQCN parece del namespace del controller, falta el `use` '
                .'de la clase del Service — PHP resuelve `Foo::class` contra el '
                .'namespace del archivo actual. Sin esto, TODOS los hooks del '
                .'módulo quedan apagados en silencio.',
                static::class,
                $serviceClass,
            ));
        }

        if ($serviceClass instanceof MkModuleServiceInterface) {
            return $serviceClass;
        }

        return null;
    }

    /**
     * Obtener el resource para transformación
     */
    protected function getResource(): ?string
    {
        return $this->mkConfig['resource'] ?? null;
    }

    /**
     * Obtener campos searchables
     */
    protected function getSearchable(): array
    {
        return $this->mkConfig['searchable'] ?? [];
    }

    /**
     * Obtener relaciones para eager loading
     */
    protected function getWith(): array
    {
        return $this->mkConfig['with'] ?? [];
    }

    /**
     * Obtener contadores para eager loading
     */
    protected function getWithCount(): array
    {
        return $this->mkConfig['withCount'] ?? [];
    }

    /**
     * Obtener relaciones dinámicas permitidas (include)
     */
    protected function getAllowedIncludes(): array
    {
        return $this->mkConfig['allowedIncludes'] ?? [];
    }

    /**
     * Obtener contadores dinámicos permitidos (withCount)
     */
    protected function getAllowedWithCount(): array
    {
        return $this->mkConfig['allowedWithCount'] ?? [];
    }

    /**
     * Obtener configuraciones de características para ListManager
     */
    protected function getListFeatures(): array
    {
        return $this->mkConfig['features'] ?? [];
    }

    /**
     * ¿Este controller invoca la Policy del modelo?
     *
     * El valor per-controller (`$mkConfig['features']['authorize_with_policy']`)
     * GANA en los dos sentidos: puede prender con el global apagado y apagar
     * con el global prendido. Es a propósito — durante una migración, un
     * consumer necesita ir controller por controller, y un toggle que sólo
     * suma no permite dejar afuera al que todavía tiene la Policy sin probar.
     */
    protected function isPolicyAuthorizationEnabled(): bool
    {
        $features = $this->getListFeatures();

        if (array_key_exists('authorize_with_policy', $features)) {
            return (bool) $features['authorize_with_policy'];
        }

        return (bool) config('mk_director.features.authorize_with_policy', false);
    }

    /**
     * ¿Este controller escribe SÓLO lo que el FormRequest declaró en `rules()`?
     *
     * Mismo criterio que {@see isPolicyAuthorizationEnabled()}: el valor
     * per-controller gana en los dos sentidos sobre el global.
     */
    protected function isWriteOnlyValidatedEnabled(): bool
    {
        $features = $this->getListFeatures();

        if (array_key_exists('write_only_validated', $features)) {
            return (bool) $features['write_only_validated'];
        }

        return (bool) config('mk_director.features.write_only_validated', true);
    }

    /**
     * ¿Este controller protege el `update` contra la edición perdida?
     *
     * Con esto prendido, `show()` y `update()` responden el header `ETag` con la
     * versión de la fila (su `updated_at`), y `update()` exige `If-Match`: si no
     * coincide con la versión actual responde 412 y no escribe nada; si falta,
     * responde 428. Sin esto, dos personas editando el mismo registro se pisan:
     * gana la última y la otra pierde su cambio con un 200 en la mano.
     *
     * Mismo criterio que {@see isPolicyAuthorizationEnabled()}: el valor
     * per-controller gana en los dos sentidos sobre el global.
     */
    protected function isOptimisticLockingEnabled(): bool
    {
        $features = $this->getListFeatures();

        if (array_key_exists('optimistic_locking', $features)) {
            return (bool) $features['optimistic_locking'];
        }

        return (bool) config('mk_director.features.optimistic_locking', false);
    }

    /**
     * La versión de la fila para el optimistic locking: su `updated_at`.
     *
     * 🔴 Un modelo sin timestamps con el flag prendido es un error de
     * configuración y se dice fuerte: dejarlo pasar sería una protección que se
     * lee en el `$mkConfig` y no protege nada.
     */
    private function rowVersion(Model $model): mixed
    {
        $column = $model->getUpdatedAtColumn();

        if (! $model->usesTimestamps() || $column === null) {
            throw new LogicException(sprintf(
                'features.optimistic_locking needs an updated_at column, and %s has none.',
                $model::class,
            ));
        }

        return $model->getAttribute($column);
    }

    /**
     * El ETag de una versión: el instante entre comillas, en el mismo formato
     * ISO con el que una fila de la lista serializa su `updated_at`. Así el front
     * puede mandar `If-Match` con el valor de la fila sin haber llamado al `show`.
     */
    private function etagFor(mixed $version): ?string
    {
        return $version === null ? null : '"'.Carbon::parse($version)->toJSON().'"';
    }

    /**
     * ¿El header `If-Match` nombra esta versión? `*` siempre la nombra; el
     * prefijo débil `W/` se ignora; un valor que no es una fecha ISO no la
     * nombra. 🔴 El formato se exige ANTES de `Carbon::parse()`: Carbon lee
     * `""`, `now` o `today` como el instante actual, y esos valores coincidían
     * con una fila guardada en el mismo segundo.
     *
     * ponytail: compara al segundo, porque es la precisión con la que la base
     * guarda `updated_at`. Dos guardados del mismo registro dentro del mismo
     * segundo no se distinguen; si eso llega a importar, la salida es una
     * columna `version` entera que se incremente en cada update.
     *
     * Una fila sin versión todavía (`updated_at` nulo, típico de un seed) no se
     * puede proteger: pasa.
     */
    private function ifMatchNames(string $ifMatch, mixed $version): bool
    {
        if ($version === null) {
            return true;
        }

        $current = Carbon::parse($version)->getTimestamp();

        foreach (explode(',', $ifMatch) as $tag) {
            $tag = trim($tag);

            if ($tag === '*') {
                return true;
            }

            $tag = trim((string) preg_replace('#^W/#', '', $tag), '"');

            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $tag) !== 1) {
                continue;
            }

            try {
                if (Carbon::parse($tag)->getTimestamp() === $current) {
                    return true;
                }
            } catch (\Throwable) {
                // Not a date: it names no version.
            }
        }

        return false;
    }

    /** La respuesta con el `ETag` de la fila, si el optimistic locking está prendido. */
    private function withVersionHeader(JsonResponse $response, Model $model): JsonResponse
    {
        if (! $this->isOptimisticLockingEnabled()) {
            return $response;
        }

        $etag = $this->etagFor($this->rowVersion($model));

        return $etag === null ? $response : $response->header('ETag', $etag);
    }

    private function preconditionFailed(): JsonResponse
    {
        return $this->sendError(
            'El registro fue modificado por otra persona. Recárguelo e intente de nuevo.',
            [],
            412,
            'ERR_PRECONDITION_FAILED',
        );
    }

    /**
     * La entrada que va a la escritura.
     *
     * 🔴 LAS `rules()` DE UN FORMREQUEST NO LIMITABAN LO QUE SE ESCRIBE.
     *
     * `store()`/`update()` usaban `$request->all()` y filtraban contra `$fillable`.
     * `validateResolved()` verifica lo que llegó pero **no lo recorta**, así que
     * cualquier campo `fillable` ausente de `rules()` viajaba hasta el `update()`.
     *
     * Eso convierte «no lo puse en las reglas» en una defensa IMAGINARIA, que es la peor
     * clase: se lee en el diff como si defendiera. El autor de un `UpdateRequest` cree
     * que declara qué se puede editar, y sólo declara qué se valida. Lo que se puede
     * editar es `$fillable`, que vive en otro archivo y se escribió pensando en el ALTA.
     *
     * En el piloto el campo expuesto era el eje de aislamiento (`branch_id`): un área
     * que cambia de sucursal deja sus mesas apuntando a otro edificio, y como el scope
     * filtra por esa columna la fila DESAPARECE de la pantalla de quien la acaba de
     * editar. El síntoma no es «se movió», es «se borró».
     *
     * Es el mismo hueco que el aviso de
     * {@see warnAboutHookKeysDiscardedByFillable()} por el otro lado: no se puede
     * escribir lo que no es fillable, y se puede escribir todo lo que sí lo es.
     *
     * ── ⚠️ POR QUÉ VA CON TOGGLE Y DEFAULT APAGADO ─────────────────────────
     *
     * Un consumidor que hoy dependa de escribir un campo que no declaró en `rules()`
     * dejaría de escribirlo SIN ERROR: la fila se guarda con el valor viejo.
     * Prenderlo en un `composer update` sería cambiar datos sin que nadie lo pida.
     *
     * ── 🔴 Y SÓLO APLICA SI HAY UN FORMREQUEST RESUELTO ────────────────────
     *
     * `validated()` no existe en una `Request` común. Un controller sin
     * `store_request`/`update_request` con el flag prendido dejaría de escribir TODO, y
     * eso no sería una defensa: sería el CRUD roto en silencio. Por eso el
     * `instanceof`, y por eso tiene su propio test.
     *
     * @return array<string, mixed>
     */
    protected function inputParaEscritura(Request $request): array
    {
        if ($request instanceof FormRequest && $this->isWriteOnlyValidatedEnabled()) {
            return $request->validated();
        }

        return $request->all();
    }

    /**
     * Invocar la Policy del modelo configurado, si la hay y si está activada.
     *
     * ── 🔴 LOS TRES DETALLES QUE HACEN QUE ESTO SEA SEGURO ──────────────
     *
     * 1. **`Gate::forUser($request->user())`, nunca `Gate::authorize()` a
     *    secas.** El Gate resuelve el usuario por el guard POR DEFECTO
     *    (`web`); acá al usuario lo autenticó `mk.auth:{scope}`, que es otro.
     *    Sin el `forUser`, el Gate ve `null` y TODO da 403 — una defensa que
     *    no distingue nada, y que devuelve el MISMO código que la
     *    implementación correcta, así que el síntoma no la delata.
     *
     * 2. **Sin Policy registrada, no se autoriza NADA.** `Gate::authorize()`
     *    sobre un modelo sin policy cae en las abilities sueltas del Gate, no
     *    encuentra ninguna y DENIEGA. Sin este `getPolicyFor()`, prender el
     *    toggle cerraría el CRUD entero de todo consumer que no tenga
     *    Policies — que es el caso más común.
     *
     * 3. **Se llama DESPUÉS del `findOrFail`** en `show`/`update`/`destroy`.
     *    Así una fila de otro tenant da 404 y no 403: un 403 confirmaría que
     *    ese id existe en algún lado. Y de paso no hace una segunda consulta
     *    para traer la misma fila.
     *
     * 4. **Se llama ANTES de resolver el FormRequest** en `store`/`update`
     *    (hallazgo 92). Un 403 no depende de que el payload esté bien formado,
     *    y una regla `exists`/`unique` no le contesta al que no puede escribir
     *    si una fila existe.
     *
     * @param  string  $ability  viewAny|view|create|update|delete
     * @param  mixed  $argument  class-string para los de colección, el modelo
     *                           para los que operan sobre una fila
     */
    protected function authorizeWithMkPolicy(string $ability, Request $request, mixed $argument): void
    {
        if (! $this->isPolicyAuthorizationEnabled()) {
            return;
        }

        if (Gate::getPolicyFor($this->getModel()) === null) {
            return;
        }

        Gate::forUser($request->user())->authorize($ability, $argument);
    }

    /**
     * Verificar si el caché automático está activo (Global vs Local)
     */
    protected function isCacheEnabled(): bool
    {
        // Global toggle acts as a master switch. If disabled globally, cache is off.
        if (! config('mk_director.features.auto_cache', false)) {
            return false;
        }
        $features = $this->getListFeatures();

        return $features['auto_cache'] ?? true;
    }

    /**
     * Construir la clave de caché de una query.
     *
     * 🔴 `toSql()` NO ALCANZA, Y ES EL AGUJERO QUE NADIE MIRA.
     *
     * La clave se armaba con `toSql() + bindings + page + cursor + perPage`.
     * Eso cubre filtros, búsqueda y orden, porque todos terminan en el WHERE.
     * Pero **el eager loading no está en el SQL**: `?include=category` se
     * resuelve en queries APARTE, así que `toSql()` devuelve exactamente lo
     * mismo con el include y sin él.
     *
     * Resultado: dos pedidos que piden cosas distintas comparten entrada de
     * caché. El que llega segundo recibe el payload del primero —con las
     * relaciones de más o de menos— y con `success: true`. No hay error, no
     * hay log: hay datos equivocados afirmando éxito.
     *
     * ── EL TENANT ───────────────────────────────────────────────────────────
     *
     * Va también en la clave, y no por redundancia. Hoy el tenant sólo vive en
     * los TAGS ({@see getCacheTags()}), y los tags son un mecanismo de
     * INVALIDACIÓN, no de unicidad. Peor: cuando el driver de caché no soporta
     * tags —`file` y `database`, dos defaults de Laravel—
     * {@see CacheManager::remember()} descarta todos los
     * tags menos el primero (la tabla), o sea que el tenant desaparece de la
     * separación.
     *
     * Mientras la aislación viva en un global scope, el tenant llega igual por
     * los bindings. Pero eso es depender de que el `where` esté puesto: si un
     * consumer aísla fuera de la query, la caché pasa a ser una fuga entre
     * clientes. Ponerlo explícito cuesta un `implode` y no depende de nada.
     *
     * @param  array<string, mixed>  $extra  discriminantes que no viven en la query
     */
    protected function buildQueryCacheKey($query, array $extra = []): string
    {
        $material = [
            'sql' => $query->toSql(),
            'bindings' => $query->getBindings(),
            // Eager loads: invisibles en `toSql()`, y cambian la respuesta.
            'with' => array_keys($query->getEagerLoads()),
            'tenant' => app(TenantContext::class)->current(),
        ];

        return md5(serialize($material + $extra));
    }

    /**
     * Obtener tiempo de vida del caché en segundos
     */
    protected function getCacheTTL(): int
    {
        return $this->mkConfig['cache_ttl'] ?? config('mk_director.cache.default_ttl', 3600);
    }

    /**
     * Obtener etiquetas (tags) para el caché, por defecto es el nombre de la tabla.
     *
     * R-PKG-024 P0-FIX-1: when a tenant is active (via TenantContext),
     * the tag array includes `tenant:{id}` so that cache invalidation
     * on write operations is scoped per-tenant instead of global
     * per-table. Without this, Tenant A's write flushes Tenant B's
     * cache — a performance bug in multi-tenant deployments.
     */
    protected function getCacheTags(): array
    {
        if (isset($this->mkConfig['cache_tags'])) {
            $tags = (array) $this->mkConfig['cache_tags'];
        } else {
            $modelClass = $this->getModel();
            $tags = [(new $modelClass)->getTable()];
        }

        // Scope tags to the active tenant when available
        $tenantContext = app(TenantContext::class);
        $tenantId = $tenantContext->current();
        if ($tenantId !== null) {
            $tags[] = 'tenant:'.$tenantId;
        }

        return $tags;
    }

    /**
     * Obtener DTO class para validación de tipos
     */
    protected function getDTOClass(): ?string
    {
        return $this->mkConfig['dto'] ?? null;
    }

    /**
     * Obtener mapa de enums
     */
    protected function getEnumMap(): array
    {
        return $this->mkConfig['enumMap'] ?? [];
    }

    /**
     * Obtener campos fillable del modelo
     */
    protected function getFillable(): array
    {
        $modelClass = $this->getModel();
        $model = new $modelClass;

        return $model->getFillable();
    }

    /**
     * Cached PluginManager instance — avoids redundant setup per hook call.
     */
    private ?PluginManager $pluginManagerInstance = null;

    /**
     * Obtener el PluginManager
     */
    protected function getPluginManager(): PluginManager
    {
        if ($this->pluginManagerInstance !== null) {
            return $this->pluginManagerInstance;
        }

        $manager = app(PluginManager::class);

        // Set the controller context
        $manager->setControllerConfig($this->mkConfig);

        // Register local plugins if configured in the controller
        if (isset($this->mkConfig['plugins']) && is_array($this->mkConfig['plugins'])) {
            $manager->registerPlugins($this->mkConfig['plugins']);
        }

        // Validate Requirements (Only in debug mode)
        $manager->validateRequirements($this->getFillable());

        $this->pluginManagerInstance = $manager;

        return $manager;
    }

    /**
     * GET /resource - Listar con paginación, filtros, búsqueda
     */
    public function index(Request $request)
    {
        $modelClass = $this->getModel();

        // Policy del modelo — colección, así que el argumento es la CLASE.
        // Va antes de cualquier consulta: no tiene sentido armar el listado
        // para después negarlo.
        $this->authorizeWithMkPolicy('viewAny', $request, $modelClass);

        $model = new $modelClass;

        // Apply service hook beforeList
        $service = $this->getService();
        if ($service && method_exists($service, 'beforeList')) {
            $model = $service->beforeList($request, $model) ?? $model;

            // Hallazgo 64: el gancho recibe una instancia NUEVA del modelo, no
            // el query. Quien filtra acá devuelve un Builder y `ListManager`
            // revienta con un TypeError que no nombra el gancho ni la salida.
            if (! $model instanceof Model) {
                throw new LogicException(sprintf(
                    '%s::beforeList() devolvió %s: ese gancho recibe y devuelve una '
                    .'instancia del modelo, no el query. Para filtrar el listado usá '
                    .'beforeSearch(), que recibe el builder ya armado.',
                    $service::class,
                    get_debug_type($model),
                ));
            }
        }

        // Apply list management (filters, sorting, search, pagination)
        $searchable = $this->getSearchable();
        $allowedIncludes = $this->getAllowedIncludes();
        $allowedWithCount = $this->getAllowedWithCount();
        $listFeatures = $this->getListFeatures();
        try {
            $query = ListManager::apply($request, $model, $searchable, $allowedIncludes, $allowedWithCount, $listFeatures);
        } catch (InvalidFilterException) {
            // `?filter[status][]=1`, an unknown operator: the client's mistake, not a 500.
            throw ValidationException::withMessages(['filter' => 'El filtro no está bien escrito.']);
        }

        // Apply service hook beforeSearch
        if ($service && method_exists($service, 'beforeSearch')) {
            $query = call_user_func([$service, 'beforeSearch'], $request, $query);
        }

        // Add eager loading
        $query->with($this->getWith());
        $query->withCount($this->getWithCount());

        // Plugin Hook: beforeQuery
        $this->getPluginManager()->fireBeforeQuery($query, $request);
        $this->constrainQuery($query, $request);

        // `?cols=` armó el SELECT antes de todos los `with`: sin esto, la FK
        // o el PK que necesita cada relación no viajan y llegan vacías.
        ListManager::keepRelationKeys($query);

        $perPage = ListManager::getPerPage($request);
        $page = $request->query('page', 1);
        $cursor = $request->query('cursor', '');
        $cacheKey = $this->buildQueryCacheKey($query, [
            'page' => $page,
            'cursor' => $cursor,
            'perPage' => $perPage,
        ]);

        // 🔴 Adentro del job de export se trae el filtro ENTERO, no una
        // página. El export recibe `$paginator->items()`, y con el paginado
        // normal el archivo salía con 15 filas —o 100, el tope de `per_page`—
        // marcado `completed` y sin aviso. Sin caché: la clave es por página.
        $esElJobDeExport = AsyncExportManager::esReentrada($request);

        $resolver = function () use ($query, $perPage, $listFeatures, $esElJobDeExport) {
            if ($esElJobDeExport) {
                // El tope se mide ANTES de traer las filas: el formato arma el
                // archivo entero en memoria, así que pasarse se descubre tarde
                // y caro. Un COUNT cuesta una fracción del `get()`.
                $max = (int) config('mk_director.export.max_rows', 20000);

                if ($max > 0 && ($total = $query->toBase()->getCountForPagination()) > $max) {
                    throw ExportTooLargeException::make($total, $max);
                }

                $rows = $query->get();

                return new LengthAwarePaginator($rows, $rows->count(), max(1, $rows->count()), 1);
            }

            $paginationType = $listFeatures['pagination_type'] ?? config('mk_director.features.pagination_type', 'length_aware');
            if ($paginationType === 'cursor') {
                return ListManager::cursorPaginate($query, $perPage);
            }

            return $query->paginate($perPage);
        };

        // `?filter[status]=abc` on a numeric column: PostgreSQL refuses the
        // value and the client got a 500. It is the client's mistake: 422.
        // Any other query error is re-thrown unchanged.
        try {
            $paginator = $this->isCacheEnabled() && ! $esElJobDeExport
                ? CacheManager::remember($cacheKey, $this->getCacheTags(), $this->getCacheTTL(), $resolver)
                : $resolver();
        } catch (QueryException $e) {
            if (! $this->isInvalidValue($e) || empty($request->query('filter', $request->query('filters')))) {
                throw $e;
            }

            throw ValidationException::withMessages(['filter' => 'El filtro tiene un valor que no corresponde a ese campo.']);
        }

        // R-PKG-036 HALLAZGO-NEW-FASE15-06 fix (extension): si el modelo
        // extiende `AuthUser` (R-PKG-015 BUG-NEW-06 + R-PKG-022),
        // pinear `loadMissing(['roles', 'directAbilities'])` después del
        // paginator para que `getEffectiveAbilities()` (HALLAZGO-06 fix
        // pineado en v1.8.3-rc0) funcione en el index, NO solo en
        // single resource (show/me). Defense-in-depth: ZERO costo runtime
        // para non-AuthUser models (instanceof check).
        //
        // 🔴 En LOTE, sobre la página entera: un `$item->loadMissing()` dentro
        // de un `foreach` son 2 queries POR FILA (medido: 8 queries con 3
        // filas, 22 con 10). Así son 3 en total, sean 3 filas o 100. El guard
        // de lazy loading no lo ve —es carga explícita—; lo pinea la cuenta de
        // queries de `ListadoSinNMasUnoTest`.
        if (
            is_subclass_of($modelClass, AuthUser::class)
            || $modelClass === AuthUser::class
        ) {
            $users = (new EloquentCollection($paginator->items()))->loadMissing(['roles', 'directAbilities']);

            // Las abilities de esos roles, también en lote: sin ellas `getEffectiveAbilities()` —lo que responde
            // por fila el Resource generado— hace una query POR FILA (medido: 113 con 100 filas, 14 así). Quedan
            // ocultas en el JSON: son para calcular, y salen sólo si el cliente las pidió (`?include=`) o el
            // controller las puso en su `with`, que es cuando ya llegan cargadas.
            $users->pluck('roles')->flatten()
                ->reject(fn ($role) => $role->relationLoaded('abilities'))
                ->pipe(fn ($roles) => EloquentCollection::make($roles->all())->load('abilities'))
                ->each(fn ($role) => $role->makeHidden('abilities'));
        }

        // R-PKG-024 (v1.7.0 GA) — single-level envelope. We pass the
        // paginator directly to sendResponse(); the BaseController
        // auto-extracts items to `data` and pagination metadata to
        // `__extraData` top-level. No flag, no opt-in, no `data.data`.
        //
        // afterList() TRANSFORMS/REPLACES the data rows (default: passthrough);
        // its return REPLACES `data`. setExtraData() runs AFTER afterList and
        // builds the `__extraData` metadata block (default: []). Its keys are
        // merged by BaseController AFTER the auto-extracted pagination metadata,
        // so service keys win on conflict. Cursor pagination cursors are
        // auto-extracted by BaseController::extractPaginationMetadata() for
        // CursorPaginator instances.
        // Hooks resolve to the CONTROLLER ($this) when it overrides them, else
        // the service. This lets a SmartController subclass provide afterList /
        // setExtraData directly (e.g. per-resource metadata) even when several
        // controllers share one service.
        //
        // A cursor counts nothing: `$total` is then the rows of the page. Its cursors are taken here, from the rows as
        // they were read: a row afterList() or a plugin rewrote no longer says where the next page starts.
        $total = method_exists($paginator, 'total') ? $paginator->total() : count($paginator->items());
        $cursors = $paginator instanceof CursorPaginator
            ? $this->extractPaginationMetadata((clone $paginator)->setCollection(
                $paginator->getCollection()->toBase()->map(
                    fn (Model $row) => ListManager::cursorRow($row, $paginator->getOptions()['parameters'])
                )
            ))
            : null;
        $afterListHook = method_exists($this, 'afterList')
            ? $this
            : (($service && method_exists($service, 'afterList')) ? $service : null);
        if ($afterListHook) {
            $rows = $afterListHook->afterList($request, $paginator->items(), $total);
            if ($rows !== null && method_exists($paginator, 'setCollection')) {
                $paginator->setCollection(collect($rows));
            }
        }

        // setExtraData() only runs when the client asks for it (query param
        // `__extraData`) OR the controller config forces it
        // (`$mkConfig['extraDataForce'] => true`). The front
        // (useMkList/useMkInfiniteList) sends `__extraData=1` only on the first
        // list load and caches the result, so this domain metadata — which
        // rarely changes — is not recomputed on every page/refetch. Pagination
        // metadata is ALWAYS auto-emitted by BaseController.
        $extra = [];
        $extraDataForce = $this->mkConfig['extraDataForce'] ?? false;
        if ($request->boolean('__extraData') || $extraDataForce) {
            $extraDataHook = method_exists($this, 'setExtraData')
                ? $this
                : (($service && method_exists($service, 'setExtraData')) ? $service : null);
            if ($extraDataHook) {
                $extra = $extraDataHook->setExtraData($request, $paginator->items()) ?? [];
            }
        }

        // `?restore_state=1` may have applied a saved `q` / `filter` / `sort`
        // the client never sent. It goes back so the screen shows what the
        // list is really filtered by (see `ListManager::restoreState()`).
        // An object even when empty: `{}` means "nothing applied". Service
        // keys still win on conflict.
        if (($listState = ListManager::restoredState($request)) !== null) {
            $extra = array_merge(['list_state' => (object) $listState], $extra);
        }

        if ($cursors !== null) {
            $extra = array_merge(['pagination' => $cursors], $extra);
        }

        // Plugin Hook: afterResponse (receives the raw paginator so plugins
        // can read total / currentPage / etc. without unwrapping).
        $this->getPluginManager()->fireAfterResponse($paginator);

        // 🔴 El export va DESPUÉS de `afterList`, no antes. `afterList` es el
        // gancho donde el módulo DECORA las filas, y con el orden invertido el
        // archivo sale con el dato crudo de la columna mientras la pantalla
        // muestra el resuelto: dos verdades para la misma fila.
        //
        // Devuelve `null` cuando este request no pide export o el módulo no
        // tiene `ExportConfig`, y ahí el listado sigue como siempre.
        if ($export = $this->exportarListado($request, $paginator->items())) {
            return $export;
        }

        return $this->sendResponse($paginator, '', 200, $extra);
    }

    /**
     * GET /resource/{id} - Ver detalle
     *
     * R-PKG-016 BUG-NEW-20 fix: el parámetro `$id` ahora acepta `string|int`
     * porque consumers que usan `HasUuids` (RETO, otros) generan IDs string
     * tipo `01HXYZ...`. La firma previa `int $id` lanzaba TypeError al primer
     * GET /api/{scope}/{uuid} después de migrar a UUIDs.
     *
     * El casteo se hace internamente vía `findOrFail` que acepta ambos tipos.
     */
    public function show(Request $request, string|int $id)
    {
        $modelClass = $this->getModel();
        $service = $this->getService();

        // Build query with eager loading
        $query = $modelClass::query();
        $query->with($this->getWith());
        $query->withCount($this->getWithCount());

        // Plugin Hook: beforeQuery
        $this->getPluginManager()->fireBeforeQuery($query, $request);
        $this->constrainQuery($query, $request);

        // Apply dynamic includes/counts if any
        $listFeatures = $this->getListFeatures();
        $useIncludes = $listFeatures['dynamic_includes'] ?? config('mk_director.features.dynamic_includes', true);

        if ($useIncludes) {
            $query = ListManager::applyIncludes($request, $query, $this->getAllowedIncludes(), $this->getAllowedWithCount());
        }

        $resolver = function () use ($id, $query) {
            return $query->findOrFail($id);
        };

        $cacheKey = $this->buildQueryCacheKey($query, ['show_id' => $id]);

        $model = $this->isCacheEnabled()
            ? CacheManager::remember($cacheKey, $this->getCacheTags(), $this->getCacheTTL(), $resolver)
            : $resolver();

        // Policy del modelo — DESPUÉS del findOrFail, así una fila ajena da
        // 404 y no 403 (un 403 confirmaría que ese id existe en algún lado).
        $this->authorizeWithMkPolicy('view', $request, $model);

        // Apply service hook beforeShow
        if ($service && method_exists($service, 'beforeShow')) {
            $model = $service->beforeShow($request, $model) ?? $model;
        }

        // Auto transform with resource
        $data = $this->autoTransform($model);

        // Plugin Hook: afterResponse
        $this->getPluginManager()->fireAfterResponse($data);

        return $this->withVersionHeader($this->sendResponse($data), $model);
    }

    /**
     * POST /resource - Crear
     *
     * R-PKG-046 F9-B08: si `$mkConfig['store_request']` está pineado (típicamente
     * por el scaffolder `mk:make:auth-user X --with-crud`), el FormRequest se
     * resuelve, valida y reemplaza `$request` ANTES de `$request->all()`. Esto
     * cierra el bug donde el scaffolder pineaba `store_request` en `$mkConfig`
     * pero `CRUDSmart::store()` hacía `$request->all()` directo sin validar —
     * la validación scaffoldeada era dead code. Post-fix, una validación fallida
     * produce 422 (ValidationException canónica) en lugar de 500 (SQL constraint
     * violation).
     */
    public function store(Request $request)
    {
        $modelClass = $this->getModel();
        $service = $this->getService();

        // Policy del modelo — todavía no hay fila, así que el argumento es la
        // CLASE. Va antes de validar: un 403 no debería depender de que el
        // payload esté bien formado.
        $this->authorizeWithMkPolicy('create', $request, $modelClass);

        // A batch on a CRUD with a `store_request`: each item passes the rules of one record.
        $batch = $this->validatedBatch($request);
        if ($batch !== null) {
            return $this->storeMany($request, array_map($this->inputParaEscritura(...), $batch), $batch);
        }

        // R-PKG-046 F9-B08 — Resolver FormRequest si está configurado.
        $request = $this->resolveFormRequest(
            configKey: 'store_request',
            request: $request,
            routeParamName: null,
            routeParamValue: null,
        );

        // Apply service hook beforeCreate
        $input = $this->inputParaEscritura($request);

        // FEEDBACK (bulk) — if the payload is a list of objects, do a
        // transactional bulk insert instead of a single create. This pairs
        // with the frontend `useMkCrud().createMany(items[])`, which sends
        // ONE POST with an array so the consumer doesn't fire N concurrent
        // requests. All-or-nothing: any failing item rolls back the batch.
        //
        $input = $this->inItemOrder($input);

        if ($this->isBulkPayload($input)) {
            return $this->storeMany($request, $input);
        }

        // Plugin Hook: beforeSave
        $this->getPluginManager()->fireBeforeSave($request, $input, 'create');

        $antesDeLosHooks = $input;

        if ($service && method_exists($service, 'beforeCreate')) {
            $input = $service->beforeCreate($request, $input) ?? $input;
        }

        // Filter input to only fillable fields
        $fillable = $this->getFillable();
        $this->warnAboutHookKeysDiscardedByFillable($antesDeLosHooks, $input, $fillable, 'create');

        // Apply DTO validation (type safety + enum validation)
        $input = $this->applyDTOValidation($input);
        $input = array_intersect_key($input, array_flip($fillable));

        // 🔴 La escritura y sus hooks van en UNA transacción.
        //
        // Sin esto, un `afterCreate` que tire —o un plugin de `afterSave`—
        // deja la fila YA ESCRITA y el request devuelve 500: un registro
        // huérfano, sin el efecto secundario que lo acompañaba. Y era peor que
        // un descuido: `storeMany()` SÍ usa `DB::transaction`, así que el
        // bulk era atómico y el single no. El mismo motor, dos garantías
        // distintas según cuántos ítems mandara el front.
        //
        // ⚠️ El alcance es la escritura, no el método entero. La validación,
        // la policy y el `beforeCreate` corren ANTES a propósito: son de sólo
        // lectura, y meterlas adentro mantendría abierta una transacción
        // mientras un hook hace trabajo lento —una llamada HTTP, por ejemplo—.
        $model = DB::transaction(function () use ($modelClass, $input, $service, $request) {
            $model = $modelClass::create($input);

            if ($service && method_exists($service, 'afterCreate')) {
                $service->afterCreate($request, $model, $input);
            }

            $this->getPluginManager()->fireAfterSave($model, $request, 'create');

            return $model;
        });

        // Auto-invalidate cache if enabled
        if ($this->isCacheEnabled()) {
            CacheManager::flush($this->getCacheTags());
        }

        // Auto transform with resource
        $data = $this->autoTransform($model);

        // Plugin Hook: afterResponse
        $this->getPluginManager()->fireAfterResponse($data);

        return $this->sendResponse($data, 'Creado con éxito', 201);
    }

    /**
     * FEEDBACK (bulk) — ¿el payload es una lista de objetos (bulk create)?
     *
     * `true` solo si es un array list-style (claves 0..n) y TODOS los elementos
     * son arrays. Un objeto single (`{name: ...}`) es un array asociativo →
     * `array_is_list()` es false → NO se trata como bulk (BC intacto).
     */
    protected function isBulkPayload(array $input): bool
    {
        if ($input === [] || ! array_is_list($input)) {
            return false;
        }

        foreach ($input as $item) {
            if (! is_array($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * PHP delivers the files apart from the fields, so in a multipart batch an item
     * that only carries a file comes after the others (keys `1, 0`) and the payload
     * did not look like a list: one empty row and a 201.
     */
    private function inItemOrder(array $input): array
    {
        if (array_filter(array_keys($input), 'is_string') === []) {
            ksort($input);
        }

        return $input;
    }

    /**
     * Before any rule, with or without a `store_request`: each item is a request of its own.
     */
    private function refuseOversizedBatch(array $items): void
    {
        $max = filter_var(config('mk_director.bulk.max_items'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1000;

        if (count($items) > $max && $this->isBulkPayload($items)) {
            throw ValidationException::withMessages([
                'items' => trans('validation.max.array', ['attribute' => 'items', 'max' => $max]),
            ]);
        }
    }

    /**
     * The FormRequest of each item of a batch, already validated, or `null` when the
     * payload is not a batch or the CRUD has no `store_request`.
     *
     * The FormRequest used to receive the whole list, and checked it with the rules of
     * ONE record: 422 on every batch if a field was required, and one empty row with a
     * 201 if none was. Now each item is a request of its own, so `authorize()`,
     * `prepareForValidation()` and the rules run on it as on a single create. The errors
     * of every item go in one 422, by its number (`1.name`).
     *
     * A `store_request` written for the list (`*.name`) keeps receiving the list.
     *
     * @return list<Request>|null
     */
    private function validatedBatch(Request $request): ?array
    {
        // `store()` reads the list again with the query in it: `?0=x` must not skip the limit.
        $this->refuseOversizedBatch($this->inItemOrder($request->all()));

        $items = $this->inItemOrder(array_diff_key($request->all(), $request->query()));
        $this->refuseOversizedBatch($items);
        if (! $this->isBulkPayload($items)) {
            return null;
        }

        $formRequest = $this->formRequestFor('store_request', $request);
        if ($formRequest === null) {
            return null;
        }

        $rules = method_exists($formRequest, 'rules') ? app()->call([$formRequest, 'rules']) : [];
        if (preg_grep('/^(\*|\d+)(\.|$)/', array_map(strval(...), array_keys($rules))) !== []) {
            return null;
        }

        $batch = $errors = [];
        foreach (array_keys($items) as $index) {
            try {
                $batch[] = $this->validatedItem($request, $index);
            } catch (ValidationException $e) {
                $errors += $e->errors();
            }
        }

        return $errors === [] ? $batch : throw ValidationException::withMessages($errors);
    }

    /**
     * The FormRequest of the item `$index` of a batch, validated. Its errors carry the number of the item.
     */
    private function validatedItem(Request $request, int $index): Request
    {
        $fields = (array) $request->input((string) $index);
        $item = $request->duplicate(request: $fields);
        $item->setJson(new InputBag($fields));
        // Not through `duplicate()`: with an empty list it keeps the files of the whole batch.
        $item->files->replace((array) $request->files->get((string) $index));

        try {
            return $this->resolveFormRequest('store_request', $item, null, null);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(Arr::prependKeysWith($e->errors(), "{$index}."));
        }
    }

    /**
     * FEEDBACK (bulk) — inserta N registros en UNA transacción. Cada item pasa
     * por el MISMO pipeline que el store single (plugins beforeSave/afterSave,
     * service beforeCreate/afterCreate, DTO validation, filtro fillable), así
     * que las invariantes por-registro (tenant, enums, hooks) se respetan.
     * Si cualquier item falla, la transacción entera hace rollback (todo-o-nada)
     * y la ValidationException/QueryException se propaga al handler estándar.
     *
     * Devuelve la colección creada con el envelope single-level (data = T[]).
     *
     * `$requests`: the FormRequest of each item ({@see validatedBatch()}). The hooks of the
     * service receive it, because they read from the request what is not a column (`role`).
     *
     * @param  list<Request>  $requests
     */
    protected function storeMany(Request $request, array $items, array $requests = [])
    {
        $modelClass = $this->getModel();
        $service = $this->getService();
        $fillable = $this->getFillable();

        $created = DB::transaction(function () use ($request, $items, $requests, $modelClass, $service, $fillable) {
            $models = [];

            foreach ($items as $index => $raw) {
                $data = $raw;
                $itemRequest = $requests[$index] ?? $request;

                $antesDeLosHooks = $data;

                // A file that no rule names is not in the validated item, and a plugin looks for it there: in
                // the request it is under the number of the item. What no plugin takes is not written.
                $unruled = $requests === [] ? [] : array_diff_key($itemRequest->allFiles(), $data);
                $data += $unruled;

                $this->getPluginManager()->fireBeforeSave($request, $data, 'create');

                foreach ($unruled as $key => $file) {
                    if (($data[$key] ?? null) === $file) {
                        unset($data[$key]);
                    }
                }

                if ($service && method_exists($service, 'beforeCreate')) {
                    $data = $service->beforeCreate($itemRequest, $data) ?? $data;
                }

                $this->warnAboutHookKeysDiscardedByFillable($antesDeLosHooks, $data, $fillable, 'create');
                $data = $this->applyDTOValidation($data);
                $data = array_intersect_key($data, array_flip($fillable));

                $model = $requests === []
                    ? $modelClass::create($data)
                    : $this->createItem(fn () => $modelClass::create($data), $request, $index);

                if ($service && method_exists($service, 'afterCreate')) {
                    $service->afterCreate($itemRequest, $model, $data);
                }

                $this->getPluginManager()->fireAfterSave($model, $request, 'create');

                $models[] = $model;
            }

            return $models;
        });

        // Cache invalidation once for the whole batch.
        if ($this->isCacheEnabled()) {
            CacheManager::flush($this->getCacheTags());
        }

        // Single-level envelope: data = list of transformed items.
        $data = $this->autoTransform(new Collection($created));

        $this->getPluginManager()->fireAfterResponse($data);

        return $this->sendResponse($data, count($created).' creados con éxito', 201);
    }

    /**
     * Two items of a batch with the same `unique` value pass the rules (neither is stored yet)
     * and the database rejects the second one. Its savepoint undoes only that insert, so the
     * rules run again with the items before it in sight and answer the 422 of a taken value.
     */
    private function createItem(\Closure $create, Request $request, int $index): Model
    {
        try {
            return DB::transaction($create);
        } catch (UniqueConstraintViolationException $e) {
            $this->validatedItem($request, $index);

            throw $e;
        }
    }

    /**
     * La fila `$id` como la ve el CRUD: query con los `beforeQuery` de los
     * plugins (el filtro de `MkMultiTenantPlugin`, LAR-01) y `findOrFail`. Una
     * fila que el plugin esconde da 404.
     *
     * 🔴 Un override que carga la fila ANTES de `parent::update()` o
     * `parent::destroy()` —para pasarla por una guarda— la tiene que cargar con
     * esto, no con `Model::findOrFail()`: medido en los controllers generados
     * de roles, con un plugin de tenant la guarda veía el rol de OTRO tenant y
     * daba 403 (confirmando que existía) donde el CRUD daba 404, y el sync de
     * abilities —que no pasa por el CRUD— lo escribía.
     *
     * `$modelClass` carga OTRO modelo por el mismo lookup (el rol que se le
     * asigna a un usuario, desde el controller de usuarios). Sin el `with` ni
     * el `withCount` del controller: son relaciones de SU modelo. 🔴 Medido en
     * `mk:module --with-rbac`: `assignRole`/`revokeRole` cargaban usuario y rol
     * con `findOrFail()` pelado, y con `MkMultiTenantPlugin` un tenant le
     * asignaba y quitaba roles a los usuarios de otro (200, y lo escribía).
     *
     * @param  class-string<Model>|null  $modelClass
     */
    protected function findScopedOrFail(Request $request, string|int $id, ?string $modelClass = null): Model
    {
        $ownModel = $modelClass === null || $modelClass === $this->getModel();
        $query = ($modelClass ?? $this->getModel())::query();

        if ($ownModel) {
            $query->with($this->getWith());
            $query->withCount($this->getWithCount());
        }

        // Plugin Hook: beforeQuery — MUST run before findOrFail so plugins
        // like MkMultiTenantPlugin can scope the lookup (LAR-01 IDOR fix).
        $this->getPluginManager()->fireBeforeQuery($query, $request);

        if ($ownModel) {
            $this->constrainQuery($query, $request);
        }

        return $query->findOrFail($id);
    }

    /**
     * Las filas del modelo que ESTE controller administra. No hace nada por
     * defecto; un controller lo sobreescribe cuando su tabla es compartida y
     * sólo una parte es suya (los roles de un scope, en la tabla `roles`).
     *
     * Corre en el listado, en `show()` y en `findScopedOrFail()` —el lookup de
     * `update()` y `destroy()`—, después de los `beforeQuery` de los plugins:
     * una fila que queda afuera no se lista y da 404, igual que la de otro
     * tenant. No corre cuando `findScopedOrFail()` carga OTRO modelo.
     *
     * @param  Builder<Model>  $query
     */
    protected function constrainQuery($query, Request $request): void {}

    /**
     * PUT/PATCH /resource/{id} - Actualizar
     *
     * R-PKG-016 BUG-NEW-20 fix: ver show() — acepta string|int para UUIDs.
     *
     * LAR-01 IDOR fix (2026-07-03 audit): mirror the `show()` pattern —
     * build a query, fire `beforeQuery` plugins (so MkMultiTenantPlugin can
     * inject the tenant filter), THEN `findOrFail`. The previous
     * `$modelClass::findOrFail($id)` static call bypassed every
     * `beforeQuery` hook, letting any authenticated tenant write
     * another tenant's row.
     *
     * R-PKG-046 F9-B08: si `$mkConfig['update_request']` está pineado,
     * el FormRequest se resuelve, valida y reemplaza `$request` ANTES de
     * `$request->all()`. Cierra el mismo bug que `store()` — la validación
     * scaffoldeada era dead code. Para `update`, también se pinea el route
     * resolver con `{resource} = $id` para que `Rule::unique(...)->ignore($this->route('admin'))`
     * funcione correctamente.
     *
     * 🔴 HALLAZGO 92 — CON `authorize_with_policy`, EL ORDEN ES BUSCAR → AUTORIZAR →
     * VALIDAR. Antes validaba primero: quien no podía editar recibía un 422 con los
     * mensajes de validación en vez de un 403, una regla `exists`/`unique` le
     * contestaba si una fila existe, y un id inexistente con un cuerpo inválido daba
     * 422 en vez de 404. Es el mismo criterio que `store()`.
     *
     * Con el flag apagado el orden queda como estaba (validar → buscar), a propósito:
     * el flag apagado promete no cambiar nada. Los hooks del servicio (`beforeSave`,
     * `beforeUpdate`) corren después de validar en los dos casos; lo único que se
     * adelanta con el flag prendido es el `beforeQuery` de la búsqueda, que recibe la
     * request original en vez del FormRequest (mismo usuario, mismos headers).
     */
    public function update(Request $request, string|int $id)
    {
        $service = $this->getService();
        $autorizaAntesDeValidar = $this->isPolicyAuthorizationEnabled();

        if ($autorizaAntesDeValidar) {
            $model = $this->findScopedOrFail($request, $id);
            $this->authorizeWithMkPolicy('update', $request, $model);
        }

        // R-PKG-046 F9-B08 — Resolver FormRequest si está configurado.
        // Para update, pineamos route resolver con {resource} = $id para que
        // `Rule::unique('admins', 'email')->ignore($this->route('admin'))`
        // funcione correctamente (ignorar el row actual al validar unique).
        // El pin usa el `$id`, no el modelo: no depende de haberlo buscado antes.
        $request = $this->resolveFormRequest(
            configKey: 'update_request',
            request: $request,
            routeParamName: $this->getResourceRouteParam(),
            routeParamValue: (string) $id,
        );

        if (! $autorizaAntesDeValidar) {
            // Flag apagado: `authorizeWithMkPolicy()` no hace nada; se busca
            // después de validar, como siempre.
            $model = $this->findScopedOrFail($request, $id);
        }

        // Optimistic locking: se mira ANTES de los hooks, así un 412/428 no deja
        // efectos de `beforeSave`/`beforeUpdate` (un plugin que ya subió el
        // archivo nuevo, por ejemplo). Se vuelve a mirar dentro de la transacción,
        // con la fila bloqueada: entre acá y la escritura otra request puede
        // haber guardado.
        $ifMatch = null;

        if ($this->isOptimisticLockingEnabled()) {
            $version = $this->rowVersion($model);
            $ifMatch = $request->header('If-Match');

            if ($ifMatch === null && $version !== null) {
                return $this->sendError(
                    'Falta el header If-Match con la versión del registro.',
                    [],
                    428,
                    'ERR_PRECONDITION_REQUIRED',
                );
            }

            if ($ifMatch !== null && ! $this->ifMatchNames($ifMatch, $version)) {
                return $this->preconditionFailed();
            }
        }

        // Get input
        $input = $this->inputParaEscritura($request);

        // Plugin Hook: beforeSave — el modelo persistido va como contexto para
        // que los plugins puedan ver el estado previo (e.g. FileStoragePlugin
        // borrando el archivo que reemplaza). Se limpia en fireAfterSave().
        $this->getPluginManager()->setContextModel($model);
        $this->getPluginManager()->fireBeforeSave($request, $input, 'update');

        $antesDeLosHooks = $input;

        // Apply service hook beforeUpdate
        if ($service && method_exists($service, 'beforeUpdate')) {
            $input = $service->beforeUpdate($request, $id, $input) ?? $input;
        }

        // Filter input to only fillable fields
        $fillable = $this->getFillable();
        $this->warnAboutHookKeysDiscardedByFillable($antesDeLosHooks, $input, $fillable, 'update');

        // Apply DTO validation (type safety + enum validation)
        $input = $this->applyDTOValidation($input);
        $input = array_intersect_key($input, array_flip($fillable));

        // La escritura y sus hooks, en una transacción. Ver el comentario
        // equivalente en `store()`.
        //
        // ⚠️ Acá el rollback importa MÁS que en `store()`: una creación que
        // falla a medias deja una fila de más, que se ve. Una actualización
        // que falla a medias deja la fila con los valores nuevos y sin el
        // efecto que los justificaba — y no se distingue de una actualización
        // que salió bien.
        try {
            $model = DB::transaction(function () use ($model, $input, $service, $request, $id, $ifMatch) {
                if ($ifMatch !== null) {
                    // La fila bloqueada hasta el commit: dos updates con la misma
                    // versión no pasan los dos. Sin los scopes globales porque la
                    // fila ya se encontró con ellos arriba.
                    $column = $model->getUpdatedAtColumn();
                    $locked = $model->newQueryWithoutScopes()
                        ->whereKey($model->getKey())
                        ->lockForUpdate()
                        ->first([$column]);

                    // Una fila borrada mientras tanto tampoco es la versión
                    // que se editó: sin esto, `value()` daba null, el null
                    // «pasa», y el update corría sobre nada.
                    if ($locked === null || ! $this->ifMatchNames($ifMatch, $locked->getAttribute($column))) {
                        throw new PreconditionFailedHttpException;
                    }
                }

                $model->update($input);
                $model = $model->fresh();

                if ($service && method_exists($service, 'afterUpdate')) {
                    $service->afterUpdate($request, $model, $input, $id);
                }

                $this->getPluginManager()->fireAfterSave($model, $request, 'update');

                return $model;
            });
        } catch (PreconditionFailedHttpException) {
            return $this->preconditionFailed();
        }

        // Auto-invalidate cache if enabled
        if ($this->isCacheEnabled()) {
            CacheManager::flush($this->getCacheTags());
        }

        // Auto transform with resource
        $data = $this->autoTransform($model);

        // Plugin Hook: afterResponse
        $this->getPluginManager()->fireAfterResponse($data);

        return $this->withVersionHeader($this->sendResponse($data, 'Actualizado con éxito'), $model);
    }

    /**
     * DELETE /resource/{id} - Eliminar
     *
     * R-PKG-016 BUG-NEW-20 fix: ver show() — acepta string|int para UUIDs.
     *
     * LAR-01 IDOR fix (2026-07-03 audit): mirror the `show()` pattern —
     * build a query, fire `beforeQuery` plugins (so MkMultiTenantPlugin can
     * inject the tenant filter), THEN `findOrFail`. Without this, any
     * authenticated tenant could delete another tenant's row.
     */
    public function destroy(Request $request, string|int $id)
    {
        $service = $this->getService();

        $model = $this->findScopedOrFail($request, $id);

        // Policy del modelo — DESPUÉS del findOrFail (404 gana sobre 403) y
        // ANTES del hook de borrado.
        $this->authorizeWithMkPolicy('delete', $request, $model);

        // Plugin Hook: beforeDelete
        $this->getPluginManager()->fireBeforeDelete($model, $request);

        // Apply service hook beforeDelete
        if ($service && method_exists($service, 'beforeDelete')) {
            $canDelete = $service->beforeDelete($request, $model, $id);
            if ($canDelete === false) {
                return $this->sendError('No se puede eliminar este registro');
            }
        }

        // El borrado y sus hooks, en una transacción. Ver `store()`.
        //
        // ⚠️ Un `afterDelete` que tira es el caso más caro de los tres: la
        // fila ya no está y el efecto que tenía que acompañarla —limpiar un
        // archivo, avisar a otro sistema, ajustar un saldo— no ocurrió. No hay
        // forma de deshacerlo a mano porque el registro que decía qué borrar
        // es justamente el que se fue.
        //
        // 🔴 A row another table still references: the DB raises an FK
        // violation and the client used to get a 500. Now it is a 409 that
        // says what to do instead. The transaction already rolled back
        // everything that ran inside it (the model's `deleting` listeners
        // included), so nothing is left half-done. Any other error is
        // re-thrown unchanged.
        try {
            DB::transaction(function () use ($model, $service, $request, $id) {
                $model->delete();

                if ($service && method_exists($service, 'afterDelete')) {
                    $service->afterDelete($request, $model, $id);
                }

                $this->getPluginManager()->fireAfterDelete($model, $request);
            });
        } catch (QueryException $e) {
            if (! $this->isForeignKeyViolation($e)) {
                throw $e;
            }

            return $this->sendError('No se puede eliminar: tiene registros vinculados. Desactívelo en lugar de borrarlo.', [], 409);
        }

        // Auto-invalidate cache if enabled
        if ($this->isCacheEnabled()) {
            CacheManager::flush($this->getCacheTags());
        }

        return $this->sendResponse(true, 'Eliminado con éxito');
    }

    /**
     * PostgreSQL refused a value the column's type cannot hold: not a number, a
     * uuid or a boolean (22P02), out of range (22003), a wrong date (22007,
     * 22008) or a null character (22021). MySQL and SQLite compare anyway.
     */
    protected function isInvalidValue(QueryException $e): bool
    {
        return in_array((string) ($e->errorInfo[0] ?? $e->getCode()), ['22P02', '22003', '22007', '22008', '22021'], true);
    }

    /**
     * Did the query fail because another table still references the row?
     *
     * Only FK violations, never anything else sharing the SQLSTATE: on MySQL
     * `23000` is also a duplicate key (1062) and a NOT NULL (1048).
     *
     *  - PostgreSQL: SQLSTATE `23503`.
     *  - MySQL / MariaDB: `23000` with driver code `1451` (or `1217`, the
     *    variant that does not name the child table).
     *  - SQLite: `23000` with the message `FOREIGN KEY constraint failed` (the
     *    driver code is 19, shared by every constraint).
     */
    protected function isForeignKeyViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23503'
            || ($sqlState === '23000' && in_array($driverCode, [1451, 1217], true))
            || ($sqlState === '23000' && str_contains($e->getMessage(), 'FOREIGN KEY constraint failed'));
    }

    /**
     * Aplicar validación de DTO (type safety + enum validation)
     */
    protected function applyDTOValidation(array $input): array
    {
        $modelClass = $this->getModel();
        $dtoClass = $this->getDTOClass();
        $enumMap = $this->getEnumMap();

        try {
            return DTOFactory::makeFromArray($input, $modelClass, $dtoClass, $enumMap);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'payload' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Auto transformar con resource si está configurado.
     *
     * @deprecated since R-PKG-044 v2.0.0 — use `parent::autoTransform()`
     * (BaseController::autoTransform) which is the canonical SSoT.
     *
     * The canonical pattern (v2.0.0+) is per-model `public $apiResource`
     * declaration (see HALLAZGO-NEW-FASE15-07 + R-PKG-035/036):
     * - BaseController::autoTransform() uses `property_exists($data, 'apiResource')`
     *   + recursive array handling for nested Model values.
     * - Each model owns its own Resource (DRY, scaffolder-driven).
     *
     * This wrapper keeps BC for legacy consumers that still use the
     * `mkConfig['resource']` per-controller pattern. When `$this->getResource()`
     * is set, this legacy path is used. Otherwise we delegate to the
     * parent (BaseController::autoTransform) which checks per-model
     * `$apiResource`.
     *
     ** MIGRATION (RETO 2.0.0+):
     *   - Replace `protected array $mkConfig = ['resource' => FooResource::class]`
     *     on SmartController subclasses with `public $apiResource = FooResource::class`
     *     on the Eloquent model itself (the scaffolder already does this since R-PKG-035).
     *   - Drop any custom `autoTransform()` override in your controllers —
     *     BaseController::autoTransform handles Model / Collection / Paginator
     *     / array-with-nested-Model uniformly.
     */
    protected function autoTransform($data)
    {
        $resourceClass = $this->getResource();

        if ($resourceClass && class_exists($resourceClass)) {
            // Legacy BC path: per-controller `mkConfig['resource']`.
            // Single model
            if ($data instanceof Model) {
                return new $resourceClass($data);
            }

            // `afterList()` may answer arrays: they go out as they are, as in the canonical path.
            if ($data instanceof Collection && $data->contains(fn ($row) => is_array($row))) {
                return $this->mapRows($data, fn ($row) => is_array($row) ? $this->autoTransform($row) : new $resourceClass($row));
            }

            // Collection or Paginator wrappers
            if ($data instanceof Collection ||
                $data instanceof Paginator ||
                $data instanceof CursorPaginator) {
                return $resourceClass::collection($data);
            }
        }

        // Canonical path (R-PKG-044 v2.0.0): delegate to BaseController::autoTransform
        // which uses per-model `public $apiResource` + recursive array handling
        // (HALLAZGO-NEW-FASE15-07). This is the path RETO and all v2.0.0+ consumers
        // should rely on.
        return parent::autoTransform($data);
    }

    /**
     * R-PKG-046 F9-B08 — Resolver y validar FormRequest si está pineado en `$mkConfig`.
     *
     * Pre-fix, el scaffolder pineaba `'store_request' => StoreXRequest::class` en
     * `$mkConfig` pero `CRUDSmart::store()` hacía `$request->all()` directo sin
     * validar. La validación scaffoldeada era dead code — un POST sin email
     * producía `Integrity constraint violation: NOT NULL constraint failed`
     * (500 SQL) en vez de `ValidationException` (422 con errores estructurados).
     *
     * Post-fix, este helper:
     *   1. Lee `$mkConfig[$configKey]` (e.g. `store_request`, `update_request`).
     *   2. Si no está pineado o está vacío → retorna `$request` sin tocar (BC).
     *   3. Si está pineado:
     *      a. Construye la instancia con `app()->build()` (DI del constructor, SIN los
     *         callbacks `resolving`/`afterResolving`) y le copia la request con
     *         `createFrom()`.
     *      b. `setContainer(app())` + `setRedirector(app('redirect'))` para que
     *         `validateResolved()` route correctamente las failures.
     *      c. Si `$routeParamName !== null` (caso update) → setRouteResolver
     *         con una copia de la ruta real que además tiene `{$routeParamName} = $id`.
     *         Esto permite que `Rule::unique('admins', 'email')->ignore($this->route('admin'))`
     *         funcione aunque la ruta real se llame `{id}`.
     *      d. `validateResolved()` UNA vez: `prepareForValidation()` → `authorize()`
     *         (403 si da false) → `rules()` → `passedValidation()`. Si las reglas
     *         fallan, `ValidationException` se lanza → 422 canónico.
     *      e. Retorna el FormRequest validado. `validated()` queda filtrado por las
     *         reglas; `all()` NO (ver {@see inputParaEscritura()}).
     *
     * 🔴 HALLAZGO 93 — NO SE RESUELVE CON `app($formRequestClass)`.
     *
     * Laravel valida un FormRequest AL RESOLVERLO: `FormRequestServiceProvider`
     * registra `afterResolving(ValidatesWhenResolved::class, fn ($r) => $r->validateResolved())`.
     * Con `app()`, todo el pipeline corría DENTRO de la resolución, contra la ruta
     * REAL, antes de que existiera el pin; y como el FormRequest cachea su validator,
     * el segundo `validateResolved()` reusaba las reglas armadas SIN pin. El pin no
     * llegaba nunca a las reglas, y `prepareForValidation()`, `authorize()`, la
     * validación y `passedValidation()` corrían dos veces. Medido: con la ruta en
     * `{id}` y `resource_route_param` pineado, guardar sin cambiar un valor `unique`
     * daba 422. Lo fija `CrudSmartFormRequestValidaUnaVezTest`.
     *
     * Lo que se pierde de `app()`: un `resolving()`/`afterResolving()` que el
     * consumidor haya registrado para SU clase de FormRequest ya no corre acá.
     *
     * @param  string  $configKey  'store_request' o 'update_request'
     * @param  Request  $request  El request original
     * @param  string|null  $routeParamName  Nombre del route param (e.g. 'admin', 'member'). Null para store.
     * @param  string|null  $routeParamValue  Valor del route param (el $id). Null para store.
     * @return Request El FormRequest validado (mismo tipo que el original).
     *
     * @throws ValidationException Si las rules() fallan.
     */
    protected function resolveFormRequest(
        string $configKey,
        Request $request,
        ?string $routeParamName,
        ?string $routeParamValue,
    ): Request {
        $formRequest = $this->formRequestFor($configKey, $request);

        if ($formRequest === null) {
            return $request;
        }

        if ($routeParamName !== null && $routeParamValue !== null) {
            // R-PKG-046 F9-B08 — Route resolver para FormRequest de update.
            //
            // FormRequest usa `$this->route('admin')` para reglas como
            // `Rule::unique('admins', 'email')->ignore($this->route('admin'))`.
            // Se pinea una COPIA de la ruta real —conserva sus otros parámetros— con
            // `$routeParamName = $routeParamValue` encima. La copia no toca la ruta
            // del request original. Sin ruta real (fuera de HTTP), una vacía:
            // `setParameter()` exige `parameters` inicializado o tira «Route is not bound».
            $route = clone ($request->route() ?? new Route(['PUT', 'PATCH'], '{resource}', []));
            $route->parameters ??= [];
            $route->setParameter($routeParamName, $routeParamValue);

            $formRequest->setRouteResolver(fn () => $route);
        }

        // validateResolved() corre el pipeline completo UNA vez. Si las reglas
        // fallan, ValidationException se lanza → manejado por el framework → 422.
        $formRequest->validateResolved();

        // 🔴 `validated()` SÍ QUEDA FILTRADO. `all()` NO.
        //
        // Este comentario decía «el FormRequest tiene `validated()` + `all()` filtrados
        // — el controller sigue trabajando con `$request->all()`, ahora filtrado», y era
        // FALSO: `validateResolved()` verifica lo que llegó pero no lo recorta. Todo
        // campo `fillable` ausente de `rules()` viajaba igual hasta la escritura, así que
        // «no lo puse en las reglas» era una defensa imaginaria.
        //
        // Quién decide de dónde sale la entrada está en
        // {@see inputParaEscritura()}, detrás del flag `write_only_validated`.
        return $formRequest;
    }

    /**
     * El FormRequest de `$mkConfig[$configKey]` con los datos de `$request`, SIN validar;
     * `null` si no hay uno configurado.
     */
    private function formRequestFor(string $configKey, Request $request): ?FormRequest
    {
        $formRequestClass = $this->mkConfig[$configKey] ?? null;

        if (! is_string($formRequestClass) || ! class_exists($formRequestClass)) {
            return null;
        }

        // `build()` y no `app()`: `app()` dispara el `afterResolving` de Laravel, que
        // valida ANTES del pin (hallazgo 93, en el docblock). `build()` conserva la
        // inyección del constructor y no dispara ningún callback.
        /** @var FormRequest $formRequest */
        $formRequest = $formRequestClass::createFrom($request, app()->build($formRequestClass));

        $formRequest->setContainer(app());
        $formRequest->setRedirector(app('redirect'));

        return $formRequest;
    }

    /**
     * R-PKG-046 F9-B08 — Helper: nombre del route param para el resource.
     *
     * Convention: el scaffolder pine el route como `/api/{scope}/{resources}/{resource}`
     * (e.g. `/api/admin/admins/{admin}`). El nombre del param es el singular del
     * resource name (e.g. `admin` para `Admin` scope, `member` para `Member` scope).
     *
     * Se declara a mano en `$mkConfig['resource_route_param']`: el scaffolder NO lo
     * emite (sus UpdateRequest leen el nombre de la ruta real). Sin la clave devuelve
     * `null`, no se pinea nada y el FormRequest ve la ruta real tal cual.
     *
     * Si el consumer pineó `update_request` con reglas que usan
     * `$this->route('admin')`, DEBE pinear `resource_route_param` también.
     */
    protected function getResourceRouteParam(): ?string
    {
        return $this->mkConfig['resource_route_param'] ?? null;
    }
}
