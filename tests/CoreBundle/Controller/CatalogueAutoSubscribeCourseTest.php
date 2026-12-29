<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * CatalogueController::autoSubscribeCourse() used to only check Course::getAllowSelfSignup()
 * (visibility !== REGISTERED), so a CLOSED course, a course with self-subscription disabled, or one
 * protected by a registration code all let a plain logged-in student in -- this endpoint creates a
 * session enrolling the caller as a student, and CourseVoter grants session students access.
 */
class CatalogueAutoSubscribeCourseTest extends WebTestCase
{
    use ChamiloTestTrait;

    private function enableAutoSession(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.course_subscription_in_user_s_session', 'true');
    }

    private function save(Course $course): void
    {
        /** @var CourseRepository $repo */
        $repo = self::getContainer()->get(CourseRepository::class);
        $repo->update($course);
    }

    private function createChildUrl(): AccessUrl
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);

        $child = (new AccessUrl())
            ->setUrl('https://cat-auto-sub-child-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        $urlRepo->create($child);

        return $child;
    }

    private function createUserOnUrl(string $username, AccessUrl $url, string $role = ''): User
    {
        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);

        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getAdmin())
            ->setCurrentUrl($url)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;

        if ('' !== $role) {
            $user->addRole($role);
        }

        $repo->updateUser($user);

        return $user;
    }

    public function testClosedCourseCannotBeAutoSubscribed(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $course = $this->createCourse('Cat closed '.uniqid());
        $course->setVisibility(Course::CLOSED);
        $this->save($course);

        $client->loginUser($this->createUser('cat_auto_sub_'.uniqid()));
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCourseWithSubscriptionDisabledCannotBeAutoSubscribed(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $course = $this->createCourse('Cat no-sub '.uniqid());
        $course->setSubscribe(false);
        $this->save($course);

        $client->loginUser($this->createUser('cat_auto_sub_'.uniqid()));
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCourseWithRegistrationCodeCannotBeAutoSubscribed(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $course = $this->createCourse('Cat reg-code '.uniqid());
        $course->setRegistrationCode('secret-code');
        $this->save($course);

        $client->loginUser($this->createUser('cat_auto_sub_'.uniqid()));
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * Regression: an eligible course (open, subscription allowed, no registration code) must keep
     * working exactly as before.
     */
    public function testEligibleCourseCanStillBeAutoSubscribed(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $course = $this->createCourse('Cat eligible '.uniqid());

        $client->loginUser($this->createUser('cat_auto_sub_'.uniqid()));
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertNotEmpty($data['sessionId'] ?? null);
    }

    /**
     * isEligibleForAutoSubscribe()'s own hand-rolled checks (visibility, subscribe flag,
     * registration code) never covered the catalogue's own deny-list: a course the platform
     * hides from the catalogue via the "show_in_catalogue" extra field must not be reachable
     * through this endpoint either, even though it is otherwise open and subscribable.
     */
    public function testCourseHiddenFromCatalogueCannotBeAutoSubscribed(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.only_show_selected_courses', 'true');
        $course = $this->createCourse('Cat hidden '.uniqid());

        $client->loginUser($this->createUser('cat_auto_sub_'.uniqid()));
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * CourseRelUserVoter::canCreate() (the same self-subscription rule for the ordinary
     * subscribe-myself path) grants a full eligibility bypass to ROLE_ADMIN only -- not to
     * ROLE_SESSION_MANAGER. This endpoint must match: a session manager is still just another
     * caller as far as a closed course is concerned.
     */
    public function testSessionManagerDoesNotBypassEligibilityChecks(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $course = $this->createCourse('Cat session-mgr '.uniqid());
        $course->setVisibility(Course::CLOSED);
        $this->save($course);

        $client->loginUser($this->createUser('cat_auto_sub_sm_'.uniqid(), '', '', 'ROLE_SESSION_MANAGER'));
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * A ROLE_GLOBAL_ADMIN is not automatically unrestricted: AccessUrlScopeHelper only treats one
     * registered in the topmost URL of a tree that way. One registered on a child URL manages
     * only that subtree, same as every other Multi URLs action, and must not reach a course that
     * belongs to an unrelated branch.
     */
    public function testSubtreeGlobalAdminCannotAutoSubscribeIntoACourseOutsideItsSubtree(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $child = $this->createChildUrl();
        $foreignUrl = $this->createChildUrl();
        $subtreeAdmin = $this->createUserOnUrl('cat_subtree_admin_'.uniqid(), $child, 'ROLE_GLOBAL_ADMIN');

        $course = (new Course())
            ->setTitle('Cat foreign subtree '.uniqid())
            ->addAccessUrl($foreignUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($course);

        $client->loginUser($subtreeAdmin);
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * The access-URL gate must not be satisfied merely because the course belongs to the Host-
     * resolved "current" URL: the actor must actually be registered there too. A plain admin
     * registered only on a child URL, with the request's Host resolving to root (the test
     * client's default), must still be refused for a course that belongs to root.
     */
    public function testPlainAdminNotRegisteredOnTheResolvedUrlCannotAutoSubscribe(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $child = $this->createChildUrl();
        // Not registered on the default/root URL at all -- only on $child.
        $plainAdmin = $this->createUserOnUrl('cat_plain_admin_unreg_'.uniqid(), $child, 'ROLE_ADMIN');
        // Belongs to root, the Host-resolved "current" URL for this request.
        $course = $this->createCourse('Cat root course '.uniqid());

        $client->loginUser($plainAdmin);
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * Admins keep their existing ability to auto-subscribe into any course regardless of its
     * restrictions (used as an admin preview tool) -- only non-privileged callers are now checked.
     */
    public function testAdminStillBypassesEligibilityChecks(): void
    {
        $client = static::createClient();
        $this->enableAutoSession();
        $course = $this->createCourse('Cat admin '.uniqid());
        $course->setVisibility(Course::CLOSED);
        $this->save($course);

        $client->loginUser($this->getAdmin());
        $client->request(
            'POST',
            '/catalogue/auto-subscribe-course/'.$course->getId(),
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();
    }
}
