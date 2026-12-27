<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use MessageManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserGroupModel;

/**
 * Posting a message into a social group needs membership of that group.
 *
 * Fixtures: ids from 900000 up (mt3_).
 */
final class MessageTier3CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const BASE = 900000;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/social/groups.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        ChamiloSession::erase('_user');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        parent::tearDown();
    }

    // group_topics.php used to trust $_POST['group_id'] for the message it created, and
    // only checked membership for action=add_message_group -- a reply (or an edit) posted no membership
    // check at all, for any group id taken from the request. send_message() itself must refuse this now,
    // so every caller is protected, not only group_topics.php's own (now also fixed) gate.
    public function testSendMessageToAGroupRefusesANonMember(): void
    {
        $group = $this->group();
        $outsider = $this->createUser('mt3_outsider')->getId();
        $before = $this->countGroupMessages($group);

        $result = MessageManager::send_message($outsider, 'reply', 'x', [], [], $group, 0, 0, 0, $outsider);

        $this->assertFalse($result, 'a non-member must never be able to post into the group');
        $this->assertSame($before, $this->countGroupMessages($group));
    }

    public function testSendMessageToAGroupAllowsAMember(): void
    {
        $group = $this->group();
        $member = $this->createUser('mt3_member')->getId();
        (new UserGroupModel())->add_user_to_group($member, $group);

        $result = MessageManager::send_message($member, 'topic', 'x', [], [], $group, 0, 0, 0, $member);

        $this->assertNotFalse($result, 'a real member must still be able to post');
        $this->assertSame(1, $this->countGroupMessages($group));
    }

    public function testSendMessageToAGroupRefusesAReplyWhoseParentIsOfAnotherGroup(): void
    {
        $groupA = $this->group();
        $groupB = $this->group();
        $memberOfBoth = $this->createUser('mt3_both')->getId();
        $model = new UserGroupModel();
        $model->add_user_to_group($memberOfBoth, $groupA);
        $model->add_user_to_group($memberOfBoth, $groupB);
        $this->msg(self::BASE + 31, $memberOfBoth, $groupB, null, 5, 'topic of B', 'x');

        // Posting against group A ($group_id) a reply whose parent_id actually belongs to group B must be
        // refused, even though the sender is a member of BOTH groups: a reply must stay inside its own
        // group's thread, never cross into another group's.
        $result = MessageManager::send_message($memberOfBoth, 'reply', 'x', [], [], $groupA, self::BASE + 31, 0, 0, $memberOfBoth);

        $this->assertFalse($result);
        $this->assertSame(0, $this->countGroupMessages($groupA));
    }

    // ------------------------------------------------------------------ helpers

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function group(): int
    {
        static $next = 0;
        ++$next;
        $this->conn()->executeStatement(
            "INSERT INTO usergroup (title, description, group_type, picture, url, allow_members_leave_group, created_at, updated_at, visibility, author_id)
             VALUES (?, '', 1, '', '', 1, '2030-01-01 00:00:00', '2030-01-01 00:00:00', 1, 1)",
            ['mt3_group_'.$next.'_'.uniqid()]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function msg(int $id, int $sender, ?int $group, ?int $parent, int $type, string $title, string $content, string $date = '2030-01-02 03:04:05'): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO message (id, user_sender_id, group_id, parent_id, msg_type, status, send_date, title, content, mail_answer)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, 0)',
            [$id, $sender, $group, $parent, $type, $date, $title, $content]
        );
    }

    private function countGroupMessages(int $groupId): int
    {
        return (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM message WHERE group_id = ?', [$groupId]);
    }
}
