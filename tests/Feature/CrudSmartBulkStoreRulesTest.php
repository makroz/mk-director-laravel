<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Mk\Director\Controllers\SmartController;
use Mk\Director\Plugins\FileStoragePlugin;
use Mk\Director\Services\MkModuleService;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * A bulk store on a CRUD with a `store_request`, over HTTP.
 *
 * The FormRequest checked the whole list with the rules of ONE record: a required field
 * answered 422 on every batch and, with every field optional, the batch became one empty
 * row with a 201. MK Studio and the scaffolder always set a `store_request`.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

class BulkRuleRow extends Model
{
    protected $table = 'bulk_rule_rows';

    protected $fillable = ['code', 'note', 'photo', 'made_by'];
}

class BulkRuleRequest extends FormRequest
{
    public static int $validated = 0;

    public function authorize(): bool
    {
        return $this->input('code') !== 'forbidden';
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => trim($this->input('code'))]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:9', Rule::unique('bulk_rule_rows', 'code')],
            'note' => ['nullable', 'string', 'min:2'],
            'photo' => ['nullable', 'file', 'max:1'],
        ];
    }

    protected function passedValidation(): void
    {
        self::$validated++;
    }
}

class BulkOptionalRequest extends FormRequest
{
    public function rules(): array
    {
        return ['code' => ['nullable', 'string', 'max:9'], 'note' => ['nullable', 'string']];
    }
}

/** Written by hand for a list, before the package checked each item. */
class BulkListRequest extends FormRequest
{
    public function rules(): array
    {
        return ['*.code' => ['required', 'string', 'max:3']];
    }
}

/** Reads the request as a service does for a field that is not a column. */
class BulkRuleService extends MkModuleService
{
    public static array $after = [];

    public function beforeCreate(Request $request, array $input): array
    {
        return ['made_by' => $request->input('role')] + $input;
    }

    public function afterCreate(Request $request, Model $model, array $input): mixed
    {
        self::$after[] = [$model->code, $request->input('role')];

        return null;
    }
}

class BulkRuleController extends SmartController
{
    protected array $mkConfig = [
        'model' => BulkRuleRow::class,
        'service' => BulkRuleService::class,
        'store_request' => BulkRuleRequest::class,
        'features' => ['auto_cache' => false],
        'plugins' => [FileStoragePlugin::class],
        'plugins_config' => ['file_storage' => ['fields' => ['photo', 'cover' => 'note'], 'disk' => 'public', 'path' => 'up', 'auto_url' => false]],
    ];
}

class BulkOptionalController extends SmartController
{
    protected array $mkConfig = [
        'model' => BulkRuleRow::class,
        'store_request' => BulkOptionalRequest::class,
        'features' => ['auto_cache' => false],
    ];
}

class BulkPlainController extends SmartController
{
    protected array $mkConfig = ['model' => BulkRuleRow::class, 'features' => ['auto_cache' => false]];
}

class BulkListController extends SmartController
{
    protected array $mkConfig = [
        'model' => BulkRuleRow::class,
        'store_request' => BulkListRequest::class,
        'features' => ['auto_cache' => false],
    ];
}

beforeEach(function () {
    $this->bootHttpApp(BulkRuleRow::class, ['tenant' => ['enabled' => false]]);
    $this->httpApp['validation.presence']->setConnection(null);
    BulkRuleRequest::$validated = 0;
    BulkRuleService::$after = [];

    config(['filesystems.disks.public' => [
        'driver' => 'local', 'root' => sys_get_temp_dir().'/'.uniqid('mk-bulk-rules-'), 'url' => 'http://files.test', 'visibility' => 'public',
    ]]);
    Storage::forgetDisk('public');

    Schema::create('bulk_rule_rows', function ($t) {
        $t->increments('id');
        $t->string('code')->nullable()->unique();
        $t->string('note')->nullable();
        $t->string('photo')->nullable();
        $t->string('made_by')->nullable();
        $t->timestamps();
    });

    foreach (['rules' => BulkRuleController::class, 'optional' => BulkOptionalController::class, 'list' => BulkListController::class, 'plain' => BulkPlainController::class] as $uri => $controller) {
        Route::middleware(['api'])->post("api/{$uri}", [$controller, 'store']);
    }
});

afterEach(function () {
    Storage::disk('public')->deleteDirectory('');
    $this->tearDownHttpApp();
});

function bulkRuleBody(object $response): array
{
    return json_decode($response->getContent(), true);
}

