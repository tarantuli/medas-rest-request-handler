<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Exceptions;

use Medas\HttpRequestHandler\Exceptions\BadRequest;

/**
 * A create gives a value to a property that cannot be written on creation: one the
 * entity only shows (a number it hands out itself, say) or one writable on update
 * only. Refused for the whole request rather than skipped, so the client learns that
 * its value was not used. The value a new entity has anyway, its default, is not a
 * value of the client's own, and is accepted.
 */
class PropertyCannotBeSet extends BadRequest
{
    public function __construct(string $entity, string $field)
    {
        // The short class name, as in EntityNotFound.
        parent::__construct(substr(strrchr('\\' . $entity, '\\'), 1), $field);
    }

    public function pattern(): string
    {
        return 'the %s field %s cannot be set';
    }
}
