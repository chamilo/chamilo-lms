<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

class SessionControllerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAbout(): void
    {
        $session = $this->createSession('session 1');
        $course = $this->createCourse('course title');
        $admin = $this->getUser('admin');
        $em = $this->getEntityManager();

        $courseCoach = $this->createUser('course_coach', '', '', 'ROLE_TEACHER');

        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $session->addCourse($course);
        $sessionRepo->update($session);

        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $courseCoach, $course, $session);
        $sessionRepo->update($session);

        $item = (new CCourseDescription())
            ->setTitle('title')
            ->setContent('content')
            ->setDescriptionType(1)
            ->setProgress(100)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course, $session)
        ;
        $this->assertHasNoEntityViolations($item);
        $em->persist($item);
        $em->flush();

        $tokenFrom = $this->getUserTokenFromUser($courseCoach);

        $response = $this->createClientWithCredentials($tokenFrom)->request(
            'POST',
            '/sessions/'.$session->getId().'/about'
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('session 1', $response->getContent());
    }

    /**
     * Teachers may store any HTML in a course description, but the session about page is public and
     * renders it unescaped, so it must be filtered with the reader's profile: otherwise a stored event
     * handler runs in the session of whoever opens the page.
     */
    public function testAboutFiltersTheStoredCourseDescriptionHtml(): void
    {
        $session = $this->createSession('session html');
        $course = $this->createCourse('course html');
        $teacher = $this->createUser('session_about_teacher', '', '', 'ROLE_TEACHER');
        $reader = $this->createUser('session_about_reader');
        $em = $this->getEntityManager();

        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $session->addCourse($course);
        $sessionRepo->update($session);

        foreach ([CCourseDescription::TYPE_DESCRIPTION, CCourseDescription::TYPE_OBJECTIVES] as $type) {
            $item = (new CCourseDescription())
                ->setTitle('<b>sahtml-title</b><img src="x.png" alt="t" onerror="alert(1)">')
                ->setContent('<p>sahtml-content</p><img src="x.png" alt="c" onerror="alert(1)">')
                ->setDescriptionType($type)
                ->setProgress(0)
                ->setParent($course)
                ->setCreator($teacher)
                ->addCourseLink($course, $session)
            ;
            $em->persist($item);
        }
        $em->flush();

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($reader))->request(
            'GET',
            '/sessions/'.$session->getId().'/about'
        );

        $this->assertResponseStatusCodeSame(200);
        $content = $response->getContent();
        $this->assertStringContainsString('sahtml-content', $content);
        $this->assertStringContainsString('sahtml-title', $content);
        $this->assertStringNotContainsString('onerror', $content);
    }

    /**
     * Session managers, not only administrators, set the session title and description, and the
     * about page is public: the title must be escaped and the description filtered with the
     * reader's profile, otherwise a stored event handler runs for every visitor, anonymous included.
     */
    public function testAboutFiltersTheSessionTitleAndDescriptionForAnonymousVisitors(): void
    {
        $session = $this->createSession('saxss-title <img src="x.png" alt="t" onerror="alert(1)">');
        $session
            ->setDescription('<p>saxss-description</p><img src="x.png" alt="d" onerror="alert(1)">')
            ->setShowDescription(true)
        ;
        self::getContainer()->get(SessionRepository::class)->update($session);

        $response = static::createClient()->request('GET', '/sessions/'.$session->getId().'/about');

        $this->assertResponseStatusCodeSame(200);
        $content = $response->getContent();
        $this->assertStringContainsString('saxss-description', $content);
        $this->assertStringContainsString('saxss-title &lt;img', $content);
        $this->assertStringNotContainsString('<img src="x.png" alt="t"', $content);
        $this->assertStringNotContainsString('onerror="', $content);
    }

    /**
     * The coach's profile fields can hold HTML stored by an older version, and the about page is
     * public and unescaped: the open area must be filtered with the reader's profile and the diploma,
     * plain text, escaped, otherwise the coach's script runs for every visitor.
     */
    public function testAboutFiltersTheCourseCoachProfileFields(): void
    {
        $session = $this->createSession('session coach profile');
        $course = $this->createCourse('course coach profile');
        $coach = $this->createUser('session_about_coach', '', '', 'ROLE_TEACHER');
        $coach
            ->setOpenarea('<p>sacoach-openarea</p><img src="x.png" alt="o" onerror="alert(1)">')
            ->setDiplomas('sacoach-diploma <img src="x.png" alt="d" onerror="alert(2)">')
        ;

        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $session->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);
        $sessionRepo->update($session);

        $response = static::createClient()->request('GET', '/sessions/'.$session->getId().'/about');

        $this->assertResponseStatusCodeSame(200);
        $content = $response->getContent();
        $this->assertStringContainsString('sacoach-openarea', $content);
        $this->assertStringContainsString('sacoach-diploma &lt;img', $content);
        $this->assertStringNotContainsString('onerror="', $content);
    }

    /**
     * Neither about page may break on the fields visible to others: the ones of the coaches of the session, and the
     * video of the course. The pages are public and their values unescaped, so no markup of theirs may get through.
     */
    public function testAboutLetsTheStudentsOfASessionWithoutDurationEnter(): void
    {
        $session = $this->createSession('session without duration');
        $course = $this->createCourse('course without duration');
        $student = $this->createUser('session_about_student');
        $session->addCourse($course);
        $session->addUserInSession(Session::STUDENT, $student);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($student));

        $html = $client->request('GET', '/sessions/'.$session->getId().'/about')->getContent();
        $this->assertStringContainsString('/course/'.$course->getId().'/home?sid='.$session->getId(), $html);
        $this->assertStringNotContainsString('Your session time is expired.', $html);
    }

    public function testAboutShowsTheVisibleExtraFields(): void
    {
        $session = $this->createSession('session extra fields');
        $course = $this->createCourse('course extra fields');
        $coach = $this->createUser('session_about_extra', '', '', 'ROLE_TEACHER');
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $session->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);
        $sessionRepo->update($session);

        $this->addVisibleValue(ExtraField::USER_FIELD_TYPE, 'saextra_city', (int) $coach->getId(), 'saextra-city');
        $this->addVisibleValue(ExtraField::COURSE_FIELD_TYPE, 'video_url', (int) $course->getId(), 'saextra-video');

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($coach));
        foreach (['/sessions/'.$session->getId().'/about', '/course/'.$course->getId().'/about'] as $url) {
            $response = $client->request('GET', $url);
            $this->assertResponseStatusCodeSame(200);
            $content = $response->getContent();
            $this->assertStringContainsString('saextra-video', $content);
            $this->assertStringNotContainsString('onerror="', $content);
            if (str_starts_with($url, '/sessions')) {
                $this->assertStringContainsString('saextra-city &lt;img', $content);
            }
        }
    }

    /**
     * ctrl-m-z-02: a session admin who does not manage the target session must not be able to
     * reactivate one of its students and pull their account onto the current access URL.
     */
    public function testSendCourseNotificationRequiresManagingTheSession(): void
    {
        $session = $this->createSession('scn session unmanaged');
        $student = $this->createUser('scn_student_unmanaged');
        $student->setActive(0);
        $session->addUserInSession(Session::STUDENT, $student);
        $this->getEntityManager()->persist($student);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        // A session manager with no session_rel_user row at all for this session.
        $unrelatedSessionAdmin = $this->createUser('scn_unrelated_admin', '', '', 'ROLE_SESSION_MANAGER');

        $this->createClientWithCredentials($this->getUserTokenFromUser($unrelatedSessionAdmin))->request(
            'POST',
            '/sessions/'.$session->getId().'/send-course-notification',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['parameters' => ['studentId' => (string) $student->getId()]],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
        $studentId = $student->getId();
        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame(
            0,
            $em->find(User::class, $studentId)->getActive(),
            'A session admin not managing the session must not reactivate its students.'
        );
    }

    public function testSendCourseNotificationWorksForTheAssignedSessionAdmin(): void
    {
        $session = $this->createSession('scn session managed');
        $student = $this->createUser('scn_student_managed');
        $student->setActive(0);
        $session->addUserInSession(Session::STUDENT, $student);
        $this->getEntityManager()->persist($student);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $sessionAdmin = $this->createUser('scn_assigned_admin', '', '', 'ROLE_SESSION_MANAGER');
        $session->addSessionAdmin($sessionAdmin);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $this->createClientWithCredentials($this->getUserTokenFromUser($sessionAdmin))->request(
            'POST',
            '/sessions/'.$session->getId().'/send-course-notification',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['parameters' => ['studentId' => (string) $student->getId()]],
            ]
        );

        $this->assertResponseIsSuccessful();
        $studentId = $student->getId();
        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame(
            1,
            $em->find(User::class, $studentId)->getActive(),
            'The assigned session admin must still be able to reactivate its students.'
        );
    }

    private function addVisibleValue(int $itemType, string $variable, int $itemId, string $text): void
    {
        $em = $this->getEntityManager();
        $field = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => $itemType, 'variable' => $variable])
            ?? (new ExtraField())->setItemType($itemType)->setVariable($variable)->setDisplayText($variable)->setValueType(1);
        $field->setVisibleToOthers(true);
        $em->persist($field);
        $em->persist(
            (new ExtraFieldValues())
                ->setField($field)
                ->setItemId($itemId)
                ->setFieldValue($text.' <img src="x.png" alt="x" onerror="alert(1)">')
        );
        $em->flush();
    }
}
