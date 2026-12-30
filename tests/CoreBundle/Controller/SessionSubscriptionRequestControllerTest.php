<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SessionSubscriptionRequestControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string BASE = '/session-subscription-data';

    public function testLearnerBossAndAdministratorEachSeeAndDoOnlyTheirPart(): void
    {
        $client = self::createClient();
        $this->setting('session_subscription_requests_enabled', 'true');
        $session = $this->requestableSession(Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN);
        [$student, $boss, $other] = [$this->createUser('ssrc_student'), $this->createUser('ssrc_boss'), $this->createUser('ssrc_other')];
        $this->makeBoss($boss, $student);
        $sessionId = (int) $session->getId();
        $state = self::BASE.'/state?sessionIds[]='.$sessionId;

        $client->loginUser($student);
        self::assertNull($this->call($client, 'GET', $state)['sessions'][$sessionId]['status']);
        $id = (int) $this->call($client, 'POST', self::BASE.'/requests', ['sessionId' => $sessionId], 201)['id'];
        $this->call($client, 'POST', self::BASE.'/requests', ['sessionId' => $sessionId], 422);
        self::assertSame(SessionSubscriptionRequest::PENDING_BOSS, $this->call($client, 'GET', $state)['sessions'][$sessionId]['status']);
        self::assertSame(1, $this->call($client, 'GET', self::BASE.'/requests/mine')['total']);
        $this->call($client, 'GET', self::BASE.'/requests/queue', status: 403);
        $this->call($client, 'POST', self::BASE."/requests/$id/boss-decision", ['approve' => true], 422);
        $this->call($client, 'POST', self::BASE."/requests/$id/decision", ['approve' => true], 422);

        $client->loginUser($other);
        self::assertSame(0, $this->call($client, 'GET', self::BASE.'/requests/mine')['total']);
        self::assertSame(0, $this->call($client, 'GET', self::BASE.'/requests/approvals')['total']);
        $this->call($client, 'POST', self::BASE."/requests/$id/cancel", [], 422);
        $this->call($client, 'POST', self::BASE."/requests/$id/boss-decision", ['approve' => true], 422);

        $client->loginUser($boss);
        $approvals = $this->call($client, 'GET', self::BASE.'/requests/approvals');
        self::assertSame(1, $approvals['total']);
        self::assertSame('ssrc_student', $approvals['items'][0]['user']['username']);
        $this->call($client, 'POST', self::BASE."/requests/$id/boss-decision", [], 400);
        $this->call($client, 'POST', self::BASE."/requests/$id/boss-decision", ['approve' => true]);

        $client->loginUser($this->getAdmin());
        $queue = $this->call($client, 'GET', self::BASE.'/requests/queue?sessionId='.$sessionId);
        self::assertSame(1, $queue['total']);
        self::assertSame(0, $queue['items'][0]['session']['takenSeats']);
        self::assertSame(
            SessionSubscriptionRequest::APPROVED,
            $this->call($client, 'POST', self::BASE."/requests/$id/decision", ['approve' => true])['status'],
        );
        self::assertSame(0, $this->call($client, 'GET', self::BASE.'/requests/queue?sessionId='.$sessionId)['total']);
    }

    public function testTheStudentBossRejectsWithAReason(): void
    {
        $client = self::createClient();
        $this->setting('session_subscription_requests_enabled', 'true');
        $sessionId = (int) $this->requestableSession(Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN)->getId();
        [$student, $boss] = [$this->createUser('ssrc_refused'), $this->createUser('ssrc_refusing')];
        $this->makeBoss($boss, $student);

        $client->loginUser($student);
        $id = (int) $this->call($client, 'POST', self::BASE.'/requests', ['sessionId' => $sessionId], 201)['id'];

        $client->loginUser($boss);
        $decision = $this->call($client, 'POST', self::BASE."/requests/$id/boss-decision", ['approve' => false, 'reason' => 'Too many credits']);
        self::assertSame(SessionSubscriptionRequest::REJECTED_BOSS, $decision['status']);
    }

    public function testTheSessionOverviewShowsTheRequestPropertiesOnlyWithTheFeature(): void
    {
        $client = self::createClient();
        $this->setting('session_subscription_requests_enabled', 'true');
        $session = $this->requestableSession(Session::SUBSCRIPTION_REQUEST_ADMIN);
        $session->setSeats(12)->setSubscriptionTerms('Read this first');
        $this->getEntityManager()->flush();
        $url = '/admin/session-overview-data/'.$session->getId();
        $client->loginUser($this->getAdmin());

        $properties = $this->call($client, 'GET', $url)['subscriptionRequests'];
        self::assertSame(Session::SUBSCRIPTION_REQUEST_ADMIN, $properties['mode']);
        self::assertSame(12, $properties['seats']);
        self::assertSame(0, $properties['takenSeats']);
        self::assertSame('Read this first', $properties['terms']);

        $this->setting('session_subscription_requests_enabled', 'false');
        self::assertNull($this->call($client, 'GET', $url)['subscriptionRequests']);
    }

    public function testSessionAdministratorQueueFollowsTheManageAllSessionsSetting(): void
    {
        $client = self::createClient();
        $this->setting('session_subscription_requests_enabled', 'true');
        $own = $this->requestableSession(Session::SUBSCRIPTION_REQUEST_ADMIN);
        $other = $this->requestableSession(Session::SUBSCRIPTION_REQUEST_ADMIN);
        $sessionAdmin = $this->createUser('ssrc_sadmin', role: 'ROLE_SESSION_MANAGER');
        $own->addSessionAdmin($sessionAdmin);
        $this->getEntityManager()->flush();
        $ids = [(int) $own->getId(), (int) $other->getId()];
        $student = $this->createUser('ssrc_queued');

        $client->loginUser($student);
        foreach ($ids as $sessionId) {
            $this->call($client, 'POST', self::BASE.'/requests', ['sessionId' => $sessionId], 201);
        }

        $this->setting('session.allow_session_admins_to_manage_all_sessions', 'false');
        $client->loginUser($sessionAdmin);
        $queue = $this->call($client, 'GET', self::BASE.'/requests/queue');
        self::assertSame(1, $queue['total']);
        self::assertSame($ids[0], $queue['items'][0]['session']['id']);

        $this->setting('session.allow_session_admins_to_manage_all_sessions', 'true');
        self::assertSame(2, $this->call($client, 'GET', self::BASE.'/requests/queue')['total']);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(KernelBrowser $client, string $method, string $url, ?array $body = null, int $status = 200): array
    {
        $client->request(
            $method,
            $url,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            content: null === $body ? null : (string) json_encode((object) $body),
        );
        $response = $client->getResponse();
        self::assertSame($status, $response->getStatusCode(), substr((string) $response->getContent(), 0, 2000));

        return (array) json_decode((string) $response->getContent(), true);
    }

    private function requestableSession(int $mode): Session
    {
        $session = $this->createSession('ssrc '.bin2hex(random_bytes(4)));
        $session->setSubscriptionRequestMode($mode);
        $session->setAccessStartDate(null)->setAccessEndDate(null);
        $this->getEntityManager()->flush();

        return $session;
    }

    private function setting(string $variable, string $value): void
    {
        $name = str_contains($variable, '.') ? $variable : 'workflows.'.$variable;
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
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
}
