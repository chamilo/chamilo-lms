<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\CourseAccessResolver;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\TestCase;

class CourseAccessResolverTest extends TestCase
{
    public function testGeneralCoachGetsNoRoleOutsideTheirSession(): void
    {
        $coach = new User();
        $inSession = (new Course())->setVisibility(Course::REGISTERED);
        $outside = (new Course())->setVisibility(Course::REGISTERED);
        $session = (new Session())
            ->addGeneralCoach($coach)
            ->addCourse($inSession)
        ;
        $resolver = new CourseAccessResolver($this->createMock(SettingsManager::class));

        $this->assertSame(
            [ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER],
            $resolver->resolveCourseRoles($coach, $inSession, $session),
            'A general coach is a teacher of the courses of their session.'
        );

        $this->assertSame(
            [],
            $resolver->resolveCourseRoles($coach, $outside, $session),
            'A general coach must get no role in a course that is not part of their session.'
        );
    }

    /**
     * A general coach only holds rights on the courses of their own session. Passing their
     * session id with the request of a registered course outside that session must not
     * grant them the session teacher role.
     */
    public function testGeneralCoachGetsNoRoleOutsideTheirSession(): void
    {
        static::createClient();
        $em = $this->getEntityManager();
        $resolver = static::getContainer()->get(CourseAccessResolver::class);

        $coach = $this->createUser('general_coach_scope');

        $inSession = $this->createCourse('general_coach_in_session');
        $inSession->setVisibility(Course::REGISTERED);
        $outside = $this->createCourse('general_coach_outside_session');
        $outside->setVisibility(Course::REGISTERED);

        $session = $this->createSession('general_coach_scope_session');
        $session->addGeneralCoach($coach);
        $session->addCourse($inSession);
        $em->persist($session);
        $em->flush();

        $this->assertSame(
            [ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER],
            $resolver->resolveCourseRoles($coach, $inSession, $session),
            'A general coach is a teacher of the courses of their session.'
        );

        $this->assertSame(
            [],
            $resolver->resolveCourseRoles($coach, $outside, $session),
            'A general coach must get no role in a course that is not part of their session.'
        );
    }
}
