<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use SessionManager;

/**
 * The session course copy of a coach only writes into the course being copied, in a session the coach manages.
 */
final class CoachSessionCopyDestinationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testACoachOnlyCopiesIntoTheSameCourseOfACoachedSession(): void
    {
        require_once __DIR__.'/../../../public/main/inc/lib/api.lib.php';

        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);
        Database::setConnection($em->getConnection());

        $suffix = bin2hex(random_bytes(4));
        $coach = $this->createUser('copy_coach_'.$suffix);
        $course = $this->createCourse('copy source '.$suffix);
        $otherCourse = $this->createCourse('copy other '.$suffix);

        $sessions = [];
        foreach (['own', 'foreign'] as $key) {
            $session = (new Session())
                ->setTitle($key.' session '.$suffix)
                ->addGeneralCoach('own' === $key ? $coach : $this->getAdmin())
                ->addAccessUrl($this->getAccessUrl())
            ;
            self::getContainer()->get(SessionRepository::class)->update($session);
            $session->addCourse($course);
            $session->addCourse($otherCourse);
            $this->getEntityManager()->flush();
            $sessions[$key] = $session->getId();
        }

        $code = $course->getCode();
        $userId = (int) $coach->getId();

        self::assertTrue(SessionManager::isCoachCopyDestination($code, $sessions['own'], $code, $userId));
        self::assertFalse(SessionManager::isCoachCopyDestination($code, $sessions['foreign'], $code, $userId));
        self::assertFalse(SessionManager::isCoachCopyDestination($otherCourse->getCode(), $sessions['own'], $code, $userId));
        self::assertFalse(SessionManager::isCoachCopyDestination($code, 0, $code, $userId));
    }
}
