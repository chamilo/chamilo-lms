<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service;

use Chamilo\CoreBundle\Service\Exercise\ExerciseAttemptRecycleBin;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathTrackingRecycleBin;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use ReflectionMethod;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Both recycle bins refuse to delete tracking rows when an unknown table has a foreign key to them (its rows would be
 * cascaded away unarchived). The foreign keys come from the DBAL schema manager, on any platform.
 */
final class RecycleBinSchemaChecksTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function call(object $service, string $method, Connection $connection): mixed
    {
        return (new ReflectionMethod($service, $method))->invoke($service, $connection);
    }

    private function connectionWithDependent(string $referenced, string $dependent): Connection
    {
        $schema = new Schema();
        $target = $schema->createTable($referenced);
        $target->addColumn('id', Types::INTEGER);
        $other = $schema->createTable($dependent);
        $other->addColumn('ref_id', Types::INTEGER);
        $other->addForeignKeyConstraint($referenced, ['ref_id'], ['id']);
        $manager = $this->createStub(AbstractSchemaManager::class);
        $manager->method('introspectSchema')->willReturn($schema);
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($manager);

        return $connection;
    }

    public function testTheCurrentSchemaOnlyHasHandledDependents(): void
    {
        $exercise = self::getContainer()->get(ExerciseAttemptRecycleBin::class);
        $this->call($exercise, 'assertSupportedCascadeDependencies', $this->conn());
        $columns = $this->call($exercise, 'getTableColumns', $this->conn());
        self::assertContains('exe_id', $columns['track_e_exercises']);
        self::assertArrayHasKey('track_e_attempt', $columns);

        $this->call(self::getContainer()->get(LearningPathTrackingRecycleBin::class), 'assertDependencies', $this->conn());
        $this->addToAssertionCount(1);
    }

    public function testAnUnknownTableReferencingAnAttemptBlocksTheExerciseRecycling(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('An unhandled dependent table prevents safe recycling: some_plugin_answers');
        $this->call(self::getContainer()->get(ExerciseAttemptRecycleBin::class), 'assertSupportedCascadeDependencies', $this->connectionWithDependent('track_e_attempt', 'some_plugin_answers'));
    }

    public function testAHandledTableReferencingAnAttemptIsAccepted(): void
    {
        $this->call(self::getContainer()->get(ExerciseAttemptRecycleBin::class), 'assertSupportedCascadeDependencies', $this->connectionWithDependent('track_e_exercises', 'track_e_attempt'));
        $this->addToAssertionCount(1);
    }

    public function testAnUnknownTableReferencingALearningPathViewBlocksTheTrackingRecycling(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('An unhandled learning path tracking dependency prevents safe recycling: some_plugin_scores');
        $this->call(self::getContainer()->get(LearningPathTrackingRecycleBin::class), 'assertDependencies', $this->connectionWithDependent('c_lp_item_view', 'some_plugin_scores'));
    }

    public function testItemViewsOfAViewAreTheOnlyHandledDependent(): void
    {
        $service = self::getContainer()->get(LearningPathTrackingRecycleBin::class);
        $this->call($service, 'assertDependencies', $this->connectionWithDependent('c_lp_view', 'c_lp_item_view'));

        $this->expectException(RuntimeException::class);
        $this->call($service, 'assertDependencies', $this->connectionWithDependent('c_lp_view', 'some_plugin_scores'));
    }
}
