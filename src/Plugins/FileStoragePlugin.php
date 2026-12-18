<?php

declare(strict_types=1);

namespace Mk\Director\Plugins;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mk\Director\Contracts\MkPluginInterface;
use Mk\Director\Managers\PluginManager;
use Mk\Director\Storage\MkStorage;

/**
 * FileStoragePlugin — auto file uploads.
 *
 * **Hook**: `beforeSave` — corre ANTES del `Model::create` / `Model::update`.
 * El path se escribe en `$data[$columnName]` que Eloquent luego persiste en la
 * columna del modelo. NO se ejecuta después del insert (no es `afterCreate`).
 *
 * Si necesitás organizar archivos por ID de modelo (e.g.
 * `uploads/{id}/file.jpg`), ese patrón NO está soportado por este plugin —
 * YAGNI hasta que un consumer lo pida (FEEDBACK8 F8-B02 backlog deferred).
 *
 * **Config (R-PKG-045 D1)** — Mapeo explícito `request field → column`:
 *
 *   'plugins_config' => [
 *       'file_storage' => [
 *           'fields' => [
 *               // BC-safe (array plano): identity map
 *               'photo',  // request 'photo' → column 'photo'
 *               // NEW (asociativo): mapeo rename
 *               'avatar' => 'avatar_path',  // request 'avatar' → column 'avatar_path'
 *           ],
 *           // 'disk' => 'r2_avatars',  // opcional: sin él, el disk del rol público
 *           'path' => 'uploads/files',
 *           'auto_url' => true,
 *       ],
 *   ],
 *
 * **Auto-register (R-PKG-045 D2)**: el plugin se carga por default vía
 * `MkServiceProvider::registerPlugins()`. Opt-out vía config flag
 * `'features.file_storage_plugin' => false`.
 */
class FileStoragePlugin implements MkPluginInterface
{
    protected PluginManager $manager;

    /**
     * Archivos reemplazados en `beforeSave()` que se borran en `afterSave()`.
     *
     * @var array<int, array{0: string, 1: string}> pares `[disk, path]`
     */
    protected array $pendingDeletions = [];

    public function __construct(PluginManager $manager)
    {
        $this->manager = $manager;
    }

    public function boot(): void
    {
        // Preparation if needed
    }

    public function getRequirements(): array
    {
        $config = $this->manager->getConfigValue('plugins_config.file_storage', []);

        return [
            'required_config' => ['plugins_config.file_storage.fields'],
            'fields_added' => $config['fields'] ?? [],
        ];
    }

    public function beforeQuery(Builder $query, Request $request): void
    {
        // No query modifications needed
    }

