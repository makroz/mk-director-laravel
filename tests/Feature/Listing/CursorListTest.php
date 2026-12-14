<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\PaginationState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mk\Director\Controllers\SmartController;
use Mk\Director\Managers\ListManager;
use Mk\Director\Services\MkModuleService;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * Lists by cursor (`features.pagination_type => 'cursor'`), through the CRUD.
 *
 * Three defects nobody had seen, because no test took a cursor list past the paginator:
 * - `afterList(..., int $total)` got null, so every list with a service was a 500.
 * - `?sort=` took a hidden or hashed field, and its value went out in `next_cursor`.
 * - A sort by a field some rows leave empty compared against null: it lost those rows or was a 500.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

class CoveredText implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): string
    {
        return 'same';
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}

class CursorNote extends Model
{
    protected $table = 'cursor_notes';

    protected $fillable = ['title', 'priority', 'secret', 'pin', 'note', 'seen_at', 'code', 'extra'];

    protected $hidden = ['secret'];

    // `note` is neither hidden nor listed here, so it is in no answer.
    protected $visible = ['id', 'title', 'priority', 'pin', 'secret', 'seen_at', 'code', 'extra'];

    protected $casts = ['pin' => 'hashed', 'seen_at' => 'datetime', 'extra' => CoveredText::class];

    public $timestamps = false;

    public function getCodeAttribute(?string $code): string
    {
        return 'same';
    }
}

class CursorNoteService extends MkModuleService
{
    public static array $totals = [];

    public static ?Closure $row = null;

    public function afterList(Request $request, $data, int $total)
    {
        self::$totals[] = $total;

        // A module that decorates its rows: the cursor still has to carry what the row stores.
        return array_map(self::$row ?? fn (Model $row) => $row->forceFill(['title' => 'Shown', 'priority' => 99]), $data);
    }
}

class CursorNoteController extends SmartController
{
    protected array $mkConfig = [
        'model' => CursorNote::class,
        'service' => CursorNoteService::class,
        'features' => ['pagination_type' => 'cursor', 'auto_cache' => false],
    ];
}

class PagedNoteController extends SmartController
{
    protected array $mkConfig = [
        'model' => CursorNote::class,
        'features' => ['pagination_type' => 'length_aware', 'auto_cache' => false],
    ];
}

beforeEach(function () {
    $this->bootHttpApp(CursorNote::class, ['tenant' => ['enabled' => false]]);
    CursorNoteService::$totals = [];
    CursorNoteService::$row = null;
    // What PaginationServiceProvider does in an app: without it the request's cursor is never read.
    PaginationState::resolveUsing(app());
    app()->instance('request', Request::create('/'));

    Schema::create('cursor_notes', function ($t) {
        $t->increments('id');
        $t->string('title');
        $t->integer('priority')->nullable();
        $t->string('secret')->nullable();
        $t->string('pin')->nullable();
        $t->string('note')->nullable();
        $t->string('seen_at');
        $t->string('code');
        $t->string('extra')->nullable();
    });
    // Ties on every column but the key, and rows without a priority at both ends of the key.
    foreach ([null, 2, 1, null, 2, 3, null, 1] as $i => $priority) {
        DB::table('cursor_notes')->insert([
            'title' => $i % 2 ? 'b' : 'a', 'priority' => $priority, 'secret' => "s{$i}", 'pin' => "hash{$i}", 'note' => "n{$i}",
            'seen_at' => "2026-01-01 10:00:00.{$i}00000", 'code' => "c{$i}",
        ]);
    }

    Route::middleware(['api'])->group(function () {
        Route::get('api/cursor-notes', [CursorNoteController::class, 'index']);
        Route::get('api/paged-notes', [PagedNoteController::class, 'index']);
    });
});

afterEach(function () {
    $this->tearDownHttpApp();
});

function cursorNotes(string $query, string $path = 'cursor-notes'): array
{
    $response = test()->httpGet("/api/{$path}?{$query}");
    expect($response->getStatusCode())->toBe(200, "{$query}: ".$response->getContent());

    return json_decode((string) $response->getContent(), true);
}

