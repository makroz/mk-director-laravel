<?php

declare(strict_types=1);

namespace Mk\Director\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Interface for Module Services with Hooks
 *
 * Todo service de módulo puede implementar esta interfaz.
 * Los métodos son opcionales - si no existen, el controller usa默认值.
 */
interface MkModuleServiceInterface
{
    /**
     * Hook before create - modificar input antes de crear
     */
    public function beforeCreate(Request $request, array $input): array;

    /**
     * Hook after create - lógica después de crear
     */
    public function afterCreate(Request $request, Model $model, array $input): mixed;

    /**
     * Hook before update - modificar input antes de actualizar.
     *
     * R-PKG-034 BUG-NEW-33: `$id` ahora acepta `string|int` para
     * compatibilidad con modelos que usan `HasUuids` (UUIDs v7 tipo
     * `01HXYZ...`). Razón histórica: la firma pineaba `int $id` desde v1.0,
     * pero `CRUDSmart::show()` y `CRUDSmart::update()` (R-PKG-016 BUG-NEW-20)
     * ya aceptaban `string|int $id` desde v1.6.x. Cualquier consumer MME
     * que implementaba esta interface con UUIDs pineaba TypeError en runtime
     * al primer `update()` con ID string. Esta firma alinea la interface
     * con el call-site real. BC-safe: una impl con `int $id` no rompe
     * (PHP permite narrowing en la implementación).
     */
    public function beforeUpdate(Request $request, string|int $id, array $input): array;

    /**
     * Hook after update - lógica después de actualizar.
     *
     * R-PKG-034 BUG-NEW-33: ver `beforeUpdate()` — `$id` ahora es `string|int`.
     */
    public function afterUpdate(Request $request, Model $model, array $input, string|int $id): mixed;

    /**
     * Hook before delete - retornar false para bloquear.
     *
     * R-PKG-034 BUG-NEW-33: ver `beforeUpdate()` — `$id` ahora es `string|int`.
     */
    public function beforeDelete(Request $request, Model $model, string|int $id): bool;

    /**
     * Hook after delete - lógica después de eliminar.
     *
     * R-PKG-034 BUG-NEW-33: ver `beforeUpdate()` — `$id` ahora es `string|int`.
     */
    public function afterDelete(Request $request, Model $model, string|int $id): mixed;

    /**
     * Hook before list — recibe una instancia NUEVA del modelo y devuelve una
     * instancia del modelo (hallazgo 64: se llamaba «modificar query» y no lo
     * es). Sirve para cambiar la conexión o la tabla del listado.
     *
     * 🔴 PARA FILTRAR EL LISTADO, `beforeSearch()`: ése recibe el builder. Si
     * este gancho devuelve un Builder, `CRUDSmart::index()` tira un
     * `LogicException` que lo dice.
     */
    public function beforeList(Request $request, $query);

    /**
     * Hook after list — transformar/reemplazar las filas de `data`.
     *
     * Recibe los items paginados y retorna las filas (posiblemente
     * transformadas) que REEMPLAZAN a `data` en el response. Corre ANTES
     * de setExtraData(). Si no se sobreescribe, retorna el mismo $data
     * sin tocar (passthrough).
     *
     * Una fila puede ser un modelo o un array. El modelo sale por su
     * Resource; el array sale como está, sin Resource. Los huecos que deja
     * un `filter()` se renumeran, salvo si la primera fila es un modelo sin
     * Resource: ahí devolvé una lista (`array_values()`).
     *
     * `$total`: todas las filas del listado. Un listado por cursor no las
     * cuenta: son las de la página.
     */
    public function afterList(Request $request, $data, int $total);

    /**
     * Hook after list — construir el bloque de metadata `__extraData`.
     *
     * Se llama DESPUÉS de afterList(), recibe las filas (posiblemente
     * transformadas). Retorna un array que se mergea en `__extraData`
     * (hermano de `data`). Si no se sobreescribe, retorna [] — la metadata
     * de paginación la sigue emitiendo BaseController automáticamente.
     */
    public function setExtraData(Request $request, $data): array;

    /**
     * Hook before search - agregar condiciones de búsqueda
     */
    public function beforeSearch(Request $request, $query);

    /**
     * Hook for detail view (show)
     */
    public function beforeShow(Request $request, Model $model): Model;
}
