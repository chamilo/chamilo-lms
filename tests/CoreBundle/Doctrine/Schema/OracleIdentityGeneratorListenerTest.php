<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Orm\OracleIdentityGenerator;
use Chamilo\CoreBundle\Doctrine\Schema\OracleIdentityGeneratorListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Id\AssignedGenerator;
use Doctrine\ORM\Id\IdentityGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The ORM reads the id of an IDENTITY entity back without naming a sequence, and OCI8 then answers nothing: the entity
 * got the id 0. On Oracle the generator names the sequence of the id trigger; no other platform is touched.
 */
final class OracleIdentityGeneratorListenerTest extends TestCase
{
    public function testAnIdentityEntityGetsTheGeneratorThatNamesItsSequenceOnOracle(): void
    {
        $metadata = $this->metadata(ClassMetadata::GENERATOR_TYPE_IDENTITY);

        (new OracleIdentityGeneratorListener())->loadClassMetadata($this->args($metadata, new OraclePlatform()));

        self::assertInstanceOf(OracleIdentityGenerator::class, $metadata->idGenerator);
        self::assertTrue($metadata->idGenerator->isPostInsertGenerator());
    }

    public function testTheGeneratorReadsTheIdFromTheSequenceOfTheTable(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('lastInsertId')->with('COURSE_TYPE_SEQ')->willReturn('7');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        self::assertSame(7, (new OracleIdentityGenerator('COURSE_TYPE_SEQ'))->generateId($em, null));
    }

    public function testOtherPlatformsAndOtherStrategiesAreNotTouched(): void
    {
        $metadata = $this->metadata(ClassMetadata::GENERATOR_TYPE_IDENTITY);
        $before = $metadata->idGenerator;
        (new OracleIdentityGeneratorListener())->loadClassMetadata($this->args($metadata, new MySQLPlatform()));
        self::assertSame($before, $metadata->idGenerator);
        self::assertInstanceOf(IdentityGenerator::class, $metadata->idGenerator);

        $none = $this->metadata(ClassMetadata::GENERATOR_TYPE_NONE);
        $generator = $none->idGenerator;
        (new OracleIdentityGeneratorListener())->loadClassMetadata($this->args($none, new OraclePlatform()));
        self::assertSame($generator, $none->idGenerator);
    }

    private function metadata(int $generatorType): ClassMetadata
    {
        $metadata = new ClassMetadata(stdClass::class);
        $metadata->setPrimaryTable(['name' => 'course_type']);
        $metadata->mapField(['fieldName' => 'id', 'columnName' => 'id', 'type' => 'integer', 'id' => true]);
        $metadata->setIdGeneratorType($generatorType);
        $metadata->setIdGenerator(ClassMetadata::GENERATOR_TYPE_IDENTITY === $generatorType ? new IdentityGenerator() : new AssignedGenerator());

        return $metadata;
    }

    private function args(ClassMetadata $metadata, AbstractPlatform $platform): LoadClassMetadataEventArgs
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new LoadClassMetadataEventArgs($metadata, $em);
    }
}
