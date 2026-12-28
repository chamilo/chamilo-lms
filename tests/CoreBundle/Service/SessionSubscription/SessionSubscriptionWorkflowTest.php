<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\SessionSubscription;

use Chamilo\CoreBundle\Component\LegacyCliBootstrapper;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\SessionCatalogueSubscriptionHelper;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Service\SessionSubscription\SessionSubscriptionWorkflow;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionEligibilityChecker;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestException;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestNotifier;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestPermissions;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestSettings;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Closure;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class SessionSubscriptionWorkflowTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        // Subscribing goes through the legacy SessionManager, which a web request prepares.
        LegacyCliBootstrapper::bootstrap(self::$kernel, $this->getEntityManager());
    }

    public function testSwitchedOffNothingIsRequestedAndSelfSubscriptionStays(): void
    {
        $session = $this->requestableSession('Off', Session::SUBSCRIPTION_REQUEST_ADMIN);
        $student = $this->createUser('ssr_off');

        self::assertTrue($this->catalogue()->canSelfSubscribe($session, $student));
        $this->assertRefused(fn () => $this->workflow()->request($student, $session), 'cannot be requested');

        $this->set('session_subscription_requests_enabled', 'true');
        self::assertFalse($this->catalogue()->canSelfSubscribe($session, $student), 'A session with requests is closed to self-subscription.');

        $session->setSubscriptionRequestMode(Session::SUBSCRIPTION_REQUEST_OFF);
        $this->getEntityManager()->flush();
        self::assertTrue($this->catalogue()->canSelfSubscribe($session, $student));
    }

    public function testASessionOfAnotherPortalCannotBeRequested(): void
    {
        $this->enable();
        $session = $this->requestableSession('Elsewhere', Session::SUBSCRIPTION_REQUEST_ADMIN);
        foreach ($session->getUrls() as $relation) {
            $this->getEntityManager()->remove($relation);
        }
        $session->getUrls()->clear();
        $this->getEntityManager()->flush();
        $student = $this->createUser('ssr_elsewhere');

        $this->assertRefused(fn () => $this->workflow()->request($student, $session), 'cannot be requested');
    }

    public function testBossThenAdministratorSubscribesTheLearner(): void
    {
        $this->enable();
        $session = $this->requestableSession('Two steps', Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN);
        [$student, $boss] = [$this->createUser('ssr_student'), $this->createUser('ssr_boss')];
        $this->makeBoss($boss, $student);
        $admin = $this->getUser('admin');

        $request = $this->workflow()->request($student, $session);
        self::assertSame(SessionSubscriptionRequest::PENDING_BOSS, $request->getStatus());
        $this->assertRefused(fn () => $this->workflow()->request($student, $session), 'already have a pending request');
        $this->assertRefused(fn () => $this->workflow()->decideAsAdmin($request, $admin, true), 'cannot decide');
        $this->assertRefused(fn () => $this->workflow()->decideAsBoss($request, $student, true), 'cannot decide');

        $this->workflow()->decideAsBoss($request, $boss, true);
        self::assertSame(SessionSubscriptionRequest::PENDING_ADMIN, $request->getStatus());
        $this->assertRefused(fn () => $this->workflow()->decideAsAdmin($request, $boss, true), 'cannot decide');
        self::assertSame(0, $this->workflow()->countTakenSeats($session));

        $this->workflow()->decideAsAdmin($request, $admin, true);
        self::assertSame(SessionSubscriptionRequest::APPROVED, $request->getStatus());
        self::assertSame(1, $this->workflow()->countTakenSeats($session));
        $this->assertRefused(fn () => $this->workflow()->request($student, $session), 'already subscribed');
    }

    public function testARejectedOrCancelledRequestCanBeMadeAgain(): void
    {
        $this->enable();
        $session = $this->requestableSession('Again', Session::SUBSCRIPTION_REQUEST_ADMIN);
        $student = $this->createUser('ssr_again');

        $first = $this->workflow()->request($student, $session);
        $this->workflow()->decideAsAdmin($first, $this->getUser('admin'), false, ' Not this time ');
        self::assertSame(SessionSubscriptionRequest::REJECTED_ADMIN, $first->getStatus());
        self::assertSame('Not this time', $first->getReason());

        $second = $this->workflow()->request($student, $session);
        $this->assertRefused(fn () => $this->workflow()->cancel($second, $this->getUser('admin')), 'cannot be cancelled');
        $this->workflow()->cancel($second, $student);
        self::assertSame(SessionSubscriptionRequest::CANCELLED, $second->getStatus());
        self::assertSame(SessionSubscriptionRequest::PENDING_ADMIN, $this->workflow()->request($student, $session)->getStatus());
    }

    public function testLearnerWithoutBossGoesToTheAdministratorsOrIsRefused(): void
    {
        $this->enable();
        $session = $this->requestableSession('No boss', Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN);

        $skipped = $this->workflow()->request($this->createUser('ssr_noboss1'), $session);
        self::assertSame(SessionSubscriptionRequest::PENDING_ADMIN, $skipped->getStatus());

        $this->set('session_subscription_request_without_boss', 'block');
        $student = $this->createUser('ssr_noboss2');
        $this->assertRefused(fn () => $this->workflow()->request($student, $session), 'no student boss');
    }

    public function testAFullSessionQueuesRequestsButDoesNotApproveThem(): void
    {
        $this->enable();
        $session = $this->requestableSession('Full', Session::SUBSCRIPTION_REQUEST_ADMIN, seats: 1);
        $admin = $this->getUser('admin');

        $first = $this->workflow()->request($this->createUser('ssr_seat1'), $session);
        $second = $this->workflow()->request($this->createUser('ssr_seat2'), $session);
        $this->workflow()->decideAsAdmin($first, $admin, true);

        $this->assertRefused(fn () => $this->workflow()->decideAsAdmin($second, $admin, true), 'no free seat');
        self::assertSame(SessionSubscriptionRequest::PENDING_ADMIN, $second->getStatus(), 'It stays in the waiting list.');
        self::assertSame(1, $this->workflow()->countTakenSeats($session));
    }

    public function testTermsMustBeAcceptedAndAreKept(): void
    {
        $this->enable();
        $this->set('session_subscription_request_terms', 'Default terms');
        $session = $this->requestableSession('Terms', Session::SUBSCRIPTION_REQUEST_ADMIN);
        $session->setSubscriptionTerms('Session terms');
        $this->getEntityManager()->flush();
        $student = $this->createUser('ssr_terms');

        $this->assertRefused(fn () => $this->workflow()->request($student, $session), 'accept the terms');
        $request = $this->workflow()->request($student, $session, true);

        self::assertSame('Session terms', $request->getTermsSnapshot());
        self::assertNotNull($request->getTermsAcceptedAt());
    }

    public function testYearlyLimitsCanBeReachedButNotExceededAndCountPendingRequests(): void
    {
        $this->enable();
        $this->set('session_subscription_request_max_sessions', '2');
        $this->set('session_subscription_request_max_hours', '30');
        $this->set('session_subscription_request_max_cost', '100');
        $student = $this->createUser('ssr_limits');

        // Exactly 30 hours and a cost of 100: allowed.
        $this->workflow()->request($student, $this->requestableSession('L1', Session::SUBSCRIPTION_REQUEST_ADMIN, hours: 10, cost: 40.0));
        $this->workflow()->request($student, $this->requestableSession('L2', Session::SUBSCRIPTION_REQUEST_ADMIN, hours: 20, cost: 60.0));

        $third = $this->requestableSession('L3', Session::SUBSCRIPTION_REQUEST_ADMIN, hours: 1, cost: 0.5);

        try {
            $this->workflow()->request($student, $third);
            self::fail('All three limits are exceeded.');
        } catch (SubscriptionRequestException $e) {
            self::assertCount(3, $e->getViolations());
        }

        foreach (['sessions', 'hours', 'cost'] as $limit) {
            $this->set('session_subscription_request_max_'.$limit, '0');
        }
        self::assertSame(SessionSubscriptionRequest::PENDING_ADMIN, $this->workflow()->request($student, $third)->getStatus());
    }

    public function testInductionSessionMustBePassedWhenRequired(): void
    {
        $this->enable();
        $induction = $this->createSession('ssr induction');
        $course = $this->createCourse('ssr induction course');
        $induction->addCourse($course);
        $this->getEntityManager()->flush();
        $session = $this->requestableSession('After induction', Session::SUBSCRIPTION_REQUEST_ADMIN);
        $session->setInductionSession($induction);
        $this->getEntityManager()->flush();
        $student = $this->createUser('ssr_induction');
        $request = fn () => $this->workflow()->request($student, $session);

        // Without the global switch the session named is ignored.
        $this->workflow()->cancel($request(), $student);

        $this->set('session_subscription_request_require_induction', 'true');
        $this->assertRefused($request, 'first');

        $induction->addUserInSession(Session::STUDENT, $student);
        $category = (new GradebookCategory())
            ->setTitle('root')
            ->setCourse($course)
            ->setSession($induction)
            ->setUser($this->getUser('admin'))
            ->setWeight(100)
            ->setVisible(true)
            ->setCertifMinScore(50)
        ;
        $this->getEntityManager()->persist($category);
        $this->getEntityManager()->flush();
        $this->assertRefused($request, 'first');

        $category->setCertifMinScore(0);
        $this->getEntityManager()->flush();
        self::assertSame(SessionSubscriptionRequest::PENDING_ADMIN, $request()->getStatus());
    }

    public function testSessionAdministratorsDecideOnTheirSessionsUnlessTheyManageAll(): void
    {
        $this->enable();
        $own = $this->requestableSession('Own', Session::SUBSCRIPTION_REQUEST_ADMIN);
        $other = $this->requestableSession('Other', Session::SUBSCRIPTION_REQUEST_ADMIN);
        $sessionAdmin = $this->createUser('ssr_sadmin', role: 'ROLE_SESSION_MANAGER');
        $teacher = $this->createUser('ssr_teacher', role: 'ROLE_TEACHER');
        $own->addSessionAdmin($sessionAdmin);
        $own->addGeneralCoach($teacher);
        $this->getEntityManager()->flush();
        $student = $this->createUser('ssr_scoped');

        $onOwn = $this->workflow()->request($student, $own);
        $onOther = $this->workflow()->request($student, $other);

        $this->set('session.allow_session_admins_to_manage_all_sessions', 'false');
        $this->assertRefused(fn () => $this->workflow()->decideAsAdmin($onOwn, $teacher, true), 'cannot decide');
        $this->assertRefused(fn () => $this->workflow()->decideAsAdmin($onOther, $sessionAdmin, true), 'cannot decide');
        $this->workflow()->decideAsAdmin($onOwn, $sessionAdmin, true);

        $this->set('session.allow_session_admins_to_manage_all_sessions', 'true');
        $this->workflow()->decideAsAdmin($onOther, $sessionAdmin, true);
        self::assertSame(SessionSubscriptionRequest::APPROVED, $onOther->getStatus());
    }

    private function enable(): void
    {
        $this->set('session_subscription_requests_enabled', 'true');
    }

    private function set(string $variable, string $value): void
    {
        $name = str_contains($variable, '.') ? $variable : 'workflows.'.$variable;
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function requestableSession(
        string $title,
        int $mode,
        ?int $seats = null,
        ?int $hours = null,
        ?float $cost = null,
    ): Session {
        $session = $this->createSession('ssr '.$title);
        $session
            ->setSubscriptionRequestMode($mode)
            ->setSeats($seats)
            ->setTeachingHours($hours)
            ->setCost($cost)
        ;
        // A new session object ends "now"; these have no end date.
        $session->setAccessStartDate(null)->setAccessEndDate(null);
        $this->getEntityManager()->flush();

        return $session;
    }

    private function makeBoss(User $boss, User $student): void
    {
        $relation = (new UserRelUser())
            ->setUser($student)
            ->setFriend($boss)
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS)
        ;
        $this->getEntityManager()->persist($relation);
        $this->getEntityManager()->flush();
    }

    private function assertRefused(Closure $action, string $expected): void
    {
        try {
            $action();
        } catch (SubscriptionRequestException $e) {
            self::assertStringContainsString($expected, $e->getMessage());

            return;
        }

        self::fail('Expected a refusal: '.$expected);
    }

    private function catalogue(): SessionCatalogueSubscriptionHelper
    {
        return new SessionCatalogueSubscriptionHelper(
            $this->getEntityManager(),
            self::getContainer()->get(AccessUrlHelper::class),
            $this->requestSettings(),
            self::getContainer()->get(UsergroupRepository::class),
        );
    }

    public function testALearnerCannotEnterARequestableSessionThroughOneOfItsCourses(): void
    {
        $this->set('session_subscription_requests_enabled', 'true');
        $session = $this->requestableSession('Side door', Session::SUBSCRIPTION_REQUEST_ADMIN);
        $course = $this->createCourse('ssw door '.bin2hex(random_bytes(4)));
        $session->addCourse($course);
        $this->getEntityManager()->flush();
        $learner = $this->createUser('ssw_side_door');
        self::getContainer()->get('security.token_storage')
            ->setToken(new UsernamePasswordToken($learner, 'main', $learner->getRoles()))
        ;

        $result = self::getContainer()->get(CourseSubscriptionWriter::class)->subscribeCurrentUser(
            (int) $course->getId(),
            sessionId: (int) $session->getId(),
        );

        self::assertFalse($result->done);
        self::assertFalse($session->hasUserInSession($learner, Session::STUDENT));
    }

    private function requestSettings(): SubscriptionRequestSettings
    {
        return new SubscriptionRequestSettings(self::getContainer()->get(SettingsManager::class));
    }

    private function workflow(): SessionSubscriptionWorkflow
    {
        $container = self::getContainer();
        $settings = $this->requestSettings();
        $requests = $container->get(SessionSubscriptionRequestRepository::class);
        $users = $container->get(UserRepository::class);

        return new SessionSubscriptionWorkflow(
            $this->getEntityManager(),
            $settings,
            new SubscriptionRequestPermissions(
                $container->get(Security::class),
                $container->get(SettingsManager::class),
                $container->get(AccessUrlHelper::class),
                $users,
            ),
            new SubscriptionEligibilityChecker($this->getEntityManager(), $settings, $requests),
            $requests,
            $this->catalogue(),
            $container->get(AccessUrlHelper::class),
            $users,
            $container->get(SubscriptionRequestNotifier::class),
            $container->get(SessionSubscriptionWriter::class),
        );
    }
}
