<?php

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations;

use Chamilo\CoreBundle\Tool\Assignment;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Version\MigrationFactory as DoctrineMigrationFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

class MigrationFactory implements DoctrineMigrationFactory
{
    private DoctrineMigrationFactory $migrationFactory;
    private ContainerInterface $container;
    private bool $assignmentNamesChecked = false;

    /**
     * @psalm-suppress ContainerDependency
     */
    public function __construct(
        DoctrineMigrationFactory $migrationFactory,
        ContainerInterface $container,
        protected readonly EntityManagerInterface $entityManager,
        private readonly MigrationIssueReporter $issueReporter
    ) {
        $this->migrationFactory = $migrationFactory;
        $this->container = $container;
    }

    public function createVersion(string $migrationClassName): AbstractMigration
    {
        if (!$this->assignmentNamesChecked) {
            $this->assignmentNamesChecked = true;
            Assignment::useLegacyNames(AssignmentTableNames::hasLegacyNames($this->entityManager->getConnection()));
        }

        $instance = $this->migrationFactory->createVersion($migrationClassName);

        if ($instance instanceof AbstractMigrationChamilo) {
            $instance->setContainer($this->container);
            $instance->setEntityManager($this->entityManager);
            $instance->setIssueReporter($this->issueReporter);
        }

        return $instance;
    }
}
