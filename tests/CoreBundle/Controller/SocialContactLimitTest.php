<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\SessionLoginTrait;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One account cannot flood others: its social contacts are counted, and a social message only
 * goes where a message created through the API could go.
 */
final class SocialContactLimitTest extends AbstractApiTest
{
    use SessionLoginTrait;
    use ChamiloTestTrait;

    public function testInvitationsAreRefusedOnceTheSenderReachedTheLimit(): void
    {
        $sender = $this->createUser('contact_sender');
        $first = $this->createUser('contact_first');
        $second = $this->createUser('contact_second');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($sender));

        $this->getLimiter($sender)->reset();
        $client->request('POST', '/social-network/user-action', ['json' => [
            'targetUserId' => $first->getId(),
            'action' => 'send_invitation',
            'content' => 'Hello',
        ]]);
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['success' => 'Action completed successfully']);

        $this->getLimiter($sender)->consume(59);
        foreach (['send_invitation', 'send_message', 'send_friend_request_message'] as $action) {
            $client->request('POST', '/social-network/user-action', ['json' => [
                'targetUserId' => $second->getId(),
                'action' => $action,
                'content' => 'Hello',
            ]]);
            $this->assertResponseStatusCodeSame(429);
        }

        $client->request('POST', '/api/user_rel_users', ['json' => [
            'user' => $sender->getIri(),
            'friend' => $second->getIri(),
            'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
        ]]);
        $this->assertResponseStatusCodeSame(429);

        $this->getLimiter($sender)->reset();
    }

    public function testSocialMessagesFollowTheRecipientRule(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('message.allow_send_message_to_all_platform_users', 'false');
        $sender = $this->createUser('contact_writer');
        $stranger = $this->createUser('contact_stranger');
        $friend = $this->createUser('contact_friend');
        $em = $this->getEntityManager();
        foreach ([[$sender, $friend], [$friend, $sender]] as [$from, $to]) {
            $em->persist((new UserRelUser())->setUser($from)->setFriend($to)->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND));
        }
        $em->flush();
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($sender));
        $this->getLimiter($sender)->reset();

        $message = ['action' => 'send_message', 'subject' => 'Hi', 'content' => 'Hello'];
        $client->request('POST', '/social-network/user-action', ['json' => $message + ['targetUserId' => $stranger->getId()]]);
        $this->assertResponseStatusCodeSame(403);

        $client->request('POST', '/social-network/user-action', ['json' => $message + ['targetUserId' => $friend->getId()]]);
        $this->assertResponseIsSuccessful();

        $this->getLimiter($sender)->reset();
    }

    private function getLimiter(User $sender): LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = self::getContainer()->get('limiter.social_contact');

        return $factory->create((string) $sender->getId());
    }
}
