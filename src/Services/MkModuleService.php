<?php

declare(strict_types=1);

namespace Mk\Director\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Mk\Director\Contracts\MkModuleServiceInterface;

/**
 * Base de un service de módulo: los 11 hooks de `MkModuleServiceInterface` como
 * passthrough. El service del módulo la extiende y sobreescribe sólo el hook que
 * necesita; qué hace cada uno y cuándo corre está en la interfaz.
 *
 * 🔴 Los `after*` devuelven `null` a propósito: el tipo es `mixed`, no `void`, y
 * un cuerpo sin `return` es un `TypeError` apenas el hook dispara.
 */
abstract class MkModuleService implements MkModuleServiceInterface
{
    public function beforeCreate(Request $request, array $input): array
    {
        return $input;
    }

    public function afterCreate(Request $request, Model $model, array $input): mixed
    {
        return null;
    }

    public function beforeUpdate(Request $request, string|int $id, array $input): array
    {
        return $input;
    }

    public function afterUpdate(Request $request, Model $model, array $input, string|int $id): mixed
    {
        return null;
    }

    public function beforeDelete(Request $request, Model $model, string|int $id): bool
    {
        return true;
    }

    public function afterDelete(Request $request, Model $model, string|int $id): mixed
    {
        return null;
    }

    public function beforeList(Request $request, $query)
    {
        return $query;
    }

    public function afterList(Request $request, $data, int $total)
    {
        return $data;
    }

    public function setExtraData(Request $request, $data): array
    {
        return [];
    }

    public function beforeSearch(Request $request, $query)
    {
        return $query;
    }

    public function beforeShow(Request $request, Model $model): Model
    {
        return $model;
    }
}
