<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SessionSubscriptionNotificationTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTheBossDecidesFromTheSignedLinkWithoutLoggingInAndOnlyOnce(): void
    {
        $client = self::createClient();
        $this->setting('true');
        $session = $this->requestableSession();
        $student = $this->createUser('ssn_student');
        $boss = $this->createUser('ssn_boss');
        $this->makeBoss($boss, $student);
        $server = ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];

        $client->loginUser($student);
        $client->request('POST', '/session-subscription-data/requests', [], [], $server, json_encode(['sessionId' => $session->getId()]));
        self::assertResponseStatusCodeSame(201);
        $id = (int) json_decode((string) $client->getResponse()->getContent(), true)['id'];

        $bossMessage = $this->lastMessageTo($boss);
        self::assertStringContainsString($session->getTitle(), $bossMessage);
        self::assertMatchesRegularExpression('~/session-subscription/decide/'.$id.'\?[^"]+~', $bossMessage);
        preg_match('~/session-subscription/decide/'.$id.'\?([^"]+)~', $bossMessage, $matches);
        $query = html_entity_decode($matches[1]);
        $url = '/session-subscription-link-data/'.$id.'?';

        $client->restart();
        $client->request('GET', $url.str_replace('signature=', 'signature=0', $query));
        self::assertResponseStatusCodeSame(404);

        // Following the link decides nothing.
        $client->request('GET', $url.$query);
        self::assertResponseIsSuccessful();
        self::assertSame(SessionSubscriptionRequest::PENDING_BOSS, json_decode((string) $client->getResponse()->getContent(), true)['status']);

        $client->request('POST', $url.$query, [], [], $server, json_encode(['approve' => false, 'reason' => 'Not <now>']));
        self::assertResponseIsSuccessful();
        $rejection = $this->lastMessageTo($student);
        self::assertStringContainsString('Not &lt;now&gt;', $rejection);

        $client->request('POST', $url.$query, [], [], $server, json_encode(['approve' => true]));
        self::assertResponseStatusCodeSame(422);
    }

    public function testRemindersAreOnlySentWhenAskedTo(): void
    {
        $client = self::createClient();
        $this->setting('true');
        $session = $this->requestableSession();
        $student = $this->createUser('ssn_waiting');
        $boss = $this->createUser('ssn_reminded');
        $this->makeBoss($boss, $student);
        $client->loginUser($student);
        $client->request('POST', '/session-subscription-data/requests', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'], json_encode(['sessionId' => $session->getId()]));
        self::assertResponseStatusCodeSame(201);
        $before = $this->countMessagesTo($boss);

        $command = new CommandTester((new Application(self::$kernel))->find('chamilo:subscription-request:remind'));
        $command->execute([]);
        self::assertStringContainsString('ssn_reminded (student boss): 1 request(s)', $command->getDisplay());
        self::assertSame($before, $this->countMessagesTo($boss));

        $command->execute(['--send' => true]);
        self::assertSame($before + 1, $this->countMessagesTo($boss));
    }

    public function testTheAdministratorStepWritesToTheSessionAdministrators(): void
    {
        $client = self::createClient();
        $this->setting('true');
        $session = $this->requestableSession();
        $session->setSubscriptionRequestMode(Session::SUBSCRIPTION_REQUEST_ADMIN);
        $admin = $this->createUser('ssn_session_admin', '', '', 'ROLE_SESSION_MANAGER');
        $session->addUserInSession(Session::SESSION_ADMIN, $admin);
        $this->getEntityManager()->flush();
        $client->loginUser($this->createUser('ssn_direct'));

        $client->request('POST', '/session-subscription-data/requests', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'], json_encode(['sessionId' => $session->getId()]));

        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('/session-subscription/queue?sid='.$session->getId(), $this->lastMessageTo($admin));
    }

    private function lastMessageTo(User $user): string
    {
        $messages = $this->messagesTo($user);
        self::assertNotEmpty($messages, 'No message for '.$user->getUsername());

        return (string) end($messages)->getContent();
    }

    private function countMessagesTo(User $user): int
    {
        return \count($this->messagesTo($user));
    }

    /**
     * @return Message[]
     */
    private function messagesTo(User $user): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('m')
            ->from(Message::class, 'm')
            ->innerJoin('m.receivers', 'r')
            ->where('r.receiver = :user AND r.receiverType = 1')
            ->setParameter('user', (int) $user->getId())
            ->orderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    private function requestableSession(): Session
    {
        $session = $this->createSession('ssn '.bin2hex(random_bytes(4)));
        $session->setSubscriptionRequestMode(Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN);
        $session->setAccessStartDate(null)->setAccessEndDate(null);
        $this->getEntityManager()->flush();

        return $session;
    }

    private function setting(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.session_subscription_requests_enabled', $value);
    }

    private function makeBoss(User $boss, User $student): void
    {
        $relation = (new UserRelUser())->setUser($student)->setFriend($boss)->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS);
        $this->getEntityManager()->persist($relation);
        $this->getEntityManager()->flush();
    }
}
