<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * What the pages of the social groups show to each user: his role in every group, who he can invite and the picture.
 */
final class SocialGroupPagesApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $group;
    private User $moderator;
    private User $member;
    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle('sgp_group')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $this->moderator = $this->createUser('sgp_moderator');
        $this->member = $this->createUser('sgp_member');
        $this->stranger = $this->createUser('sgp_stranger');
        foreach ([
            [$this->moderator, Usergroup::GROUP_USER_PERMISSION_MODERATOR],
            [$this->member, Usergroup::GROUP_USER_PERMISSION_READER],
            [$this->createUser('sgp_asker'), Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER],
        ] as [$user, $role]) {
            $em->persist((new UsergroupRelUser())->setUsergroup($group)->setUser($user)->setRelationType($role));
        }
        $em->flush();
        $this->group = (int) $group->getId();
    }

    public function testTheListsSayTheRoleOfTheUserAndCountOnlyTheMembers(): void
    {
        foreach ([[$this->moderator, Usergroup::GROUP_USER_PERMISSION_MODERATOR], [$this->stranger, null]] as [$user, $role]) {
            $groups = array_column($this->get($user, '/api/usergroup/list/newest')['hydra:member'], null, 'id');

            self::assertSame($role, $groups[$this->group]['currentUserRole'] ?? null);
            self::assertSame(2, $groups[$this->group]['memberCount']);
        }
    }

    public function testOnlyTheModeratorsFindUsersToInviteAndOnlyWhenThePlatformAllowsIt(): void
    {
        $url = '/social-network/group/'.$this->group.'/invitable-users?q=sgp_';

        $this->set('group.allow_invite_non_friends_to_social_groups', 'false');
        $this->get($this->moderator, $url, 403);

        $this->set('group.allow_invite_non_friends_to_social_groups', 'true');
        $this->set('message.allow_send_message_to_all_platform_users', 'true');
        $this->get($this->member, $url, 403);
        // The members and who asked to join are left out.
        self::assertSame([$this->stranger->getId()], array_column($this->get($this->moderator, $url)['users'], 'id'));
        self::assertSame([], $this->get($this->moderator, '/social-network/group/'.$this->group.'/invitable-users?q=')['users']);

        $friends = $this->get($this->moderator, '/social-network/invite-friends/'.$this->moderator->getId().'/'.$this->group);
        self::assertTrue($friends['canInviteAnyUser']);
    }

    public function testTheFriendsAreInvitedAsBefore(): void
    {
        $this->set('group.allow_invite_non_friends_to_social_groups', 'false');
        $this->getEntityManager()->persist((new UserRelUser())->setUser($this->moderator)->setFriend($this->stranger)->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND));
        $this->getEntityManager()->flush();

        $data = $this->get($this->moderator, '/social-network/invite-friends/'.$this->moderator->getId().'/'.$this->group);

        self::assertSame([$this->stranger->getId()], array_column($data['friends'], 'id'));
        self::assertFalse($data['canInviteAnyUser']);
    }

    public function testTheModeratorsRemoveThePicture(): void
    {
        $illustrations = self::getContainer()->get(IllustrationRepository::class);
        $group = self::getContainer()->get(UsergroupRepository::class)->find($this->group);
        $illustrations->addIllustration($group, $this->getAdmin(), $this->getUploadedFile());
        self::assertTrue($this->get($this->moderator, '/social-network/group-details/'.$this->group)['hasPicture']);

        $this->removePicture($this->member, 403);
        $this->removePicture($this->moderator, 200);

        self::assertFalse($this->get($this->moderator, '/social-network/group-details/'.$this->group)['hasPicture']);
    }

    private function removePicture(User $user, int $status): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', '/social-network/upload-group-picture/'.$this->group, [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['parameters' => ['removePicture' => '1']],
        ]);
        self::assertResponseStatusCodeSame($status);
    }

    private function set(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function get(User $user, string $url, int $status = 200): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $url);
        self::assertResponseStatusCodeSame($status);

        return 200 === $status ? $response->toArray() : [];
    }
}
