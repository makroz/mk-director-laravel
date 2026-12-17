<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mk\Director\Controllers\SmartController;
use Mk\Director\Managers\PluginManager;
use Mk\Director\Plugins\FileStoragePlugin;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * `file_storage.auto_url` through a real CRUD, over HTTP.
 *
 * The plugin's own tests hand it an array. The CRUD never does: it hands the raw
 * paginator (index), a Resource or the bare model (show, store, update). For months
 * the conversion walked those with `foreach`, found nothing, and every endpoint
 * answered the stored relative path with `auto_url: true`, without an error.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

class AutoUrlStaff extends Model
{
    protected $table = 'auto_url_staff';

    protected $fillable = ['name', 'photo'];
}

class AutoUrlStaffResource extends JsonResource
{
    public function toArray($request): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'photo' => $this->photo];
    }
}

class AutoUrlStaffBare extends SmartController
{
    protected array $mkConfig = [
        'model' => AutoUrlStaff::class,
        'searchable' => ['name'],
        'features' => ['auto_cache' => false],
        'plugins' => [FileStoragePlugin::class],
        'plugins_config' => ['file_storage' => ['fields' => ['photo'], 'disk' => 'public', 'auto_url' => true]],
    ];
}

class AutoUrlStaffWithResource extends SmartController
{
    protected array $mkConfig = [
        'model' => AutoUrlStaff::class,
        'resource' => AutoUrlStaffResource::class,
        'searchable' => ['name'],
        'features' => ['auto_cache' => false],
        'plugins' => [FileStoragePlugin::class],
        'plugins_config' => ['file_storage' => ['fields' => ['photo'], 'disk' => 'public', 'auto_url' => true]],
    ];
}

class AutoUrlStaffOff extends SmartController
{
    protected array $mkConfig = [
        'model' => AutoUrlStaff::class,
        'searchable' => ['name'],
        'features' => ['auto_cache' => false],
        'plugins' => [FileStoragePlugin::class],
        'plugins_config' => ['file_storage' => ['fields' => ['photo'], 'disk' => 'public', 'auto_url' => false]],
    ];
}

const AUTO_URL_STAFF_URL = 'http://files.test/storage/staff/a.jpg';

beforeEach(function () {
    $this->bootHttpApp(AutoUrlStaff::class, ['tenant' => ['enabled' => false]]);

    config(['filesystems.disks.public' => [
        'driver' => 'local',
        'root' => sys_get_temp_dir(),
        'url' => 'http://files.test/storage',
        'visibility' => 'public',
    ]]);

    Schema::create('auto_url_staff', function ($t) {
        $t->increments('id');
        $t->string('name');
        $t->string('photo')->nullable();
        $t->timestamps();
    });

    Route::middleware(['api'])->group(function () {
        foreach ([
            'bare' => AutoUrlStaffBare::class,
            'resource' => AutoUrlStaffWithResource::class,
            'off' => AutoUrlStaffOff::class,
        ] as $prefix => $controller) {
            Route::get("api/staff-{$prefix}", [$controller, 'index']);
            Route::get("api/staff-{$prefix}/{id}", [$controller, 'show']);
            Route::post("api/staff-{$prefix}", [$controller, 'store']);
            Route::patch("api/staff-{$prefix}/{id}", [$controller, 'update']);
        }
    });

    AutoUrlStaff::query()->create(['name' => 'With photo', 'photo' => 'staff/a.jpg']);
    AutoUrlStaff::query()->create(['name' => 'No photo', 'photo' => null]);
});

afterEach(fn () => $this->tearDownHttpApp());

/** The decoded JSON body, or the value at `$key` inside it. */
function autoUrlBody(object $response, ?string $key = null): mixed
{
    return data_get(json_decode($response->getContent(), true), $key);
}

test('auto_url answers the file URL on index, show, store and update', function (string $prefix) {
    $index = autoUrlBody($this->httpGet("api/staff-{$prefix}"));
    $photos = collect($index['data'])->pluck('photo', 'name')->all();
    expect($photos['With photo'])->toBe(AUTO_URL_STAFF_URL)
        ->and($photos['No photo'])->toBeNull()
        ->and($index['__extraData']['pagination']['total'])->toBe(2);

    expect(autoUrlBody($this->httpGet("api/staff-{$prefix}/1"), 'data.photo'))->toBe(AUTO_URL_STAFF_URL);

    $stored = $this->httpPost("api/staff-{$prefix}", ['name' => 'New', 'photo' => 'staff/a.jpg']);
    expect(autoUrlBody($stored, 'data.photo'))->toBe(AUTO_URL_STAFF_URL);

    // The front sends the whole record back, the URL it received included.
    $updated = $this->httpSendPatch("api/staff-{$prefix}/1", ['name' => 'Renamed', 'photo' => AUTO_URL_STAFF_URL]);
    expect(autoUrlBody($updated, 'data.photo'))->toBe(AUTO_URL_STAFF_URL)
        ->and(autoUrlBody($updated, 'data.name'))->toBe('Renamed');

    // The column keeps the relative path: only the answer carries the URL.
    expect(AutoUrlStaff::query()->pluck('photo')->all())->toBe(['staff/a.jpg', null, 'staff/a.jpg']);
})->with(['bare', 'resource']);

test('auto_url off answers the stored path', function () {
    expect(collect(autoUrlBody($this->httpGet('api/staff-off'), 'data'))->pluck('photo', 'id')->all()[1])->toBe('staff/a.jpg')
        ->and(autoUrlBody($this->httpGet('api/staff-off/1'), 'data.photo'))->toBe('staff/a.jpg');
});

