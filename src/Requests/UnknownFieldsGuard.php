<?php

declare(strict_types=1);

namespace Medas\RestRequestHandler\Requests;

use Medas\Core\{Attributes\PreferredDefault, Attributes\Service, Interfaces\Serializer};
use Medas\EntityManager\{MetaData, MetaDataManager};
use Medas\RestRequestHandler\{
    Exceptions\PropertyCannotBeSet,
    Exceptions\UnknownField,
    Serializers\RestSerializer
};

/**
 * Refuses a create whose body holds a field the entity does not know, or a value for a
 * property that cannot be written on creation. Either used to be skipped, which left
 * the client believing it was stored.
 *
 * Run it on the raw request body, before anything is applied. Known are the entity's
 * readable and writable fields, computed ones included, and the fields given in
 * $alsoAccepted: those a controller applies itself, and those a normalizer adds to its
 * output. A property that is readable but not writable on creation may be sent with the
 * value a new entity has anyway, its default, so a client may send a form's defaults;
 * an empty list for a collection, which a new entity starts with, is accepted the same
 * way; any other value is refused (PropertyCannotBeSet). Not checked that way are the id,
 * the timestamps and fields backed by a method, which have no value to compare with.
 *
 * An update runs checkKnown() only, through FixedPropertiesGuard, which compares a
 * fixed field with the stored value instead of the default.
 */
#[Service]
readonly class UnknownFieldsGuard
{
    public function __construct(
        private MetaDataManager $metaDataManager,

        #[PreferredDefault(RestSerializer::class)]
        private Serializer      $serializer,
    )
    {
    }

    /**
     * The check for a create.
     *
     * @param class-string $className
     * @param array $body The request body as sent, keyed by field name.
     * @param string[] $alsoAccepted Field names that are not the entity's but are expected.
     */
    public function check(string $className, array $body, array $alsoAccepted = []): void
    {
        $this->checkKnown($className, $body, $alsoAccepted);

        $metaData = $this->metaDataManager->get($className);

        foreach ($this->notSettableOnCreate($metaData) as $name => $source) {
            if (!array_key_exists($name, $body) || in_array($name, $alsoAccepted, true)) {
                continue;
            }

            $property = $metaData->property($source, ignoreUnknownProperties: true);

            if ($property === null
                    || $property->isId
                    || $property->isCreationTimestamp
                    || $property->isModificationTimestamp) {
                continue;
            }

            if (!$this->isDefaultValue($property, $body[$name])) {
                throw new PropertyCannotBeSet($className, $name);
            }
        }
    }

    /**
     * The fields a client can see or send that a create may not set, as field name =>
     * property name. Fields backed by a method are left out.
     *
     * @return array<string, string>
     */
    private function notSettableOnCreate(MetaData $metaData): array
    {
        $fields = [];
        $settable = [];

        foreach ($metaData->writableFields as $field) {
            if ($field->onCreate) {
                $settable[$field->name] = true;
            }
            elseif (!$field->isMethod) {
                $fields[$field->name] = $field->source;
            }
        }

        foreach ($metaData->readableFields as $field) {
            if (!$field->isMethod) {
                $fields[$field->name] ??= $field->source;
            }
        }

        return array_diff_key($fields, $settable);
    }

    // Compared as the API shows them, as FixedPropertiesGuard compares with the stored
    // value. A collection starts empty on a new entity (CollectionInitializer); another
    // property without a default has no value a client could be echoing.
    private function isDefaultValue(MetaData\Property $property, mixed $sent): bool
    {
        if ($property->collectionClass !== null) {
            return $sent === [];
        }

        if (!$property->hasDefault) {
            return false;
        }

        $sent = $this->serializer->unserialize($sent, $property->type);

        return $this->serializer->serialize($sent) === $this->serializer->serialize($property->default);
    }

    /**
     * Only whether the entity knows every field, for a create or an update.
     *
     * @param class-string $className
     * @param array $body The request body as sent, keyed by field name.
     * @param string[] $alsoAccepted Field names that are not the entity's but are expected.
     */
    public function checkKnown(string $className, array $body, array $alsoAccepted = []): void
    {
        $metaData = $this->metaDataManager->get($className);
        $known = array_fill_keys($alsoAccepted, true);

        foreach ([...$metaData->readableFields, ...$metaData->writableFields] as $field) {
            $known[$field->name] = true;
        }

        foreach (array_keys($body) as $name) {
            if (!isset($known[$name])) {
                throw new UnknownField($className, (string) $name);
            }
        }
    }
}
