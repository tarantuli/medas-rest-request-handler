<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Filtering\FilterParser;

use Medas\EntityManager\Selector\DerivedValues\DerivedValue;

class Job
{
    public int $page = 1;
    public int $pageSize;
    public array $elements = [];

    // Entities named by their store ("accounts.fullName"), by class
    public array $referencedEntities = [];

    // Entities named by the relation property that refers to them ("assignedTo.fullName"): the related entity's
    // class, by property
    public array $joinedRelations = [];

    /**
     * @param array<string, DerivedValue> $derivedValues the names a filter or sort may name
     *                                                  beside the entity's properties
     */
    public function __construct(
        public string $entity,
        public array  $derivedValues = [],
    )
    {
    }
}
