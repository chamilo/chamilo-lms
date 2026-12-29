<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\LtiBundle\EventSubscriber;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseMembershipHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\LtiBundle\EventSubscriber\LtiProviderRequestSubscriber;
use Chamilo\LtiBundle\Security\LtiProviderLaunchToken;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A launch token proves a launch on the Access URL that issued it, and nowhere else: the same
 * installation signs every portal's tokens with one secret, so without the binding a token
 * minted on one portal would restore its user's session on a sibling portal.
 */
final class LtiProviderRequestSubscriberTest extends TestCase
{
    private const SECRET = 'test-secret';

    public function testTokenIssuedForAnotherAccessUrlDoesNotReachUserLookup(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getRepository');

        $this->handle($this->token(['access_url_id' => 2]), $entityManager);
    }

    public function testTokenWithoutAccessUrlBindingDoesNotReachUserLookup(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getRepository');

        $this->handle($this->token([]), $entityManager);
    }

    public function testTokenIssuedForCurrentAccessUrlIsProcessed(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('find')->with(1001)->willReturn(null);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('getRepository')->with(User::class)->willReturn($repository);

        $this->handle($this->token(['access_url_id' => 1]), $entityManager);
    }

    public function testTokenOpenedFromAnotherAddressDoesNotReachUserLookup(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getRepository');

        $this->handle($this->token(['access_url_id' => 1]), $entityManager, remoteAddress: '203.0.113.9');
    }

    public function testActiveSubscribedUserIsSignedInWithANewSessionId(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $sessionId = $session->getId();

        $tokenStorage = $this->handle($this->token(['access_url_id' => 1]), $this->entityManager($this->user()), $session);

        self::assertSame('learner', $tokenStorage->getToken()?->getUserIdentifier());
        self::assertNotSame($sessionId, $session->getId());
    }

    public function testDisabledUserIsNotSignedIn(): void
    {
        $user = $this->user()->setActive(User::INACTIVE);

        $tokenStorage = $this->handle($this->token(['access_url_id' => 1]), $this->entityManager($user));

        self::assertNull($tokenStorage->getToken());
    }

    public function testFailedSubscriptionCheckDoesNotSignIn(): void
    {
        $entityManager = $this->entityManager($this->user(), new RuntimeException('database down'));

        self::assertNull($this->handle($this->token(['access_url_id' => 1]), $entityManager)->getToken());
    }

    public function testSessionOfAnotherUserIsNotTakenOver(): void
    {
        $other = (new User())->setUsername('victim');
        $serialized = serialize(new UsernamePasswordToken($other, 'main', ['ROLE_USER']));
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_main', $serialized);

        $tokenStorage = $this->handle($this->token(['access_url_id' => 1]), $this->entityManager($this->user()), $session);

        self::assertNull($tokenStorage->getToken());
        self::assertSame($serialized, $session->get('_security_main'));
    }

    private function user(): User
    {
        $user = (new User())->setUsername('learner')->setActive(User::ACTIVE);
        (new ReflectionProperty(User::class, 'id'))->setValue($user, 1001);

        return $user;
    }

    /**
     * The user and the course exist, and the user has one subscription in it unless the count fails.
     */
    private function entityManager(User $user, ?RuntimeException $failure = null): EntityManagerInterface
    {
        $course = (new Course())->setTitle('Temp')->setCode('TEMP');
        (new ReflectionProperty(Course::class, 'id'))->setValue($course, 1);

        $users = $this->createStub(EntityRepository::class);
        $users->method('find')->willReturn($user);
        $courses = $this->createStub(EntityRepository::class);
        $courses->method('find')->willReturn($course);

        $query = $this->createStub(Query::class);
        $query->method('getSingleScalarResult')->willReturn(1);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        foreach (['select', 'from', 'where', 'andWhere', 'setParameter'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        $queryBuilder->method('getQuery')->willReturn($query);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => User::class === $class ? $users : $courses
        );
        if (null === $failure) {
            $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);
        } else {
            $entityManager->method('createQueryBuilder')->willThrowException($failure);
        }

        return $entityManager;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function token(array $extra): string
    {
        $helper = new LtiProviderLaunchToken(self::SECRET);

        return $helper->createToken($extra + [
            'client' => $helper->fingerprintClient('127.0.0.1'),
            'user_id' => 1001,
            'course_id' => 1,
            'course_code' => 'TEMP',
            'launch_id' => 'launch-1',
            'exp' => time() + 600,
        ]);
    }

    private function handle(
        string $token,
        EntityManagerInterface $entityManager,
        ?Session $session = null,
        string $remoteAddress = '127.0.0.1'
    ): TokenStorage {
        $accessUrl = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($accessUrl, 1);

        $accessUrlRepository = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepository->method('getFirstId')->willReturn(1);
        $accessUrlRepository->method('find')->willReturn($accessUrl);
        $accessUrlRepository->method('count')->willReturn(2);
        $accessUrlRepository->method('findOneBy')->willReturn($accessUrl);

        $request = Request::create('/main/lp/lp_controller.php', 'GET', ['lti_provider_token' => $token]);
        $request->server->set('REMOTE_ADDR', $remoteAddress);
        $request->setSession($session ?? new Session(new MockArraySessionStorage()));

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $tokenStorage = new TokenStorage();

        $subscriber = new LtiProviderRequestSubscriber(
            new LtiProviderLaunchToken(self::SECRET),
            $entityManager,
            $tokenStorage,
            new NullLogger(),
            new AccessUrlHelper($accessUrlRepository, $requestStack),
            new CourseMembershipHelper($entityManager, $this->createStub(SettingsManager::class)),
        );

        $subscriber->onKernelRequest(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST
        ));

        return $tokenStorage;
    }
}
