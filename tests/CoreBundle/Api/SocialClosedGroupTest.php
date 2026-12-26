<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A closed group is only entered with the agreement of its moderators: by invitation, or by an approved request.
 */
final class SocialClosedGroupTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testARequestToJoinWaitsForAModerator(): void
    {
        $group = $this->group('scg_closed', Usergroup::GROUP_PERMISSION_CLOSED);
        $asker = $this->createUser('scg_asker');

        foreach (['join', 'accept', 'join', 'accept'] as $action) {
            $this->act($asker, $group, $action);
            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER, $this->relation($group, $asker), $action);
        }
        $this->createClientWithCredentials($this->getUserTokenFromUser($asker))->request('GET', '/social-network/group/'.$group.'/discussion/0/messages');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnInvitationIsAcceptedEitherWay(): void
    {
        $group = $this->group('scg_invites', Usergroup::GROUP_PERMISSION_CLOSED);
        foreach (['accept', 'join'] as $action) {
            $guest = $this->createUser('scg_guest_'.$action);
            $this->relate($group, $guest, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION);

            $this->act($guest, $group, $action);

            $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($group, $guest), $action);
        }
    }

    public function testAnOpenGroupIsJoinedAtOnceAndJoiningKeepsARole(): void
    {
        $group = $this->group('scg_open', Usergroup::GROUP_PERMISSION_OPEN);
        $newcomer = $this->createUser('scg_newcomer');
        $moderator = $this->createUser('scg_moderator');
        $this->relate($group, $moderator, Usergroup::GROUP_USER_PERMISSION_MODERATOR);

        $this->act($newcomer, $group, 'join');
        $this->act($moderator, $group, 'join');

        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($group, $newcomer));
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_MODERATOR, $this->relation($group, $moderator));
    }

    private function group(string $title, int $visibility): int
    {
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle($title)
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) $visibility)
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

    private function act(User $user, int $group, string $action): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/social-network/group-action',
            ['json' => ['groupId' => $group, 'action' => $action]],
        );
        $this->assertResponseIsSuccessful();
    }
}
