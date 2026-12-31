<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Who may remove the members of a social group and change its moderators.
 */
final class SocialGroupMembersApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $group;
    private User $owner;
    private User $moderator;
    private User $otherModerator;
    private User $member;
    private User $asker;

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle('sgm_group')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_CLOSED)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();
        $this->group = (int) $group->getId();

        $this->owner = $this->createUser('sgm_owner');
        $this->moderator = $this->createUser('sgm_moderator');
        $this->otherModerator = $this->createUser('sgm_moderator2');
        $this->relate($this->otherModerator, Usergroup::GROUP_USER_PERMISSION_MODERATOR);
        $this->member = $this->createUser('sgm_member');
        $this->asker = $this->createUser('sgm_asker');
        $this->relate($this->owner, Usergroup::GROUP_USER_PERMISSION_ADMIN);
        $this->relate($this->moderator, Usergroup::GROUP_USER_PERMISSION_MODERATOR);
        $this->relate($this->member, Usergroup::GROUP_USER_PERMISSION_READER);
        $this->relate($this->asker, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER);
    }

    public function testAModeratorOnlyRemovesReaders(): void
    {
        $this->change($this->moderator, $this->member, 'set_moderator', 403);
        $this->change($this->moderator, $this->otherModerator, 'remove_moderator', 403);
        $this->change($this->moderator, $this->otherModerator, 'remove', 409);
        $this->change($this->moderator, $this->owner, 'remove', 409);
        $this->change($this->moderator, $this->asker, 'remove', 409);
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($this->member));

        $this->change($this->moderator, $this->member, 'remove');
        $this->assertNull($this->relation($this->member));
        $event = $this->getEntityManager()->getConnection()->fetchAssociative(
            "SELECT default_user_id, default_value FROM track_e_default WHERE default_event_type = 'soc_gr_u_unsubs' ORDER BY default_id DESC"
        );
        $this->assertSame(
            [$this->moderator->getId(), 'gid: '.$this->group.' - uid: '.$this->member->getId()],
            [(int) $event['default_user_id'], $event['default_value']]
        );
    }

    public function testTheAdministratorsChangeTheModerators(): void
    {
        foreach ([$this->owner, $this->getAdmin()] as $administrator) {
            $this->change($administrator, $this->member, 'set_moderator');
            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_MODERATOR, $this->relation($this->member));
            $this->change($administrator, $this->member, 'remove_moderator');
            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($this->member));
            foreach (['remove', 'set_moderator', 'remove_moderator'] as $action) {
                $this->change($administrator, $this->owner, $action, 409);
            }
            $this->change($administrator, $this->member, 'promote', 400);
        }
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_ADMIN, $this->relation($this->owner));
    }

    public function testOthersMayNotChangeTheMembers(): void
    {
        foreach ([$this->member, $this->asker, $this->createUser('sgm_stranger')] as $user) {
            foreach (['remove', 'set_moderator'] as $action) {
                $this->change($user, $this->member, $action, 403);
            }
        }
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($this->member));
    }

    /**
     * A page only holds a part of the members, so the total must say how many there are, without the pending requests.
     */
    public function testTheMembersAreListedByPages(): void
    {
        $first = $this->listMembers('itemsPerPage=3&page=1');
        $second = $this->listMembers('itemsPerPage=3&page=2');

        $this->assertSame(['sgm_member', 'sgm_moderator', 'sgm_moderator2'], array_column($first['hydra:member'], 'username'));
        $this->assertSame(['sgm_owner'], array_column($second['hydra:member'], 'username'));
        $this->assertSame([4, 4], [$first['hydra:totalItems'], $second['hydra:totalItems']]);
    }

    private function listMembers(string $query): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($this->owner))->request(
            'GET',
            '/api/usergroups/'.$this->group.'/members?'.$query,
        );
        $this->assertResponseIsSuccessful();

        return $response->toArray();
    }

    private function change(User $user, User $target, string $action, int $status = 200): void
    {
        $this->call($user, 'POST', ['userId' => $target->getId(), 'action' => $action]);
        $this->assertResponseStatusCodeSame($status, $user->getUsername().' '.$action);
    }

    private function call(User $user, string $method, array $body = [], ?int $group = null): object
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            $method,
            '/social-network/group/'.($group ?? $this->group).'/members',
            'GET' === $method ? [] : ['json' => $body],
        );
    }

    private function relate(User $user, int $relationType): void
    {
        $this->getEntityManager()->getConnection()->insert(
            'usergroup_rel_user',
            ['usergroup_id' => $this->group, 'user_id' => $user->getId(), 'relation_type' => $relationType],
        );
    }

    private function relation(User $user): ?int
    {
        $type = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT relation_type FROM usergroup_rel_user WHERE usergroup_id = ? AND user_id = ?',
            [$this->group, $user->getId()],
        );

        return false === $type ? null : (int) $type;
    }
}
