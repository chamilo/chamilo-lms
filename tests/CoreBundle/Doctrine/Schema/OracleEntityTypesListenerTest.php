<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Schema\OracleEntityTypesListener;
use Chamilo\CoreBundle\Doctrine\Type\OracleStringType;
use Chamilo\CoreBundle\Doctrine\Type\OracleTextType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * On Oracle the string and text fields of the entities read a NULL as '', but the "string" type itself stays plain,
 * because the ORM reads IDENTITY() and the aggregates as "string" and their NULL has to stay NULL.
 */
final class OracleEntityTypesListenerTest extends TestCase
{
    public function testTheStringAndTextFieldsGetTheTypesThatReadNullAsEmpty(): void
    {
        $metadata = new ClassMetadata(stdClass::class);
        $metadata->mapField(['fieldName' => 'title', 'type' => Types::STRING, 'length' => 10]);
        $metadata->mapField(['fieldName' => 'body', 'type' => Types::TEXT, 'nullable' => true]);
        $metadata->mapField(['fieldName' => 'size', 'type' => Types::INTEGER]);

        (new OracleEntityTypesListener())->loadClassMetadata($this->args($metadata, new OraclePlatform()));

        self::assertSame(OracleStringType::NAME, $metadata->getTypeOfField('title'));
        self::assertSame(OracleTextType::NAME, $metadata->getTypeOfField('body'));
        self::assertSame(Types::INTEGER, $metadata->getTypeOfField('size'));
    }

    public function testNothingChangesOnAnotherPlatform(): void
    {
        $metadata = new ClassMetadata(stdClass::class);
        $metadata->mapField(['fieldName' => 'title', 'type' => Types::STRING, 'length' => 10]);

        (new OracleEntityTypesListener())->loadClassMetadata($this->args($metadata, new MySQLPlatform()));

        self::assertSame(Types::STRING, $metadata->getTypeOfField('title'));
    }

    private function args(ClassMetadata $metadata, object $platform): LoadClassMetadataEventArgs
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new LoadClassMetadataEventArgs($metadata, $entityManager);
    }
}
