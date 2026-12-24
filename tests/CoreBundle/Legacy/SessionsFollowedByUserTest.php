<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use SessionManager;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Reports use this list to decide which sessions a user may open, so it must hold the ids of the
 * sessions, and nothing when the user follows none.
 */
final class SessionsFollowedByUserTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAUserWithoutSessionsFollowsNone(): void
    {
        $this->startLegacyServices();
        $this->createSession('Followed other '.uniqid());
        $user = $this->createUser('followed_none_'.uniqid());

        $this->assertSame([], SessionManager::getSessionsFollowedByUser($user->getId(), SESSIONADMIN));
    }

    public function testTheListIsIndexedByTheSessionId(): void
    {
        $this->startLegacyServices();
        $em = $this->getEntityManager();
        $admin = $this->createUser('followed_admin_'.uniqid(), '', '', 'ROLE_SESSION_MANAGER');

        // Burn one id of the URL relation, so that it cannot match the id of the session.
        $gap = $this->createSession('Followed gap '.uniqid());
        $gapRelation = $em->getRepository(AccessUrlRelSession::class)->findOneBy(['session' => $gap]);
        $em->persist((new AccessUrlRelSession())->setSession($gap)->setUrl($gapRelation->getUrl()));
        $em->flush();

        $session = $this->createSession('Followed own '.uniqid());
        $session->addSessionAdmin($admin);
        $em->flush();

        $relation = $em->getRepository(AccessUrlRelSession::class)->findOneBy(['session' => $session]);
        $this->assertNotSame($session->getId(), $relation?->getId());

        $sessions = SessionManager::getSessionsFollowedByUser($admin->getId(), SESSIONADMIN);

        $this->assertSame([$session->getId()], array_keys($sessions));
        $this->assertSame($session->getId(), (int) $sessions[$session->getId()]['id']);
    }

    /**
     * The reporting page counts the teachers of every session for an administrator, who follows none,
     * but only those of the followed sessions for a human resources manager.
     */
    public function testAnAdministratorTracksTheTeachersOfEverySession(): void
    {
        $this->startLegacyServices();
        self::getContainer()->get(SettingsManager::class)->updateSetting(
            'session.drh_can_access_all_session_content',
            'true'
        );

        $suffix = uniqid();
        $teacher = $this->createUser('tracked_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $hrManager = $this->createUser('tracked_hr_'.$suffix, '', '', 'ROLE_HR');
        $course = $this->createCourse('Tracked '.$suffix);
        $course->addUserAsTeacher($teacher);
        $this->createSession('Tracked '.$suffix)->addCourse($course);
        $this->getEntityManager()->flush();

        $this->assertContains($teacher->getId(), $this->trackedTeachers($this->getUser('admin')));
        $this->assertNotContains($teacher->getId(), $this->trackedTeachers($hrManager));
    }

    /**
     * @return int[]
     */
    private function trackedTeachers(User $user): array
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        $teachers = SessionManager::getTeacherTracking($user->getId());

        return \is_array($teachers) ? array_map('intval', array_column($teachers, 'id')) : [];
    }

    private function startLegacyServices(): void
    {
        $container = self::getContainer();
        Container::$container = $container;
        Container::setLegacyServices($container);
    }
}
