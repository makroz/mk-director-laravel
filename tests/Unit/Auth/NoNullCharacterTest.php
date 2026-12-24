<?php

declare(strict_types=1);

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Mk\Director\Auth\Rules\NoNullCharacter;

/** @param  array<string, mixed>  $data */
function passwordPasses(array $data): bool
{
    $rules = ['password' => ['sometimes', 'nullable', 'string', new NoNullCharacter, 'min:8', 'max:255']];

    return (new Factory(new Translator(new ArrayLoader, 'en')))->make($data, $rules)->passes();
}

it('rechaza un nulo, también cuando el resto del valor está en blanco', function (string $password) {
    expect(passwordPasses(['password' => $password]))->toBeFalse();
})->with([
    'en el medio' => ["long\0enough"],
    'solo' => ["\0"],
    'ocho nulos' => [str_repeat("\0", 8)],
    'entre espacios' => [" \0 "],
]);

it('deja pasar un valor sin nulo, uno null y un campo que no vino', function (array $data) {
    expect(passwordPasses($data))->toBeTrue();
})->with([
    'buena' => [['password' => 'long-enough']],
    'null' => [['password' => null]],
    'vacía' => [['password' => '']],
    'ausente' => [[]],
]);