test('each item of a batch passes the rules and the hooks of one record', function () {
    $response = $this->httpPost('api/rules', [
        ['code' => ' A ', 'role' => 'admin', 'made_by' => 'sent by hand'],
        ['code' => 'B', 'note' => 'two', 'role' => 'editor'],
    ]);

    expect($response->getStatusCode())->toBe(201)
        ->and(bulkRuleBody($response)['message'])->toBe('2 creados con éxito')
        ->and(array_column(bulkRuleBody($response)['data'], 'code'))->toBe(['A', 'B'])
        // `prepareForValidation()` ran on the item, and `made_by` is not in the rules: only the hook writes it.
        ->and(BulkRuleRow::query()->orderBy('id')->get(['code', 'note', 'made_by'])->toArray())->toBe([
            ['code' => 'A', 'note' => null, 'made_by' => 'admin'],
            ['code' => 'B', 'note' => 'two', 'made_by' => 'editor'],
        ])
        ->and(BulkRuleService::$after)->toBe([['A', 'admin'], ['B', 'editor']])
        ->and(BulkRuleRequest::$validated)->toBe(2);
});

test('one 422 holds the errors of every item by its number, and no hook runs', function () {
    $response = $this->httpPost('api/rules', [['note' => 'x'], ['code' => 'B'], ['code' => 'too long code']]);

    expect($response->getStatusCode())->toBe(422)
        ->and(array_keys(bulkRuleBody($response)['errors']))->toBe(['0.code', '0.note', '2.code'])
        ->and(bulkRuleBody($response)['errors']['2.code'])->toBe(['validation.max.string'])
        ->and(BulkRuleRow::query()->count())->toBe(0)
        ->and(BulkRuleService::$after)->toBe([]);
});

test('a batch over the most records is a 422 and no item is checked', function (string $uri) {
    config(['mk_director.bulk.max_items' => 2]);
    $response = $this->httpPost("api/{$uri}", [[], [], []]);

    expect($response->getStatusCode())->toBe(422)
        ->and(array_keys(bulkRuleBody($response)['errors']))->toBe(['items'])
        ->and(BulkRuleRequest::$validated)->toBe(0)
        ->and(BulkRuleRow::query()->count())->toBe(0);

    // The limit itself passes, and with a value that is no limit it is 1000.
    expect($this->httpPost('api/optional', [['code' => 'A'], ['code' => 'B']])->getStatusCode())->toBe(201);
    config(['mk_director.bulk.max_items' => '']);
    expect($this->httpPost('api/optional', [['code' => 'C'], ['code' => 'D'], ['code' => 'E']])->getStatusCode())->toBe(201)
        ->and(array_keys(bulkRuleBody($this->httpPost("api/{$uri}", array_fill(0, 1001, [])))['errors']))->toBe(['items']);
})->with(['with a store_request' => 'rules', 'without one' => 'plain', 'with one for the list' => 'list']);

test('a query string does not lift the limit of a batch', function (string $uri) {
    config(['mk_director.bulk.max_items' => 2]);

    foreach (['0=x', 'page=1'] as $query) {
        $response = $this->httpPost("api/{$uri}?{$query}", [['code' => 'A'], ['code' => 'B'], ['code' => 'C']]);
        expect($response->getStatusCode())->toBe(422)
            ->and(array_keys(bulkRuleBody($response)['errors']))->toBe(['items']);
    }
    expect(BulkRuleRow::query()->count())->toBe(0);
})->with(['with a store_request' => 'rules', 'without one' => 'plain', 'with one for the list' => 'list']);

test('a limit that is no whole number is the default one', function (mixed $limit) {
    config(['mk_director.bulk.max_items' => $limit]);

    expect(array_keys(bulkRuleBody($this->httpPost('api/plain', array_fill(0, 1001, [])))['errors']))->toBe(['items']);
})->with(['99999999999999999999', '1e9', 'many', '0', -1, null]);

test('a batch of optional fields is not one empty row', function () {
    $response = $this->httpPost('api/optional', [['code' => 'A'], ['note' => 'only a note']]);

    expect($response->getStatusCode())->toBe(201)
        ->and(BulkRuleRow::query()->orderBy('id')->get(['code', 'note'])->toArray())->toBe([
            ['code' => 'A', 'note' => null], ['code' => null, 'note' => 'only a note'],
        ]);
});

