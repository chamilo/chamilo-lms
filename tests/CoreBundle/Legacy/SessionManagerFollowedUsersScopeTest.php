<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A human resources manager who follows no session, course nor user must not get the users of all of them.
 */
final class SessionManagerFollowedUsersScopeTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testAManagerWhoFollowsNothingGetsNoUser(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        $manager = $this->createUser('follows_nothing');
        $course = $this->createCourse('not_followed');
        $course->addSubscriptionForUser($this->createUser('not_followed_student'), 0, null, 5);
        $this->getEntityManager()->flush();

        $count = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus('drh_all', (int) $manager->getId(), true);

        $this->assertSame(0, (int) $count);
    }
}
