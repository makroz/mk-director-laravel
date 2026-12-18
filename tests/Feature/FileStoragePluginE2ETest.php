<?php

declare(strict_types=1);

namespace Mk\Director\Tests\Feature;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Mk\Director\Managers\PluginManager;
use Mk\Director\Plugins\FileStoragePlugin;
use Mk\Director\Storage\MkStorage;
use Mk\Director\Tests\MkLaravelTestCase;
use Mockery;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * R-PKG-045 F4 — FileStoragePlugin e2e tests (HALLAZGO-NEW-03).
 *
 * Per HALLAZGO-NEW-03, source-parsing pinea INTENCIÓN pero NO EFECTIVIDAD.
 * Estos tests son runtime con Storage facade + UploadedFile::fake() + temp dir
 * local adapter para validar el flujo completo del plugin end-to-end:
 *   - file upload (multipart) → store → $data populated
 *   - afterResponse → path convertido a URL
 *
 * PluginManager + FileStoragePlugin son REALES (no mocks). Solo Request +
 * UploadedFile usan helpers de Laravel test (`UploadedFile::fake()`).
 *
 * Limitación del minimal container: `Storage::fake()` requiere `storagePath()`
 * en el container (no disponible en library package test infra). Workaround:
 * configurar `filesystems.disks.public` con un temp dir + bindear
 * FilesystemManager directamente.
 */
uses(MkLaravelTestCase::class);

/**
 * Setup per-test: temp dir + filesystem config + cleanup after.
 */
beforeEach(function () {
    $tempDir = sys_get_temp_dir().'/mk-director-test-'.uniqid('', true);
    mkdir($tempDir, 0777, true);
    $this->tempDir = $tempDir;

    config([
        'filesystems.default' => 'public',
        'filesystems.disks.public' => [
            'driver' => 'local',
            'root' => $tempDir,
            'url' => 'http://localhost/storage',
            'visibility' => 'public',
            'throw' => false,
        ],
    ]);

    if (! app()->bound('filesystems')) {
        app()->singleton('filesystems', function ($app) {
            return new FilesystemManager($app);
        });
        // UploadedFile::store() typehints Illuminate\Contracts\Filesystem\Factory.
        // FilesystemManager implements it — alias el contract al binding.
        app()->alias('filesystems', Factory::class);
        // UploadedFile::getDisk() hace `app('filesystem')` (singular). Laravel's
        // Application lo bindea automáticamente; minimal container no.
        app()->alias('filesystems', 'filesystem');
    }
});

afterEach(function () {
    if (isset($this->tempDir) && is_dir($this->tempDir)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $fileinfo) {
            $action = $fileinfo->isDir() ? 'rmdir' : 'unlink';
            $action($fileinfo->getRealPath());
        }
        rmdir($this->tempDir);
    }
});

/**
 * Helper: build a FileStoragePlugin with the given plugin config, usando un
 * PluginManager mockeado (matches F1 test pattern).
 */
function buildFileStoragePluginForE2E(array $config): FileStoragePlugin
{
    $manager = Mockery::mock(PluginManager::class);
    $manager->shouldReceive('getConfigValue')
        ->with('plugins_config.file_storage', [])
        ->andReturn($config);

    return new FileStoragePlugin($manager);
}

test('e2e: beforeSave con UploadedFile::fake() y Storage local escribe path en $data (D1 BC flat)', function () {
    $plugin = buildFileStoragePluginForE2E([
        'fields' => ['photo'],  // BC: array plano
        'disk' => 'public',
        'path' => 'uploads/files',
        'auto_url' => true,
    ]);

    $request = Request::create('/api/test', 'POST');
    $uploadedFile = UploadedFile::fake()->image('photo.jpg', 100, 100);
    $request->files->set('photo', $uploadedFile);

    $data = [];
    $plugin->beforeSave($request, $data, 'create');

    // Verify file was stored on the local disk.
    expect($data)->toHaveKey('photo');
    expect($data['photo'])->toStartWith('uploads/files/');
    Storage::disk('public')->assertExists($data['photo']);
});

