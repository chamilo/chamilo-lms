<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * ctrl-m-z-01: a closed social group must not be self-joinable without moderator approval,
 * and an administrative class must not be self-joinable at all.
 */
final class SocialGroupJoinSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSelfJoinOnClosedGroupCannotSelfAccept(): void
    {
        $id = $this->createClosedSocialGroup('sgj_closed');
        $user = $this->createUser('sgj_requester');

        $this->postGroupAction($user, $id, 'join');
        $this->assertResponseIsSuccessful();
        $this->assertSame(
            Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER,
            $this->relation($id, $user),
            'A self-join request on a closed group must only create a pending request, never a moderator invitation.'
        );

        $this->postGroupAction($user, $id, 'accept');
        $this->assertSame(
            Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER,
            $this->relation($id, $user),
            'A requester must never be able to self-accept their own pending join request.'
        );
    }

    public function testModeratorInvitationCanStillBeSelfAccepted(): void
    {
        $id = $this->createClosedSocialGroup('sgj_invited');
        $user = $this->createUser('sgj_invitee');
        $this->relate($id, $user, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION);

        $this->postGroupAction($user, $id, 'accept');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            Usergroup::GROUP_USER_PERMISSION_READER,
            $this->relation($id, $user),
            'A genuine moderator-sent invitation must still be self-acceptable.'
        );
    }

    public function testCannotSelfJoinAdministrativeClass(): void
    {
        $em = $this->getEntityManager();
        $class = (new Usergroup())
            ->setTitle('sgj_class')
            ->setGroupType(Usergroup::NORMAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($class);
        $em->flush();
        $id = (int) $class->getId();
        $user = $this->createUser('sgj_class_joiner');

        $this->postGroupAction($user, $id, 'join');
        $this->assertResponseStatusCodeSame(403);

        $this->assertNull($this->relation($id, $user), 'Joining an administrative class must never be self-service.');
    }

    public function testSelfJoinOnOpenGroupStillWorksImmediately(): void
    {
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle('sgj_open')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();
        $id = (int) $group->getId();
        $user = $this->createUser('sgj_open_joiner');

        $this->postGroupAction($user, $id, 'join');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            Usergroup::GROUP_USER_PERMISSION_READER,
            $this->relation($id, $user),
            'Joining an open social group must remain immediate, with no moderation step.'
        );
    }

    private function createClosedSocialGroup(string $title): int
    {
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle($title)
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_CLOSED)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();

        return (int) $group->getId();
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

    private function postGroupAction(User $user, int $group, string $action): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/social-network/group-action',
            ['json' => ['groupId' => $group, 'action' => $action]],
        );
    }
}