function cursorPayload(string $cursor): array
{
    return json_decode(base64_decode(strtr($cursor, '-_', '+/')), true);
}

/** Every page from the first one by `next_cursor`, then the same pages back by `prev_cursor`. */
function walkCursorNotes(string $query): array
{
    $pages = $back = [];
    $page = cursorNotes($query);
    while (true) {
        $pages[] = array_column($page['data'], 'id');
        $next = $page['__extraData']['pagination']['next_cursor'];
        if ($next === null || count($pages) > 20) {
            break;
        }
        $page = cursorNotes("{$query}&cursor={$next}");
    }
    while (true) {
        array_unshift($back, array_column($page['data'], 'id'));
        $previous = $page['__extraData']['pagination']['prev_cursor'];
        if ($previous === null || count($back) > 20) {
            break;
        }
        $page = cursorNotes("{$query}&cursor={$previous}");
    }

    return [$pages, $back];
}

test('a list by cursor with a service answers, and its hook gets the rows of the page as the total', function () {
    $body = cursorNotes('per_page=3');

    expect(array_column($body['data'], 'id'))->toBe([8, 7, 6])
        ->and($body['data'][0]['title'])->toBe('Shown')
        ->and(array_keys($body['__extraData']['pagination']))->toBe(['per_page', 'next_cursor', 'prev_cursor'])
        ->and(CursorNoteService::$totals)->toBe([3]);
});

test('a list by cursor goes through every row once, the ones without a value too, and back', function (string $sort) {
    $whole = array_column(cursorNotes("{$sort}&per_page=100", 'paged-notes')['data'], 'id');

    foreach ([1, 2, 3, 8] as $size) {
        [$pages, $back] = walkCursorNotes("{$sort}&per_page={$size}");

        expect(array_merge(...$pages))->toBe($whole, "{$sort} by {$size}")
            ->and($back)->toBe($pages, "{$sort} by {$size}, back");
    }
})->with([
    'sort=id&dir=asc',
    'sort=title&dir=asc',
    'sort=priority&dir=asc',
    'sort=priority&dir=desc',
    'sort=priority,-title&dir=asc',
    'sort=title,-priority&dir=asc',
    'sort=-priority,title&dir=asc',
    // What the column stores and not what its cast answers: the fraction of a second.
    'sort=seen_at&dir=asc',
    'sort=seen_at&dir=desc',
]);

test('a hook may answer rows without the sorted field', function (Closure $row) {
    CursorNoteService::$row = $row;
    // As an app does: a warning is a 500.
    set_error_handler(fn (int $level, string $message) => throw new ErrorException($message));
    try {
        $body = cursorNotes('sort=priority&dir=desc&per_page=2');
    } finally {
        restore_error_handler();
    }

    expect($body['data'])->toHaveCount(2)
        ->and(cursorPayload($body['__extraData']['pagination']['next_cursor'])['priority'])->toBe(2);
})->with([
    'objects' => [fn (Model $row) => (object) ['id' => $row->id]],
    'resources' => [fn (Model $row) => new JsonResource(['id' => $row->id])],
]);

test('a cursor never carries the value an accessor or a cast of the app covers', function (string $field) {
    $cursor = cursorNotes("sort={$field}&dir=asc&per_page=2")['__extraData']['pagination']['next_cursor'];

    expect(cursorPayload($cursor)[$field])->toBe('same');
})->with(['an accessor' => 'code', 'a cast' => 'extra']);

test('a cursor carries every sorted column, also when the client does not ask for it', function () {
    [$pages] = walkCursorNotes('cols=title&sort=priority&dir=asc&per_page=3');

    expect(array_merge(...$pages))->toBe([1, 4, 7, 3, 8, 2, 5, 6]);
});

