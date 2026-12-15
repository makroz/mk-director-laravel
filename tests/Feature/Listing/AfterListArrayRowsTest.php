<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\PaginationState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mk\Director\Controllers\SmartController;
use Mk\Director\Services\MkModuleService;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * What `afterList()` returns replaces `data`, so its rows may be arrays and not models.
 *
 * `autoTransform()` looked for `apiResource` on the first row with `property_exists()`, which throws
 * on an array: the list was a 500.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

class ArrayRowNoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'shown' => strtoupper($this->title)];
    }
}

class ArrayRowNoteOwnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['own' => $this->id];
    }
}

class ArrayRowNote extends Model
{
    public $apiResource = ArrayRowNoteResource::class;

    protected $table = 'array_row_notes';

    protected $fillable = ['title'];

    public $timestamps = false;
}

class ArrayRowNoteService extends MkModuleService
{
    public static ?Closure $rows = null;

    public function afterList(Request $request, $data, int $total)
    {
        return self::$rows === null ? $data : (self::$rows)($data);
    }
}

class ArrayRowNoteController extends SmartController
{
    protected array $mkConfig = [
        'model' => ArrayRowNote::class,
        'service' => ArrayRowNoteService::class,
        'features' => ['pagination_type' => 'length_aware', 'auto_cache' => false],
    ];
}

/** The Resource picked by the controller, as `mk:module` generates it. */
class ArrayRowNoteControllerResourceController extends SmartController
{
    protected array $mkConfig = [
        'model' => ArrayRowNote::class,
        'service' => ArrayRowNoteService::class,
        'resource' => ArrayRowNoteOwnResource::class,
        'features' => ['pagination_type' => 'length_aware', 'auto_cache' => false],
    ];
}

class ArrayRowNotePayloadController extends SmartController
{
    public static ?Closure $payload = null;

    public function index(Request $request)
    {
        return $this->sendResponse((self::$payload)());
    }
}

class ArrayRowNoteCursorController extends SmartController
{
    protected array $mkConfig = [
        'model' => ArrayRowNote::class,
        'service' => ArrayRowNoteService::class,
        'features' => ['pagination_type' => 'cursor', 'auto_cache' => false],
    ];
}

beforeEach(function () {
    $this->bootHttpApp(ArrayRowNote::class, ['tenant' => ['enabled' => false]]);
    ArrayRowNoteService::$rows = null;
    PaginationState::resolveUsing(app());
    app()->instance('request', Request::create('/'));

    Schema::create('array_row_notes', function ($t) {
        $t->increments('id');
        $t->string('title');
    });
    DB::table('array_row_notes')->insert([['title' => 'a'], ['title' => 'b'], ['title' => 'c']]);

    Route::middleware(['api'])->group(function () {
        Route::get('api/paged', [ArrayRowNoteController::class, 'index']);
        Route::get('api/payload', [ArrayRowNotePayloadController::class, 'index']);
        Route::get('api/controller-resource', [ArrayRowNoteControllerResourceController::class, 'index']);
        Route::get('api/cursor', [ArrayRowNoteCursorController::class, 'index']);
    });
});

afterEach(function () {
    $this->tearDownHttpApp();
});

function arrayRowNotes(string $path): array
{
    $response = test()->httpGet("/api/{$path}?sort=id&dir=asc&per_page=2");
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());

    return json_decode((string) $response->getContent(), true);
}

test('rows that afterList() returns as arrays go out as they are, with the pagination', function (string $path, array $pagination) {
    ArrayRowNoteService::$rows = fn (array $rows) => array_map(
        fn (Model $row) => ['id' => $row->id, 'total' => $row->id * 10],
        $rows,
    );

    $body = arrayRowNotes($path);

    expect($body['data'])->toBe([['id' => 1, 'total' => 10], ['id' => 2, 'total' => 20]])
        ->and($body['__extraData']['pagination'])->toMatchArray($pagination);
})->with([
    'by page' => ['paged', ['total' => 3, 'per_page' => 2, 'last_page' => 2]],
    'by cursor' => ['cursor', ['per_page' => 2, 'prev_cursor' => null]],
]);

