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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A registration link only enrols in a session that the platform lists.
 */
final class RegistrationSessionLinkTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testOnlyListedSessionsAcceptARegistrationLink(): void
    {
        require_once __DIR__.'/../../../public/main/inc/lib/api.lib.php';

        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);
        Database::setConnection($em->getConnection());
        // The legacy extra field lookup reads the HTTP session of the current request.
        $request = new Request();
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        $suffix = bin2hex(random_bytes(4));
        $course = $this->createCourse('listed course '.$suffix);

        $empty = (new Session())
            ->setTitle('empty session '.$suffix)
            ->addGeneralCoach($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        self::getContainer()->get(SessionRepository::class)->update($empty);

        $listed = (new Session())
            ->setTitle('listed session '.$suffix)
            ->addGeneralCoach($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        self::getContainer()->get(SessionRepository::class)->update($listed);
        $listed->addCourse($course);
        $listed->setNbrCourses(1);
        $em->flush();

        self::assertTrue(SessionManager::isListedForRegistration($listed->getId()));
        self::assertFalse(SessionManager::isListedForRegistration($empty->getId()));
        self::assertFalse(SessionManager::isListedForRegistration(0));
    }
}
