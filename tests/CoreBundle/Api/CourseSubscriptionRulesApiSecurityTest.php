<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may enrol users from the Users tool: a class action inside a session reaches the whole session, and an e-mail
 * invitation enrols its recipient, so both follow the rules of the enrolment they perform.
 */
class CourseSubscriptionRulesApiSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCourseCoachCannotChangeTheClassesOfASession(): void
    {
        [$course, $session, $courseCoach] = $this->createClassFixture('cc');
        $class = $this->createClass('cc');

        foreach (['add', 'remove', 'remove-only'] as $action) {
            $this->postClassAction($courseCoach, $action, $course, $session, $class);
            $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public function testGeneralCoachMayAddAClassToTheSession(): void
    {
        [$course, $session, , $generalCoach] = $this->createClassFixture('gc');
        $class = $this->createClass('gc');

        $this->postClassAction($generalCoach, 'add', $course, $session, $class);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testTeacherCannotHandleInvitationsWhenTeachersMayNotSubscribeUsers(): void
    {
        [$course, , , , $teacher] = $this->createClassFixture('inv');
        $token = $this->getUserTokenFromUser($teacher);
        $query = ['query' => ['cid' => $course->getId()]];

        $this->setSubscriptionByTeachers('true');
        $this->createClientWithCredentials($token)->request('GET', '/api/course-invitations', $query);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $this->setSubscriptionByTeachers('false');
        $this->createClientWithCredentials($token)->request('GET', '/api/course-invitations', $query);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->createClientWithCredentials($token)->request('POST', '/api/course-invitation', $query + [
            'json' => ['email' => 'invitee@example.com'],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $admin = $this->createUser('rules_admin_'.bin2hex(random_bytes(3)), '', '', 'ROLE_ADMIN');
        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request('GET', '/api/course-invitations', $query);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    /**
     * @return array{0: Course, 1: Session, 2: User, 3: User, 4: User}
     */
    private function createClassFixture(string $label): array
    {
        $this->setSubscriptionByTeachers('true');
        self::getContainer()->get(SettingsManager::class)->updateSetting('session.session_classes_tab_disable', 'false');

        $suffix = $label.'_'.bin2hex(random_bytes(3));
        $courseCoach = $this->createUser('rules_cc_'.$suffix);
        $generalCoach = $this->createUser('rules_gc_'.$suffix);
        $teacher = $this->createUser('rules_t_'.$suffix);

        $course = $this->createCourse('Subscription rules '.$suffix);
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $session = $this->createSession('Subscription rules '.$suffix);
        $session->addCourse($course)->addGeneralCoach($generalCoach);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $courseCoach, $course, $session);
        $sessionRepo->update($session);

        return [$course, $session, $courseCoach, $generalCoach, $teacher];
    }

    private function createClass(string $label): Usergroup
    {
        $class = (new Usergroup())
            ->setTitle('rules_class_'.$label.'_'.bin2hex(random_bytes(3)))
            ->setDescription('')
            ->setGroupType(Usergroup::NORMAL_CLASS)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $this->getEntityManager()->persist($class);
        $this->getEntityManager()->flush();

        return $class;
    }

    private function postClassAction(User $user, string $action, Course $course, Session $session, Usergroup $class): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/course-classes/actions/'.$action,
            [
                'query' => ['cid' => $course->getId(), 'sid' => $session->getId()],
                'json' => ['usergroupId' => $class->getId()],
            ],
        );
    }

    private function setSubscriptionByTeachers(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('workflows.allow_user_course_subscription_by_course_admin', $value)
        ;
    }
}
