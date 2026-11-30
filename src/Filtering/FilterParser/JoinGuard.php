<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Filtering\FilterParser;

use Medas\Core\Attributes\Service;
use Medas\EntityManager\{Interfaces\GuardsJoins, MetaDataManager};

/**
 * Whether the caller may have an entity joined in, to filter or sort on its properties: not when one of its ownership
 * filters refuses it (GuardsJoins). The listed rows are the caller's to read, the joined ones need not be; a filter
 * or sort on them would reveal their values one comparison at a time (#408).
 */
#[Service]
readonly class JoinGuard
{
    public function __construct(
        private MetaDataManager $metaDataManager,
    )
    {
    }

    public function allows(string $entity): bool
    {
        foreach ($this->metaDataManager->get($entity)->ownershipFilters as $className) {
            $filter = service($className);

            if ($filter instanceof GuardsJoins && !$filter->allowsJoins()) {
                return false;
            }
        }

        return true;
    }
}
