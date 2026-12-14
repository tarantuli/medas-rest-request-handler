<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Handlers;

use Medas\Core\{
    Attributes\ConfigValue,
    Attributes\PreferredDefault,
    Attributes\Service,
    Events\AllowedAccess,
    Interfaces\Serializer
};
use Medas\EntityManager\EntityWithDerivedValues;
use Medas\EntityManager\Exceptions\DerivedValueNameIsAProperty;
use Medas\EntityManager\MetaDataManager;
use Medas\EntityManager\Repository;
use Medas\EntityManager\Selector\{
    Definition,
    DerivedValues\DerivedValue,
    Operants\Property,
    Relations\Relation,
    Selector,
    Sorting\SortBy
};
use Medas\HttpRequestHandler\RequestFactory;
use Medas\RestRequestHandler\{
    ConfigOptions\IncludeQueryName,
    ConfigOptions\SearchQueryName,
    Exceptions\ExtraSelectorHasNoRequiredParameters,
    Exceptions\ReadVoteRefusedSelectedRow,
    Exceptions\UnknownInclude,
    Filtering\SelectorBuilder,
    Interfaces\CollectionIncludes,
    Interfaces\DerivedIncludes,
    Interfaces\EntityNormalizer,
    Responses\CollectionResponse,
    Serializers\QueryDataSerializer,
    Serializers\RestSerializer
};

/**
 * Shared body for a GetCollection route handler. Rather than choosing a
 * single filtering source, it composes one selector from all applicable
 * sources: the generic field filters (field comparisons plus page/sort
 * parsed from the residual query), the search QuerySelector (when the
 * request carries the configured search parameter), and any extra selectors
 * (each applied when its own required parameters are present). Their
 * conditions AND together, their parameters and sorts accumulate, and
 * pagination comes from the residual query - so e.g. ?group=X&query=Y&
 * username=Z filters by all three at once instead of silently keeping one.
 *
 * Extra selectors are matched by the parameter names declared in their own
 * Definition, so a caller never repeats a name the selector already owns.
 * The search QuerySelector stays a separate argument because it alone remaps
 * a configurable external parameter name onto its fixed internal 'query'
 * binding; every other selector's external and internal names are identical.
 *
 * $entityClass and $readVoteClass are passed as class-strings, since they're
 * used differently: $entityClass is just a plain reference SelectorBuilder
 * needs, and $readVoteClass is instantiated fresh per entity
 * (new $readVoteClass($entity)) - it can never be a shared instance, since
 * each one wraps a different entity. The selectors and $normaliser, by
 * contrast, are genuine stateless per-entity services - passed in as
 * already-constructed instances (typed against the common Selector/
 * EntityNormalizer interfaces every concrete one implements), so the calling
 * GetCollection route handler's own DI-constructed instances are used
 * directly, rather than this handler resolving them itself via a service
 * locator.
 */
