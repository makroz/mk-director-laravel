<?php

declare(strict_types=1);

namespace Mk\Director\Export;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Mk\Director\Export\Contracts\CustomReportInterface;
use Mk\Director\Models\MkReport;
use Mk\Director\Tenancy\TenantContext;

/**
 * El único punto de entrada de todos los exports.
 *
 * Decide por dónde va el pedido:
 *   1. ¿Hay un `CustomReport` con esa clave? → `CustomReportDispatcher`.
 *   2. ¿Hay un `ExportConfig` con ese módulo? → `InlineExportDispatcher`.
 *   3. Ninguno → 400 con la lista de lo que sí existe.
 *
 * 🔴 **SIEMPRE async.** No hay modo síncrono, y no es una preferencia. Un
 * export sync se muere de dos maneras distintas y las dos son invisibles hasta
 * que el listado crece: el request se pasa de `max_execution_time`, o se queda
 * sin memoria armando el archivo. Medido sobre un listado de accesos real
 * —198.004 filas, ~422 MB de JSON— el request ni llegaba a responder.
 * Encolar hace que apretar "Exportar" cueste lo mismo con 20 filas que con
 * 200.000.
 */
final class AsyncExportManager
{
    /**
     * La marca que el job pone en el request al re-ejecutar el controller.
     *
     * 🔴 Es el corte de re-entrada, y sin él el motor se dispara a sí mismo en
     * cadena: el job re-ejecuta el controller, el controller vuelve a caer
     * acá, se crea OTRO reporte que encola OTRO job, que al correr crea otro.
     * Medido corriendo un job a mano: los reportes de un módulo pasaron de 6 a
     * 7 con UNA sola corrida, y en la base local había **1648 reportes
     * huérfanos** de un módulo y 55 de otro — casi todos hijos que nadie pidió.
     *
     * ⚠️ El usuario nunca lo nota: su descarga sale bien, porque sale del
     * PRIMER reporte. Sólo se ve mirando la tabla.
     */
    public const MARCA_DE_REENTRADA = '__snapshot_to_report';

    /**
     * ¿Este request es el job re-ejecutando el controller?
     *
     * 🔴 La marca vive en `$request->attributes`, que un cliente no puede
     * escribir. Antes se leía con `$request->input()`: cualquiera con permiso
     * de listar mandaba `?__snapshot_to_report=1` y `index()` le devolvía el
     * filtro ENTERO, sin `max_per_page`.
     */
    public static function esReentrada(Request $request): bool
    {
        return ! empty($request->attributes->get(self::MARCA_DE_REENTRADA));
    }

    /** Lo que hace el job antes de re-ejecutar el controller. */
    public static function marcarReentrada(Request $request, int|string $reportId): void
    {
        $request->attributes->set(self::MARCA_DE_REENTRADA, $reportId);
    }

    public function __construct(
        private readonly ExportConfigRegistry $configRegistry,
        private readonly CustomReportRegistry $customRegistry,
        private readonly InlineExportDispatcher $inlineDispatcher,
        private readonly CustomReportDispatcher $customDispatcher,
        private readonly TenantContext $tenantContext,
        private readonly FilasDelExport $buzon,
    ) {}

