<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Filtering\FilterParser;

use Medas\Core\{Attributes\Service, Types\Collection};
use Medas\EntityManager\MetaDataManager;
use Medas\EntityManager\Selector\Relations\LeftJoin;
use Medas\RestRequestHandler\Exceptions\FilterOnUnrelatedEntity;

/**
 * A filter on a property of another entity ("subscriptions.tenant") needs that entity
 * joined, through the property of the filtered entity that refers to it.
 *
 * Left joins: a row without a related one stays in the list, sorted as having no
 * value, where an inner join left it out altogether (a task without an assignee,
 * sorted on the assignee's name). A filter on the related value still leaves it out,
 * as null compares as nothing.
 */
#[Service]
readonly class ReferencedEntitiesHandler
{
    public function __construct(
        private MetaDataManager $metaDataManager,
    )
    {
    }

    public function handle(Job $job): void
    {
        foreach (array_keys($job->referencedEntities) as $referencedEntity) {
            // A dotted filter naming the filtered entity's own store needs no join.
            if ($referencedEntity === $job->entity) {
                continue;
            }

            $job->elements[] = LeftJoin::c(
                $referencedEntity,
                $this->referringProperty($job->entity, $referencedEntity),
                $this->idPropertyName($referencedEntity),
            );
        }

        // Each under the relation's own name, so two relations to the same entity are two joins
        foreach ($job->joinedRelations as $relation => $relatedEntity) {
            $job->elements[] = LeftJoin::c(
                $relatedEntity,
                $relation,
                $this->idPropertyName($relatedEntity),
                $relation,
            );
        }
    }

    /** @throws FilterOnUnrelatedEntity */
    private function referringProperty(string $entity, string $referencedEntity): string
    {
        $referringProperties = [];

        foreach ($this->metaDataManager->get($entity)->properties as $property) {
            if (!$property->type instanceof Collection && in_array($referencedEntity, $property->phpTypes, true)) {
                $referringProperties[] = $property->name;
            }
        }

        // With none there is nothing to join on; with several, which one is meant is a guess: the
        // relation property names it ("assignedTo.fullName")
        if (count($referringProperties) !== 1) {
            throw new FilterOnUnrelatedEntity(
                $entity,
                $referencedEntity,
                count($referringProperties)
            );
        }

        return $referringProperties[0];
    }

    private function idPropertyName(string $entity): string
    {
        return $this->metaDataManager->get($entity)->idProperty->name;
    }
}
