<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use UserManager;

use const JSON_THROW_ON_ERROR;

/**
 * The docked chat only reports the online status of the people the caller can chat with.
 */
final class ChatPresenceSecurityTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOnlyContactsAreReportedOnline(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)->updateSetting('chat.allow_global_chat', 'true');
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        $me = $this->createUser('presence_me_'.uniqid());
        $friend = $this->createUser('presence_friend_'.uniqid());
        $stranger = $this->createUser('presence_stranger_'.uniqid());

        $relation = (new UserRelUser())
            ->setUser($me)
            ->setFriend($friend)
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND)
        ;
        $this->getEntityManager()->persist($relation);
        $this->getEntityManager()->flush();

        $friendId = (int) $friend->getId();
        $strangerId = (int) $stranger->getId();
        $this->putOnline($client, $friend);
        $this->putOnline($client, $stranger);
        $client->loginUser($me);

        $ids = $friendId.','.$strangerId;

        $client->request('POST', '/account/chat/api/presence', ['ids' => $ids], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseIsSuccessful();
        $this->assertPresence($client, $friendId, $strangerId);

        $client->request('GET', '/account/chat/api/heartbeat?mode=min&presence_ids='.$ids);
        $this->assertResponseIsSuccessful();
        $this->assertPresence($client, $friendId, $strangerId);
    }

    private function assertPresence(KernelBrowser $client, int $friendId, int $strangerId): void
    {
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $data['presence'][$friendId]);
        self::assertSame(0, $data['presence'][$strangerId]);
    }

    private function putOnline(KernelBrowser $client, User $user): void
    {
        $this->getEntityManager()->getConnection()->insert('track_e_online', [
            'login_user_id' => $user->getId(),
            'login_date' => (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            'user_ip' => '127.0.0.1',
            'c_id' => 0,
            'session_id' => 0,
            'access_url_id' => $this->getAccessUrl()->getId(),
        ]);
        UserManager::update_extra_field_value($user->getId(), 'user_chat_status', '1');
    }
}
