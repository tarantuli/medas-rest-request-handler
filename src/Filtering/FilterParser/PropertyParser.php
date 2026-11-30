<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Filtering\FilterParser;

use Medas\Core\{Attributes\Service, Types\Relation};
use Medas\EntityManager\EntityClassFinder;
use Medas\EntityManager\Exceptions\ClassIsNotAnEntity;
use Medas\EntityManager\MetaDataManager;
use Medas\EntityManager\Selector\Operants\Property;

/**
 * The property a filter or a sort names, the same check for both: one of the entity's
 * own, "name", or one of another entity. That entity is named either by the relation
 * property that refers to it, "assignedTo.fullName", or by its store, "products.name";
 * either marks it to be joined in (ReferencedEntitiesHandler). A relation property
 * goes first, as it says which of several relations to the same entity is meant.
 *
 * Null when the name is no property of the entity it refers to, also when no entity has
 * the store it names, and when the caller may not have that entity joined (JoinGuard).
 * The caller then refuses the query part with CannotParseQueryValue (400), so an
 * unknown name never reaches the database as an unknown column, and a restricted
 * entity's values cannot be found out by filtering or sorting on them.
 */
#[Service]
readonly class PropertyParser
{
    public function __construct(
        private EntityClassFinder $entityClassFinder,
        private JoinGuard         $joinGuard,
        private MetaDataManager   $metaDataManager,
    )
    {
    }

    public function parse(Job $job, string $name): Property|null
    {
        if (!str_contains($name, '.')) {
            return $this->propertyOf($job->entity, $name);
        }

        // Split at the first dot only, so "products.name.x" is refused rather than read
        // as "products.name"
        [$prefix, $name] = explode('.', $name, 2);
        $relatedEntity = $this->relatedEntity($job->entity, $prefix);

        if ($relatedEntity !== null) {
            return $this->propertyThroughRelation($job, $prefix, $relatedEntity, $name);
        }

        $entity = $this->entityClassFinder->getByStore($prefix)?->className;

        if ($entity === null || ($entity !== $job->entity && !$this->joinGuard->allows($entity))) {
            return null;
        }

        $property = $this->propertyOf($entity, $name);

        if ($property !== null) {
            $job->referencedEntities[$entity] = true;
        }

        return $property;
    }

    // The entity a property of the entity refers to, if it is a relation to an entity (not a collection, nor an enum)
    private function relatedEntity(string $entity, string $propertyName): string|null
    {
        if ($entity === '' || !property_exists($entity, $propertyName)) {
            return null;
        }

        try {
            $type = $this->metaDataManager->get($entity)->property($propertyName, true)?->type;
        }
        catch (ClassIsNotAnEntity) {
            return null;
        }

        if (!$type instanceof Relation || enum_exists($type->entity)) {
            return null;
        }

        return $type->entity;
    }

    // Joined under the relation's own name, so that two relations to the same entity are two joins
    private function propertyThroughRelation(Job $job, string $relation, string $entity, string $name): Property|null
    {
        if (!$this->joinGuard->allows($entity) || !property_exists($entity, $name)) {
            return null;
        }

        $job->joinedRelations[$relation] = $entity;

        return Property::c($name, $entity, $relation);
    }

    private function propertyOf(string $entity, string $name): Property|null
    {
        if ($entity !== '' && !property_exists($entity, $name)) {
            return null;
        }

        return Property::c($name, $entity);
    }
}
