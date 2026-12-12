<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Mk\Director\Tenancy\HasTenantScope;
use Mk\Director\Tenancy\TenantContext;
use Mk\Director\Tests\Concerns\UsesDatabase;
use Mk\Director\Tests\MkLaravelTestCase;

/**
 * AL CREAR, LA COLUMNA DEL TENANT SE LLENA DESDE EL CONTEXTO.
 *
 * Un modelo con `HasTenantScope` filtraba sus lecturas por el tenant del
 * {@see TenantContext}, pero al crear nadie llenaba la columna: el controller
 * tenía que copiar el tenant a mano o la fila nacía sin dueño (y el propio
 * scope la escondía después). Ahora el trait la llena en `creating`, con tres
 * límites que se miden acá:
 *  - sólo si el modelo optó y la tenencia está prendida (los mismos guards
 *    que registran el scope);
 *  - sólo si la columna vino vacía: un valor explícito nunca se pisa;
 *  - sólo si el contexto tiene un tenant: sin tenant no hace nada (el
 *    strict / fail_closed se resuelven en otro lado).
 *
 * Sobre sqlite real: lo que se afirma es la fila guardada, no el atributo en
 * memoria.
 */
uses(MkLaravelTestCase::class, UsesDatabase::class);

beforeEach(function () {
    $this->setUpDatabase();

    $this->schema()->create('tenant_fill_rows', function ($t) {
        $t->id();
        $t->string('tenant_id')->nullable();
        $t->string('client_id')->nullable();
        $t->string('name');
    });

    config(['mk_director.tenant.enabled' => true]);
    app()->instance(TenantContext::class, new TenantContext);
});

afterEach(function () {
    $this->tearDownDatabase();
});

/** Opted-in model, default column `tenant_id`. */
class TenantFillRow extends Model
{
    use HasTenantScope;

    protected static bool $usesTenant = true;

    protected $table = 'tenant_fill_rows';

    protected $guarded = [];

    public $timestamps = false;
}

/** Opted-in model with the column overridden to `client_id`. */
class TenantFillClientRow extends Model
{
    use HasTenantScope;

    protected static bool $usesTenant = true;

    protected $table = 'tenant_fill_rows';

    protected $guarded = [];

    public $timestamps = false;

    public function getTenantKey(): string
    {
        return 'client_id';
    }
}

/** Uses the trait but did NOT opt in. */
class TenantFillNotOptedRow extends Model
{
    use HasTenantScope;

    protected $table = 'tenant_fill_rows';

    protected $guarded = [];

    public $timestamps = false;
}

/** Raw row as stored, bypassing every model and scope. */
function tenantFillStored(int $id): object
{
    return app('db')->connection('testing')->table('tenant_fill_rows')->find($id);
}

test('fills tenant_id from the context on create', function () {
    app(TenantContext::class)->set('t-42');

    $row = TenantFillRow::create(['name' => 'a']);

    expect(tenantFillStored($row->id)->tenant_id)->toBe('t-42');
});

test('an explicit value is never overwritten', function () {
    app(TenantContext::class)->set('t-42');

    $row = TenantFillRow::create(['name' => 'a', 'tenant_id' => 't-7']);

    expect(tenantFillStored($row->id)->tenant_id)->toBe('t-7');
});

test('an empty string counts as empty and is filled', function () {
    app(TenantContext::class)->set('t-42');

    $row = TenantFillRow::create(['name' => 'a', 'tenant_id' => '']);

    expect(tenantFillStored($row->id)->tenant_id)->toBe('t-42');
});

test('does nothing without a tenant in the context', function () {
    $row = TenantFillRow::create(['name' => 'a']);

    expect(tenantFillStored($row->id)->tenant_id)->toBeNull();
});

test('does nothing when the model did not opt in', function () {
    app(TenantContext::class)->set('t-42');

    $row = TenantFillNotOptedRow::create(['name' => 'a']);

    expect(tenantFillStored($row->id)->tenant_id)->toBeNull();
});

test('does nothing when tenancy is disabled in config', function () {
    config(['mk_director.tenant.enabled' => false]);
    app(TenantContext::class)->set('t-42');

    $row = TenantFillRow::create(['name' => 'a']);

    expect(tenantFillStored($row->id)->tenant_id)->toBeNull();
});

test('uses getTenantKey() when the model overrides it', function () {
    app(TenantContext::class)->set('t-42');

    $row = TenantFillClientRow::create(['name' => 'a']);

    $stored = tenantFillStored($row->id);
    expect($stored->client_id)->toBe('t-42');
    expect($stored->tenant_id)->toBeNull();
});

test('works inside TenantContext::run() (a job or command creating a row)', function () {
    $id = app(TenantContext::class)->run('t-job', fn () => TenantFillRow::create(['name' => 'job'])->id);

    expect(tenantFillStored($id)->tenant_id)->toBe('t-job');
    // run() put the context back: the next create outside it is not filled.
    expect(tenantFillStored(TenantFillRow::create(['name' => 'after'])->id)->tenant_id)->toBeNull();
});

test('only fills on create: an update keeps the stored tenant', function () {
    $row = TenantFillRow::create(['name' => 'a', 'tenant_id' => 't-7']);
    $row->tenant_id = null;

    app(TenantContext::class)->run('t-42', fn () => $row->save());

    expect(tenantFillStored($row->id)->tenant_id)->toBeNull();
});
