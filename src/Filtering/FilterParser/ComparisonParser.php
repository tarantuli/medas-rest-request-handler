<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Filtering\FilterParser;

use Medas\Core\{
    Attributes\ConfigValue,
    Attributes\PreferredDefault,
    Attributes\Service,
    Interfaces\Serializer
};
use Medas\EntityManager\Selector\{
    Conditions\IsArrayComparison,
    Conditions\WhereContains,
    Conditions\WhereEndsWith,
    Conditions\WhereIs,
    Conditions\WhereIsNot,
    Conditions\WhereIsNotNull,
    Conditions\WhereIsNull,
    Conditions\WhereStartsWith,
    DerivedValues\DerivedValue,
    Element,
    Operants\Property,
    Operants\Value,
    Operants\Values
};
use Medas\Json\StringProtector;
use Medas\RestRequestHandler\{
    ConfigOptions\NullSentinel,
    Exceptions\CannotParseQueryValue,
    Serializers\QueryDataSerializer
};

#[Service]
readonly class ComparisonParser
{
    public function __construct(
        #[PreferredDefault(QueryDataSerializer::class)]
        private Serializer      $serializer,
        private StringProtector $stringProtector,

        #[ConfigValue(NullSentinel::class)]
        private string|null     $nullSentinel,
    )
    {
    }

    /**
     * @param string|null $joinAlias the alias of the join the property is read through, for a property of an entity
     *                               named by its relation ("assignedTo.fullName", PropertyParser)
     */
    public function parse(
        string      $entity,
        string      $name,
        string      $comparisonType,
        string      $value,
        mixed       $type,
        string|null $joinAlias = null,
    ): Element
    {
        $property = Property::c($name, $entity, $joinAlias);

        // A value equal to the null sentinel means "is null" (with the equality
        // operator) or "is not null" (with the not-equal operator), handled here
        // before any type-aware deserialization.
        if ($this->nullSentinel !== null && $value === $this->nullSentinel) {
            return $this->createNullElement($property, $comparisonType, $value);
        }

        if (new \ReflectionClass($comparisonType)->implementsInterface(IsArrayComparison::class)) {
            $element = $this->createArrayValueElement($property, $comparisonType, $value, $type);
        }
        else {
            $element = $this->createSingletonValueElement(
                $property,
                $comparisonType,
                $value,
                $type
            );
        }

        return $element;
    }

    private function createNullElement(Property $property, string $comparisonType, string $value): Element
    {
        $name = $property->name;

        // The null sentinel is only meaningful for equality: contains, ranges,
        // in/not-in etc. against null are nonsensical, so reject them.
        $conditionClass = match ($comparisonType) {
            WhereIs::class => WhereIsNull::class,
            WhereIsNot::class => WhereIsNotNull::class,
            default => throw new CannotParseQueryValue($name, $value),
        };

        // A null check on a non-nullable property can never match, so it's a
        // query mistake rather than a valid empty result.
        $propertyType = new \ReflectionProperty($property->entity, $name)->getType();

        if ($propertyType !== null && !$propertyType->allowsNull()) {
            throw new CannotParseQueryValue($name, $value);
        }

        return new $conditionClass($property);
    }

    private function createArrayValueElement(
        Property $property,
        string   $comparisonType,
        string   $value,
        mixed    $type
    ): Element
    {
        $values = [];

        foreach ($this->parts($value) as $part) {
            $values[] = $this->serializer->unserialize($part, $type);
        }

        return new $comparisonType(
            $property,
            Values::c($values),
        );
    }

    private function createSingletonValueElement(
        Property $property,
        string   $comparisonType,
        string   $value,
        mixed    $type
    ): Element
    {
        $unserializedValue = $this->isTextMatch($comparisonType)
            ? $value
            : $this->serializer->unserialize($value, $type);

        if ($unserializedValue === null) {
            if ($comparisonType === WhereIs::class) {
                $comparisonType = WhereIsNull::class;
            }
            elseif ($comparisonType === WhereIsNot::class) {
                $comparisonType = WhereIsNotNull::class;
            }
        }

        return new $comparisonType(
            $property,
            Value::c($unserializedValue),
        );
    }

    /**
     * A filter on a derived value, such as activeSubscriptionCount.gte=1: compared as the
     * value's expression, its input read with the value's own type.
     */
    public function parseDerived(DerivedValue $derived, string $comparisonType, string $value): Element
    {
        if ($this->nullSentinel !== null && $value === $this->nullSentinel) {
            $conditionClass = match ($comparisonType) {
                WhereIs::class => WhereIsNull::class,
                WhereIsNot::class => WhereIsNotNull::class,
                default => throw new CannotParseQueryValue($derived->name, $value),
            };

            // As for a property: a null check that can never match is a query mistake
            if (!$derived->isNullable) {
                throw new CannotParseQueryValue($derived->name, $value);
            }

            return new $conditionClass($derived);
        }

        if (new \ReflectionClass($comparisonType)->implementsInterface(IsArrayComparison::class)) {
            $values = array_map(
                fn(string $part) => $this->serializer->unserialize($part, $derived->type),
                $this->parts($value)
            );

            return new $comparisonType($derived, Values::c($values));
        }

        $unserializedValue = $this->isTextMatch($comparisonType)
            ? $value
            : $this->serializer->unserialize($value, $derived->type);

        if ($unserializedValue === null && $comparisonType === WhereIs::class) {
            return new WhereIsNull($derived);
        }

        if ($unserializedValue === null && $comparisonType === WhereIsNot::class) {
            return new WhereIsNotNull($derived);
        }

        return new $comparisonType($derived, Value::c($unserializedValue));
    }

    /**
     * The values of a list, "a,b", each decoded on its own (StringProtector): a value with a comma in it is sent
     * encoded, "b64:…", so that it is not split.
     *
     * @return string[]
     */
    private function parts(string $value): array
    {
        return array_map(
            fn(string $part) => $this->stringProtector->decode($part),
            explode(',', $value)
        );
    }

    // A contains, starts-with or ends-with match compares the field as text, so its value
    // stays text whatever the field's type: part of a date or a number is no date or
    // number of its own, and reading it as one would refuse it (#407).
    private function isTextMatch(string $comparisonType): bool
    {
        return in_array(
            $comparisonType,
            [WhereContains::class, WhereStartsWith::class, WhereEndsWith::class],
            true
        );
    }
}
