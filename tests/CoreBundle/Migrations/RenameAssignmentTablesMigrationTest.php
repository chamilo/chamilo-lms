<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Migrations\AssignmentTableNames;
use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261222180000;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class RenameAssignmentTablesMigrationTest extends TestCase
{
    public function testItRenamesTheTablesTheirColumnsAndTheirIndexes(): void
    {
        self::assertSame([
            'RENAME TABLE c_student_publication TO c_assignment, c_peer_assessment_rel_student_publication TO c_peer_assessment_rel_assignment',
            'ALTER TABLE c_assignment ADD INDEX IDX_1C107DB9A76ED395 (user_id), DROP INDEX IDX_5246F746A76ED395',
            'ALTER TABLE c_peer_assessment_rel_assignment CHANGE student_publication_id assignment_id INT DEFAULT NULL',
            'ALTER TABLE c_peer_assessment_rel_assignment ADD INDEX IDX_B435E528D19302F8 (assignment_id), DROP INDEX IDX_1B078BC72F50351C',
        ], $this->sql($this->oldSchema()));
    }

    /**
     * MySQL commits each DDL statement: an interrupted run has to be completed, not rejected.
     */
    public function testItCompletesAnInterruptedRun(): void
    {
        $schema = $this->oldSchema();
        $schema->renameTable('c_student_publication', 'c_assignment');
        $schema->renameTable('c_peer_assessment_rel_student_publication', 'c_peer_assessment_rel_assignment');

        $sql = $this->sql($schema);
        self::assertCount(3, $sql);
        self::assertStringStartsWith('ALTER TABLE c_assignment ADD INDEX', $sql[0]);
    }

    public function testAFreshInstallationHasNothingToRename(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('c_assignment');
        $table->addColumn('user_id', 'integer');
        $table->addIndex(['user_id'], 'IDX_1C107DB9A76ED395');

        self::assertSame([], $this->sql($schema));
    }

    public function testItNeverChoosesBetweenTwoTables(): void
    {
        $schema = $this->oldSchema();
        $schema->createTable('c_assignment')->addColumn('iid', 'integer');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Both c_student_publication and c_assignment exist');
        $this->sql($schema);
    }

    /**
     * An upgrade from 1.11 loads the assignments through the ORM before the tables are renamed.
     */
    public function testTheEarlierMigrationsUseTheTablesThatExist(): void
    {
        $metadata = [];
        $em = $this->entityManager(true, $metadata);

        AssignmentTableNames::runWithExistingTables($em, static function () use (&$metadata): void {
            self::assertSame('c_student_publication', $metadata[CAssignment::class]->getTableName());
            self::assertSame('c_student_publication_assignment', $metadata[CAssignmentSettings::class]->getTableName());
        });
        self::assertSame('c_assignment', $metadata[CAssignment::class]->getTableName());
        self::assertSame('c_assignment_settings', $metadata[CAssignmentSettings::class]->getTableName());

        try {
            AssignmentTableNames::runWithExistingTables($em, static fn () => throw new RuntimeException('failed step'));
            self::fail('The error of the step must not be hidden.');
        } catch (RuntimeException $exception) {
            self::assertSame('failed step', $exception->getMessage());
        }
        self::assertSame('c_assignment', $metadata[CAssignment::class]->getTableName());
    }

    public function testTheCurrentNamesAreKeptOnceTheTablesAreRenamed(): void
    {
        $metadata = [];
        $em = $this->entityManager(false, $metadata);

        self::assertSame('done', AssignmentTableNames::runWithExistingTables($em, static fn (): string => 'done'));
        self::assertSame([], $metadata);
    }

    /**
     * @param array<string, ClassMetadata<object>> $metadata
     */
    private function entityManager(bool $legacyTables, array &$metadata): EntityManagerInterface
    {
        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaManager->method('tablesExist')->willReturn($legacyTables);
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($schemaManager);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getConfiguration')->willReturn(new Configuration());
        $em->method('getClassMetadata')->willReturnCallback(
            static function (string $class) use (&$metadata): ClassMetadata {
                return $metadata[$class] ??= new ClassMetadata($class);
            }
        );

        return $em;
    }

    private function oldSchema(): Schema
    {
        $schema = new Schema();
        $table = $schema->createTable('c_student_publication');
        $table->addColumn('user_id', 'integer');
        $table->addIndex(['user_id'], 'IDX_5246F746A76ED395');

        $table = $schema->createTable('c_peer_assessment_rel_student_publication');
        $table->addColumn('student_publication_id', 'integer');
        $table->addIndex(['student_publication_id'], 'IDX_1B078BC72F50351C');

        return $schema;
    }

    /**
     * @return list<string>
     */
    private function sql(Schema $schema): array
    {
        $migration = new Version20261222180000($this->createStub(Connection::class), new NullLogger());
        $migration->up($schema);

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }
}
