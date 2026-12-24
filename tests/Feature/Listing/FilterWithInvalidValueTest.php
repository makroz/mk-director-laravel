<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Controllers\SmartController;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * `?filter[status]=abc` on a numeric column answers 422, not 500.
 *
 * SQLite compares anyway, so PostgreSQL's refusal is fed as the `QueryException`
 * it raises, when the list query runs.
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

final class BadFilterAdmin extends AuthUser
{
    protected $table = 'bad_filter_admins';

    protected $guarded = [];

    public function getAuthScope(): string
    {
        return 'admin';
    }
}

final class BadFilterItem extends Model
{
    protected $table = 'bad_filter_items';

    protected $fillable = ['name', 'status'];

    public $timestamps = false;
}

final class BadFilterController extends SmartController
{
    protected array $mkConfig = [
        'model' => BadFilterItem::class,
        'allowedIncludes' => ['owner'],
        'allowedWithCount' => ['tags'],
        'features' => ['authorize_with_policy' => false, 'allowed_filters' => ['status', 'name']],
    ];
}

function badFilterList(array $query): mixed
{
    $request = Request::create('/x', 'GET', $query);
    app()->instance('request', $request);

    return app(BadFilterController::class)->index($request);
}

function databaseRefuses(string $sqlState): void
{
    DB::connection()->beforeExecuting(function (string $sql) use ($sqlState): void {
        if (str_contains($sql, 'bad_filter_items')) {
            $pdo = new PDOException('refused');
            $pdo->errorInfo = [$sqlState, 7, 'refused'];

            throw new QueryException('testing', $sql, [], $pdo);
        }
    });
}

beforeEach(function () {
    $this->bootHttpApp(BadFilterAdmin::class, [
        'tenant' => ['enabled' => false],
        'features' => ['auto_cache' => false, 'authorize_with_policy' => false],
    ]);

    Schema::create('bad_filter_items', function ($t) {
        $t->id();
        $t->string('name')->nullable();
        $t->integer('status');
    });
    BadFilterItem::create(['name' => 'one', 'status' => 1]);
    BadFilterItem::create(['name' => 'two', 'status' => 2]);
});

afterEach(fn () => $this->tearDownHttpApp());

test('🔴 a value the column cannot hold is a 422 on `filter`', function (string $sqlState, string $param) {
    databaseRefuses($sqlState);

    try {
        badFilterList([$param => ['status' => 'abc']]);
        $this->fail('expected a ValidationException');
    } catch (ValidationException $e) {
        expect($e->status)->toBe(422)
            ->and($e->errors())->toBe(['filter' => ['El filtro tiene un valor que no corresponde a ese campo.']]);
    }
})->with(['22P02', '22003', '22007', '22008', '22021'])->with(['filter', 'filters']);

test('without a filter, or with another error, the query error is re-thrown unchanged', function (string $sqlState, array $query) {
    databaseRefuses($sqlState);

    expect(fn () => badFilterList($query))->toThrow(QueryException::class);
})->with([
    'no filter' => ['22P02', []],
    'a missing column' => ['42703', ['filter' => ['status' => '1']]],
    'a division by zero' => ['22012', ['filter' => ['status' => '1']]],
]);

test('a valid filter still filters', function () {
    $body = badFilterList(['filter' => ['status' => '2']])->getData(true);

    expect(array_column($body['data'], 'name'))->toBe(['two']);
});

test('🔴 a filter that is not well written is a 422, not a 500', function (array $filter) {
    try {
        badFilterList(['filter' => $filter]);
        $this->fail('expected a ValidationException');
    } catch (ValidationException $e) {
        expect($e->status)->toBe(422)->and($e->errors())->toBe(['filter' => ['El filtro no está bien escrito.']]);
    }
})->with([
    'a list without operator' => [['status' => ['1']]],
    'an unknown operator' => [['status' => ['gt3' => '1']]],
    'a list as the value of `in`' => [['status' => ['in' => ['1', '2']]]],
    'a list as the value of `eq`' => [['status' => ['eq' => ['1']]]],
]);

test('the operators still filter', function () {
    $body = badFilterList(['filter' => ['status' => ['in' => '2,3']]])->getData(true);

    expect(array_column($body['data'], 'name'))->toBe(['two']);
});

test('🔴 an operator without a value compares with an empty text, not a 500', function (string $operator, array $names) {
    $body = badFilterList(['sort' => 'id', 'dir' => 'asc', 'filter' => ['name' => [$operator => null]]])->getData(true);

    expect(array_column($body['data'], 'name'))->toBe($names);
})->with([
    ['gt', ['one', 'two']],
    ['gte', ['one', 'two']],
    ['lt', []],
    ['lte', []],
    ['in', []],
    ['not_in', ['one', 'two']],
    ['like', ['one', 'two']],
]);

test('`eq` and `neq` without a value still ask for the rows without or with one', function () {
    BadFilterItem::create(['name' => null, 'status' => 3]);
    $statuses = fn (string $operator): array => array_column(
        badFilterList(['sort' => 'id', 'dir' => 'asc', 'filter' => ['name' => [$operator => null]]])->getData(true)['data'],
        'status',
    );

    expect($statuses('eq'))->toBe([3])->and($statuses('neq'))->toBe([1, 2]);
});

test('🔴 a direction that is not a text sorts as without it, not a 500', function (array $query) {
    $body = badFilterList($query)->getData(true);

    expect(array_column($body['data'], 'name'))->toBe(['two', 'one']);
})->with([
    '`dir`' => [['sort' => 'name', 'dir' => ['asc']]],
    '`orderBy`' => [['sort' => 'name', 'orderBy' => ['asc']]],
    'kept in the saved state' => [['sort' => 'name', 'dir' => ['asc'], 'restore_state' => '1']],
]);

test('🔴 a list inside a list of names is left out, not a 500', function (array $query) {
    expect(badFilterList($query)->getData(true)['data'])->toHaveCount(2);
})->with([
    '`sort`' => [['sort' => [['name']]]],
    '`include`' => [['include' => [['owner']]]],
    '`with_count`' => [['with_count' => [['tags']]]],
    '`cols`' => [['cols' => [['name']]]],
]);

test('🔴 `cols[]=name` selects the column, not a 500', function () {
    expect(badFilterList(['cols' => ['name'], 'sort' => 'name', 'dir' => 'asc'])->getData(true)['data'][0])
        ->toBe(['name' => 'one', 'id' => 1]);
});
