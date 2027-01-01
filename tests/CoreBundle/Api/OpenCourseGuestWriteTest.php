<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Portfolio;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CNotebook;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Anybody can open an open course, but only its members leave content in it: a guest reads the
 * notebook and the portfolio, and cannot write in them.
 */
final class OpenCourseGuestWriteTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAGuestOfAnOpenCourseOnlyReads(): void
    {
        [$course, $student, $item] = $this->openCourse();
        $guest = $this->createUser('open_course_guest');
        $cid = '?cid='.$course->getId();

        self::assertSame(403, $this->call($guest, 'POST', '/api/notebook'.$cid, ['title' => 'Note', 'content' => 'Note']));
        self::assertSame(403, $this->call($guest, 'POST', '/api/portfolio'.$cid, ['title' => 'Item', 'content' => 'Item']));
        self::assertSame(403, $this->call($guest, 'POST', '/api/portfolio/comments'.$cid, ['itemId' => $item, 'content' => 'Hi']));
        self::assertCount(1, $this->getEntityManager()->getRepository(Portfolio::class)->findAll());
        self::assertCount(0, $this->getEntityManager()->getRepository(CNotebook::class)->findAll());

        $notebook = $this->read($guest, '/api/notebook/list'.$cid);
        self::assertTrue($notebook['isGuest']);
        self::assertFalse($notebook['canWrite']);
        $portfolio = $this->read($guest, '/api/portfolio/list'.$cid);
        self::assertTrue($portfolio['isGuest']);
        self::assertFalse($portfolio['canCreate']);
        self::assertFalse($this->read($guest, '/api/portfolio/'.$item.$cid)['canComment']);

        self::assertLessThan(300, $this->call($student, 'POST', '/api/notebook'.$cid, ['title' => 'Note', 'content' => 'Note']));
        self::assertLessThan(300, $this->call($student, 'POST', '/api/portfolio'.$cid, ['title' => 'Item', 'content' => 'Item']));
        self::assertLessThan(300, $this->call($student, 'POST', '/api/portfolio/comments'.$cid, ['itemId' => $item, 'content' => 'Hi']));
        self::assertFalse($this->read($student, '/api/notebook/list'.$cid)['isGuest']);
        self::assertTrue($this->read($student, '/api/portfolio/'.$item.$cid)['canComment']);
    }

    /**
     * The students of a session of the course are not guests, neither in the session nor in its base
     * course.
     */
    public function testTheMembersOfASessionAreNotGuests(): void
    {
        [$course] = $this->openCourse();
        $teacher = $this->createUser('open_course_teacher');
        $learner = $this->createUser('open_course_session_learner');
        $course->addUserAsTeacher($teacher);
        $session = $this->createSession('Open course session')->setVisibility(Session::AVAILABLE)->addCourse($course);
        $session->addUserInSession(Session::STUDENT, $learner)->addUserInCourse(Session::STUDENT, $learner, $course);
        $this->getEntityManager()->flush();
        $cid = '?cid='.$course->getId();
        $sid = $cid.'&sid='.$session->getId();

        foreach ([[$learner, $cid], [$learner, $sid], [$teacher, $cid]] as [$user, $context]) {
            $message = $user->getUsername().' '.$context;
            self::assertFalse($this->read($user, '/api/notebook/list'.$context)['isGuest'], $message);
            self::assertLessThan(300, $this->call($user, 'POST', '/api/notebook'.$context, ['title' => 'N', 'content' => 'N']), $message);
            self::assertLessThan(300, $this->call($user, 'POST', '/api/portfolio'.$context, ['title' => 'P', 'content' => 'P']), $message);
        }
    }

    /**
     * @return array{Course, User, int}
     */
    private function openCourse(): array
    {
        $student = $this->createUser('open_course_student');
        $course = $this->createCourse('Open course');
        $course->setVisibility(Course::OPEN_WORLD);
        $course->addUserAsStudent($student);
        $item = (new Portfolio())->setTitle('First')->setContent('First')->setCreator($student)->setParent($student);
        $item->addCourseLink($course);
        $this->getEntityManager()->persist($item);
        $this->getEntityManager()->flush();

        return [$course, $student, (int) $item->getId()];
    }

    /**
     * @param array<string, mixed> $json
     */
    private function call(User $user, string $method, string $url, array $json): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request($method, $url, ['json' => $json])
            ->getStatusCode()
        ;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(User $user, string $url): array
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $url)->toArray();
    }
}