test('on PostgreSQL, where a null sorts above every value, the rows without a value come after the ones with it', function () {
    config(['database.connections.pg' => ['driver' => 'pgsql', 'host' => 'none', 'database' => 'none']]);
    $sql = function (array $parameters, string $direction): string {
        request()->query->set('cursor', (new Cursor($parameters))->encode());
        $query = CursorNote::on('pg')->orderBy('priority', $direction)->orderBy('id', $direction);

        return $query->getConnection()->pretend(fn () => ListManager::cursorPaginate($query, 2))[0]['query'];
    };

    expect($sql(['priority' => 2, 'id' => 5], 'asc'))->toContain('("priority" > 2 or "priority" is null)')
        ->and($sql(['priority' => 2, 'id' => 5], 'desc'))->not->toContain('is null')
        ->and($sql(['priority' => 2, 'id' => 5], 'asc'))->not->toContain('"id" is null')
        ->and($sql(['priority' => null, 'id' => 5], 'asc'))->toContain('"priority" is null and "id" > 5')->not->toContain('is not null')
        ->and($sql(['priority' => null, 'id' => 5], 'desc'))->toContain('"priority" is not null');
});

test('a hidden or a hashed field does not sort, so its value never goes out in a cursor', function (string $field) {
    $page = cursorNotes("sort={$field}&dir=asc&per_page=3");
    $cursor = cursorPayload($page['__extraData']['pagination']['next_cursor']);

    expect(array_keys($cursor))->toBe(['id', '_pointsToNextItems'])
        // Nor does the order of a list by page tell which value is greater.
        ->and(array_column(cursorNotes("sort={$field}&dir=asc", 'paged-notes')['data'], 'id'))->toBe([8, 7, 6, 5, 4, 3, 2, 1]);
})->with(['secret', 'pin', 'note']);

test('a saved sort keeps only the fields that sort', function () {
    $saved = Closure::bind(fn () => self::sanitizeSortState('secret,-title,pin', new CursorNote), null, ListManager::class);

    expect($saved())->toBe('-title');
});

test('a field repeated in sort counts once', function () {
    $repeated = 'sort=title'.str_repeat(',title', 900).'&dir=asc&per_page=3';

    expect(walkCursorNotes($repeated))->toBe(walkCursorNotes('sort=title&dir=asc&per_page=3'));
});

test('an order the list does not write itself goes on with the paginator of Laravel', function (Closure $list, array $whole) {
    $ids = [];
    do {
        $page = ListManager::cursorPaginate($list(CursorNote::query()), 3);
        array_push($ids, ...array_column($page->items(), 'id'));
        request()->query->set('cursor', $page->nextCursor()?->encode());
    } while ($page->hasMorePages() && count($ids) < 20);

    expect($ids)->toBe($whole);
})->with([
    'an alias' => [fn ($query) => $query->select('id')->selectRaw("(case title when 'a' then 'z' else 'y' end) as title")->orderBy('title')->orderBy('id'), [2, 4, 6, 8, 1, 3, 5, 7]],
    'a column with its table' => [fn ($query) => $query->orderBy('cursor_notes.title')->orderBy('id'), [1, 3, 5, 7, 2, 4, 6, 8]],
]);

test('an order by a column of a join leaves the field of the same name as it is', function (Closure $order) {
    Schema::create('cursor_kinds', function ($t) {
        $t->integer('kind_of');
        $t->integer('rank');
        $t->string('title');
    });
    CursorNote::query()->pluck('id')->each(fn (int $id) => DB::table('cursor_kinds')->insert(['kind_of' => $id, 'title' => "kind {$id}", 'rank' => 1]));

    $page = ListManager::cursorPaginate(
        $order(CursorNote::query()->select('cursor_notes.id', 'cursor_notes.title')
            ->join('cursor_kinds', 'kind_of', '=', 'cursor_notes.id'))->orderBy('id'),
        20
    );

    expect(array_column($page->items(), 'title', 'id'))->toBe(CursorNote::query()->pluck('title', 'id')->all());
})->with([
    'with its table' => [fn ($query) => $query->orderBy('cursor_kinds.title')],
    'without its table' => [fn ($query) => $query->addSelect('cursor_kinds.rank')->orderBy('rank')],
]);
