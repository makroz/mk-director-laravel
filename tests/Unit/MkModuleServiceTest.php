<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Mk\Director\Contracts\MkModuleServiceInterface;
use Mk\Director\Services\MkModuleService;

/**
 * `MkModuleService` es la base de un service de módulo: los 11 hooks de
 * `MkModuleServiceInterface` como passthrough, para sobreescribir sólo el que hace falta.
 *
 * 🔴 Sin ella cada service los escribía a mano, y el que `mk:module` generaba ni
 * siquiera cargaba: declaraba 2 de los 11, uno con `void` contra `mixed`.
 */
test('sin sobreescribir nada, cada hook devuelve lo que recibió', function () {
    $service = new class extends MkModuleService {};
    $request = Request::create('/');
    $model = new class extends Model {};
    $query = new stdClass;

    expect($service)->toBeInstanceOf(MkModuleServiceInterface::class)
        ->and($service->beforeCreate($request, ['a' => 1]))->toBe(['a' => 1])
        ->and($service->afterCreate($request, $model, []))->toBeNull()
        ->and($service->beforeUpdate($request, 'uuid', ['a' => 1]))->toBe(['a' => 1])
        ->and($service->afterUpdate($request, $model, [], 7))->toBeNull()
        ->and($service->beforeDelete($request, $model, 7))->toBeTrue()
        ->and($service->afterDelete($request, $model, 7))->toBeNull()
        ->and($service->beforeList($request, $model))->toBe($model)
        ->and($service->afterList($request, [1, 2], 2))->toBe([1, 2])
        ->and($service->setExtraData($request, [1, 2]))->toBe([])
        ->and($service->beforeSearch($request, $query))->toBe($query)
        ->and($service->beforeShow($request, $model))->toBe($model);
});

test('🔴 el service que genera `mk:module` carga y cumple la interfaz', function () {
    $stub = (string) file_get_contents(__DIR__.'/../../src/Stubs/service.stub');
    $code = str_replace(['{{ModuleName}}', '{{moduleNameLower}}'], ['StubProbe', 'stubprobe'], $stub);

    eval('namespace App\Modules\StubProbe\Contracts; interface StubProbeRepositoryInterface {}');
    eval('namespace App\Modules\StubProbe\DTOs; class StubProbeData {}');
    eval('namespace App\Modules\StubProbe\Models; class StubProbe extends \Illuminate\Database\Eloquent\Model {}');
    eval(preg_replace('/^<\?php/', '', $code));

    expect(is_subclass_of('App\Modules\StubProbe\Services\StubProbeService', MkModuleServiceInterface::class))->toBeTrue();
});
