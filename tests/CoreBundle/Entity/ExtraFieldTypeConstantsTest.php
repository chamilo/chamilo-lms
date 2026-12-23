<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Entity;

use Chamilo\CoreBundle\Entity\ExtraField;
use ExtraField as LegacyExtraField;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use const ARRAY_FILTER_USE_KEY;

/**
 * The type of a field is stored as a number, so the entity and the legacy class must give the same number to each type.
 */
final class ExtraFieldTypeConstantsTest extends TestCase
{
    public function testTheEntityHasTheSameTypesAsTheLegacyClass(): void
    {
        self::assertNotEmpty($this->types(ExtraField::class));
        self::assertSame($this->types(LegacyExtraField::class), $this->types(ExtraField::class));
    }

    /**
     * @param class-string $class
     *
     * @return array<string, int>
     */
    private function types(string $class): array
    {
        $types = array_filter(
            (new ReflectionClass($class))->getConstants(),
            static fn (string $name): bool => str_starts_with($name, 'FIELD_TYPE_'),
            ARRAY_FILTER_USE_KEY
        );
        ksort($types);

        return $types;
    }
}
