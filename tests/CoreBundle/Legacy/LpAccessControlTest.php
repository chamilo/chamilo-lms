<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use learnpath;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

use const PREG_OFFSET_CAPTURE;

/**
 * The legacy learning path pages take learning path and category ids from the request. The guard helpers of the
 * learnpath class must prove the id belongs to the CURRENT course (behavioural tests below); the page guards are
 * source-level pins, weak by nature but they fail when a guard is removed. Fixtures: prepared inserts, tag "lc2_".
 */
final class LpAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const COURSE_ID = 1;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/lp/lp_controller.php');
        $request->setSession($session);
        Container::setRequest($request);
        $session->set('_real_cid', self::COURSE_ID);
        $session->set('_cid', 'TEMP');
    }

    public function testLpOfTheCurrentCourseIsAccepted(): void
    {
        $lpId = $this->lp(self::COURSE_ID);

        $this->assertTrue(learnpath::lpBelongsToCurrentCourse($lpId));
    }

    public function testLpOfAnotherCourseUnknownOrEmptyIdIsRejected(): void
    {
        $foreign = $this->lp($this->otherCourse());

        $this->assertFalse(learnpath::lpBelongsToCurrentCourse($foreign), 'linked to another course only');
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse(999999999));
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse(0));
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse(-5));
    }

    public function testSessionSpecificLpIsAcceptedOnlyInThatSession(): void
    {
        $sessionA = $this->courseSession();
        $sessionB = $this->courseSession();
        $lpId = $this->lp(self::COURSE_ID, $sessionB);

        $this->setCurrentSession($sessionA);
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse($lpId), 'a link in another session must not grant access');

        $this->setCurrentSession(0);
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse($lpId), 'a session link is not a base-course link');

        $this->setCurrentSession($sessionB);
        $this->assertTrue(learnpath::lpBelongsToCurrentCourse($lpId), 'the exact session link grants access');
    }

    public function testBaseCourseLpIsAcceptedWithinASession(): void
    {
        $sessionId = $this->courseSession();
        $otherSessionId = $this->courseSession();
        $lpId = $this->lp(self::COURSE_ID);
        $nodeId = (int) $this->conn()->fetchOne('SELECT resource_node_id FROM c_lp WHERE iid = ?', [$lpId]);
        $this->link($nodeId, self::COURSE_ID, 40, $otherSessionId);

        $this->setCurrentSession($sessionId);

        $this->assertTrue(learnpath::lpBelongsToCurrentCourse($lpId), 'base-course learning paths are shared into sessions');
    }

    public function testCategoryGuardFollowsTheCourseLink(): void
    {
        $own = $this->category(self::COURSE_ID);
        $foreign = $this->category($this->otherCourse());

        $this->assertTrue(learnpath::categoryBelongsToCurrentCourse($own));
        $this->assertFalse(learnpath::categoryBelongsToCurrentCourse($foreign));
        $this->assertFalse(learnpath::categoryBelongsToCurrentCourse(0));
        $this->assertFalse(learnpath::categoryBelongsToCurrentCourse(999999999));
    }

    public function testScormPackageIsOnlyReplacedThroughTheApi(): void
    {
        // The legacy page replaced the package of any learning path id; the API processor checks it is in the course.
        $page = 'public/main/lp/lp_update_scorm.php';
        $this->assertFileDoesNotExist(__DIR__.'/../../../'.$page);
        $this->assertContains($page, json_decode($this->source('UPDATE-METADATA.json'), true)['remove']);
    }

    /**
     * The subscription pages load the path or category by the id of the request: the course guard has to deny the
     * request before the first write.
     *
     * @dataProvider subscriptionPages
     */
    public function testSubscriptionPagesOnlyChangeResourcesOfTheCurrentCourse(string $path, string $guard): void
    {
        $code = $this->source($path);
        $this->assertSame(1, preg_match('/if \(!'.preg_quote($guard, '/').'\) \{\s*api_not_allowed\(true\);/', $code, $match, PREG_OFFSET_CAPTURE), $path);
        $this->assertLessThan(strpos($code, '->flush('), $match[0][1], $path);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function subscriptionPages(): array
    {
        return [
            'lp_subscribe_users' => ['public/main/lp/lp_subscribe_users.php', 'learnpath::lpBelongsToCurrentCourse($lpId)'],
            'lp_subscribe_users_to_category' => ['public/main/lp/lp_subscribe_users_to_category.php', 'learnpath::categoryBelongsToCurrentCourse($categoryId)'],
        ];
    }

    /**
     * api_protect_course_script() checks the course of the query string; a cid or sid of the body would make the
     * course check of the learning path run against a course the user was never checked for.
     *
     * @dataProvider pagesBoundToTheCheckedCourse
     */
    public function testCourseAndSessionComeFromTheCheckedContext(string $path): void
    {
        $code = $this->source($path);
        $this->assertDoesNotMatchRegularExpression('/\$_(REQUEST|POST)\[(\'cid\'|\'sid\')\]/', $code, $path);
        $this->assertStringContainsString('= api_get_course_int_id();', $code, $path);
        $this->assertStringContainsString('= api_get_session_id();', $code, $path);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pagesBoundToTheCheckedCourse(): array
    {
        return [
            'lp_controller' => ['public/main/lp/lp_controller.php'],
            'lp_view' => ['public/main/lp/lp_view.php'],
        ];
    }

    public function testControllerRefusesTwoDifferentLearningPathIds(): void
    {
        $code = $this->source('public/main/lp/lp_controller.php');
        $guard = strpos($code, "[\$_GET['lp_id'] ?? null, \$_POST['lp_id'] ?? null, \$_REQUEST['lp_id'] ?? null]");
        $this->assertNotFalse($guard);
        $this->assertStringContainsString("if (count(array_unique(array_map('intval', \$lpIdSources))) > 1) {\n    api_not_allowed(true);", $code);
        $this->assertLessThan(strpos($code, 'lpBelongsToCurrentCourse($lpId)'), $guard);
    }

    public function testControllerDropsTheSessionPathAndForeignItems(): void
    {
        $code = $this->source('public/main/lp/lp_controller.php');
        $this->assertMatchesRegularExpression('/\} else \{\s*\/\/[^\n]*\n\s*\$lp_found = false;\s*\$oLP = null;/', $code);
        $this->assertStringContainsString(
            'if ($lpItem && (null === $lp || (int) $lpItem->getLp()->getIid() !== (int) $lp->getIid())) {',
            $code
        );
    }

    public function testPlayerUsesTheCheckedLearningPathAndItsItems(): void
    {
        $code = $this->source('public/main/lp/lp_view.php');
        $this->assertStringContainsString(
            'if (!$oLP instanceof learnpath || (int) $oLP->get_id() !== (int) $lp->getIid()) {',
            $code
        );
        $this->assertStringContainsString('learnpath::lpItemBelongsToLp($safe_item_id, $safe_id)', $code);
    }

    public function testCreationFormOnlyAcceptsACategoryOfTheCourse(): void
    {
        $code = $this->source('public/main/lp/lp_add.php');
        $this->assertStringContainsString('if (!isset($items[$categoryId])) {', $code);
        $this->assertStringNotContainsString("\$request->request->get('category_id')", $code);
    }

    public function testPlayerPageOnlyLoadsLearningPathsOfTheCurrentCourse(): void
    {
        $this->assertStringContainsString(
            'learnpath::lpBelongsToCurrentCourse($lp_id) ? $lpRepo->find($lp_id) : null',
            $this->source('public/main/lp/lp_view.php')
        );
    }

    public function testSettingsFormSavesTheCheckedLearningPathAndACategoryOfTheCourse(): void
    {
        $code = $this->source('public/main/lp/lp_edit.php');
        $this->assertStringNotContainsString("getInt('lp_id')", $code);
        $this->assertStringNotContainsString('$lpRepo->find(', $code);
        $this->assertMatchesRegularExpression('/if \(!isset\(\$lp\) \|\| !\$lp instanceof CLp\) \{\s*api_not_allowed\(true\);/', $code);
        $this->assertStringContainsString('$lpId = (int) $lp->getIid();', $code);
        $this->assertStringContainsString('if ($categoryId > 0 && isset($items[$categoryId])) {', $code);
    }

    public function testNotifyTeacherActionRequiresTheToken(): void
    {
        // It sends e-mails to the coaches on a plain GET: it must not be triggerable by a cross-site link.
        $this->assertMatchesRegularExpression(
            '/case \'send_notify_teacher\':\s+\$requireToken\(\);/',
            $this->source('public/main/lp/lp_controller.php')
        );
    }

    /**
     * These pages still process a POST reaching them directly (the controller only redirects their GET): a
     * FormValidator checks its token only when protect() was called.
     */
    public function testLegacyFormPagesProtectTheirForms(): void
    {
        $pages = ['lp_edit' => 1, 'lp_add' => 1, 'lp_add_category' => 1, 'lp_subscribe_users_to_category' => 3];
        foreach ($pages as $page => $forms) {
            $code = $this->source('public/main/lp/'.$page.'.php');
            $this->assertSame($forms, substr_count($code, '->protect();'), $page);
        }
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function node(string $title, int $type): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO resource_node (resource_type_id, title, slug, created_at, updated_at, public, uuid)
             VALUES (?, ?, ?, NOW(), NOW(), 0, ?)',
            [$type, $title, $title.'-'.uniqid(), Uuid::v4()->toBinary()]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function link(int $nodeId, int $courseId, int $type, ?int $sessionId = null): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO resource_link (resource_node_id, c_id, session_id, visibility, display_order, resource_type_group, created_at, updated_at)
             VALUES (?, ?, ?, 2, 0, ?, NOW(), NOW())',
            [$nodeId, $courseId, $sessionId, $type]
        );
    }

    private function otherCourse(): int
    {
        return (int) $this->conn()->fetchOne('SELECT MIN(id) FROM course WHERE id <> ?', [self::COURSE_ID]);
    }

    private function lp(int $courseId, ?int $sessionId = null): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_lp (lp_type, title, path, force_commit, content_maker, content_license, js_lib, debug, theme,
                author, prerequisite, hide_toc_frame, seriousgame_mode, autolaunch, max_attempts, subscribe_users,
                created_on, modified_on)
             VALUES (1, 'lc2_lp', '', 0, '', '', '', 0, '', '', 0, 0, 0, 0, 0, 0, '2030-01-01 00:00:00', '2030-01-01 00:00:00')"
        );
        $lpId = (int) $this->conn()->lastInsertId();
        $node = $this->node('lc2_lp', 40);
        $this->conn()->executeStatement('UPDATE c_lp SET resource_node_id = ? WHERE iid = ?', [$node, $lpId]);
        $this->link($node, $courseId, 40, $sessionId);

        return $lpId;
    }

    private function courseSession(): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status)
             VALUES ('lc2_session_".uniqid()."', 1, 0, 0, 1, 0)"
        );
        $sessionId = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)',
            [$sessionId, self::COURSE_ID]
        );

        return $sessionId;
    }

    private function setCurrentSession(int $sessionId): void
    {
        $session = Container::getSession();
        $this->assertInstanceOf(Session::class, $session);
        $session->set('sid', $sessionId);
    }

    private function category(int $courseId): int
    {
        $node = $this->node('lc2_cat', 41);
        $this->conn()->executeStatement('INSERT INTO c_lp_category (resource_node_id, title) VALUES (?, ?)', [$node, 'lc2_cat']);
        $id = (int) $this->conn()->lastInsertId();
        $this->link($node, $courseId, 41);

        return $id;
    }

    private function source(string $path): string
    {
        $code = file_get_contents(__DIR__.'/../../../'.$path);
        $this->assertNotFalse($code);

        return $code;
    }

    /**
     * The source of one `case 'name':` block of lp_controller.php (up to the next case at the same indentation).
     */
    private function caseBlock(string $case): string
    {
        $code = $this->source('public/main/lp/lp_controller.php');
        $code = substr($code, (int) strpos($code, "\$redirectTo = '';"));
        $start = strpos($code, "\n    case '".$case."':");
        $this->assertNotFalse($start, "case $case exists");
        $end = strpos($code, "\n    case '", $start + 5);
        $end = false === $end ? strpos($code, "\n    default:", $start) : $end;

        return substr($code, $start, $end - $start);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stateChangingActions(): array
    {
        $names = [
            'delete', 'delete_lp_category', 'move_up_category', 'move_down_category', 'toggle_category_visibility',
            'toggle_visible', 'toggle_category_publish', 'toggle_publish', 'move_lp_up', 'move_lp_down', 'auto_launch',
            'copy', 'toggle_seriousgame', 'switch_force_commit', 'switch_attempt_mode', 'switch_scorm_debug',
            'switch_view_mode', 'set_previous_step_as_prerequisite', 'clear_prerequisites', 'dissociate_forum',
        ];

        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    public function testStatsOfAnotherUserAreForTeachersOnly(): void
    {
        $code = $this->source('public/main/lp/lp_stats.php');
        $this->assertMatchesRegularExpression('/api_get_user_id\(\)\s*!==\s*\$userId/', $code);
        $this->assertStringContainsString('api_is_allowed_to_edit', $code);
        $this->assertStringContainsString('api_not_allowed', $code);
    }

    public function testAiCreationEndpointIsTeacherOnlyAndBoundToTheCurrentCourse(): void
    {
        $code = $this->source('public/main/inc/ajax/lp.ajax.php');
        $block = substr($code, (int) strpos($code, "case 'add_lp_ai':"), 900);
        $this->assertStringContainsString('api_is_allowed_to_edit', $block);
        $this->assertStringContainsString('getCode()', $block, 'course_code must be the current course');
    }

    public function testCategoryFormOnlyReadsCategoriesOfTheCurrentCourse(): void
    {
        $this->assertStringContainsString('categoryBelongsToCurrentCourse', $this->source('public/main/lp/lp_add_category.php'));
    }

    public function testRequestValuesAreNotEchoedRawInTheSearchLinks(): void
    {
        $code = $this->source('public/main/lp/lp_list_search.php');
        $this->assertStringNotContainsString("\$_REQUEST['query'], \$get_params", $code);
    }
}
