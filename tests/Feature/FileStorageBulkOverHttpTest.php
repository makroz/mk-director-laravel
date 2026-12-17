<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mk\Director\Controllers\SmartController;
use Mk\Director\Plugins\FileStoragePlugin;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * A bulk store with files, over HTTP: `0[photo]`, `1[photo]`.
 *
 * The plugin asked the request for `photo`, which in a batch does not exist at the
 * top level. The file was never stored and the column kept its temporary path,
 * which PHP deletes when the request ends, with a 201.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

class BulkFilePhoto extends Model
{
    protected $table = 'bulk_file_photos';

    protected $fillable = ['name', 'photo_path'];
}

class BulkFilePhotoController extends SmartController
{
    protected array $mkConfig = [
        'model' => BulkFilePhoto::class,
        'features' => ['auto_cache' => false],
        'plugins' => [FileStoragePlugin::class],
        'plugins_config' => ['file_storage' => ['fields' => ['photo' => 'photo_path'], 'disk' => 'public', 'path' => 'up']],
    ];
}

/** The same CRUD with the request field and the column named alike, as the scaffolder writes it. */
class BulkFileSameNameController extends BulkFilePhotoController
{
    public function __construct()
    {
        $this->mkConfig['plugins_config']['file_storage']['fields'] = ['photo_path'];
    }
}

beforeEach(function () {
    $this->bootHttpApp(BulkFilePhoto::class, ['tenant' => ['enabled' => false]]);

    config(['filesystems.disks.public' => [
        'driver' => 'local',
        'root' => sys_get_temp_dir().'/'.uniqid('mk-bulk-files-'),
        'url' => 'http://files.test/storage',
        'visibility' => 'public',
    ]]);
    Storage::forgetDisk('public');

    Schema::create('bulk_file_photos', function ($t) {
        $t->increments('id');
        $t->string('name')->nullable()->unique();
        $t->string('photo_path')->nullable();
        $t->timestamps();
    });

    Route::middleware(['api'])->post('api/bulk-photos', [BulkFilePhotoController::class, 'store']);
    Route::middleware(['api'])->post('api/bulk-same-name', [BulkFileSameNameController::class, 'store']);
});

afterEach(function () {
    Storage::disk('public')->deleteDirectory('');
    $this->tearDownHttpApp();
});

/** A multipart request as in production: `createFromBase()` is what drops an empty file input. */
function bulkFileRequest(string $uri, array $fields, array $files): Request
{
    return Request::createFromBase(SymfonyRequest::create($uri, 'POST', $fields, files: $files, server: [
        'HTTP_ACCEPT' => 'application/json',
    ]));
}

/** One entry of `$_FILES`, as PHP fills it when the upload ended in `$error`. */
function bulkFailedUpload(int $error): array
{
    return ['name' => $error === UPLOAD_ERR_NO_FILE ? '' : 'big.jpg', 'type' => '', 'tmp_name' => '', 'error' => $error, 'size' => 0];
}

test('each file of a batch is stored and its relative path saved', function (string $uri, string $field) {
    $response = $this->httpKernel->handle(bulkFileRequest(
        $uri,
        [['name' => 'A'], ['name' => 'B'], ['name' => 'No photo']],
        [
            [$field => UploadedFile::fake()->createWithContent('a.txt', 'file A')],
            [$field => UploadedFile::fake()->createWithContent('b.txt', 'file B')],
            [$field => bulkFailedUpload(UPLOAD_ERR_NO_FILE)],
        ],
    ));
    $paths = BulkFilePhoto::query()->pluck('photo_path', 'name')->all();

    expect($response->getStatusCode())->toBe(201)
        ->and($paths['A'])->toStartWith('up/')
        ->and(Storage::disk('public')->get($paths['A']))->toBe('file A')
        ->and(Storage::disk('public')->get($paths['B']))->toBe('file B')
        ->and($paths['No photo'])->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toHaveCount(2)
        ->and(data_get(json_decode($response->getContent(), true), 'data.*.photo_path'))->toBe([
            'http://files.test/storage/'.$paths['A'], 'http://files.test/storage/'.$paths['B'], null,
        ]);
})->with([
    'request field and column apart' => ['api/bulk-photos', 'photo'],
    'request field and column alike' => ['api/bulk-same-name', 'photo_path'],
]);

/** PHP builds the files apart from the fields, so this payload arrives with its keys as `1, 0`. */
test('a batch whose first item only carries a file is still a batch', function () {
    $response = $this->httpKernel->handle(bulkFileRequest('api/bulk-photos', [1 => ['name' => 'B']], [
        ['photo' => UploadedFile::fake()->createWithContent('a.txt', 'file A')],
        ['photo' => UploadedFile::fake()->createWithContent('b.txt', 'file B')],
    ]));
    $rows = BulkFilePhoto::query()->orderBy('id')->get();

    expect($response->getStatusCode())->toBe(201)
        ->and($rows->pluck('name')->all())->toBe([null, 'B'])
        ->and($rows->map(fn ($row) => Storage::disk('public')->get($row->photo_path))->all())->toBe(['file A', 'file B']);
});

test('a refused file answers 422 on its item and nothing of the batch is stored', function (Closure $refused) {
    $response = $this->httpKernel->handle(bulkFileRequest('api/bulk-photos', [['name' => 'A'], ['name' => 'B']], [
        ['photo' => UploadedFile::fake()->createWithContent('a.txt', 'file A')],
        ['photo' => $refused()],
    ]));

    expect($response->getStatusCode())->toBe(422)
        ->and(json_decode($response->getContent(), true)['errors'])->toBe(['1.photo' => ['El archivo no se subió correctamente.']])
        ->and(BulkFilePhoto::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'over upload_max_filesize' => [fn () => bulkFailedUpload(UPLOAD_ERR_INI_SIZE)],
    'cut half way' => [fn () => bulkFailedUpload(UPLOAD_ERR_PARTIAL)],
    'not uploaded by PHP' => [fn () => new UploadedFile(__FILE__, 'a.txt', 'text/plain', UPLOAD_ERR_OK, false)],
    'a list where one file goes' => [fn () => [UploadedFile::fake()->createWithContent('b.txt', 'file B')]],
]);

test('a batch that the database rejects leaves no file behind', function () {
    $response = $this->httpKernel->handle(bulkFileRequest('api/bulk-photos', [['name' => 'Same'], ['name' => 'Same']], [
        ['photo' => UploadedFile::fake()->createWithContent('a.txt', 'file A')],
        ['photo' => UploadedFile::fake()->createWithContent('b.txt', 'file B')],
    ]));

    expect($response->getStatusCode())->toBe(500)
        ->and(BulkFilePhoto::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

test('a batch without files writes the path it was given', function () {
    $response = $this->httpPost('api/bulk-photos', [['name' => 'A', 'photo_path' => 'up/old.jpg'], ['name' => 'B']]);

    expect($response->getStatusCode())->toBe(201)
        ->and(BulkFilePhoto::query()->pluck('photo_path', 'name')->all())->toBe(['A' => 'up/old.jpg', 'B' => null]);
});
