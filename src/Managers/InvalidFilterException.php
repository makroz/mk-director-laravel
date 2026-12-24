<?php

declare(strict_types=1);

namespace Mk\Director\Managers;

use InvalidArgumentException;

/**
 * A list filter that cannot be read: an operator that does not exist
 * (`?filter[status][]=1`, `?filter[age][gt3]=18`) or a list as its value.
 * `CRUDSmart` answers it as a 422 on `filter`.
 */
final class InvalidFilterException extends InvalidArgumentException {}
