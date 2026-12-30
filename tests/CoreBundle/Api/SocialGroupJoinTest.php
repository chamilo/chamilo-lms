<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CatalogueSessionRelAccessUrlRelUsergroup;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\SessionCatalogueSubscriptionHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A closed group has two ways in: a moderator invites a user, who accepts, or a user asks to join and
 * a moderator accepts. Nobody may answer their own request.
 */
final class SocialGroupJoinTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAUserCannotAcceptTheirOwnRequestToAClosedGroup(): void
    {
        $id = $this->createGroup('closed', Usergroup::GROUP_PERMISSION_CLOSED);
        $user = $this->createUser('sgj_requester');

        foreach (['join', 'accept', 'join'] as $action) {
            $this->act($user, $id, $action);
            $this->assertSame(
                Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER,
                $this->relation($id, $user),
                "The request still waits after \"$action\"."
            );
        }
    }

    /**
     * The group page answers an invitation with "join" and the invitation list with "accept".
     */
    public function testAnInvitedUserEntersAClosedGroup(): void
    {
        $id = $this->createGroup('invited', Usergroup::GROUP_PERMISSION_CLOSED);

        foreach (['join', 'accept'] as $action) {
            $user = $this->createUser('sgj_invited_'.$action);
            $this->relate($id, $user, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION);
            $this->act($user, $id, $action);
            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($id, $user), $action);
        }
    }

    public function testJoiningAnOpenGroupKeepsTheRoleOfAModerator(): void
    {
        $id = $this->createGroup('open', Usergroup::GROUP_PERMISSION_OPEN);
        $user = $this->createUser('sgj_new');
        $moderator = $this->createUser('sgj_open_moderator');
        $this->relate($id, $moderator, Usergroup::GROUP_USER_PERMISSION_MODERATOR);

        $this->act($user, $id, 'join');
        $this->act($moderator, $id, 'join');

        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($id, $user));
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_MODERATOR, $this->relation($id, $moderator));
    }

    public function testNobodyJoinsAClass(): void
    {
        $id = $this->createGroup('class', Usergroup::GROUP_PERMISSION_OPEN, Usergroup::NORMAL_CLASS);
        $user = $this->createUser('sgj_class');

        $this->act($user, $id, 'join', 403);

        $this->assertNull($this->relation($id, $user));
    }

    /**
     * The legacy pages store a reader as 0, which the group page does not read as a member.
     */
    public function testAReaderOfTheLegacyPagesEntersTheirClosedGroup(): void
    {
        $id = $this->createGroup('legacy', Usergroup::GROUP_PERMISSION_CLOSED);
        $user = $this->createUser('sgj_legacy');
        $this->relate($id, $user, 0);

        $this->act($user, $id, 'join');

        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($id, $user));
    }

    public function testNobodyJoinsAGroupOfAnotherPortal(): void
    {
        $otherUrl = (new AccessUrl())
            ->setUrl('https://sgj-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $here = $this->createGroup('here', Usergroup::GROUP_PERMISSION_OPEN);
        $there = $this->createGroup('there', Usergroup::GROUP_PERMISSION_OPEN, Usergroup::SOCIAL_CLASS, $otherUrl);
        $user = $this->createUser('sgj_portal');

        $this->act($user, $here, 'join');
        $this->act($user, $there, 'join', 404);

        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($here, $user));
        $this->assertNull($this->relation($there, $user));
    }

    public function testInvitingAFriendWhoManagesTheGroupKeepsTheirRole(): void
    {
        $id = $this->createGroup('managed', Usergroup::GROUP_PERMISSION_OPEN);
        $moderator = $this->createUser('sgj_inviter');
        $owner = $this->createUser('sgj_owner');
        $friend = $this->createUser('sgj_friend');
        $this->relate($id, $moderator, Usergroup::GROUP_USER_PERMISSION_MODERATOR);
        $this->relate($id, $owner, Usergroup::GROUP_USER_PERMISSION_ADMIN);
        $this->befriend($moderator, $owner, UserRelUser::USER_RELATION_TYPE_FRIEND);
        $this->befriend($moderator, $friend, UserRelUser::USER_RELATION_TYPE_FRIEND);
        $this->befriend($moderator, $this->createUser('sgj_boss'), UserRelUser::USER_RELATION_TYPE_BOSS);

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($moderator));
        $data = $client->request('GET', \sprintf('/social-network/invite-friends/%d/%d', $moderator->getId(), $id))->toArray();
        $this->assertSame([$friend->getId()], array_column($data['friends'], 'id'), 'Only friends outside the group are offered.');

        $client->request('POST', "/social-network/add-users-to-group/$id", ['json' => ['userIds' => [$owner->getId(), $friend->getId()]]]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_ADMIN, $this->relation($id, $owner));
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION, $this->relation($id, $friend));
    }

    /**
     * A user who only asked to join has nothing of the group yet: neither its messages nor its sessions.
     */
    public function testARequestGivesNothingOfTheGroup(): void
    {
        $id = $this->createGroup('nothing', Usergroup::GROUP_PERMISSION_CLOSED);
        $author = $this->createUser('sgj_author');
        $reader = $this->createUser('sgj_reader');
        $legacyReader = $this->createUser('sgj_legacy_reader');
        $requester = $this->createUser('sgj_asked');
        $this->relate($id, $author, Usergroup::GROUP_USER_PERMISSION_READER);
        $this->relate($id, $reader, Usergroup::GROUP_USER_PERMISSION_READER);
        $this->relate($id, $legacyReader, 0);
        $this->act($requester, $id, 'join');

        $this->createClientWithCredentials($this->getUserTokenFromUser($author))->request('POST', '/social-network/group-action', [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['parameters' => [
                'groupId' => $id,
                'action' => 'add_message_group',
                'title' => 'For the members',
                'content' => 'For the members',
            ]],
        ]);
        $this->assertResponseIsSuccessful();
        $notified = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT dest_user_id FROM notification WHERE dest_user_id IN (?, ?, ?) ORDER BY dest_user_id',
            [$reader->getId(), $legacyReader->getId(), $requester->getId()],
        );
        $this->assertSame([$reader->getId(), $legacyReader->getId()], array_map('intval', $notified));

        $em = $this->getEntityManager();
        $session = $this->createSession('sgj_'.uniqid());
        $em->persist(
            (new CatalogueSessionRelAccessUrlRelUsergroup())
                ->setSession($session)
                ->setAccessUrl($this->getAccessUrl())
                ->setUsergroup($em->find(Usergroup::class, $id))
        );
        $em->flush();

        foreach ([[$reader, true], [$legacyReader, true], [$requester, false]] as [$user, $listed]) {
            $sessions = $this->createClientWithCredentials($this->getUserTokenFromUser($user))
                ->request('GET', '/catalogue/sessions-list')->toArray()
            ;
            $this->assertSame($listed, \in_array($session->getId(), array_column($sessions, 'id'), true), $user->getUsername());
            $this->assertSame(
                $listed,
                self::getContainer()->get(SessionCatalogueSubscriptionHelper::class)->canSelfSubscribe($session, $user),
                $user->getUsername()
            );
        }
    }

    private function createGroup(string $title, int $visibility, int $type = Usergroup::SOCIAL_CLASS, ?AccessUrl $url = null): int
    {
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle('sgj_'.$title)
            ->setGroupType($type)
            ->setVisibility((string) $visibility)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($url ?? $this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();

        return (int) $group->getId();
    }

    private function befriend(User $user, User $friend, int $relationType): void
    {
        $em = $this->getEntityManager();
        $em->persist((new UserRelUser())->setUser($user)->setFriend($friend)->setRelationType($relationType));
        $em->flush();
    }

    private function relate(int $group, User $user, int $relationType): void
    {
        $this->getEntityManager()->getConnection()->insert(
            'usergroup_rel_user',
            ['usergroup_id' => $group, 'user_id' => $user->getId(), 'relation_type' => $relationType],
        );
    }

    private function relation(int $group, User $user): ?int
    {
        $type = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT relation_type FROM usergroup_rel_user WHERE usergroup_id = ? AND user_id = ?',
            [$group, $user->getId()],
        );

        return false === $type ? null : (int) $type;
    }

    private function act(User $user, int $group, string $action, int $status = 200): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/social-network/group-action',
            ['json' => ['groupId' => $group, 'action' => $action]],
        );
        $this->assertResponseStatusCodeSame($status);
    }
}