test('e2e: beforeSave con D1 mapeo explícito foto → photo_path (D1 NEW rename)', function () {
    $plugin = buildFileStoragePluginForE2E([
        'fields' => ['photo' => 'photo_path'],  // D1 NEW: explicit rename
        'disk' => 'public',
        'path' => 'admins',
        'auto_url' => true,
    ]);

    $request = Request::create('/api/admins', 'POST');
    $uploadedFile = UploadedFile::fake()->image('avatar.jpg', 200, 200);
    $request->files->set('photo', $uploadedFile);

    $data = [];
    $plugin->beforeSave($request, $data, 'create');

    // Verify file was stored.
    expect($data)->toHaveKey('photo_path');
    expect($data)->not->toHaveKey('photo');
    expect($data['photo_path'])->toStartWith('admins/');
    Storage::disk('public')->assertExists($data['photo_path']);
});

test('e2e: afterResponse con auto_url=true convierte path a URL completa', function () {
    $plugin = buildFileStoragePluginForE2E([
        'fields' => ['photo' => 'photo_path'],
        'disk' => 'public',
        'path' => 'admins',
        'auto_url' => true,
    ]);

    $response = [
        'data' => [
            'id' => 1,
            'name' => 'Mario',
            'photo_path' => 'admins/fake-hash.jpg',
        ],
    ];
    $plugin->afterResponse($response);

    // The photo_path debe ser una URL completa (empieza con http).
    expect($response['data']['photo_path'])->toStartWith('http');
    // Otros campos no se tocan.
    expect($response['data']['name'])->toBe('Mario');
    expect($response['data']['id'])->toBe(1);
});

test('e2e: afterResponse con auto_url=false deja paths como strings', function () {
    $plugin = buildFileStoragePluginForE2E([
        'fields' => ['photo' => 'photo_path'],
        'disk' => 'public',
        'path' => 'admins',
        'auto_url' => false,
    ]);

    $response = [
        'data' => [
            'photo_path' => 'admins/fake-hash.jpg',
        ],
    ];
    $plugin->afterResponse($response);

    // auto_url=false → no conversion.
    expect($response['data']['photo_path'])->toBe('admins/fake-hash.jpg');
});

test('e2e: afterResponse con mapeo BC plano convierte paths a URLs', function () {
    // D1 BC: array plano ['photo'] → identity map. Response key 'photo' → URL.
    $plugin = buildFileStoragePluginForE2E([
        'fields' => ['photo'],
        'disk' => 'public',
        'path' => 'uploads/files',
        'auto_url' => true,
    ]);

    $response = [
        'data' => [
            'photo' => 'uploads/files/fake-hash.jpg',
        ],
    ];
    $plugin->afterResponse($response);

    expect($response['data']['photo'])->toStartWith('http');
});

test('e2e: flow completo beforeSave → afterResponse encadena file store + URL conversion', function () {
    // HALLAZGO-NEW-03 honored: este test ejercita el flujo COMPLETO end-to-end
    // (no source-parsing) — la integración antesSave + afterResponse.
    $plugin = buildFileStoragePluginForE2E([
        'fields' => ['photo' => 'photo_path'],
        'disk' => 'public',
        'path' => 'admins',
        'auto_url' => true,
    ]);

    // 1. beforeSave: file upload → store → $data populated.
    $request = Request::create('/api/admins', 'POST');
    $uploadedFile = UploadedFile::fake()->image('avatar.jpg', 300, 300);
    $request->files->set('photo', $uploadedFile);

    $data = [];
    $plugin->beforeSave($request, $data, 'create');

    expect($data)->toHaveKey('photo_path');
    $storedPath = $data['photo_path'];

    // 2. Simulate response with the stored path.
    $response = ['data' => $data];
    $plugin->afterResponse($response);

    // 3. The stored path should now be a full URL.
    expect($response['data']['photo_path'])->toStartWith('http');
    expect($response['data']['photo_path'])->not->toBe($storedPath);  // se convirtió
});

/**
 * F11-P03 — reemplazo de archivo en `update`.
 *
 * `store()` genera un nombre aleatorio por upload, así que sin limpieza cada
 * update deja el archivo anterior huérfano en disco (QA RETO: la carpeta
 * `uploads/admin` crecía un archivo por cada cambio de foto de perfil).
 */
