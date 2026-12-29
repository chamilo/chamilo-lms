<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Who may see and answer the requests to join a social group.
 */
final class SocialGroupWaitingListApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $group;
    private User $owner;
    private User $moderator;
    private User $member;
    private User $asker;

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle('swl_group')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_CLOSED)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();
        $this->group = (int) $group->getId();

        $this->owner = $this->createUser('swl_owner');
        $this->moderator = $this->createUser('swl_moderator');
        $this->member = $this->createUser('swl_member');
        $this->asker = $this->createUser('swl_asker');
        $this->relate($this->owner, Usergroup::GROUP_USER_PERMISSION_ADMIN);
        $this->relate($this->moderator, Usergroup::GROUP_USER_PERMISSION_MODERATOR);
        $this->relate($this->member, Usergroup::GROUP_USER_PERMISSION_READER);
        $this->relate($this->asker, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER);
    }

    public function testModeratorsSeeWhoIsWaiting(): void
    {
        foreach ([[$this->owner, true], [$this->moderator, false], [$this->getAdmin(), true]] as [$user, $canAddModerators]) {
            $list = $this->call($user, 'GET')->toArray();
            $this->assertSame([$this->asker->getId()], array_column($list['users'], 'id'));
            $this->assertSame($canAddModerators, $list['canAddModerators'], $user->getUsername());
        }
    }

    public function testOthersMayNeitherSeeNorAnswer(): void
    {
        foreach ([$this->member, $this->asker, $this->createUser('swl_stranger')] as $user) {
            $this->call($user, 'GET');
            $this->assertResponseStatusCodeSame(403, $user->getUsername());
            $this->call($user, 'POST', ['userId' => $this->asker->getId(), 'action' => 'accept']);
            $this->assertResponseStatusCodeSame(403, $user->getUsername());
        }
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER, $this->relation($this->asker));
    }

    public function testARequestIsAcceptedOrDenied(): void
    {
        $this->call($this->moderator, 'POST', ['userId' => $this->asker->getId(), 'action' => 'accept']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($this->asker));

        $other = $this->createUser('swl_other');
        $this->relate($other, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER);
        $this->call($this->moderator, 'POST', ['userId' => $other->getId(), 'action' => 'deny']);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->relation($other));
    }

    public function testOnlyTheGroupAdministratorAddsAModerator(): void
    {
        $request = ['userId' => $this->asker->getId(), 'action' => 'set_moderator'];

        $this->call($this->moderator, 'POST', $request);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER, $this->relation($this->asker));

        $this->call($this->owner, 'POST', $request);
        $this->assertResponseIsSuccessful();
        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_MODERATOR, $this->relation($this->asker));
    }

    public function testOnlyAWaitingRequestCanBeAnswered(): void
    {
        foreach ([$this->owner, $this->member] as $target) {
            $before = $this->relation($target);
            $this->call($this->moderator, 'POST', ['userId' => $target->getId(), 'action' => 'deny']);
            $this->assertResponseStatusCodeSame(404);
            $this->assertSame($before, $this->relation($target));
        }
        $this->call($this->moderator, 'POST', ['userId' => $this->asker->getId(), 'action' => 'promote']);
        $this->assertResponseStatusCodeSame(400);
        $this->call($this->moderator, 'GET', [], 999999999);
        $this->assertResponseStatusCodeSame(404);
    }

    private function call(User $user, string $method, array $body = [], ?int $group = null): object
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            $method,
            '/social-network/group/'.($group ?? $this->group).'/waiting-list',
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