/**
 * A crafted multipart request can make Symfony build an `UploadedFile` that
 * points at any file of the server (CVE-2026-149603). `isValid()` is what tells
 * it apart from a real upload, and this CRUD has no `file` rule to stop it.
 */
test('a file that PHP did not upload answers 422 and is never stored', function (string $method, string $uri, bool $inList) {
    $root = sys_get_temp_dir().'/'.uniqid('mk-forged-');
    config(['filesystems.disks.public.root' => $root]);
    Storage::forgetDisk('public');

    $serverFile = tempnam(sys_get_temp_dir(), 'mk');
    file_put_contents($serverFile, 'SECRET');
    $forged = new UploadedFile($serverFile, 'a.txt', 'text/plain', UPLOAD_ERR_OK, false);

    try {
        $response = $this->httpKernel->handle(Request::create($uri, $method, ['name' => 'Forged'], files: [
            'photo' => $inList ? ['name' => $forged] : $forged,
        ], server: ['HTTP_ACCEPT' => 'application/json']));
        $stored = Storage::disk('public')->allFiles();
    } finally {
        unlink($serverFile);
        Storage::disk('public')->deleteDirectory('');
    }

    expect($response->getStatusCode())->toBe(422)
        ->and(autoUrlBody($response, 'errors.photo'))->toBe(['El archivo no se subió correctamente.'])
        ->and($stored)->toBe([])
        ->and(AutoUrlStaff::query()->pluck('photo', 'name')->all())->toBe(['With photo' => 'staff/a.jpg', 'No photo' => null]);
})->with([
    'store' => ['POST', 'api/staff-bare', false],
    'store, a list where one file goes' => ['POST', 'api/staff-bare', true],
    'update' => ['PATCH', 'api/staff-bare/1', false],
]);

/** One entry of `$_FILES`, as PHP fills it when the upload ended in `$error`. */
function failedUpload(int $error, string $name = 'big.jpg'): array
{
    return ['name' => $name, 'type' => '', 'tmp_name' => '', 'error' => $error, 'size' => 0];
}

/** A request built as in production: `createFromBase()` is what drops an empty file input. */
function photoRequest(string $uri, string $method, array $photo): Request
{
    return Request::createFromBase(SymfonyRequest::create($uri, $method, ['name' => 'Renamed'], files: [
        'photo' => $photo,
    ], server: ['HTTP_ACCEPT' => 'application/json']));
}

/**
 * PHP leaves the path of a file it refused empty. The plugin took it for "no file
 * sent", and the CRUD wrote that empty path over the stored one, answering 200.
 */
test('an upload that PHP refused answers 422 and keeps the stored path', function (string $method, string $uri, array $photo) {
    $response = $this->httpKernel->handle(photoRequest($uri, $method, $photo));

    expect($response->getStatusCode())->toBe(422)
        ->and(autoUrlBody($response, 'errors.photo'))->toBe(['El archivo no se subió correctamente.'])
        ->and(AutoUrlStaff::query()->pluck('photo', 'name')->all())->toBe(['With photo' => 'staff/a.jpg', 'No photo' => null]);
})->with([
    'update, over upload_max_filesize' => ['PATCH', 'api/staff-bare/1', failedUpload(UPLOAD_ERR_INI_SIZE)],
    'update, cut half way' => ['PATCH', 'api/staff-bare/1', failedUpload(UPLOAD_ERR_PARTIAL)],
    'update, inside a list' => ['PATCH', 'api/staff-bare/1', [failedUpload(UPLOAD_ERR_INI_SIZE)]],
    'store, over upload_max_filesize' => ['POST', 'api/staff-bare', failedUpload(UPLOAD_ERR_INI_SIZE)],
]);

test('a file input left empty changes nothing in the stored path', function (array $photo) {
    $response = $this->httpKernel->handle(photoRequest('api/staff-bare/1', 'PATCH', $photo));

    expect($response->getStatusCode())->toBe(200)
        ->and(AutoUrlStaff::query()->find(1)->only(['name', 'photo']))->toBe(['name' => 'Renamed', 'photo' => 'staff/a.jpg']);
})->with([
    'one file' => [failedUpload(UPLOAD_ERR_NO_FILE, '')],
    'a list' => [[failedUpload(UPLOAD_ERR_NO_FILE, '')]],
]);

/**
 * Every field is checked before any file is stored. Storing as it went left the
 * first file orphaned, and its old path queued for deletion in the plugin, which
 * a long-lived worker keeps: the next save deleted a file still in use.
 */
test('a refused second file leaves nothing of the first one', function () {
    $root = sys_get_temp_dir().'/'.uniqid('mk-two-files-');
    config(['filesystems.disks.local' => ['driver' => 'local', 'root' => $root]]);
    Storage::forgetDisk('local');

    $request = Request::create('/', 'PATCH', files: [
        'photo' => UploadedFile::fake()->image('ok.jpg'),
        'doc' => failedUpload(UPLOAD_ERR_INI_SIZE),
    ]);
    $manager = Mockery::mock(PluginManager::class);
    $manager->shouldReceive('getConfigValue')->andReturn(['fields' => ['photo', 'doc'], 'disk' => 'local', 'path' => 'up']);
    $manager->shouldReceive('getContextModel')->andReturn(null);
    $data = [];

    try {
        expect(fn () => (new FileStoragePlugin($manager))->beforeSave($request, $data, 'update'))
            ->toThrow(ValidationException::class);
        expect(Storage::disk('local')->allFiles())->toBe([]);
    } finally {
        Storage::disk('local')->deleteDirectory('');
    }
});
