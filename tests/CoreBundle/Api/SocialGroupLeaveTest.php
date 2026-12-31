<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A group may forbid its members to leave: declining an invitation must not be a way around that.
 */
final class SocialGroupLeaveTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testDecliningDoesNotRemoveAMember(): void
    {
        $em = $this->getEntityManager();
        $group = (new Usergroup())
            ->setTitle('sgl_no_leaving')
            ->setGroupType(Usergroup::SOCIAL_CLASS)
            ->setVisibility((string) Usergroup::GROUP_PERMISSION_OPEN)
            ->setCreator($this->getAdmin())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $em->persist($group);
        $em->flush();
        $id = (int) $group->getId();
        $member = $this->createUser('sgl_member');
        $invited = $this->createUser('sgl_invited');
        $this->relate($id, $member, Usergroup::GROUP_USER_PERMISSION_READER);
        $this->relate($id, $invited, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION);

        $this->deny($member, $id);
        $this->deny($invited, $id);

        $this->assertSame(Usergroup::GROUP_USER_PERMISSION_READER, $this->relation($id, $member), 'Still a member.');
        $this->assertNull($this->relation($id, $invited), 'The invitation is gone.');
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

    private function deny(User $user, int $group): void
    {
        // The social controller sits behind the session firewall of the web pages.
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser($user);
        $client->request(
            'POST',
            '/social-network/group-action',
            ['headers' => ['Sec-Fetch-Site' => 'same-origin'], 'json' => ['groupId' => $group, 'action' => 'deny']],
        );
        $this->assertResponseIsSuccessful();
    }
}