    /**
     * @param  iterable  $data  Las filas ya procesadas, cuando el job está
     *                          re-ejecutando el controller. En el pedido del
     *                          usuario van vacías: el request no arma la lista.
     * @return JsonResponse 202 con el uuid, o 400 / 401 si algo falta.
     */
    public function export(
        Request $request,
        iterable $data,
        string $type,
        ?string $controllerClass = null,
    ): JsonResponse {
        // Re-entrada desde el job: acá NO se pide un export nuevo. Ver la
        // constante de arriba.
        if (self::esReentrada($request)) {
            return $this->entregarleLasFilasAlJob($data, $type);
        }

        $user = $request->user();

        if (! $user) {
            return new JsonResponse(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $tenantId = $this->tenantContext->current();

        if ($tenantId === null && config('mk_director.tenant.enabled', false)) {
            return new JsonResponse([
                'success' => false,
                'message' => 'No hay tenant en contexto para este export.',
            ], 400);
        }

        $params = $this->paramsDelPedido($request);
        $format = $request->input('_export', 'pdf');

        // `?_export[]=x` llega como lista: convertirla a texto era un 500.
        if (! is_string($format)) {
            throw ValidationException::withMessages(['_export' => ['El formato del reporte no es válido.']]);
        }

        // El custom se pregunta PRIMERO: su clave es más específica que el
        // módulo, y un custom puede compartir nombre con el listado del que
        // cuelga.
        if ($this->customRegistry->has($type)) {
            if (! $this->puedePedirElCustom($user, $type)) {
                return new JsonResponse([
                    'success' => false,
                    'message' => 'No tiene permiso para este reporte.',
                ], 403);
            }

            return $this->customDispatcher->dispatch(
                userId: $user->getKey(),
                tenantId: $tenantId,
                type: $type,
                format: (string) $format,
                params: $params,
                userType: MkReport::tipoDe($user),
            );
        }

        if ($this->configRegistry->has($type)) {
            return $this->inlineDispatcher->dispatch(
                userId: $user->getKey(),
                tenantId: $tenantId,
                type: $type,
                format: (string) $format,
                params: $params,
                controllerClass: $controllerClass,
                userType: MkReport::tipoDe($user),
            );
        }

        return new JsonResponse([
            'success' => false,
            'message' => "No hay ExportConfig ni CustomReport registrado para '{$type}'.",
            'available_export_configs' => $this->configRegistry->availableModules(),
            'available_custom_reports' => $this->customRegistry->availableModules(),
        ], 400);
    }

    public function isMigrated(string $type): bool
    {
        return $this->configRegistry->has($type) || $this->customRegistry->has($type);
    }

    /**
     * Ver {@see CustomReportInterface::ability()}.
     */
    private function puedePedirElCustom(mixed $user, string $type): bool
    {
        $ability = $this->customRegistry->get($type)?->ability();

        if ($ability === null) {
            return true;
        }

        return method_exists($user, 'canMk') && $user->canMk($ability);
    }

    /**
     * Guarda las filas recién calculadas en el buzón del job.
     *
     * Es el otro lado del corte de re-entrada: el job re-ejecutó el controller
     * y lo que salió de ahí es la lista de ESE reporte, no de uno nuevo.
     */
    private function entregarleLasFilasAlJob(iterable $data, string $type): JsonResponse
    {
        $this->precargarLasRelacionesDeLasColumnas($data, $type);

        $this->buzon->dejar($data);

        // ⚠️ El job no mira esta respuesta —llama al controller sólo para que
        // deje las filas—, pero devolver algo es parte del contrato de
        // `index()`.
        return new JsonResponse(['success' => true, 'filas_entregadas' => true], 200);
    }

    /**
     * Carga EN LOTE las relaciones que piden las columnas con punto del
     * `ExportConfig` (`category.name` → `category`).
     *
     * 🔴 Sin esto el motor las traía de a UNA por fila: `RowValue` lee
     * `$fila->category` y Eloquent hace una query cada vez que la relación no
     * vino en el `with` del controller: una query más por fila y por relación
     * (medido: 4 queries con 3 filas, 11 con 10; ahora 2 y 2). Con 2+ modelos y `preventLazyLoading` prendido es
     * una `LazyLoadingViolationException` (medido en `ListadoSinNMasUnoTest`).
     *
     * ⚠️ Va ACÁ, adentro del `index()` que re-ejecuta el job, y no en el
     * render: acá todavía corre con el usuario y el tenant del reporte, así
     * que los scopes de la relación ven lo mismo que vería la pantalla.
     *
     * ⚠️ Sólo columnas con punto: lo que lee un `renderer()` propio no se
     * puede deducir. Ese módulo pone la relación en su `with`.
     */
    private function precargarLasRelacionesDeLasColumnas(iterable $data, string $type): void
    {
        $filas = is_array($data) && isset($data['data']) && is_iterable($data['data']) ? $data['data'] : $data;

        // Un generator se consumiría al recorrerlo: sólo listas ya armadas.
        if (! is_array($filas) && ! $filas instanceof Collection) {
            return;
        }

        $modelo = collect($filas)->first();
        $config = $this->configRegistry->get($type);

        if (! $modelo instanceof Model || $config === null) {
            return;
        }

        $relaciones = [];
        foreach ($config->columns() as $columna) {
            if ($ruta = self::rutaDeRelaciones($modelo, $columna->key)) {
                $relaciones[$ruta] = $ruta;
            }
        }

        if ($relaciones !== []) {
            (new EloquentCollection(collect($filas)->whereInstanceOf($modelo::class)->all()))
                ->loadMissing(array_values($relaciones));
        }
    }

    /**
     * El tramo de relaciones de una clave con punto: `category.parent.name`
     * → `category.parent`. Corta en el primer tramo que NO es relación
     * (`meta.color` sobre un atributo → `''`), así un atributo con punto no
     * termina en un `loadMissing` de una relación que no existe.
     */
    private static function rutaDeRelaciones(Model $modelo, string $clave): string
    {
        $ruta = [];

        foreach (array_slice(explode('.', $clave), 0, -1) as $tramo) {
            $relacion = $modelo->isRelation($tramo) ? $modelo->{$tramo}() : null;

            if (! $relacion instanceof Relation) {
                break;
            }

            $ruta[] = $tramo;
            $modelo = $relacion->getRelated();
        }

        return implode('.', $ruta);
    }

    /**
     * Los filtros del pedido, que es lo ÚNICO que se guarda en el reporte.
     *
     * De acá sale todo lo que el job necesita para reconstruir la misma lista.
     * La data no: la recalcula el controller adentro del job.
     *
     * ⚠️ Los dos flags del transporte NO van al reporte. `_export` es lo que
     * pidió el usuario en ESTE request, y la marca de re-entrada es la señal
     * que corta la cadena: guardarlas haría que el job se re-dispachara a sí
     * mismo al reconstruir el request.
     */
    private function paramsDelPedido(Request $request): array
    {
        $params = $request->all();

        unset($params['_export'], $params[self::MARCA_DE_REENTRADA]);

        return $params;
    }
}
