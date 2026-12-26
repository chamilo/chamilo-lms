<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Type\OracleStringType;
use Chamilo\CoreBundle\Doctrine\Type\OracleTextType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\FieldMapping;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Oracle (beta) only: the string and text fields of the entities read a NULL back as the empty string, because Oracle
 * cannot tell the two apart and those entities declare plain strings (OracleStringType, OracleTextType). The "string" type
 * itself is left alone: the ORM reads the result of IDENTITY(), of the aggregates and of the other functions as
 * "string", and a NULL there has to stay NULL. It does nothing on any other platform.
 *
 * The fields whose type a Gedmo extension checks keep the plain type (those with one of the attributes in
 * GEDMO_CHECKED_ATTRIBUTES, and those such an attribute names, like the "title" of a Slug). Gedmo checks the type of
 * each of them against a list of its own, and it does it again, without a cache of its own, whenever the metadata
 * comes from Doctrine's metadata cache instead of from the mapping: the cached metadata holds the types as this
 * listener left them, so a remapped field would be refused on every request after the first one. Such a field is
 * never NULL in practice (a title that is the source of a slug or of a path, a slug, a position). The extensions that
 * check no type (Translatable, Loggable, SoftDeleteable) do not matter here: their fields keep the conversion.
 */
// After the Gedmo listeners (priority 0), which check that their fields are of the type "string" and the like.
#[AsDoctrineListener(event: Events::loadClassMetadata, priority: -100)]
final class OracleEntityTypesListener
{
    /**
     * The attributes of Gedmo whose extension checks the type of the field (the namespace is added).
     */
    private const GEDMO_CHECKED_ATTRIBUTES = [
        'Slug', 'TreePath', 'TreePathSource', 'TreeParent', 'TreeLeft', 'TreeRight', 'TreeLevel', 'TreeRoot',
        'SortablePosition', 'SortableGroup', 'Timestampable', 'Blameable', 'IpTraceable',
    ];

    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        if (!$args->getEntityManager()->getConnection()->getDatabasePlatform() instanceof OraclePlatform) {
            return;
        }

        $metadata = $args->getClassMetadata();
        $types = [Types::STRING => OracleStringType::NAME, Types::TEXT => OracleTextType::NAME];
        $readByGedmo = $this->fieldsReadByGedmo($metadata);
        foreach ($metadata->fieldMappings as $mapping) {
            if (isset($types[$mapping->type])
                && !isset($readByGedmo[$mapping->fieldName])
                && !$this->canHoldNull($metadata, $mapping)
            ) {
                $mapping->type = $types[$mapping->type];
            }
        }
    }

    /**
     * A field that is nullable in the mapping and in the class keeps its NULL, as on the other databases. Not when its
     * getter promises a string: an '' the code saved comes back as NULL on Oracle, and the getter would fail on it.
     */
    private function canHoldNull(ClassMetadata $metadata, FieldMapping $mapping): bool
    {
        if (true !== $mapping->nullable) {
            return false;
        }

        $class = $mapping->declared ?? $metadata->getName();

        try {
            $type = (new ReflectionProperty($class, $mapping->fieldName))->getType();
        } catch (ReflectionException) {
            return false;
        }

        $getter = 'get'.ucfirst($mapping->fieldName);
        $returned = method_exists($metadata->getName(), $getter)
            ? (new ReflectionMethod($metadata->getName(), $getter))->getReturnType()
            : null;

        return null !== $type && $type->allowsNull() && (null === $returned || $returned->allowsNull());
    }

    /**
     * @return array<string, true> the names of the fields that carry an attribute of Gedmo that checks the type, or that one names
     */
    private function fieldsReadByGedmo(ClassMetadata $metadata): array
    {
        $fields = [];
        foreach ($metadata->fieldMappings as $mapping) {
            try {
                $property = new ReflectionProperty($mapping->declared ?? $metadata->getName(), $mapping->fieldName);
            } catch (ReflectionException) {
                continue; // a field of an embedded object
            }

            foreach ($property->getAttributes() as $attribute) {
                $attributeName = $attribute->getName();
                $namespace = 'Gedmo\Mapping\Annotation\\';
                if (
                    !str_starts_with($attributeName, $namespace)
                    || !\in_array(substr($attributeName, \strlen($namespace)), self::GEDMO_CHECKED_ATTRIBUTES, true)
                ) {
                    continue;
                }
                $fields[$mapping->fieldName] = true;
                $arguments = $attribute->getArguments();
                foreach ([$arguments['fields'] ?? [], $arguments['field'] ?? []] as $named) {
                    foreach ((array) $named as $name) {
                        $fields[(string) $name] = true;
                    }
                }
            }
        }

        return $fields;
    }
}
