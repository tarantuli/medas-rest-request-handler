<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Exceptions;

use Medas\HttpRequestHandler\Exceptions\BadRequest;

/**
 * A request gives an enum-typed value that is none of the enum's cases. A bad request:
 * the client sent it, so it must hear about it rather than get a server error.
 */
class InvalidEnumValue extends BadRequest
{
    public function __construct(string $enum, mixed $value)
    {
        // The short class name, as in RelatedEntityNotFound; the value as the client sent it
        parent::__construct(
            substr(strrchr('\\' . $enum, '\\'), 1),
            is_string($value) ? $value : json_encode($value)
        );
    }

    public function pattern(): string
    {
        return '%s has no case %s';
    }
}