    /**
     * Hook `beforeSave` — corre ANTES de `Model::create` / `Model::update`.
     * El path se escribe en `$data[$columnName]` para que Eloquent lo
     * persista al insertar/actualizar.
     *
     * **R-PKG-045 D1 — Mapeo explícito `request field → column`**:
     *   - Array plano (BC): `'fields' => ['photo']` se auto-normaliza como
     *     `['photo' => 'photo']` (identity map). Request field === column
     *     name, comportamiento legacy v1.x preservado.
     *   - Array asociativo (NEW): `'fields' => ['photo' => 'photo_path']`
     *     pinea el rename. Útil cuando el scaffolder genera columnas con
     *     sufijo `_path` (FEEDBACK A6 RETO: `--profile-fields=photo_path`).
     *   - Mixto: `'fields' => ['photo', 'avatar' => 'avatar_path']` es válido.
     */
    public function beforeSave(Request $request, array &$data, string $mode): void
    {
        $config = $this->manager->getConfigValue('plugins_config.file_storage', []);

        $fields = $config['fields'] ?? [];
        $disk = $config['disk'] ?? app(MkStorage::class)->diskName('public');
        $path = $config['path'] ?? 'uploads/files';

        // Every field is checked before any file is stored: a refused second file
        // must not leave the first one orphaned, nor its old path queued for deletion.
        foreach ($fields as $requestField => $columnName) {
            // BC: array plano ['photo'] se auto-normaliza a ['photo' => 'photo']
            // (identity map). PHP foreach sobre array plano da keys integer
            // (0, 1, 2...) — is_int los detecta, y en ese caso el request
            // field ES el column name.
            if (is_int($requestField)) {
                $requestField = $columnName;
            }

            // Not `hasFile()`: it answers false for a file PHP refused (over
            // `upload_max_filesize`, cut half way), whose path is empty, and that
            // empty path ended up written over the stored one.
            $file = $request->file($requestField);

            $this->assertUploaded($file, $requestField);

            // In a bulk store the request has the file under its item (`0[photo]`),
            // and what reaches this hook is the item. The first one with a file checks
            // the whole batch: the error names its item (`1.photo`) and no file of the
            // items before it was stored.
            if (! $file && $this->carriesFile($data[$requestField] ?? null)) {
                foreach ($request->allFiles() as $index => $item) {
                    if (is_int($index) && is_array($item)) {
                        $this->assertUploaded($item[$requestField] ?? null, "{$index}.{$requestField}");
                    }
                }

                // The file may not be one of those: a controller can reshape the payload.
                $this->assertUploaded($data[$requestField], $requestField);
            }
        }

        foreach ($fields as $requestField => $columnName) {
            $requestField = is_int($requestField) ? $columnName : $requestField;
            $file = $request->file($requestField);

            $fromBatch = ! $file && $this->carriesFile($data[$requestField] ?? null);
            $file = $fromBatch ? $data[$requestField] : $file;

            if ($file) {
                // Store file
                $storedPath = $file->store($path, $disk);

                // A batch is all or nothing: if a later item fails, the rows are
                // rolled back and their files go with them.
                if ($fromBatch) {
                    DB::afterRollBack(fn () => Storage::disk($disk)->delete($storedPath));
                }

                // D1: escribir al column name (post-rename), no al request field name.
                $data[$columnName] = $storedPath;

                // F11-P03: `store()` genera un nombre aleatorio en cada upload,
                // así que un update deja el archivo anterior huérfano en disco.
                // Lo encolamos y recién lo borramos en `afterSave()`, cuando el
                // update ya está persistido: si la mutación falla, el archivo
                // viejo sigue siendo el vigente y borrarlo acá dejaría al
                // registro apuntando a la nada.
                if ($mode === 'update') {
                    $previousPath = $this->resolvePreviousPath($columnName);

                    if ($previousPath !== null && $previousPath !== $storedPath) {
                        $this->pendingDeletions[] = [$disk, $previousPath];
                    }
                }
            } elseif ($mode === 'update' && ($config['auto_url'] ?? true) && $this->isAutoUrlEcho($data[$columnName] ?? null, $columnName, $disk)) {
                // `auto_url` responde la URL en esta misma columna. Un front
                // que reenvía el registro entero la devuelve como texto, y
                // guardarla pisaría la ruta (en un disk privado, con una URL
                // firmada que vence). Sin la key, el update deja la columna
                // como está.
                unset($data[$columnName]);
            }
        }
    }

    /**
     * Refuses anything that is not one file uploaded by PHP.
     *
     * A crafted request can make a file point at any file of the server
     * (CVE-2026-149603), and the request may lack the `file` rule that would have
     * stopped it: never store it unchecked.
     */
    protected function assertUploaded(mixed $file, string $errorKey): void
    {
        if ($file && (! $file instanceof UploadedFile || ! $file->isValid())) {
            throw ValidationException::withMessages([
                $errorKey => 'El archivo no se subió correctamente.',
            ]);
        }
    }

    /** Whether a value of the payload is a file, or a list with one inside. */
    protected function carriesFile(mixed $value): bool
    {
        return Arr::first(Arr::flatten([$value]), fn ($leaf) => $leaf instanceof UploadedFile) !== null;
    }

    /**
     * Path previo del campo, leído del modelo en contexto.
     *
     * Devuelve `null` si el caller no pineó el modelo (BC: callers viejos que
     * no llaman `setContextModel()` simplemente no borran nada) o si el campo
     * venía vacío.
     */
    protected function resolvePreviousPath(string $columnName): ?string
    {
        $model = $this->manager->getContextModel();

        if ($model === null) {
            return null;
        }

        $previous = data_get($model, $columnName);

        return is_string($previous) && $previous !== '' ? $previous : null;
    }

    /**
     * ¿`$value` es la URL que `auto_url` respondió para lo guardado, devuelta
     * como texto?
     *
     * Se compara contra la URL que el plugin arma hoy para la ruta guardada,
     * sin la query: en un disk privado la firma cambia en cada respuesta. Así
     * sólo se frena el eco. Cualquier otro texto (otra URL, una ruta) es lo que
     * el cliente quiso escribir y se respeta.
     */
    protected function isAutoUrlEcho(mixed $value, string $columnName, string $disk): bool
    {
        $stored = $this->resolvePreviousPath($columnName);

        if (! is_string($value) || $value === '' || $stored === null || $value === $stored) {
            return false;
        }

        $sinQuery = fn (?string $url): string => explode('?', (string) $url, 2)[0];

        return $sinQuery($value) === $sinQuery(app(MkStorage::class)->url($disk, $stored));
    }

