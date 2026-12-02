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
}