function buildFileStoragePluginWithContext(array $config, mixed $contextModel): FileStoragePlugin
{
    $manager = Mockery::mock(PluginManager::class);
    $manager->shouldReceive('getConfigValue')
        ->with('plugins_config.file_storage', [])
        ->andReturn($config);
    $manager->shouldReceive('getContextModel')->andReturn($contextModel);

    return new FileStoragePlugin($manager);
}

test('F11-P03: update borra el archivo anterior una vez confirmado el save', function () {
    $config = [
        'fields' => ['avatar' => 'avatar'],
        'disk' => 'public',
        'path' => 'uploads/admin',
        'auto_url' => true,
    ];

    // Archivo previo ya persistido, tal como lo tendría el modelo en DB.
    $previousPath = 'uploads/admin/previous-avatar.jpg';
    Storage::disk('public')->put($previousPath, 'contenido viejo');
    Storage::disk('public')->assertExists($previousPath);

    $model = (object) ['avatar' => $previousPath];
    $plugin = buildFileStoragePluginWithContext($config, $model);

    $request = Request::create('/api/admin/auth/me', 'PATCH');
    $request->files->set('avatar', UploadedFile::fake()->image('nuevo.jpg', 100, 100));

    $data = [];
    $plugin->beforeSave($request, $data, 'update');

    // El viejo sigue vivo: si el update explota, la foto vigente no se pierde.
    Storage::disk('public')->assertExists($previousPath);
    expect($data['avatar'])->not->toBe($previousPath);

    $plugin->afterSave($model, $request, 'update');

    // Confirmado el save, el reemplazado se va y queda solo el nuevo.
    Storage::disk('public')->assertMissing($previousPath);
    Storage::disk('public')->assertExists($data['avatar']);
});

test('F11-P03: sin context model no borra nada (BC con callers que no lo pinean)', function () {
    $config = [
        'fields' => ['avatar' => 'avatar'],
        'disk' => 'public',
        'path' => 'uploads/admin',
        'auto_url' => true,
    ];

    $previousPath = 'uploads/admin/huerfano.jpg';
    Storage::disk('public')->put($previousPath, 'contenido viejo');

    $plugin = buildFileStoragePluginWithContext($config, null);

    $request = Request::create('/api/admin/auth/me', 'PATCH');
    $request->files->set('avatar', UploadedFile::fake()->image('nuevo.jpg', 100, 100));

    $data = [];
    $plugin->beforeSave($request, $data, 'update');
    $plugin->afterSave(null, $request, 'update');

    Storage::disk('public')->assertExists($previousPath);
});

test('F11-P03: create nunca borra, aunque el modelo en contexto traiga un path', function () {
    $config = [
        'fields' => ['avatar' => 'avatar'],
        'disk' => 'public',
        'path' => 'uploads/admin',
        'auto_url' => true,
    ];

    $otherPath = 'uploads/admin/de-otro-registro.jpg';
    Storage::disk('public')->put($otherPath, 'contenido ajeno');

    $model = (object) ['avatar' => $otherPath];
    $plugin = buildFileStoragePluginWithContext($config, $model);

    $request = Request::create('/api/admin', 'POST');
    $request->files->set('avatar', UploadedFile::fake()->image('nuevo.jpg', 100, 100));

    $data = [];
    $plugin->beforeSave($request, $data, 'create');
    $plugin->afterSave($model, $request, 'create');

    Storage::disk('public')->assertExists($otherPath);
});

test('F11-P03: un archivo ya ausente no rompe el update', function () {
    $config = [
        'fields' => ['avatar' => 'avatar'],
        'disk' => 'public',
        'path' => 'uploads/admin',
        'auto_url' => true,
    ];

    // El modelo apunta a un path que ya no existe (borrado a mano, disco
    // rotado, update concurrente). Borrar debe ser best-effort.
    $model = (object) ['avatar' => 'uploads/admin/ya-no-esta.jpg'];
    $plugin = buildFileStoragePluginWithContext($config, $model);

    $request = Request::create('/api/admin/auth/me', 'PATCH');
    $request->files->set('avatar', UploadedFile::fake()->image('nuevo.jpg', 100, 100));

    $data = [];
    $plugin->beforeSave($request, $data, 'update');
    $plugin->afterSave($model, $request, 'update');

    Storage::disk('public')->assertExists($data['avatar']);
});

