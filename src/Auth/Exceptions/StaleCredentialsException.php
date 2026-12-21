<?php

declare(strict_types=1);

namespace Mk\Director\Auth\Exceptions;

use Illuminate\Auth\AuthenticationException;

/**
 * La sesión no se abre: entre que el pedido probó quién era y la emisión de los
 * tokens, la contraseña de la cuenta cambió (un reset que se cruzó) o la cuenta
 * se borró.
 *
 * Los endpoints del paquete la traducen a su respuesta de siempre («Credenciales
 * inválidas.», «Desafío inválido o expirado.»). Extiende `AuthenticationException`
 * para que quien llame a `TokenIssuer::issueTokenPair()` por su cuenta conteste
 * 401 y no 500 sin tener que capturarla.
 */
final class StaleCredentialsException extends AuthenticationException {}
