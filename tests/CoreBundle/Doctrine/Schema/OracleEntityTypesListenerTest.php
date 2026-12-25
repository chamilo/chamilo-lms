<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Schema\OracleEntityTypesListener;
use Chamilo\CoreBundle\Doctrine\Type\OracleStringType;
use Chamilo\CoreBundle\Doctrine\Type\OracleTextType;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CourseBundle\Entity\CAttendanceSheet;
use Chamilo\CourseBundle\Entity\CForum;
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

    /**
     * Gedmo checks the type of the fields it reads ("title" as the source of the path, "slug", "path") against its own
     * list, and it checks them again from the metadata that Doctrine's metadata cache holds when a request does not
     * build it: those fields must hold the plain type in what is cached, or every request after the first one fails
     * with "Tree PathSource field - [title] type is not valid".
     */
    public function testTheFieldsThatAGedmoExtensionReadsKeepThePlainType(): void
    {
        $metadata = new ClassMetadata(ResourceNode::class);
        $metadata->mapField(['fieldName' => 'title', 'type' => Types::STRING, 'length' => 255]);
        $metadata->mapField(['fieldName' => 'slug', 'type' => Types::STRING, 'length' => 255]);
        $metadata->mapField(['fieldName' => 'path', 'type' => Types::TEXT, 'nullable' => true]);

        (new OracleEntityTypesListener())->loadClassMetadata($this->args($metadata, new OraclePlatform()));

        self::assertSame(Types::STRING, $metadata->getTypeOfField('title'), 'named by Slug(fields) and TreePathSource');
        self::assertSame(Types::STRING, $metadata->getTypeOfField('slug'), 'carries Slug');
        self::assertSame(Types::TEXT, $metadata->getTypeOfField('path'), 'carries TreePath');
    }

    /**
     * Translatable checks no type, so the code of a skill, which can be empty, keeps the conversion of a NULL to ''.
     */
    public function testAFieldOfAnExtensionThatChecksNoTypeKeepsTheConversion(): void
    {
        $metadata = new ClassMetadata(Skill::class);
        $metadata->mapField(['fieldName' => 'shortCode', 'type' => Types::STRING, 'length' => 255]);

        (new OracleEntityTypesListener())->loadClassMetadata($this->args($metadata, new OraclePlatform()));

        self::assertSame(OracleStringType::NAME, $metadata->getTypeOfField('shortCode'));
    }

    public function testAFieldThatCanHoldNullKeepsItsNull(): void
    {
        $metadata = new ClassMetadata(CAttendanceSheet::class);
        $metadata->mapField(['fieldName' => 'signature', 'type' => Types::TEXT, 'nullable' => true]);

        (new OracleEntityTypesListener())->loadClassMetadata($this->args($metadata, new OraclePlatform()));

        self::assertSame(Types::TEXT, $metadata->getTypeOfField('signature'));
    }

    public function testANullableFieldWhoseGetterPromisesAStringKeepsTheConversion(): void
    {
        $metadata = new ClassMetadata(CForum::class);
        $metadata->mapField(['fieldName' => 'forumGroupPublicPrivate', 'type' => Types::STRING, 'nullable' => true]);

        (new OracleEntityTypesListener())->loadClassMetadata($this->args($metadata, new OraclePlatform()));

        self::assertSame(OracleStringType::NAME, $metadata->getTypeOfField('forumGroupPublicPrivate'));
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
