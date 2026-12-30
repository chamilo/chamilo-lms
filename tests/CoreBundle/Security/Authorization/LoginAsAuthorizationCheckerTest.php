<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Security\Authorization\LoginAsAuthorizationChecker;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Authorization policy coverage for "login as" (switch_user).
 *
 * Every decision below is taken with the legacy Container forced to null, reproducing the
 * request ordering in production: the Symfony firewall fires switch_user on kernel.request
 * (priority 8) before LegacyListener (priority 7) wires the legacy Container. The checker
 * must therefore resolve every path natively (User entity + injected repositories), never
 * through legacy helpers that would fatal with "Call to a member function get() on null".
 */
class LoginAsAuthorizationCheckerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    // --- Platform admin paths ---------------------------------------------------------

    public function testGlobalAdminCanImpersonateAdmin(): void
    {
        $impersonator = $this->createUser('login_as_global_admin', '', '', 'ROLE_GLOBAL_ADMIN');
        $target = $this->createUser('login_as_target_admin', '', '', 'ROLE_ADMIN');

        $this->assertTrue($this->decide($impersonator, $target));
    }

    public function testPlainAdminCanImpersonateAdmin(): void
    {
        $impersonator = $this->createUser('login_as_plain_admin', '', '', 'ROLE_ADMIN');
        $target = $this->createUser('login_as_other_admin', '', '', 'ROLE_ADMIN');

        $this->assertTrue($this->decide($impersonator, $target));
    }

    public function testPlainAdminCannotImpersonateGlobalAdmin(): void
    {
        $impersonator = $this->createUser('login_as_plain_admin_2', '', '', 'ROLE_ADMIN');
        $target = $this->createUser('login_as_global_admin_target', '', '', 'ROLE_GLOBAL_ADMIN');

        $this->assertFalse($this->decide($impersonator, $target));
    }

    /**
     * A non-global admin registered on a non-root URL may still impersonate a student who
     * shares that same URL.
     */
    public function testPlainAdminCanImpersonateStudentOnOwnUrl(): void
    {
        $impersonator = $this->createUser('login_as_plain_admin_3', '', '', 'ROLE_ADMIN');
        $childUrl = $this->moveToOtherUrl($impersonator);

        $target = $this->createUser('login_as_own_url_student', '', '', 'ROLE_STUDENT');
        $this->moveToOtherUrl($target, $childUrl);

        $this->assertTrue($this->decide($impersonator, $target));
    }

    /**
     * A non-global admin is confined to the access URL(s) they share with the target, exactly
     * like AccessUrlScopeHelper::canEditUser() for editing; without it, any admin of one portal
     * could impersonate a student who exists only on another one (history-authz-01).
     */
    public function testPlainAdminCannotImpersonateStudentOfAnotherUrl(): void
    {
        $impersonator = $this->createUser('login_as_plain_admin_4', '', '', 'ROLE_ADMIN');
        $this->moveToOtherUrl($impersonator);

        $target = $this->createUser('login_as_foreign_url_student', '', '', 'ROLE_STUDENT');
        $this->moveToOtherUrl($target);

        $this->assertFalse($this->decide($impersonator, $target));
    }

    /**
     * A ROLE_GLOBAL_ADMIN registered at the topmost URL of a tree is unrestricted and keeps
     * impersonating across every URL, same as AccessUrlScopeHelper::canEditUser().
     */
    public function testUnrestrictedGlobalAdminCanImpersonateStudentOfAnotherUrl(): void
    {
        $impersonator = $this->createUser('login_as_global_admin_2', '', '', 'ROLE_GLOBAL_ADMIN');
        $target = $this->createUser('login_as_global_admin_target_student', '', '', 'ROLE_STUDENT');
        $this->moveToOtherUrl($target);

        $this->assertTrue($this->decide($impersonator, $target));
    }

    public function testGlobalAdminOfAChildUrlOnlyImpersonatesTheUsersTheyMayEdit(): void
    {
        $main = $this->getAccessUrl();
        $child = $this->createUrl('http://login-as-child.example.com/', $main);
        $scoped = $this->createUserOnUrl('login_as_scoped_global', 'ROLE_GLOBAL_ADMIN', $child);
        $unrestricted = $this->createUserOnUrl('login_as_main_global', 'ROLE_GLOBAL_ADMIN', $main);

        $this->assertFalse($this->decide($scoped, $unrestricted));
        $this->assertFalse($this->decide($scoped, $this->createUserOnUrl('login_as_child_global', 'ROLE_GLOBAL_ADMIN', $child)));
        $this->assertFalse($this->decide($scoped, $this->createUserOnUrl('login_as_main_admin', 'ROLE_ADMIN', $main)));
        $this->assertFalse($this->decide($scoped, $this->createUserOnUrl('login_as_main_learner', 'ROLE_STUDENT', $main)));
        $this->assertTrue($this->decide($scoped, $this->createUserOnUrl('login_as_child_admin', 'ROLE_ADMIN', $child)));
        $this->assertTrue($this->decide($scoped, $this->createUserOnUrl('login_as_child_learner', 'ROLE_STUDENT', $child)));

        $this->assertTrue($this->decide($unrestricted, $scoped));
        $this->assertTrue($this->decide($unrestricted, $this->createUserOnUrl('login_as_child_learner_2', 'ROLE_STUDENT', $child)));
    }

    public function testPlainAdminOnlyImpersonatesTheUsersOfTheirUrl(): void
    {
        $main = $this->getAccessUrl();
        $child = $this->createUrl('http://login-as-child.example.com/', $main);
        $other = $this->createUrl('http://login-as-sibling.example.com/', $main);
        $admin = $this->createUserOnUrl('login_as_child_plain', 'ROLE_ADMIN', $child);

        $this->assertTrue($this->decide($admin, $this->createUserOnUrl('login_as_same_url', 'ROLE_STUDENT', $child)));
        $this->assertFalse($this->decide($admin, $this->createUserOnUrl('login_as_sibling_url', 'ROLE_STUDENT', $other)));
        $this->assertFalse($this->decide($admin, $this->createUserOnUrl('login_as_main_admin', 'ROLE_ADMIN', $main)));
    }

    public function testTheFirewallRefusesTheSwitchToAGlobalAdminOfTheMainUrl(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $main = $this->getAccessUrl();
        $scoped = $this->createUserOnUrl('switch_scoped', 'ROLE_GLOBAL_ADMIN', $this->createUrl('http://switch-child.example.com/', $main));
        $this->createUserOnUrl('switch_main', 'ROLE_GLOBAL_ADMIN', $main);

        $browser = $client->getKernelBrowser();
        $browser->loginUser($scoped);
        $browser->request('GET', '/?_switch_user=switch_main');

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('switch_scoped', $this->loggedInUsername($browser));
    }

    // --- Session administrator paths ---------------------------------------------------

    public function testSessionAdminCanImpersonateLearnersOnlyByDefault(): void
    {
        $this->allowSessionAdminLoginAsTeacher('false');
        $sessionAdmin = $this->createUser('login_as_sa', '', '', 'ROLE_SESSION_MANAGER');

        $this->assertTrue($this->decide($sessionAdmin, $this->createUserWithStatus('login_as_sa_learner', STUDENT, 'ROLE_STUDENT')));
        $this->assertFalse($this->decide($sessionAdmin, $this->createUserWithStatus('login_as_sa_teacher', COURSEMANAGER, 'ROLE_TEACHER')));
    }

    public function testSessionAdminCanImpersonateTeachersWhenTheSettingAllowsIt(): void
    {
        $this->allowSessionAdminLoginAsTeacher('true');
        $sessionAdmin = $this->createUser('login_as_sa_2', '', '', 'ROLE_SESSION_MANAGER');

        $this->assertTrue($this->decide($sessionAdmin, $this->createUserWithStatus('login_as_sa_teacher_2', COURSEMANAGER, 'ROLE_TEACHER')));
    }

    /**
     * The status of an account does not tell its roles: a learner or a teacher can also be an HR manager.
     */
    public function testSessionAdminCannotImpersonateAnAccountWithARoleTheyLack(): void
    {
        $this->allowSessionAdminLoginAsTeacher('true');
        $sessionAdmin = $this->createUser('login_as_sa_3', '', '', 'ROLE_SESSION_MANAGER');

        foreach ([STUDENT, COURSEMANAGER] as $status) {
            foreach (['ROLE_HR', 'ROLE_QUESTION_MANAGER'] as $role) {
                $target = $this->createUserWithStatus('login_as_sa_'.$status.strtolower($role), $status, $role);
                $this->assertFalse($this->decide($sessionAdmin, $target), $status.' '.$role);
            }
        }
    }

    /**
     * An account that is not assigned to the current URL cannot log in there, so nobody enters as that account.
     */
    public function testSessionAdminCannotImpersonateAnAccountOfAnotherUrl(): void
    {
        $this->allowSessionAdminLoginAsTeacher('false');
        $sessionAdmin = $this->createUser('login_as_sa_4', '', '', 'ROLE_SESSION_MANAGER');
        $learner = $this->createUserWithStatus('login_as_sa_here', STUDENT, 'ROLE_STUDENT');
        $foreigner = $this->createUserWithStatus('login_as_sa_elsewhere', STUDENT, 'ROLE_STUDENT');
        $this->moveToOtherUrl($foreigner);

        $this->assertTrue($this->decide($sessionAdmin, $learner));
        $this->assertFalse($this->decide($sessionAdmin, $foreigner));
    }

    // --- HR manager (DRH) paths -------------------------------------------------------

    public function testHrManagerCanImpersonateRrhhFollowedStudent(): void
    {
        $drh = $this->createUser('login_as_drh', '', '', 'ROLE_HR');
        $student = $this->createUser('login_as_drh_student');
        $this->linkRrhh($student, $drh);

        $this->assertTrue($this->decide($drh, $student));
    }

    public function testHrManagerCannotImpersonateUnfollowedStudent(): void
    {
        $drh = $this->createUser('login_as_drh_2', '', '', 'ROLE_HR');
        $student = $this->createUser('login_as_unrelated_student');

        $this->assertFalse($this->decide($drh, $student));
    }

    /**
     * The HRM relation is platform-wide, so it must not reach an account of another portal.
     */
    public function testHrManagerCannotImpersonateFollowedStudentOfAnotherUrl(): void
    {
        $drh = $this->createUser('login_as_drh_url', '', '', 'ROLE_HR');
        $student = $this->createUser('login_as_drh_foreign_student');
        $this->linkRrhh($student, $drh);
        $this->moveToOtherUrl($student);

        $this->assertFalse($this->decide($drh, $student));
    }

    /**
     * Legacy parity: belonging to a session the DRH coaches must NOT grant impersonation
     * rights — only the direct RRHH relation does.
     */
    public function testHrManagerCannotImpersonateUserInCoachedSession(): void
    {
        $drh = $this->createUser('login_as_drh_3', '', '', 'ROLE_HR');
        $student = $this->createUser('login_as_session_student');
        // DRH coaches the session and the student is enrolled, but there is no RRHH relation.
        $this->enrolStudentInDrhSession($student, $drh);

        $this->assertFalse($this->decide($drh, $student));
    }

    /**
     * Privilege-escalation guard: a followed user holding a role the DRH lacks
     * (here ROLE_SESSION_MANAGER) must never be impersonable.
     */
    public function testHrManagerCannotImpersonateFollowedSessionAdmin(): void
    {
        $drh = $this->createUser('login_as_drh_4', '', '', 'ROLE_HR');
        $sessionAdmin = $this->createUser('login_as_followed_session_admin', '', '', 'ROLE_SESSION_MANAGER');
        $this->linkRrhh($sessionAdmin, $drh);

        $this->assertFalse($this->decide($drh, $sessionAdmin));
    }

    public function testHrManagerCannotImpersonateFollowedAdmin(): void
    {
        $drh = $this->createUser('login_as_drh_5', '', '', 'ROLE_HR');
        $admin = $this->createUser('login_as_followed_admin', '', '', 'ROLE_ADMIN');
        $this->linkRrhh($admin, $drh);

        $this->assertFalse($this->decide($drh, $admin));
    }

    /**
     * A teacher is not "higher" than a DRH: ROLE_HR already reaches ROLE_TEACHER through the
     * role hierarchy, so impersonating a followed teacher is not an escalation.
     */
    public function testHrManagerCanImpersonateFollowedTeacher(): void
    {
        $drh = $this->createUser('login_as_drh_6', '', '', 'ROLE_HR');
        $teacher = $this->createUser('login_as_followed_teacher', '', '', 'ROLE_TEACHER');
        $this->linkRrhh($teacher, $drh);

        $this->assertTrue($this->decide($drh, $teacher));
    }

    // --- Helpers ----------------------------------------------------------------------

    /**
     * Runs canLoginAs() with the legacy Container forced to null, proving the decision is
     * free of any legacy-Container dependency.
     */
    private function decide(User $impersonator, User $target): bool
    {
        /** @var LoginAsAuthorizationChecker $checker */
        $checker = self::getContainer()->get(LoginAsAuthorizationChecker::class);

        $previous = Container::$container;
        Container::$container = null;

        try {
            return $checker->canLoginAs($impersonator, $target);
        } finally {
            Container::$container = $previous;
        }
    }

    private function createUrl(string $address, AccessUrl $parent): AccessUrl
    {
        $url = (new AccessUrl())
            ->setUrl($address)
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($parent)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($url);

        return $url;
    }

    private function createUserOnUrl(string $username, string $role, AccessUrl $url): User
    {
        $user = $this->createUser($username, '', '', $role);
        $em = $this->getEntityManager();
        $em->createQuery('DELETE '.AccessUrlRelUser::class.' r WHERE r.user = :user')->execute(['user' => $user->getId()]);
        $em->persist((new AccessUrlRelUser())->setUrl($url)->setUser($user));
        $em->flush();

        return $user;
    }

    private function loggedInUsername(KernelBrowser $browser): ?string
    {
        $token = unserialize((string) $browser->getRequest()->getSession()->get('_security_main'));

        return $token instanceof TokenInterface ? $token->getUserIdentifier() : null;
    }

    private function allowSessionAdminLoginAsTeacher(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('session.allow_session_admin_login_as_teacher', $value);
    }

    private function createUserWithStatus(string $username, int $status, string $role): User
    {
        $user = $this->createUser($username, '', '', $role)->setStatus($status);
        $this->getEntityManager()->flush();

        return $user;
    }

    /**
     * Reassigns $user from the current (default, root) access URL to $url, or to a freshly
     * created child URL when none is given, so a user moved without that same $url shares no
     * access URL with $user anymore. Returns the URL, so a second user can be moved to the
     * same one.
     */
    private function moveToOtherUrl(User $user, ?AccessUrl $url = null): AccessUrl
    {
        $em = $this->getEntityManager();
        if (null === $url) {
            $url = (new AccessUrl())
                ->setUrl('https://other-portal.example.com/')
                ->setDescription('')
                ->setActive(1)
                ->setCreator($this->getUser('admin'))
                ->setParent($this->getAccessUrl())
            ;
            $em->persist($url);
        }
        foreach ($user->getPortals() as $portal) {
            $portal->setUrl($url);
        }
        $em->flush();

        return $url;
    }

    private function linkRrhh(User $student, User $drh): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new UserRelUser())
                ->setUser($student)
                ->setFriend($drh)
                ->setRelationType(UserRelUser::USER_RELATION_TYPE_RRHH)
        );
        $em->flush();
    }

    private function enrolStudentInDrhSession(User $student, User $drh): void
    {
        $sessionRepo = self::getContainer()->get(SessionRepository::class);

        $course = $this->createCourse('LoginAs DRH course');
        $session = $this->createSession('LoginAs DRH session');
        $session
            ->addCourse($course)
            ->addUserInSession(Session::DRH, $drh)
        ;
        $sessionRepo->update($session);

        $sessionRepo->addUserInCourse(Session::STUDENT, $student, $course, $session);
        $sessionRepo->update($session);
    }
}
