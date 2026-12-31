<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\SessionLoginTrait;

/**
 * ctrl-m-z-01: a closed social group must not be self-joinable without moderator approval,
 * and an administrative class must not be self-joinable at all.
 */
final class SocialGroupJoinSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use SessionLoginTrait;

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

    public function testSelfJoinNeverDowngradesAnExistingActiveRole(): void
    {
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle('sgj_open_mod')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();
        $id = (int) $group->getId();
        $user = $this->createUser('sgj_moderator');
        $this->relate($id, $user, Usergroup::GROUP_USER_PERMISSION_MODERATOR);

        $this->postGroupAction($user, $id, 'join');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            Usergroup::GROUP_USER_PERMISSION_MODERATOR,
            $this->relation($id, $user),
            'Re-joining a group where the user is already a moderator must not reset their role to reader.'
        );
    }

    /**
     * ctrl-m-z-04: group() used a plain find(), unlike groupDetails(), which exposed a group
     * created on another portal to a request resolved against this one. The Host-matching half
     * of AccessUrlHelper::getCurrent() short-circuits under the CLI SAPI PHPUnit always runs
     * under, so "current" here is always the default/root URL; it is enough to prove a group
     * that belongs ONLY to a different access URL is excluded by findGroupById() once multi-URL
     * is enabled, same as groupDetails() already was.
     */
    public function testFindGroupByIdIsScopedToTheCurrentAccessUrl(): void
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);
        $root = $this->getAccessUrl();
        $otherUrl = (new AccessUrl())
            ->setUrl('http://sgj-other-portal-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        $urlRepo->create($otherUrl);

        $em = $this->getEntityManager();
        $ownGroup = (new Usergroup())
            ->setTitle('sgj_own_portal')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($root)
        ;
        $otherGroup = (new Usergroup())
            ->setTitle('sgj_other_portal')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($otherUrl)
        ;
        $em->persist($ownGroup);
        $em->persist($otherGroup);
        $em->flush();

        /** @var UsergroupRepository $usergroupRepository */
        $usergroupRepository = self::getContainer()->get(UsergroupRepository::class);

        $this->assertSame(
            (int) $ownGroup->getId(),
            $usergroupRepository->findGroupById((int) $ownGroup->getId())?->getId(),
            'A group of the current access URL must stay reachable.'
        );
        $this->assertNull(
            $usergroupRepository->findGroupById((int) $otherGroup->getId()),
            'A group of another access URL must not be reachable.'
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
