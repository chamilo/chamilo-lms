<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Evaluation;
use Gradebook;
use GradebookUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Gradebook queries of the W4b wave: the history tables (showlog_eval/showlog_link), the forum thread links of
 * gradebook_add_link.php, Gradebook::is_active() and Gradebook::getSkillsByGradebook().
 */
final class W25GradebookQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function log(int $linkEvalId, string $type, string $title, ?int $user, ?string $date): void
    {
        $this->getEntityManager()->getConnection()->insert('gradebook_linkeval_log', [
            'id_linkeval_log' => $linkEvalId, 'title' => $title, 'description' => 'd-'.$title, 'weight' => 3,
            'visible' => 1, 'type' => $type, 'user_id_log' => $user, 'created_at' => $date ?? '2020-01-01 00:00:00',
        ]);
    }

    public function testTheHistoryOfAnEvaluationHasOnlyEvaluationRowsOfThatIdWithTheAuthorId(): void
    {
        $a = (int) $this->createUser('w25gl-a')->getId();
        $b = (int) $this->createUser('w25gl-b')->getId();
        $this->log(987001, 'evaluation', 'e1', $a, '2020-01-02 03:04:05');
        $this->log(987001, 'evaluation', 'e2', $b, '2020-01-03 03:04:05');
        $this->log(987001, 'link', 'a link row with the same id', $a, null);
        $this->log(987002, 'evaluation', 'other evaluation', $a, null);

        $rows = GradebookUtils::getLinkEvalLogRows(987001, 'evaluation');

        $this->assertCount(2, $rows);
        $titles = array_column($rows, 0);
        sort($titles);
        $this->assertSame(['e1', 'e2'], $titles);
        $byTitle = array_column($rows, null, 0);
        $this->assertSame('d-e1', $byTitle['e1'][1]);
        $this->assertSame(3, (int) $byTitle['e1'][2]);
        $this->assertSame(1, (int) $byTitle['e1'][3]);
        $this->assertSame('evaluation', $byTitle['e1'][4]);
        $this->assertSame('2020-01-02 03:04:05', $byTitle['e1'][5]);
        $this->assertSame($a, (int) $byTitle['e1'][6]);
        $this->assertSame($b, (int) $byTitle['e2'][6]);
        $this->assertSame([], GradebookUtils::getLinkEvalLogRows(987003, 'evaluation'));
    }

    public function testTheHistoryOfALinkHasOnlyLinkRowsWithTheUsernameAndSkipsRowsWithoutAuthor(): void
    {
        $a = (int) $this->createUser('w25gl-link-a')->getId();
        $this->log(987011, 'link', 'l1', $a, null);
        $this->log(987011, 'evaluation', 'an evaluation row with the same id', $a, null);
        $this->log(987011, 'link', 'no author', null, null);

        $rows = GradebookUtils::getLinkEvalLogRows(987011, 'link');

        $this->assertCount(1, $rows);
        $this->assertSame('l1', $rows[0][0]);
        $this->assertSame('w25gl-link-a', $rows[0][6]);
    }

    private function link(int $nodeId, int $courseId, int $type): void
    {
        $this->getEntityManager()->getConnection()->insert('gradebook_link', [
            'ref_id' => $nodeId, 'c_id' => $courseId, 'type' => $type, 'created_at' => '2020-01-01 00:00:00',
            'weight' => 1, 'visible' => 1, 'locked' => 0,
        ]);
    }

    public function testForumThreadLinksAreCountedPerResourceNodeCourseAndForumType(): void
    {
        $course = $this->createCourse('w25gl-course');
        $other = $this->createCourse('w25gl-other');
        $node = (int) $course->getResourceNode()->getId();
        $otherNode = (int) $other->getResourceNode()->getId();
        $courseId = (int) $course->getId();
        $this->link($node, $courseId, 5);
        $this->link($node, $courseId, 5);
        $this->link($node, $courseId, 1);
        $this->link($node, (int) $other->getId(), 5);
        $this->link($otherNode, $courseId, 5);

        $this->assertSame(2, GradebookUtils::countForumThreadLinks($node, $courseId), 'two forum links, not the other type, course or node');
        $this->assertSame(1, GradebookUtils::countForumThreadLinks($node, (int) $other->getId()));
        $this->assertSame(0, GradebookUtils::countForumThreadLinks($node + 987654, $courseId));
    }

    public function testTheForumThreadQualificationIsSetOnlyOnTheGivenThread(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $insert = static function () use ($conn): int {
            $conn->executeStatement(
                "INSERT INTO c_forum_thread (title, thread_date, thread_sticky, locked, thread_title_qualify, thread_qualify_max, thread_weight, thread_peer_qualify) VALUES ('w25 thread', '2020-01-01 00:00:00', 0, 0, 'old', 1, 1, 0)"
            );

            return (int) $conn->lastInsertId();
        };
        $a = $insert();
        $b = $insert();

        GradebookUtils::setForumThreadQualification($a, 7.5, 'He said "hi" and it\'s fine');

        $rowA = $conn->fetchAssociative('SELECT title, thread_title_qualify, thread_qualify_max, thread_weight FROM c_forum_thread WHERE iid = ?', [$a]);
        $rowB = $conn->fetchAssociative('SELECT thread_title_qualify, thread_qualify_max, thread_weight FROM c_forum_thread WHERE iid = ?', [$b]);
        $this->assertSame('He said "hi" and it\'s fine', $rowA['thread_title_qualify']);
        $this->assertEquals(7.5, $rowA['thread_qualify_max']);
        $this->assertEquals(7.5, $rowA['thread_weight']);
        $this->assertSame('w25 thread', $rowA['title']);
        $this->assertSame('old', $rowB['thread_title_qualify']);
        $this->assertEquals(1, $rowB['thread_weight']);
    }

    private function tool(int $courseId, ?int $nodeId, ?int $sessionId = null): void
    {
        $this->getEntityManager()->getConnection()->insert('c_tool', [
            'c_id' => $courseId, 'tool_id' => 1, 'title' => 'gradebook', 'position' => 1,
            'resource_node_id' => $nodeId, 'session_id' => $sessionId,
        ]);
    }

    private function resourceLink(int $nodeId, int $courseId, int $visibility, array $extra = []): void
    {
        $this->getEntityManager()->getConnection()->insert('resource_link', array_merge([
            'resource_node_id' => $nodeId, 'c_id' => $courseId, 'visibility' => $visibility, 'display_order' => 0,
            'resource_type_group' => 0, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00',
        ], $extra));
    }

    public function testTheGradebookIsActiveUnlessHiddenBySettingOrByTheLatestCourseWideLinkVisibility(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->executeStatement("DELETE FROM settings WHERE variable = 'course_hide_tools' AND subkey = 'gradebook'");
        $course = $this->createCourse('w25gl-active');
        $courseId = (int) $course->getId();
        $node = (int) $course->getResourceNode()->getId();
        $session = (int) $this->createSession('w25gl-active-session')->getId();

        $this->assertTrue(Gradebook::is_active($courseId), 'no tool row: active');

        $this->tool($courseId, null);
        $this->assertTrue(Gradebook::is_active($courseId), 'a tool without resource node: active');

        $conn->executeStatement('DELETE FROM c_tool WHERE c_id = ?', [$courseId]);
        $this->tool($courseId, $node);
        $this->assertTrue(Gradebook::is_active($courseId), 'no link: active');

        $this->resourceLink($node, $courseId, 0);
        $this->assertFalse(Gradebook::is_active($courseId), 'draft');
        $this->resourceLink($node, $courseId, 2, ['session_id' => $session]);
        $this->assertFalse(Gradebook::is_active($courseId), 'a session link does not count for a base tool');
        $this->resourceLink($node, $courseId, 2, ['user_id' => 1]);
        $this->assertFalse(Gradebook::is_active($courseId), 'a link for one user does not count');
        $groupId = (int) $this->createGroup('w25gl-group', $course)->getIid();
        $this->resourceLink($node, $courseId, 2, ['group_id' => $groupId]);
        $this->assertFalse(Gradebook::is_active($courseId), 'a link for one group does not count');
        $userGroupId = (int) $this->createUserGroup('w25gl-usergroup')->getId();
        $this->resourceLink($node, $courseId, 2, ['usergroup_id' => $userGroupId]);
        $this->assertFalse(Gradebook::is_active($courseId), 'a link for one class does not count');
        $filters = $this->getEntityManager()->getFilters();
        $softDelete = $filters->isEnabled('softdeleteable');
        if ($softDelete) {
            $filters->disable('softdeleteable');
        }
        $this->resourceLink($node, $courseId, 2, ['deleted_at' => '2020-02-02 00:00:00']);
        $this->assertFalse(Gradebook::is_active($courseId), 'a deleted link does not count, even without the Doctrine filter');
        if ($softDelete) {
            $filters->enable('softdeleteable');
        }
        $this->resourceLink($node, $courseId, 1);
        $this->assertFalse(Gradebook::is_active($courseId), 'the latest course wide link wins: visibility 1');
        $this->resourceLink($node, $courseId, 2);
        $this->assertTrue(Gradebook::is_active($courseId), 'the latest course wide link wins: visibility 2');
        $this->assertSame(
            Gradebook::is_active($courseId),
            Gradebook::is_active((int) $course->getId())
        );

        $conn->insert('settings', [
            'variable' => 'course_hide_tools', 'subkey' => 'gradebook', 'selected_value' => 'true',
            'title' => 'x', 'access_url' => 1, 'access_url_locked' => 0, 'access_url_changeable' => 0, 'confidential' => 0,
        ]);
        $this->assertFalse(Gradebook::is_active($courseId), 'hidden by the setting');
        $conn->executeStatement("UPDATE settings SET selected_value = 'false' WHERE variable = 'course_hide_tools' AND subkey = 'gradebook'");
        $this->assertTrue(Gradebook::is_active($courseId), 'setting false: the link decides');
    }

    public function testTheGradebookOfASessionToolUsesTheLinksOfThatSession(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->executeStatement("DELETE FROM settings WHERE variable = 'course_hide_tools' AND subkey = 'gradebook'");
        $course = $this->createCourse('w25gl-active-s');
        $courseId = (int) $course->getId();
        $node = (int) $course->getResourceNode()->getId();
        $session = (int) $this->createSession('w25gl-active-s-session')->getId();
        $conn->executeStatement('DELETE FROM c_tool WHERE c_id = ?', [$courseId]);
        $this->tool($courseId, $node, $session);
        $this->resourceLink($node, $courseId, 2);
        $this->resourceLink($node, $courseId, 0, ['session_id' => $session]);

        $this->assertFalse(Gradebook::is_active($courseId), 'the session link (hidden) is the one read');
    }

    public function testTheSkillsOfAGradebookAreListedWithIdAndTitleAsName(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->insert('gradebook_category', [
            'title' => 'w25 gb', 'description' => '', 'weight' => 1, 'visible' => 1, 'locked' => 0,
            'generate_certificates' => 0, 'is_requirement' => 0, 'depends' => 0, 'minimum_to_validate' => 0,
            'gradebooks_to_validate_in_dependence' => 0, 'allow_skills_by_subcategory' => 0, 'document_id' => null,
        ]);
        $gb = (int) $conn->lastInsertId();
        $conn->insert('gradebook_category', [
            'title' => 'w25 other gb', 'description' => '', 'weight' => 1, 'visible' => 1, 'locked' => 0,
            'generate_certificates' => 0, 'is_requirement' => 0, 'depends' => 0, 'minimum_to_validate' => 0,
            'gradebooks_to_validate_in_dependence' => 0, 'allow_skills_by_subcategory' => 0, 'document_id' => null,
        ]);
        $otherGb = (int) $conn->lastInsertId();
        $skills = [];
        foreach (['w25 skill b', 'w25 skill a', 'w25 skill other'] as $title) {
            $conn->insert('skill', ['title' => $title, 'short_code' => '', 'description' => '', 'access_url_id' => 1, 'icon' => '', 'criteria' => '', 'status' => 1, 'updated_at' => '2020-01-01 00:00:00']);
            $skills[$title] = (int) $conn->lastInsertId();
        }
        $conn->insert('skill_rel_gradebook', ['gradebook_id' => $gb, 'skill_id' => $skills['w25 skill b'], 'type' => 'a']);
        $conn->insert('skill_rel_gradebook', ['gradebook_id' => $gb, 'skill_id' => $skills['w25 skill a'], 'type' => 'a']);
        $conn->insert('skill_rel_gradebook', ['gradebook_id' => $otherGb, 'skill_id' => $skills['w25 skill other'], 'type' => 'a']);

        $rows = (new Gradebook())->getSkillsByGradebook($gb);

        $this->assertCount(2, $rows);
        $byName = array_column($rows, 'id', 'name');
        $this->assertEquals($skills['w25 skill b'], $byName['w25 skill b']);
        $this->assertEquals($skills['w25 skill a'], $byName['w25 skill a']);
        $this->assertSame([], (new Gradebook())->getSkillsByGradebook($gb + 987654));
    }

    public function testStudentsWithoutResultInTheEvaluationAreListedByLastname(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $mk = function (string $username, string $last, int $status): int {
            $user = $this->createUser($username);
            $this->getEntityManager()->flush();
            $this->getEntityManager()->getConnection()->update(
                'user',
                ['lastname' => $last, 'firstname' => 'F-'.$username, 'status' => $status],
                ['id' => $user->getId()]
            );

            return (int) $user->getId();
        };
        $zed = $mk('w25ns-zed', 'Zzw25', 5);
        $abe = $mk('w25ns-abe', 'Zzw25', 5);
        $graded = $mk('w25ns-graded', 'Zzw25graded', 5);
        $teacher = $mk('w25ns-teacher', 'Zzw25teacher', 1);
        $other = $mk('w25ns-other-eval', 'Zzw25other', 5);
        $conn->insert('gradebook_evaluation', ['title' => 'w25 eval', 'created_at' => '2020-01-01 00:00:00', 'weight' => 1, 'max' => 10, 'visible' => 1, 'type' => '', 'locked' => 0]);
        $evalId = (int) $conn->lastInsertId();
        $conn->insert('gradebook_evaluation', ['title' => 'w25 eval 2', 'created_at' => '2020-01-01 00:00:00', 'weight' => 1, 'max' => 10, 'visible' => 1, 'type' => '', 'locked' => 0]);
        $otherEval = (int) $conn->lastInsertId();
        $conn->insert('gradebook_result', ['evaluation_id' => $evalId, 'user_id' => $graded, 'created_at' => '2020-01-01 00:00:00']);
        $conn->insert('gradebook_result', ['evaluation_id' => $otherEval, 'user_id' => $other, 'created_at' => '2020-01-01 00:00:00']);
        $this->getEntityManager()->clear();

        $evaluation = new Evaluation();
        $evaluation->set_id($evalId);
        $rows = $evaluation->get_not_subscribed_students('Zzw25');

        $ids = array_column($rows, 0);
        $this->assertSame([$zed, $abe, $other], array_map('intval', $ids), 'by lastname, ties by id');
        $this->assertNotContains($graded, array_map('intval', $ids), 'a student with a result is not listed');
        $this->assertNotContains($teacher, array_map('intval', $ids), 'a teacher is not a student');
        $this->assertContains($other, array_map('intval', $ids), 'a result in another evaluation does not count');
        $this->assertSame('Zzw25', $rows[0][1]);
        $this->assertSame('F-w25ns-zed', $rows[0][2]);
        $this->assertSame($rows[0]['username'], $rows[0][3]);
        $this->assertSame($rows[0]['user_id'], $rows[0][0]);
        $this->assertSame([], $evaluation->get_not_subscribed_students('Qqqnone'));
        $this->assertSame([], $evaluation->get_not_subscribed_students('Zzw25_'), 'LIKE wildcards of the letter are literal');
    }
}
