<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\EventListener\CidReqListener;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A gid only has a meaning for a group of the requested course. Every tool reads the group
 * context that CidReqListener validates, so a group of another course accepted here hands
 * the teacher of any course the rights of a teacher over the groups of every other course.
 */
final class CidReqListenerGroupContextTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTeacherUsesAGroupOfTheirOwnCourse(): void
    {
        $ctx = $this->bootstrap();

        $this->requestGroups($ctx, $ctx['ownGroup']);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testTeacherCannotUseAGroupOfAnotherCourse(): void
    {
        $ctx = $this->bootstrap();

        $this->requestGroups($ctx, $ctx['foreignGroup']);
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * Tools read the group entity from the session, not the gid: leaving the course context
     * must drop the group too, or a group checked for one course follows the user elsewhere.
     */
    public function testLeavingTheCourseContextDropsTheGroup(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('gid', 1);
        $session->set('group', new CGroup());

        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get(RequestStack::class)->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($session);

        self::getContainer()->get(CidReqListener::class)->cleanSessionHandler($request);

        $this->assertFalse($session->has('gid'));
        $this->assertFalse($session->has('group'));
    }

    /**
     * @param array{teacher: User, ownCourse: Course, ownGroup: CGroup, foreignGroup: CGroup} $ctx
     */
    private function requestGroups(array $ctx, CGroup $group): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'GET',
            '/api/groups?cid='.$ctx['ownCourse']->getId()
                .'&sid=0&gid='.$group->getIid()
                .'&resourceNode.parent='.$ctx['ownCourse']->getResourceNode()?->getId()
        );
    }

    /**
     * A teacher of one course, a group in that course and a group in a course the teacher
     * has no relation with.
     *
     * @return array{teacher: User, ownCourse: Course, ownGroup: CGroup, foreignGroup: CGroup}
     */
    private function bootstrap(): array
    {
        $suffix = uniqid();
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $teacher = $this->createUser('gidctx_teacher_'.$suffix, '', '', 'ROLE_TEACHER');

        $ownCourse = $this->createCourse('Group context own '.$suffix);
        $ownCourse->setVisibility(Course::REGISTERED);
        $ownCourse->addUserAsTeacher($teacher);
        $courseRepo->update($ownCourse);

        $foreignCourse = $this->createCourse('Group context foreign '.$suffix);
        $foreignCourse->setVisibility(Course::REGISTERED);
        $courseRepo->update($foreignCourse);

        return [
            'teacher' => $teacher,
            'ownCourse' => $ownCourse,
            'ownGroup' => $this->createGroup('Own group '.$suffix, $ownCourse),
            'foreignGroup' => $this->createGroup('Foreign group '.$suffix, $foreignCourse),
        ];
    }
}
