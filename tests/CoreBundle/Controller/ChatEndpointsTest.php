<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The private chat between users (the dock) and its video call signalling.
 *
 * @psalm-type Result = array{status: int, data: mixed, body: string}
 */
final class ChatEndpointsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string API = '/account/chat/api/';
    private const string CALL = 'abcdefgh-1234567890';

    public function testADisabledChatDoesNothing(): void
    {
        $this->setting('chat.allow_global_chat', 'false');
        $user = $this->createUser('ch_off');
        $peer = $this->createUser('ch_off_peer');

        $this->assertSame([], $this->call('GET', 'start', [], $user)['data']['items']);
        $this->assertSame('disabled', $this->call('GET', 'heartbeat?presence_ids=1&include_contacts=1&since_id=7', [], $user)['data']['error']);
        $this->call('POST', 'send', ['to' => $peer->getId(), 'message' => 'hello'], $user);
        $this->assertSame(0, $this->stored($user));
        $this->assertSame([], $this->call('GET', 'history?user_id='.$peer->getId(), [], $user)['data']);
        $this->assertSame([], $this->call('GET', 'history_since?user_id='.$peer->getId(), [], $user)['data']);
        foreach ([['contacts', []], ['preview', ['message' => 'x']]] as [$path, $body]) {
            $this->assertStringNotContainsString($peer->getUsername(), $this->call('POST', $path, $body, $user)['body'], $path);
        }
        $this->assertFalse($this->call('POST', 'status', ['status' => 1], $user)['data']['ok']);
        $this->assertSame([], $this->call('POST', 'presence', ['ids' => (string) $peer->getId()], $user)['data']['presence']);
        $this->assertFalse($this->call('POST', 'ack', ['peer_id' => $peer->getId(), 'last_seen_id' => 1], $user)['data']['ok']);
    }

    public function testTwoFriendsExchangeMessagesThatOnlyTheySee(): void
    {
        $this->setting('chat.allow_global_chat', 'true');
        $anna = $this->createUser('ch_anna');
        $bert = $this->createUser('ch_bert');
        $carl = $this->createUser('ch_carl');
        $this->befriend($anna, $bert);
        $this->befriend($bert, $anna);

        $this->assertSame(200, $this->call('GET', 'start', [], $anna)['status']);
        $sent = $this->call('POST', 'send', ['to' => $bert->getId(), 'message' => 'Hello <script>alert(1)</script> Bert'], $anna);
        $this->assertSame(200, $sent['status'], $sent['body']);
        $this->assertSame(1, $this->stored($anna), $sent['body']);
        $this->assertGreaterThan(0, $sent['data']['id'] ?? 0, 'The dock reads the id of the stored message.');

        $history = $this->call('GET', 'history?user_id='.$anna->getId(), [], $bert);
        $this->assertStringContainsString('Bert', $history['body']);
        $this->assertStringNotContainsString('<script>', $history['body']);
        $since = $this->call('GET', 'history_since?user_id='.$anna->getId().'&since_id=0', [], $bert);
        $this->assertStringContainsString('Bert', $since['body']);
        $this->assertStringNotContainsString('Bert', $this->call('GET', 'history?user_id='.$anna->getId(), [], $carl)['body']);
        $this->assertSame([], $this->call('GET', 'history?user_id=0', [], $bert)['data']);
        $this->assertSame([], $this->call('GET', 'history_since?user_id=0', [], $bert)['data']);

        foreach (['min', 'tiny', 'full'] as $mode) {
            $beat = $this->call('GET', 'heartbeat?mode='.$mode.'&peer_id='.$anna->getId().'&presence_ids='.$anna->getId().'&include_contacts=1', [], $bert);
            $this->assertSame(200, $beat['status'], $mode.' '.$beat['body']);
        }

        $last = (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT MAX(id) FROM chat');
        $this->assertSame(400, $this->call('POST', 'ack', ['peer_id' => $anna->getId()], $bert)['status']);
        $this->assertSame(400, $this->call('POST', 'ack', ['peer_id' => 0, 'last_seen_id' => $last], $bert)['status']);
        // Someone else cannot mark their messages as read.
        $this->assertSame(0, $this->call('POST', 'ack', ['peer_id' => $anna->getId(), 'last_seen_id' => $last], $carl)['data']['updated']);
        $this->assertSame(1, $this->call('POST', 'ack', ['peer_id' => $anna->getId(), 'last_seen_id' => $last], $bert)['data']['updated']);

        $this->assertStringContainsString($bert->getFirstname(), $this->call('POST', 'contacts', [], $anna)['body']);
        $this->assertStringContainsString('hi', $this->call('POST', 'preview', ['message' => 'hi'], $anna)['body']);
        $this->assertSame(1, $this->call('POST', 'status', ['status' => 1], $anna)['data']['status']);
        $presence = $this->call('POST', 'presence', ['ids' => $bert->getId().',x,'.$carl->getId()], $anna)['data']['presence'];
        $this->assertEqualsCanonicalizing([$bert->getId(), $carl->getId()], array_keys($presence));
    }

    public function testACallIsOnlySignalledToAFriend(): void
    {
        $this->setting('chat.allow_global_chat', 'true');
        $this->setting('chat.hide_chat_video', 'false');
        $anna = $this->createUser('ch_caller');
        $bert = $this->createUser('ch_callee');
        $carl = $this->createUser('ch_stranger');
        $this->befriend($anna, $bert);
        $this->befriend($bert, $anna);
        $signal = fn (array $body, User $from): array => $this->call('POST', 'video/signal', $body + ['type' => 'hangup', 'call_id' => self::CALL], $from);

        $this->assertSame(400, $signal(['to' => $anna->getId()], $anna)['status'], 'Not oneself.');
        $this->assertSame(400, $signal(['to' => $bert->getId(), 'type' => 'shout'], $anna)['status']);
        $this->assertSame('invalid_call_id', $signal(['to' => $bert->getId(), 'call_id' => 'short'], $anna)['data']['error']);
        $this->assertSame(404, $signal(['to' => 999999999], $anna)['status']);
        $this->assertSame(403, $signal(['to' => $bert->getId()], $carl)['status']);
        $sent = $signal(['to' => $bert->getId()], $anna);
        $this->assertTrue($sent['data']['ok'], $sent['body']);
        $this->assertSame([], $this->call('GET', 'video/signals', [], $carl)['data']['signals']);
        $received = $this->call('GET', 'video/signals', [], $bert)['data']['signals'];
        $this->assertSame([[$anna->getId(), 'hangup']], array_map(static fn (array $s): array => [$s['from'], $s['type']], $received));

        $this->setting('chat.hide_chat_video', 'true');
        $this->assertFalse($signal(['to' => $bert->getId()], $anna)['data']['ok']);
        $this->assertSame([], $this->call('GET', 'video/signals', [], $bert)['data']['signals']);
    }

    private function befriend(User $user, User $friend): void
    {
        $em = $this->getEntityManager();
        $relation = (new UserRelUser())
            ->setUser($em->find(User::class, $user->getId()))
            ->setFriend($em->find(User::class, $friend->getId()))
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND)
        ;
        $em->persist($relation);
        $em->flush();
    }

    private function stored(User $from): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM chat WHERE from_user = ?', [$from->getId()]);
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function call(string $method, string $path, array $body, User $user): array
    {
        $options = [];
        if ('POST' === $method) {
            $options = [
                'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
                'extra' => ['parameters' => $body],
            ];
        }
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request($method, self::API.$path, $options);
        $status = $response->getStatusCode();
        $content = $response->getContent(false);

        return ['status' => $status, 'data' => json_decode($content, true), 'body' => $content];
    }
}
