<?php

declare(strict_types=1);

namespace Mk\Director\Auth\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rechaza una contraseña con el carácter nulo.
 *
 * bcrypt corta ahí: al guardarla da un 500, y al entrar acepta la contraseña
 * correcta seguida de un nulo y cualquier otra cosa.
 */
class NoNullCharacter implements ValidationRule
{
    /**
     * Laravel se saltea una regla común si `trim()` deja vacío el valor, y
     * `trim()` también saca los nulos: `"\0"` llegaría a bcrypt.
     */
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && str_contains($value, "\0")) {
            $fail('La contraseña tiene caracteres que no se aceptan.');
        }
    }
}