#[Service]
readonly class GetCollectionHandler
{
    public function __construct(
        private MetaDataManager            $metaDataManager,
        private Repository                 $repository,
        private RequestFactory             $requestFactory,
        private SelectorBuilder            $selectorBuilder,
        private SelectorRequiredParameters $selectorRequiredParameters,

        #[PreferredDefault(QueryDataSerializer::class)]
        private Serializer                 $serializer,

        // For the derived values in the rows, as a normaliser serialises the entity's own
        #[PreferredDefault(RestSerializer::class)]
        private Serializer                 $responseSerializer,

        #[ConfigValue(SearchQueryName::class)]
        private string                     $searchQueryName,

        #[ConfigValue(IncludeQueryName::class)]
        private string                     $includeQueryName,

        // Bound by RestRequestHandlerPackage from the service configuration.
        private bool                       $isDev = false,
    )
    {
    }

    /**
     * @param class-string $entityClass
     * @param class-string $readVoteClass
     * @param Selector[]   $extraSelectors
     * @param CollectionIncludes|null $includes the values a request may ask for by name
     *                                          (?include=a,b); without, any is refused
     */
    public function handle(
        string                  $entityClass,
        string                  $readVoteClass,
        EntityNormalizer        $normalizer,
        Selector|null           $querySelector = null,
        array                   $extraSelectors = [],
        CollectionIncludes|null $includes = null,
    ): CollectionResponse
    {
        $filters = $this->requestFactory->get()->uri->query;

        // Not a filter: taken out before the generic parser sees the query, which would
        // refuse it as an unknown property. Checked before any query runs.
        $includeNames = $this->includeNames($filters, $includes);
        $derivedValues = $this->derivedValues($entityClass, $includes);

        unset($filters[$this->includeQueryName]);

        // Sources are composed, not chosen: gather every selector that
        // applies, the request-argument bindings they need, and the filter
        // names they consume. Whatever names remain build the generic base;
        // the applicable selectors are then folded into it.
        $applicableSelectors = [];
        $arguments = [];
        $consumedNames = [];

        if ($querySelector !== null && array_key_exists($this->searchQueryName, $filters)) {
            $applicableSelectors[] = $querySelector;
            $consumedNames[] = $this->searchQueryName;

            // Remap the configurable external name onto the fixed internal
            // 'query' key every search QuerySelector's Parameter::c('query')
            // binding expects.
            $arguments['query'] = $filters[$this->searchQueryName];

            // A search may take further values of its own, such as the kinds whose
            // translated text matches what was typed; they are bound like an extra
            // selector's parameters.
            $this->bindParameters(
                $querySelector,
                $filters,
                $arguments,
                $consumedNames,
                except: ['query']
            );
        }

        foreach ($extraSelectors as $extraSelector) {
            // A selector's required (non-default) parameters are its gate: it
            // applies only when the request supplies all of them. Without at
            // least one required parameter, it would match every request and
            // shadow both the other sources and the generic path, so that is
            // a misconfiguration rather than a valid "always on" selector.
            $requiredParameterNames = $this->selectorRequiredParameters->find($extraSelector);

            if ($requiredParameterNames === []) {
                throw new ExtraSelectorHasNoRequiredParameters($extraSelector);
            }

            if (array_diff($requiredParameterNames, array_keys($filters)) !== []) {
                continue;
            }

            $applicableSelectors[] = $extraSelector;

            $this->bindParameters($extraSelector, $filters, $arguments, $consumedNames);
        }

        // The consumed names are removed before the generic builder sees the
        // query; the remaining filters still carry page/perPage/multisort and
        // any plain field comparisons, so the base selector already has
        // pagination and client sorting. (A consumed name like 'group' is not
        // a scalar property and would otherwise make the generic parser throw.)
        $residualFilters = array_diff_key($filters, array_flip($consumedNames));
        $selector = $this->selectorBuilder->build($entityClass, $residualFilters, $derivedValues);

        // Fold each applicable selector's conditions, parameters and sorts
        // into the single base Definition. Conditions AND together; sorts
        // append after any client multisort, so a selector's baked-in sort
        // acts as the default ordering when the request specifies none. The
        // slice is left untouched - pagination comes from the residual query
        // alone, so a selector cannot override it.
        foreach ($applicableSelectors as $applicableSelector) {
            $source = $applicableSelector->definition();

            $selector->definition()->add(
                ...$this->newRelations($selector->definition()->relations, $source->relations),
                ...$source->conditions,
                ...$source->parameters,
                ...$source->sorts,
            );
        }

        // Selected only when asked for: a sort or filter on one writes its expression itself
        foreach ($includeNames as $name) {
            if (array_key_exists($name, $derivedValues)) {
                $selector->definition()->add($derivedValues[$name]);
            }
        }

        $this->addIdTieBreaker($selector->definition(), $entityClass);

        $rows = $this->repository->fetchWithDerivedValues($selector, $arguments);
        $totalCount = $this->repository->fetchCount($selector, $arguments) ?? count($rows);

        foreach ($rows as $i => $row) {
            $vote = dispatch(new $readVoteClass($row->entity));

            if ($vote->allowedAccess !== AllowedAccess::Allowed) {
                // The query should not have selected it: it was counted and took a
                // place on the page. Loud in development, so a missing ownership
                // filter fails its tests; production still just leaves it out.
                if ($this->isDev) {
                    throw new ReadVoteRefusedSelectedRow($entityClass, $readVoteClass);
                }

                unset($rows[$i]);
            }
        }

        $rows = array_values($rows);
        $entities = array_map(fn(EntityWithDerivedValues $row) => $row->entity, $rows);
        $included = $this->included($rows, $includes, $includeNames, $derivedValues);

        $entities = array_map(
            fn($entity)
                => $this->withIncludes(
                    $normalizer->normalizeAndSerialize($entity),
                    $entity,
                    $includeNames,
                    $included
                ),
            $entities
        );

        return new CollectionResponse($entities, $totalCount);
    }

    /** @return list<string> */
    private function includeNames(array $filters, CollectionIncludes|null $includes): array
    {
        $value = $filters[$this->includeQueryName] ?? '';

        $names = array_values(array_filter(
            array_map('trim', explode(',', (string) $value)),
            fn($name) => $name !== ''
        ));

        $offered = $includes?->names() ?? [];

        foreach ($names as $name) {
            if (!in_array($name, $offered, true)) {
                throw new UnknownInclude($name, $offered);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The derived values the includes offer, by name: names() is the gate, for these as for
     * the others.
     *
     * @return array<string, DerivedValue>
     */
    private function derivedValues(string $entityClass, CollectionIncludes|null $includes): array
    {
        if (!$includes instanceof DerivedIncludes) {
            return [];
        }

        $offered = $includes->names();
        $metaData = $this->metaDataManager->get($entityClass);
        $derivedValues = [];

        foreach ($includes->derivedValues() as $derivedValue) {
            // A filter or sort on the name would otherwise silently mean the derived value
            if ($metaData->property($derivedValue->name, ignoreUnknownProperties: true) !== null) {
                throw new DerivedValueNameIsAProperty($entityClass, $derivedValue->name);
            }

            if (in_array($derivedValue->name, $offered, true)) {
                $derivedValues[$derivedValue->name] = $derivedValue;
            }
        }

        return $derivedValues;
    }

    // Binds every parameter the selector declares that the request supplies; the
    // parameter processor fills defaults for any optional ones left out.
    private function bindParameters(
        Selector $selector,
        array    $filters,
        array    &$arguments,
        array    &$consumedNames,
        array    $except = [],
    ): void
    {
        foreach ($selector->definition()->parameters as $parameter) {
            if (in_array($parameter->name, $except, true) || !array_key_exists($parameter->name, $filters)) {
                continue;
            }

            $consumedNames[] = $parameter->name;

            // A parameter that declares a type has its raw request string deserialized
            // into that type (e.g. a uuid string into a Uuid), the same way generic field
            // filters are parsed; an untyped parameter is passed through as-is.
            $arguments[$parameter->name] = $parameter->type !== null
                ? $this->serializer->unserialize($filters[$parameter->name], $parameter->type)
                : $filters[$parameter->name];
        }
    }

    /**
     * A selector's joins come along with its conditions, which may well name a
     * joined entity's property (a search on an order's tenant name, say). A join
     * the base already has (from a dotted filter on the same entity) is left out,
     * as joining the same table twice would make its columns ambiguous.
     *
     * @param Relation[] $existing
     * @param Relation[] $relations
     *
     * @return Relation[]
     */
    private function newRelations(array $existing, array $relations): array
    {
        $new = [];

        foreach ($relations as $relation) {
            // Loose comparison on purpose: two joins are the same when their
            // target and properties are, whichever instance holds them.
            if (!in_array($relation, [...$existing, ...$new])) {
                $new[] = $relation;
            }
        }

        return $new;
    }

    /**
     * Rows that sort the same have no order of their own, so the database may return
     * them differently per page and a row can move between pages, or show on two. The
     * id, last, makes the order total. Without any sort the list keeps the database's
     * order, as before.
     */
    private function addIdTieBreaker(Definition $definition, string $entityClass): void
    {
        if ($definition->sorts === []) {
            return;
        }

        $idProperty = $this->metaDataManager->get($entityClass)->idProperty->name;

        foreach ($definition->sorts as $sort) {
            if ($sort->operant instanceof Property
                    && $sort->operant->name === $idProperty
                    && in_array($sort->operant->entity, [null, $entityClass], true)) {
                return;
            }
        }

        $definition->add(SortBy::c(Property::c($idProperty)));
    }

    /**
     * Per row id, the value of every name asked for: the derived values from the rows
     * themselves, the others from values().
     *
     * @param EntityWithDerivedValues[]   $rows
     * @param list<string>                $names
     * @param array<string, DerivedValue> $derivedValues
     *
     * @return array<string, array<string, mixed>>
     */
    private function included(
        array                   $rows,
        CollectionIncludes|null $includes,
        array                   $names,
        array                   $derivedValues
    ): array
    {
        if ($names === []) {
            return [];
        }

        $otherNames = array_values(array_diff($names, array_keys($derivedValues)));

        $included = $otherNames === []
            ? []
            : $includes->values(
                array_map(fn(EntityWithDerivedValues $row) => $row->entity, $rows),
                $otherNames
            );

        foreach ($rows as $row) {
            foreach ($row->values as $name => $value) {
                $included[(string) $row->entity->id()][$name] = $this->responseSerializer->serialize($value);
            }
        }

        return $included;
    }

    // Every name asked for is present on every row, null where the includes gave no
    // value, so a client can tell "asked for and empty" from "not asked for".
    private function withIncludes(array $data, object $entity, array $names, array $included): array
    {
        if ($names === []) {
            return $data;
        }

        $values = $included[(string) $entity->id()] ?? [];

        foreach ($names as $name) {
            $data[$name] = $values[$name] ?? null;
        }

        return $data;
    }
}