    /**
     * Borra los archivos reemplazados, ya con el update confirmado.
     *
     * Best-effort: si el archivo ya no está (borrado a mano, disco rotado,
     * dos updates concurrentes), `delete()` devuelve false y seguimos. Un
     * archivo huérfano es basura; una excepción acá tiraría abajo un update
     * que en los hechos salió bien.
     */
    public function afterSave($model, Request $request, string $mode): void
    {
        foreach ($this->pendingDeletions as [$disk, $path]) {
            try {
                Storage::disk($disk)->delete($path);
            } catch (\Throwable) {
                // no-op — ver docblock
            }
        }

        $this->pendingDeletions = [];
    }

    public function beforeDelete($model, Request $request): void
    {
        // Handle file deletion if needed
    }

    public function afterDelete($model, Request $request): void
    {
        // Handle file cleanup after deletion
    }

    public function afterResponse(&$responseData): void
    {
        // Convert internal paths to full URLs if config says so
        $config = $this->manager->getConfigValue('plugins_config.file_storage', []);

        if (! ($config['auto_url'] ?? true)) {
            return;
        }

        $fields = $config['fields'] ?? [];
        $disk = $config['disk'] ?? app(MkStorage::class)->diskName('public');

        // Recursive URL conversion helper
        $this->convertPathsToUrls($responseData, $fields, $disk);
    }

    /**
     * Convierte a URL las columnas de archivo de `$data`, sea cual sea su forma.
     *
     * `CRUDSmart` no entrega un array: entrega el paginador crudo (index), un
     * Resource (show, store, update), una colección de Resources (alta masiva)
     * o el modelo pelado cuando el módulo no tiene Resource. `foreach` sobre un
     * modelo Eloquent no llega a sus atributos, así que con sólo el recorrido
     * de arrays la conversión no hacía nada y la respuesta salía con la ruta
     * cruda, sin error.
     *
     * 🔴 Nunca se escribe sobre el modelo original: se responde con una COPIA.
     * El controller lo sigue usando después del hook (header de versión) y el
     * listado puede venir del cache; un modelo con la URL en la columna es un
     * `save()` de distancia de persistirla. Los accessors del proyecto que
     * arman su `*_url` desde la columna siguen andando porque
     * `MkStorage::url()` devuelve tal cual lo que ya es una URL.
     */
    protected function convertPathsToUrls(&$data, array $fields, string $disk): void
    {
        if ($data instanceof Model) {
            $urls = [];

            foreach ($fields as $column) {
                $path = $data->getAttributes()[$column] ?? null;

                if (is_string($path) && $path !== '') {
                    $urls[$column] = app(MkStorage::class)->url($disk, $path);
                }
            }

            if ($urls !== []) {
                $copy = clone $data;
                // `array_replace` y no `+`: la columna queda en su lugar del JSON.
                $copy->setRawAttributes(array_replace($data->getAttributes(), $urls));
                $data = $copy;
            }

            return;
        }

        // Antes que `JsonResource`: una colección de Resources también lo es.
        if ($data instanceof ResourceCollection) {
            foreach ($data->collection as $resource) {
                $this->convertPathsToUrls($resource, $fields, $disk);
            }

            return;
        }

        if ($data instanceof JsonResource) {
            $this->convertPathsToUrls($data->resource, $fields, $disk);

            return;
        }

        if ($data instanceof AbstractPaginator || $data instanceof AbstractCursorPaginator) {
            $rows = $data->getCollection();
            $this->convertPathsToUrls($rows, $fields, $disk);
            $data = (clone $data)->setCollection($rows);

            return;
        }

        if ($data instanceof Collection) {
            $data = $data->map(function ($row) use ($fields, $disk) {
                $this->convertPathsToUrls($row, $fields, $disk);

                return $row;
            });

            return;
        }

        if (is_array($data) || is_object($data)) {
            foreach ($data as $key => &$value) {
                if (in_array($key, $fields) && is_string($value) && ! empty($value)) {
                    // Público: el link plano; privado: firmado (ver MkStorage).
                    $value = app(MkStorage::class)->url($disk, $value);
                } elseif (is_array($value) || is_object($value)) {
                    $this->convertPathsToUrls($value, $fields, $disk);
                }
            }
        }
    }
}