test('a value that is taken, by a row or by another item, is a 422 on its item', function () {
    BulkRuleRow::query()->create(['code' => 'taken']);

    $stored = $this->httpPost('api/rules', [['code' => 'A'], ['code' => 'taken']]);
    $twice = $this->httpPost('api/rules', [['code' => 'A'], ['code' => 'B'], ['code' => 'A']]);

    expect($stored->getStatusCode())->toBe(422)
        ->and(bulkRuleBody($stored)['errors'])->toBe(['1.code' => ['validation.unique']])
        ->and($twice->getStatusCode())->toBe(422)
        ->and(bulkRuleBody($twice)['errors'])->toBe(['2.code' => ['validation.unique']])
        ->and(BulkRuleRow::query()->pluck('code')->all())->toBe(['taken']);
});

test('an item that the request does not authorize stops the batch', function () {
    expect($this->httpPost('api/rules', [['code' => 'A'], ['code' => 'forbidden']])->getStatusCode())->toBe(403)
        ->and(BulkRuleRow::query()->count())->toBe(0);
});

test('the files of a batch pass the rules of their item', function () {
    $send = fn (array $fields, array $files) => $this->httpKernel->handle(Request::create(
        'api/rules', 'POST', $fields, files: $files, server: ['HTTP_ACCEPT' => 'application/json'],
    ));

    $ok = $send([['code' => 'A'], ['code' => 'B']], [1 => ['photo' => UploadedFile::fake()->createWithContent('b.txt', 'file B')]]);
    $paths = BulkRuleRow::query()->pluck('photo', 'code')->all();
    expect($ok->getStatusCode())->toBe(201)
        ->and($paths['A'])->toBeNull()
        ->and(Storage::disk('public')->get($paths['B']))->toBe('file B');

    $refused = $send([['code' => 'C'], ['code' => 'D']], [
        ['photo' => UploadedFile::fake()->createWithContent('c.txt', 'file C')],
        ['photo' => UploadedFile::fake()->create('d.txt', 2)],
    ]);
    $twice = $send([['code' => 'E'], ['code' => 'E']], [
        ['photo' => UploadedFile::fake()->createWithContent('e.txt', 'file E')],
        ['photo' => UploadedFile::fake()->createWithContent('f.txt', 'file F')],
    ]);
    expect(array_keys(bulkRuleBody($refused)['errors']))->toBe(['1.photo'])
        ->and(array_keys(bulkRuleBody($twice)['errors']))->toBe(['1.code'])
        ->and(Storage::disk('public')->allFiles())->toBe([$paths['B']])
        ->and(BulkRuleRow::query()->count())->toBe(2);
});

test('a file that no rule names is stored with its item, as in one record', function () {
    $file = fn (string $text) => UploadedFile::fake()->createWithContent('c.txt', $text);
    $send = fn (array $files) => $this->httpKernel->handle(Request::create(
        'api/rules', 'POST', [['code' => 'A'], ['code' => 'B']], files: $files, server: ['HTTP_ACCEPT' => 'application/json'],
    ));
    $refused = $send([['cover' => $file('A')], ['cover' => new UploadedFile('', 'big.txt', null, UPLOAD_ERR_INI_SIZE)]]);

    expect($refused->getStatusCode())->toBe(422)
        ->and(array_keys(bulkRuleBody($refused)['errors']))->toBe(['1.cover'])
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    expect($send([1 => ['cover' => $file('B'), 'made_by' => $file('never')]])->getStatusCode())->toBe(201);
    $notes = BulkRuleRow::query()->pluck('note', 'code')->all();
    expect($notes['A'])->toBeNull()
        ->and(Storage::disk('public')->get($notes['B']))->toBe('B')
        ->and(Storage::disk('public')->allFiles())->toHaveCount(1)
        ->and(BulkRuleRow::query()->pluck('made_by')->all())->toBe([null, null]);
});

test('a request written for the list keeps checking the list', function () {
    $ok = $this->httpPost('api/list', [['code' => 'A'], ['code' => 'B']]);
    $bad = $this->httpPost('api/list', [['code' => 'A'], ['code' => 'long']]);

    expect($ok->getStatusCode())->toBe(201)
        ->and(array_keys(bulkRuleBody($bad)['errors']))->toBe(['1.code'])
        ->and(BulkRuleRow::query()->pluck('code')->all())->toBe(['A', 'B']);
});

test('one record still passes its rules once', function () {
    $ok = $this->httpPost('api/rules', ['code' => 'A', 'role' => 'admin']);
    $bad = $this->httpPost('api/rules', ['note' => 'two']);

    expect($ok->getStatusCode())->toBe(201)
        ->and(bulkRuleBody($ok)['data']['made_by'])->toBe('admin')
        ->and(BulkRuleRequest::$validated)->toBe(1)
        ->and(array_keys(bulkRuleBody($bad)['errors']))->toBe(['code']);
});
