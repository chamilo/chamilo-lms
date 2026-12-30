<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\User;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\User\StudentBossAssigner;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class StudentBossAssignerTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testTheListIsReplaced(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        $assigner = $container->get(StudentBossAssigner::class);
        $users = $container->get(UserRepository::class);
        [$student, $first, $second] = array_map(
            fn (string $username): int => (int) $this->createUser($username)->getId(),
            ['boss_student', 'boss_first', 'boss_second']
        );

        self::assertSame(2, $assigner->assign($student, [$second, $first]));
        self::assertNull($assigner->assign($student, [$first, $second]), 'The same ones.');
        self::assertSame(1, $assigner->assign($student, [$second, 999999999]));
        self::assertSame([$second], $users->getStudentBossIds($student));
        self::assertNull($assigner->assign(999999999, [$first]));

        self::assertSame(0, $assigner->assign($student, []));
        self::assertSame([], $users->getStudentBossIds($student));
    }
}
