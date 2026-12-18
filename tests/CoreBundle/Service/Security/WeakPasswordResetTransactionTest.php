<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Security;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Security\WeakPasswordResetTransaction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WeakPasswordResetTransactionTest extends TestCase
{
    #[DataProvider('mailerResults')]
    public function testCommitOnlyOnAcceptedMail(bool $accepted): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects($accepted ? self::once() : self::never())->method('commit');
        $connection->expects($accepted ? self::never() : self::once())->method('rollBack');
        $user = new User();
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $locks = [];
        $manager->expects($accepted ? self::once() : self::exactly(2))->method('refresh')->willReturnCallback(
            static function (User $target, mixed $mode = null) use ($user, &$locks): void {
                self::assertSame($user, $target);
                $locks[] = $mode;
            },
        );
        self::assertSame($accepted, (new WeakPasswordResetTransaction($manager))->run($user, static fn (): bool => $accepted));
        self::assertSame(LockMode::PESSIMISTIC_WRITE, $locks[0]);
        if (!$accepted) {
            self::assertSame(LockMode::NONE, $locks[1]);
        }
    }

    public static function mailerResults(): iterable
    {
        yield 'accepted' => [true];

        yield 'rejected' => [false];
    }
}