test('a model next to or inside an array row still goes out through its Resource', function () {
    ArrayRowNoteService::$rows = fn (array $rows) => [
        ['summary' => true, 'first' => $rows[0]],
        ...$rows,
        ['summary' => true, 'count' => 2],
    ];

    expect(arrayRowNotes('paged')['data'])->toBe([
        ['summary' => true, 'first' => ['id' => 1, 'shown' => 'A']],
        ['id' => 1, 'shown' => 'A'],
        ['id' => 2, 'shown' => 'B'],
        ['summary' => true, 'count' => 2],
    ]);

    // The array last, after the models.
    ArrayRowNoteService::$rows = fn (array $rows) => [...$rows, ['summary' => true, 'count' => 2]];

    expect(arrayRowNotes('paged')['data'])->toBe([
        ['id' => 1, 'shown' => 'A'],
        ['id' => 2, 'shown' => 'B'],
        ['summary' => true, 'count' => 2],
    ]);
});

test('rows that stay models keep going out through their Resource', function () {
    expect(arrayRowNotes('paged')['data'])->toBe([['id' => 1, 'shown' => 'A'], ['id' => 2, 'shown' => 'B']]);
});

test('a keyed collection that is not a list of rows goes out as it always did', function () {
    ArrayRowNotePayloadController::$payload = fn () => collect([
        'token' => 't',
        'filters' => ['q' => 'a'],
        'user' => ArrayRowNote::find(1),
        'page' => ArrayRowNote::query()->orderBy('id')->simplePaginate(2),
    ]);

    $data = arrayRowNotes('payload')['data'];

    expect($data['user'])->toBe(['id' => 1, 'title' => 'a'])
        ->and($data['filters'])->toBe(['q' => 'a'])
        ->and($data['page'])->toMatchArray(['current_page' => 1, 'per_page' => 2]);
});

test('with the Resource picked by the controller, array rows go out as they are and models through it', function () {
    expect(arrayRowNotes('controller-resource')['data'])->toBe([['own' => 1], ['own' => 2]]);

    ArrayRowNoteService::$rows = fn (array $rows) => [...$rows, ['summary' => true, 'count' => 2]];
    expect(arrayRowNotes('controller-resource')['data'])->toBe([['own' => 1], ['own' => 2], ['summary' => true, 'count' => 2]]);

    ArrayRowNoteService::$rows = fn (array $rows) => array_map(fn (Model $row) => ['total' => $row->id * 10], $rows);
    expect(arrayRowNotes('controller-resource')['data'])->toBe([['total' => 10], ['total' => 20]]);
});

test('array rows left with gaps by a filter go out as a list, and text keys stay', function (string $path, array $model) {
    ArrayRowNoteService::$rows = fn (array $rows) => collect($rows)
        ->filter(fn (Model $row) => $row->id !== 1)
        ->map(fn (Model $row) => ['total' => $row->id * 10]);
    expect(arrayRowNotes($path)['data'])->toBe([['total' => 20]]);

    ArrayRowNoteService::$rows = fn (array $rows) => [1 => $rows[1], 3 => ['total' => 5]];
    expect(arrayRowNotes($path)['data'])->toBe([$model, ['total' => 5]]);

    ArrayRowNoteService::$rows = fn (array $rows) => ['first' => $rows[1], 'sum' => ['total' => 5]];
    expect(arrayRowNotes($path)['data'])->toBe(['first' => $model, 'sum' => ['total' => 5]]);
})->with([
    'Resource of the model' => ['paged', ['id' => 2, 'shown' => 'B']],
    'Resource of the controller' => ['controller-resource', ['own' => 2]],
]);
