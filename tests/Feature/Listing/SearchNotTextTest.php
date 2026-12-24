<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Mk\Director\Auth\Models\AuthUser;
use Mk\Director\Controllers\SmartController;
use Mk\Director\Tests\Concerns\BootsHttpApp;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * `?q[]=a` (or `?search[]=a`) lists without searching: it answered 500
 * (`strlen(): Argument #1 must be of type string, array given`).
 */
uses(MkLaravelTestCase::class, BootsHttpApp::class);

final class SearchTextAdmin extends AuthUser
{
    protected $table = 'search_text_admins';

    protected $guarded = [];

    public function getAuthScope(): string
    {
        return 'admin';
    }
}

final class SearchTextItem extends Model
{
    protected $table = 'search_text_items';

    protected $fillable = ['name'];

    public $timestamps = false;
}

final class SearchTextController extends SmartController
{
    protected array $mkConfig = [
        'model' => SearchTextItem::class,
        'searchable' => ['name'],
        'features' => ['authorize_with_policy' => false],
    ];
}

function searchTextNames(array $query): array
{
    $request = Request::create('/x', 'GET', $query);
    app()->instance('request', $request);

    return array_column(app(SearchTextController::class)->index($request)->getData(true)['data'], 'name');
}

beforeEach(function () {
    $this->bootHttpApp(SearchTextAdmin::class, [
        'tenant' => ['enabled' => false],
        'features' => ['auto_cache' => false, 'authorize_with_policy' => false],
    ]);

    Schema::create('search_text_items', function ($t) {
        $t->id();
        $t->string('name');
    });
    SearchTextItem::create(['name' => 'first']);
    SearchTextItem::create(['name' => 'second']);
});

afterEach(fn () => $this->tearDownHttpApp());

test('🔴 a search that is not a text lists everything', function (string $param, mixed $value) {
    expect(searchTextNames([$param => $value]))->toEqualCanonicalizing(['first', 'second']);
})->with(['q', 'search'])->with([
    'a list' => [['second']],
    'a map' => [['x' => ['second']]],
    'empty' => [''],
]);

test('a text still searches', function (string $param) {
    expect(searchTextNames([$param => 'second']))->toBe(['second']);
})->with(['q', 'search']);
