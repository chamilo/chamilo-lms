<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Command\OpenBadge3ManagedWorkerCommand;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3ManagedKeyStore;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3SelfServicePolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class OpenBadge3ManagedWorkerCommandTest extends TestCase
{
    public function testExplicitApplyIsRequired(): void
    {
        self::assertSame(Command::INVALID, $this->tester()->execute([]));
    }

    public function testAdoptionRequiresExplicitPortal(): void
    {
        self::assertSame(Command::INVALID, $this->tester()->execute(['--apply' => true, '--adopt-key' => '/unused/key.pem']));
    }

    public function testInvalidPortalIsRejectedBeforeAccessingDatabase(): void
    {
        self::assertSame(Command::INVALID, $this->tester()->execute(['--apply' => true, '--portal-id' => '0']));
    }

    private function tester(): CommandTester
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('createQuery');
        $em->expects(self::never())->method('find');
        $issuer = new OpenBadge3IssuerService($em, $this->createStub(AssetRepository::class), '/unused/project');
        $command = new OpenBadge3ManagedWorkerCommand(
            $em,
            $this->createStub(SettingsManager::class),
            $issuer,
            new OpenBadge3OperationService($em, $issuer),
            new OpenBadge3SelfServicePolicy($em),
            new OpenBadge3ManagedKeyStore('/unused/project'),
        );

        return new CommandTester($command);
    }
}