/*
 * `auto_url` sobre lo que el CRUD entrega de verdad.
 *
 * `CRUDSmart` no le pasa un array al hook: le pasa el paginador crudo (index),
 * un Resource (show, store, update), una colección de Resources (alta masiva)
 * o el modelo pelado cuando el módulo no tiene Resource. `foreach` sobre un
 * modelo Eloquent no llega a sus atributos, así que la conversión no hacía
 * nada y la respuesta salía con la ruta cruda, sin error.
 */
class AutoUrlPhotoModel extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $appends = ['photo_url'];

    /** Un accessor del proyecto que arma su URL desde la columna, vía MkStorage. */
    public function getPhotoUrlAttribute(): ?string
    {
        return app(MkStorage::class)->url('public', $this->photo_path);
    }
}

class AutoUrlPhotoResource extends JsonResource
{
    public function toArray($request): array
    {
        return ['id' => $this->id, 'photo_path' => $this->photo_path, 'photo_url' => $this->photo_url];
    }
}

function autoUrlPlugin(bool $autoUrl = true): FileStoragePlugin
{
    return buildFileStoragePluginForE2E([
        'fields' => ['photo' => 'photo_path'],
        'disk' => 'public',
        'path' => 'admins',
        'auto_url' => $autoUrl,
    ]);
}

function autoUrlModel(int $id = 1, ?string $path = 'admins/a.jpg'): AutoUrlPhotoModel
{
    return (new AutoUrlPhotoModel)->setRawAttributes(['id' => $id, 'name' => 'Mario', 'photo_path' => $path], true);
}

/** Lo que el cliente recibe: el JSON, no el objeto. */
function autoUrlJson(mixed $data): mixed
{
    // Un Resource se resuelve contra el request del container.
    app()->bound('request') || app()->instance('request', Request::create('/'));

    return json_decode(json_encode($data), true);
}

const AUTO_URL_EXPECTED = 'http://localhost/storage/admins/a.jpg';

test('auto_url convierte la columna de un modelo sin Resource, sin tocar el original', function () {
    $model = autoUrlModel();
    $data = $model;

    autoUrlPlugin()->afterResponse($data);

    $json = autoUrlJson($data);
    expect($json['photo_path'])->toBe(AUTO_URL_EXPECTED)
        ->and($json['photo_url'])->toBe(AUTO_URL_EXPECTED)
        ->and($json['name'])->toBe('Mario');

    // El modelo que el controller sigue usando (header de versión, cache)
    // conserva la ruta y no queda sucio: nadie puede guardar la URL por error.
    expect($model->photo_path)->toBe('admins/a.jpg')
        ->and($model->isDirty())->toBeFalse();

    // La columna sigue en su lugar: convertir no reordena el JSON.
    expect(array_keys($json))->toBe(['id', 'name', 'photo_path', 'photo_url']);
});

test('auto_url convierte la columna dentro de un Resource (show, store, update)', function () {
    $model = autoUrlModel();
    $data = new AutoUrlPhotoResource($model);

    autoUrlPlugin()->afterResponse($data);

    expect($data)->toBeInstanceOf(AutoUrlPhotoResource::class);
    $json = autoUrlJson($data);
    expect($json['photo_path'])->toBe(AUTO_URL_EXPECTED)
        ->and($json['photo_url'])->toBe(AUTO_URL_EXPECTED)
        ->and($model->photo_path)->toBe('admins/a.jpg');
});

test('auto_url convierte cada fila del paginador crudo (index) y conserva la paginación', function () {
    $paginator = new LengthAwarePaginator(
        [autoUrlModel(1), autoUrlModel(2, null)], 7, 2, 1,
    );

    autoUrlPlugin()->afterResponse($paginator);

    expect($paginator)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($paginator->total())->toBe(7);
    $rows = autoUrlJson($paginator->items());
    expect($rows[0]['photo_path'])->toBe(AUTO_URL_EXPECTED)
        ->and($rows[1]['photo_path'])->toBeNull();
});

