<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\UsergroupRelSession;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserGroupModel;

/**
 * UserGroupModel::isSubscribedToCourseContext(): a teacher may list the users of a class from a course only when the
 * class is subscribed to the session (inside a session) or to the course (outside).
 */
final class W22UserGroupCourseContextTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    public function testACourseClassIsInTheCourseContextOnlyOutsideASessionAndForThatCourse(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('w22ugc-course');
        $other = $this->createCourse('w22ugc-other');
        $class = $this->createUserGroup('w22ugc-class');
        $em->persist((new UsergroupRelCourse())->setUsergroup($class)->setCourse($course));
        $em->flush();
        $model = new UserGroupModel();

        $this->assertTrue($model->isSubscribedToCourseContext((int) $class->getId(), (int) $course->getId(), 0));
        $this->assertFalse($model->isSubscribedToCourseContext((int) $class->getId(), (int) $other->getId(), 0));
        $this->assertFalse($model->isSubscribedToCourseContext((int) $class->getId() + 99999, (int) $course->getId(), 0));
    }

    public function testInsideASessionOnlyTheSessionSubscriptionCounts(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('w22ugc-scourse');
        $session = $this->createSession('w22ugc-session');
        $otherSession = $this->createSession('w22ugc-session-b');
        $class = $this->createUserGroup('w22ugc-sclass');
        $courseOnly = (new Usergroup())
            ->setTitle('w22ugc-conly')
            ->setDescription('desc')
            ->setCreator($class->getCreator())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($courseOnly);
        $em->persist((new UsergroupRelCourse())->setUsergroup($courseOnly)->setCourse($course));
        $em->persist((new UsergroupRelSession())->setUsergroup($class)->setSession($session));
        $em->flush();
        $model = new UserGroupModel();

        $this->assertTrue($model->isSubscribedToCourseContext((int) $class->getId(), (int) $course->getId(), (int) $session->getId()));
        $this->assertFalse($model->isSubscribedToCourseContext((int) $class->getId(), (int) $course->getId(), (int) $otherSession->getId()));
        $this->assertFalse($model->isSubscribedToCourseContext((int) $courseOnly->getId(), (int) $course->getId(), (int) $session->getId()), 'a class linked to the course only is not enough inside a session');
        $this->assertFalse($model->isSubscribedToCourseContext((int) $class->getId(), (int) $course->getId(), 0), 'a class linked to the session only is not enough outside it');
    }
}