test('auto_url convierte una colección de Resources (alta masiva)', function () {
    $data = AutoUrlPhotoResource::collection(new Collection([autoUrlModel(1), autoUrlModel(2)]));

    autoUrlPlugin()->afterResponse($data);

    $rows = autoUrlJson($data);
    expect($rows)->toHaveCount(2)
        ->and($rows[0]['photo_path'])->toBe(AUTO_URL_EXPECTED)
        ->and($rows[1]['photo_path'])->toBe(AUTO_URL_EXPECTED);
});

test('auto_url=false deja el modelo como está', function () {
    $model = autoUrlModel();
    $data = $model;

    autoUrlPlugin(false)->afterResponse($data);

    expect($data)->toBe($model)
        ->and(autoUrlJson($data)['photo_path'])->toBe('admins/a.jpg');
});

/*
 * El eco de `auto_url`. La respuesta trae la URL en la columna del archivo; un
 * front que reenvía el registro entero la devuelve como texto, y sin freno el
 * update pisa la ruta guardada con esa URL (que en un disk privado, además,
 * está firmada y vence).
 */
test('un update que devuelve como texto la URL de auto_url no pisa la ruta guardada', function () {
    $plugin = buildFileStoragePluginWithContext(
        ['fields' => ['avatar'], 'disk' => 'public', 'path' => 'uploads/admin', 'auto_url' => true],
        (object) ['avatar' => 'uploads/admin/a.jpg'],
    );

    $data = ['name' => 'Mario', 'avatar' => 'http://localhost/storage/uploads/admin/a.jpg?signature=abc'];
    $plugin->beforeSave(Request::create('/api/admins/1', 'PATCH'), $data, 'update');

    expect($data)->toBe(['name' => 'Mario']);
});

test('una URL como texto se respeta cuando no es el eco de una ruta guardada', function (string $mode, ?string $stored) {
    $plugin = buildFileStoragePluginWithContext(
        ['fields' => ['avatar'], 'disk' => 'public', 'path' => 'uploads/admin', 'auto_url' => true],
        (object) ['avatar' => $stored],
    );

    $data = ['avatar' => 'https://cdn.example.com/a.jpg'];
    $plugin->beforeSave(Request::create('/api/admins', 'POST'), $data, $mode);

    expect($data)->toBe(['avatar' => 'https://cdn.example.com/a.jpg']);
})->with([
    'alta' => ['create', 'uploads/admin/a.jpg'],
    'columna vacía' => ['update', null],
    'ya guardaba una URL' => ['update', 'https://cdn.example.com/old.jpg'],
    // No es el eco: es otra URL, y el cliente quiso escribirla.
    'otra URL sobre una ruta guardada' => ['update', 'uploads/admin/a.jpg'],
]);

test('el eco también se reconoce en un disk con URL relativa', function () {
    config(['filesystems.disks.relative' => [
        'driver' => 'local', 'root' => $this->tempDir, 'url' => '/storage', 'visibility' => 'public', 'throw' => false,
    ]]);
    $plugin = buildFileStoragePluginWithContext(
        ['fields' => ['avatar'], 'disk' => 'relative', 'path' => 'uploads/admin', 'auto_url' => true],
        (object) ['avatar' => 'uploads/admin/a.jpg'],
    );

    $data = ['avatar' => '/storage/uploads/admin/a.jpg'];
    $plugin->beforeSave(Request::create('/api/admins/1', 'PATCH'), $data, 'update');

    expect($data)->toBe([]);
});

test('sin auto_url no hay eco que frenar: el texto se escribe', function () {
    $plugin = buildFileStoragePluginWithContext(
        ['fields' => ['avatar'], 'disk' => 'public', 'path' => 'uploads/admin', 'auto_url' => false],
        (object) ['avatar' => 'uploads/admin/a.jpg'],
    );

    $data = ['avatar' => 'http://localhost/storage/uploads/admin/a.jpg'];
    $plugin->beforeSave(Request::create('/api/admins/1', 'PATCH'), $data, 'update');

    expect($data)->toBe(['avatar' => 'http://localhost/storage/uploads/admin/a.jpg']);
});
