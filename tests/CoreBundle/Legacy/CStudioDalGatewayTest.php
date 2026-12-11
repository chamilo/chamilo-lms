<?php

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use InvalidArgumentException;
use VirtualDatabase;

/**
 * The data layer of the CStudio plugin: the VirtualDatabase gateway (bound parameters only) and the DAL functions that
 * read and write the plugin tables (dal.save.php, dal.scorm.php, inc/csrf_token.php). The plugin tables are created
 * like teachdoc_hub does (DDL cannot run inside a test: it breaks the DAMA savepoint).
 */
final class CStudioDalGatewayTest extends PluginCharacterizationTestCase
{
    private VirtualDatabase $vdb;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $pdo = PluginTestDatabase::pdo();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS plugin_oel_tools_teachdoc(
                id INT NOT NULL AUTO_INCREMENT, id_user INT, title LONGTEXT NOT NULL, id_parent INT, order_lst INT,
                type_node INT, type_base INT, colors VARCHAR(25) NOT NULL, quizztheme VARCHAR(25) NOT NULL, id_url INT,
                lp_id INT, behavior TINYINT NOT NULL DEFAULT '0', leveldoc TINYINT NOT NULL DEFAULT '0',
                local_folder VARCHAR(255) NOT NULL, date_create VARCHAR(12) NOT NULL, base_html LONGTEXT NOT NULL,
                base_css LONGTEXT NOT NULL, gpscomps LONGTEXT NOT NULL, gpsstyle LONGTEXT NOT NULL,
                recent_save TINYINT NOT NULL DEFAULT '0', options LONGTEXT NOT NULL, PRIMARY KEY (id))"
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS plugin_oel_tools_token(
                id INT NOT NULL AUTO_INCREMENT, id_user INT, token VARCHAR(50), PRIMARY KEY (id))'
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS plugin_oel_tools_logs(
                id INT NOT NULL AUTO_INCREMENT, id_user INT, id_page INT DEFAULT 0, id_project INT DEFAULT 0,
                type_log TINYINT NOT NULL DEFAULT '0', title LONGTEXT, logs LONGTEXT, result TINYINT NOT NULL DEFAULT '0',
                date_create INT, send_xapi TINYINT, PRIMARY KEY (id))"
        );
    }

    public static function tearDownAfterClass(): void
    {
        $pdo = PluginTestDatabase::pdo();
        $pdo->exec('DROP TABLE IF EXISTS plugin_oel_tools_teachdoc');
        $pdo->exec('DROP TABLE IF EXISTS plugin_oel_tools_token');
        $pdo->exec('DROP TABLE IF EXISTS plugin_oel_tools_logs');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $dir = api_get_path(SYS_PLUGIN_PATH).'CStudio/';

        require_once $dir.'ajax/inc/functions.php';

        require_once $dir.'0_dal/dal.vdatabase.php';

        require_once $dir.'0_dal/dal.save.php';

        require_once $dir.'0_dal/dal.insert.php';

        require_once $dir.'0_dal/dal.scorm.php';

        require_once $dir.'inc/csrf_token.php';

        $this->vdb = new VirtualDatabase();
        foreach (['plugin_oel_tools_teachdoc', 'plugin_oel_tools_token', 'plugin_oel_tools_logs'] as $table) {
            $this->conn->executeStatement('DELETE FROM '.$table);
        }
        unset($_SESSION['csrf_token']);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['csrf_token']);
        $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function page(string $title, int $parent = 0, int $order = 0, array $extra = []): int
    {
        $row = $extra + [
            'title' => $title, 'id_parent' => $parent, 'order_lst' => $order, 'type_node' => 1, 'colors' => '',
            'quizztheme' => '', 'lp_id' => 0, 'behavior' => 0, 'leveldoc' => 0, 'local_folder' => '', 'date_create' => '',
            'base_html' => '', 'base_css' => '', 'gpscomps' => '', 'gpsstyle' => '', 'options' => '',
        ];

        return (int) $this->vdb->insertRow('plugin_oel_tools_teachdoc', $row);
    }

    private function column(int $id, string $column): mixed
    {
        return $this->conn->fetchOne('SELECT '.$column.' FROM plugin_oel_tools_teachdoc WHERE id = ?', [$id]);
    }

    // ---- gateway

    public function testAValueWithQuotesIsStoredAndReadBackIntactNotInterpreted(): void
    {
        $hostile = "x'); DELETE FROM plugin_oel_tools_teachdoc; -- \"\\";
        $id = $this->page($hostile);
        $this->page('other');

        $rows = $this->vdb->fetchAll('SELECT title FROM plugin_oel_tools_teachdoc WHERE title = :t', ['t' => $hostile]);

        $this->assertSame([['title' => $hostile]], $rows);
        $this->assertSame(2, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM plugin_oel_tools_teachdoc'));
        $this->assertSame($hostile, $this->column($id, 'title'));
    }

    public function testAnInjectionStringInAParameterMatchesNothing(): void
    {
        $this->page('one');

        $this->assertSame([], $this->vdb->fetchAll('SELECT id FROM plugin_oel_tools_teachdoc WHERE title = :t', ['t' => "one' OR '1'='1"]));
    }

    public function testFetchValueReturnsTheLastRowAndAnEmptyStringWithoutRow(): void
    {
        $this->page('a', 0, 1);
        $this->page('b', 0, 2);

        $this->assertSame('b', $this->vdb->fetchValue('SELECT title FROM plugin_oel_tools_teachdoc ORDER BY order_lst', 'title'));
        $this->assertSame('', $this->vdb->fetchValue('SELECT title FROM plugin_oel_tools_teachdoc WHERE id = :id', 'title', ['id' => 0]));
    }

    public function testInsertRowReturnsTheNewIdAndUpdateRowsOnlyTouchesTheMatchingRows(): void
    {
        $a = $this->page('a');
        $b = $this->page('b');
        $this->assertGreaterThan($a, $b);

        $this->assertSame(1, $this->vdb->updateRows('plugin_oel_tools_teachdoc', ['title' => 'a2'], ['id' => $a, 'id_parent' => 0]));
        $this->assertSame('a2', $this->column($a, 'title'));
        $this->assertSame('b', $this->column($b, 'title'));
        $this->assertSame(0, $this->vdb->updateRows('plugin_oel_tools_teachdoc', ['title' => 'zz'], ['id' => $a, 'id_parent' => 99]));
    }

    public function testAnUpdateOrDeleteWithoutConditionIsRefused(): void
    {
        $a = $this->page('a');

        $this->assertFalse($this->vdb->updateRows('plugin_oel_tools_teachdoc', ['title' => 'x'], []));
        $this->assertFalse($this->vdb->deleteRows('plugin_oel_tools_teachdoc', []));
        $this->assertSame('a', $this->column($a, 'title'));
        $this->assertSame(1, $this->vdb->deleteRows('plugin_oel_tools_teachdoc', ['id' => $a]));
        $this->assertFalse($this->column($a, 'title'));
    }

    public function testAnIdentifierThatIsNotAPlainNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->vdb->insertRow('plugin_oel_tools_teachdoc; DROP TABLE user', ['title' => 'x']);
    }

    public function testAColumnNameThatIsNotAPlainNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->vdb->updateRows('plugin_oel_tools_teachdoc', ['title = 1, id' => 'x'], ['id' => 1]);
    }

    // ---- dal.save.php

    public function testANewPageGoesAfterTheLastOneOfItsProjectAndInheritsItsThemes(): void
    {
        $top = $this->page('top', 0, 8, ['colors' => 'eco-chami.css', 'quizztheme' => 'q.css']);
        $this->page('p1', $top, 5);
        $this->page('foreign', 0, 40);

        $order = oel_tools_max_order($top);
        $this->assertSame(9, $order, 'one more than the highest order of the project and its pages (the project itself counts)');

        $newId = oel_tools_insert_element('new page', $top, 7, $order, 3, 2);
        $this->assertGreaterThan(0, $newId);
        $this->assertSame('eco-chami.css', $this->column($newId, 'colors'));
        $this->assertSame('q.css', $this->column($newId, 'quizztheme'));
        $this->assertSame($top, (int) $this->column($newId, 'id_parent'));
        $this->assertSame(7, (int) $this->column($newId, 'id_user'));
    }

    public function testATitleWithQuotesSurvivesTheInsertOfAPage(): void
    {
        $top = $this->page('top');

        $newId = oel_tools_insert_element("it's \"a\" \\ title", $top, 1, 2, 1, 1);

        $this->assertSame("it's \"a\" \\ title", $this->column($newId, 'title'));
    }

    public function testThemeAndFolderAreTheOnesOfTheProject(): void
    {
        $top = $this->page('top', 0, 1, ['colors' => 'orange-chami.css', 'quizztheme' => 'qq.css', 'local_folder' => 'folder-x']);
        $sub = $this->page('sub', $top, 2);

        $this->assertSame('orange-chami.css', get_local_theme($sub));
        $this->assertSame('orange-chami.css', get_local_theme($top), 'a project without parent keeps its own');
        $this->assertSame('folder-x', get_local_folder($sub));
        $this->assertSame('folder-x', get_local_folder($top));
        $this->assertSame($top, (int) get_top_page_id($sub));
        $this->assertSame('', get_local_theme(987654));
    }

    public function testASubPageDoesNotUseItsOwnThemeWhenItsProjectHasNone(): void
    {
        $top = $this->page('top');
        $sub = $this->page('sub', $top, 1, ['colors' => 'own.css']);

        $this->assertSame('', get_local_theme($sub), 'only a project (no parent) is its own fallback');
    }

    public function testTheTopPageOfALearningPathIsTheProjectNotOneOfItsPages(): void
    {
        $top = $this->page('top', 0, 1, ['lp_id' => 77]);
        $this->page('sub', $top, 2, ['lp_id' => 77]);

        $this->assertSame($top, (int) get_top_page_by_lpid(77));
        $this->assertSame(77, get_oel_tools_project_lp_id($top));
        $this->assertSame(0, get_oel_tools_project_lp_id(987654));
    }

    public function testReorderingSwapsTwoPagesOfTheProjectAndLeavesOtherProjectsAlone(): void
    {
        $top = $this->page('top');
        $p1 = $this->page('p1', $top, 1);
        $p2 = $this->page('p2', $top, 2);
        $p3 = $this->page('p3', $top, 3);
        $otherTop = $this->page('other');
        $q1 = $this->page('q1', $otherTop, 9);

        ob_start();
        range_all_pages($top, $p2, 0);
        $out = ob_get_clean();

        $this->assertSame('OK', $out);
        $this->assertSame([$p2, $p1, $p3], array_map('intval', $this->conn->fetchFirstColumn(
            'SELECT id FROM plugin_oel_tools_teachdoc WHERE id_parent = ? ORDER BY order_lst',
            [$top]
        )));
        $this->assertSame(9, (int) $this->column($q1, 'order_lst'));
    }

    public function testReorderingAPageOfAnotherProjectIsRefused(): void
    {
        $top = $this->page('top');
        $this->page('p1', $top, 1);
        $this->page('p2', $top, 2);
        $otherTop = $this->page('other');
        $q1 = $this->page('q1', $otherTop, 1);

        ob_start();
        range_all_pages($top, $q1, 1);
        $out = ob_get_clean();

        $this->assertSame('KO', $out);
    }

    public function testColorAndQuizzThemeAreAppliedToTheProjectAndItsPages(): void
    {
        $top = $this->page('top');
        $sub = $this->page('sub', $top, 1);
        $foreign = $this->page('foreign');

        update_oel_tools_color($top, 'white-sky.css');
        update_oel_tools_quizztheme($top, 'qz.css');

        $this->assertSame('white-sky.css', $this->column($top, 'colors'));
        $this->assertSame('white-sky.css', $this->column($sub, 'colors'));
        $this->assertSame('qz.css', $this->column($sub, 'quizztheme'));
        $this->assertSame('', $this->column($foreign, 'colors'));
    }

    public function testTheContentOfAPageIsSavedByIdOnly(): void
    {
        $a = $this->page('a');
        $b = $this->page('b');

        oel_tools_save_element_compo('<p>x</p>', 'p{}', $a);
        ob_start();
        oel_tools_update_element_compo('[comps]', '[style]', $a);
        ob_end_clean();

        $this->assertSame(['base_html' => '<p>x</p>', 'base_css' => 'p{}'], get_oel_tools_page_base($a));
        $this->assertSame(['base_html' => '', 'base_css' => ''], get_oel_tools_page_base($b));
        $this->assertSame(['base_html' => '', 'base_css' => ''], get_oel_tools_page_base(987654));
        $this->assertSame('[comps]', $this->column($a, 'gpscomps'));
        $this->assertSame('', $this->column($b, 'gpscomps'));
    }

    public function testProjectInfosAndOptionsAreRead(): void
    {
        $top = $this->page('Course X', 0, 1, ['lp_id' => 5, 'options' => 'img.png@checked@Oops@fr', 'local_folder' => 'lf', 'date_create' => '1/1/2026']);

        $infos = get_oel_tools_infos($top);

        $this->assertSame('Course X', $infos['title']);
        $this->assertSame(5, (int) $infos['lp_id']);
        $this->assertSame('img.png', $infos['optionsProjectImg']);
        $this->assertSame(' checked', $infos['optionsProjectCheck']);
        $this->assertSame('Oops', $infos['optionsProjectMessKo']);
        $this->assertSame('fr', $infos['optionsProjectLang']);
        $this->assertSame('img.png@checked@Oops@fr', get_oel_tools_options($top));
    }

    public function testTheEditorDataOfAPageComesWithTheOptionsOfItsProject(): void
    {
        $top = $this->page('top', 0, 1, ['options' => 'project-options']);
        $sub = $this->page('sub', $top, 2, ['base_html' => '<b>h</b>', 'options' => 'page-options']);

        $editor = get_oel_tools_editor($sub);

        $this->assertSame('sub', $editor['title']);
        $this->assertSame('<b>h</b>', $editor['base_html']);
        $this->assertSame($top, (int) $editor['id_parent']);
        $this->assertSame('project-options', $editor['options']);
        $this->assertSame('page-options', $editor['optionsstr']);
        $this->assertSame('white-chami.css', $editor['colors']);
    }

    public function testCollectionContentsListsTheProjectThenItsVisiblePagesInOrder(): void
    {
        $top = $this->page('top', 0, 1, ['base_html' => 'T']);
        $second = $this->page('second', $top, 2, ['base_html' => 'S2']);
        $first = $this->page('first', $top, 1, ['base_html' => 'S1']);
        $this->page('hidden', $top, 3, ['type_node' => -1]);
        $this->page('foreign child', $this->page('other'), 1);

        $contents = getCollectionContents($top);

        $this->assertSame([$top, $first, $second], array_map(static fn (array $c): int => (int) $c['id'], $contents));
        $this->assertSame('white-chami.css', $contents[1]['colors']);
        $this->assertSame(['T', 'S1', 'S2'], array_column($contents, 'base_html'));
    }

    public function testCollectionContentsIgnoresWhatFollowsTheNumberInTheIdentifier(): void
    {
        $top = $this->page('top');
        $other = $this->page('other');

        $contents = getCollectionContents($top.' OR 1=1');

        $this->assertSame([$top], array_map(static fn (array $c): int => (int) $c['id'], $contents));
        $this->assertNotContains($other, array_map(static fn (array $c): int => (int) $c['id'], $contents));
    }

    public function testRenamingAPageOfAnotherProjectChangesNothing(): void
    {
        $top = $this->page('top');
        $sub = $this->page('sub', $top, 1);
        $otherTop = $this->page('other');
        $foreignSub = $this->page('foreign sub', $otherTop, 1);

        update_oel_tools_page_infos($sub, $top, "It's new", 1, 3);
        update_oel_tools_page_infos($foreignSub, $top, 'hijacked', 1, 3);
        update_oel_tools_page_infos($top, $top, 'top renamed', 0, 2);

        $this->assertSame("It's new", $this->column($sub, 'title'));
        $this->assertSame(3, (int) $this->column($sub, 'leveldoc'));
        $this->assertSame('foreign sub', $this->column($foreignSub, 'title'));
        $this->assertSame('top renamed', $this->column($top, 'title'));
    }

    public function testDeletingAPageOfAnotherProjectChangesNothing(): void
    {
        $top = $this->page('top');
        $sub = $this->page('sub', $top, 1);
        $otherTop = $this->page('other');
        $foreignSub = $this->page('foreign sub', $otherTop, 1);

        hide_oel_tools_page($foreignSub, $top);
        hide_oel_tools_page($sub, $top);

        $this->assertSame(1, (int) $this->column($foreignSub, 'type_node'));
        $this->assertSame(-1, (int) $this->column($sub, 'type_node'));
    }

    public function testOptionsAreStoredOnTheProjectOrOnOneOfItsPages(): void
    {
        $top = $this->page('top');
        $sub = $this->page('sub', $top, 1);
        $foreignSub = $this->page('fs', $this->page('other'), 1);

        update_oel_tools_options($top, 0, 'project-opt');
        update_oel_tools_options($top, $sub, 'page-opt');
        update_oel_tools_options($top, $foreignSub, 'hijack');

        $this->assertSame('project-opt', $this->column($top, 'options'));
        $this->assertSame('page-opt', $this->column($sub, 'options'));
        $this->assertSame('', $this->column($foreignSub, 'options'));
    }

    public function testLogsAreInsertedFilteredAndMarkedAsSent(): void
    {
        insertOelToolsLog("it's a title", 4, 5, 'export_scorm', 2, 1);
        insertOelToolsLog('other', 4, 5, 'view', 1, 1);

        $admin = get_collection_oel_tools_logs('admin');
        $this->assertCount(1, $admin);
        $row = array_values($admin)[0];
        $this->assertSame("it's a title", $row['title']);

        $pending = get_collection_oel_tools_logs();
        $this->assertCount(2, $pending);

        update_collection_oel_tools_logs($row['id']);
        $this->assertCount(1, get_collection_oel_tools_logs());
    }

    // ---- inc/csrf_token.php

    public function testATokenIsCreatedOnceAndReusedAndOnlyValidForItsUser(): void
    {
        $token = generateCSRFToken(11);

        $this->assertStringStartsWith(date('Ymd').'xx', $token);
        $this->assertSame($token, generateCSRFToken(11), 'the stored token is reused');
        $this->assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM plugin_oel_tools_token WHERE id_user = 11'));
        $this->assertTrue(validateCSRFToken($token, 11));
        unset($_SESSION['csrf_token']); // the session copy would stand in for a user without a stored token
        $this->assertFalse(validateCSRFToken($token, 12));
        $this->assertFalse(validateCSRFToken($token.'x', 11));
    }

    public function testATokenOfAnotherDayIsReplacedButOnlyForItsOwnUser(): void
    {
        $this->conn->executeStatement("INSERT INTO plugin_oel_tools_token (id_user, token) VALUES (11, '19990101xxold'), (12, '19990101xxkeep')");

        $token = generateCSRFToken(11);

        $this->assertStringStartsWith(date('Ymd').'xx', $token);
        $this->assertSame(['19990101xxkeep'], $this->conn->fetchFirstColumn('SELECT token FROM plugin_oel_tools_token WHERE id_user = 12'));
        $this->assertSame([$token], $this->conn->fetchFirstColumn('SELECT token FROM plugin_oel_tools_token WHERE id_user = 11'));
    }

    public function testTheSentinelTokensAreNeverValid(): void
    {
        $this->assertFalse(validateCSRFToken('-2', 0));
        $this->assertFalse(validateCSRFToken('-1', 11));
        $this->assertFalse(validateCSRFToken('', 11));
    }

    // ---- dal.scorm.php

    private function lpView(int $lp, int $course, int $user, ?int $session): int
    {
        $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $this->conn->executeStatement(
            'INSERT INTO c_lp_view (lp_id, c_id, user_id, session_id, view_count, last_item, progress) VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$lp, $course, $user, $session]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function itemView(int $view, string $location): int
    {
        $this->conn->executeStatement(
            "INSERT INTO c_lp_item_view (lp_item_id, lp_view_id, view_count, start_time, total_time, score, status, lesson_location, core_exit)
             VALUES (1, ?, 1, 0, 0, 0, 'completed', ?, 'none')",
            [$view, $location]
        );

        return (int) $this->conn->lastInsertId();
    }

    public function testTheTrackingViewIsTheOneOfTheUserInTheCourseAndSession(): void
    {
        $mine = $this->lpView(9001, 1, 5, 0);
        $this->lpView(9001, 1, 6, 0);
        $this->lpView(9001, 2, 5, 0);
        $inSession = $this->lpView(9001, 1, 5, 3);
        $nullSession = $this->lpView(9002, 1, 5, null);

        $this->assertSame($mine, cstudio_lp_view_id(9001, 1, 5, 0));
        $this->assertSame($inSession, cstudio_lp_view_id(9001, 1, 5, 3));
        $this->assertSame($nullSession, cstudio_lp_view_id(9002, 1, 5, 0));
        $this->assertSame(0, cstudio_lp_view_id(9001, 1, 5, 4));
        $this->assertSame(0, cstudio_lp_view_id(9999, 1, 5, 0));
    }

    public function testTheLessonLocationOnlyMovesForwardAsANumberNotAsText(): void
    {
        $view = $this->lpView(9001, 1, 5, 0);
        $nine = $this->itemView($view, '9');
        $same = $this->itemView($view, '10');
        $ahead = $this->itemView($view, '11');
        $empty = $this->itemView($view, '');
        $text = $this->itemView($view, 'abc');
        $negative = $this->itemView($view, '-5');
        $signed = $this->itemView($view, '+5');
        $decimal = $this->itemView($view, '1.5');

        cstudio_lp_view_save_location($view, 10, 0);

        $location = fn (int $id): string => (string) $this->conn->fetchOne('SELECT lesson_location FROM c_lp_item_view WHERE iid = ?', [$id]);
        $this->assertSame('10', $location($nine), '9 < 10 as numbers (as text "9" > "10")');
        $this->assertSame('10', $location($same));
        $this->assertSame('11', $location($ahead), 'never moved backwards');
        $this->assertSame('', $location($empty));
        $this->assertSame('abc', $location($text));
        $this->assertSame('10', $location($negative), 'a negative whole number is a number');
        $this->assertSame('+5', $location($signed), 'only digits with an optional minus count as a number');
        $this->assertSame('1.5', $location($decimal), 'a decimal is not a whole number');
    }

    public function testTheProgressOnlyGrowsAndAFewPercentsMarkTheItemsIncomplete(): void
    {
        $view = $this->lpView(9001, 1, 5, 0);
        $item = $this->itemView($view, '1');
        $this->conn->executeStatement('UPDATE c_lp_view SET progress = 40 WHERE iid = ?', [$view]);

        cstudio_lp_view_save_location($view, 1, 30);
        $this->assertSame(40, (int) $this->conn->fetchOne('SELECT progress FROM c_lp_view WHERE iid = ?', [$view]));
        $this->assertSame('incomplete', $this->conn->fetchOne('SELECT status FROM c_lp_item_view WHERE iid = ?', [$item]));

        $this->conn->executeStatement("UPDATE c_lp_item_view SET status = 'completed' WHERE iid = ?", [$item]);
        cstudio_lp_view_save_location($view, 1, 80);
        $this->assertSame(80, (int) $this->conn->fetchOne('SELECT progress FROM c_lp_view WHERE iid = ?', [$view]));
        $this->assertSame('completed', $this->conn->fetchOne('SELECT status FROM c_lp_item_view WHERE iid = ?', [$item]), '75% or more keeps the status');
    }

    public function testResettingAViewSendsItsItemsBackToTheStart(): void
    {
        $view = $this->lpView(9001, 1, 5, 0);
        $other = $this->lpView(9001, 1, 6, 0);
        $item = $this->itemView($view, '12');
        $otherItem = $this->itemView($other, '12');
        $this->conn->executeStatement('UPDATE c_lp_view SET progress = 50 WHERE iid IN (?, ?)', [$view, $other]);

        cstudio_lp_view_reset($view);

        $this->assertSame('0', $this->conn->fetchOne('SELECT lesson_location FROM c_lp_item_view WHERE iid = ?', [$item]));
        $this->assertSame('incomplete', $this->conn->fetchOne('SELECT status FROM c_lp_item_view WHERE iid = ?', [$item]));
        $this->assertSame(0, (int) $this->conn->fetchOne('SELECT progress FROM c_lp_view WHERE iid = ?', [$view]));
        $this->assertSame('12', $this->conn->fetchOne('SELECT lesson_location FROM c_lp_item_view WHERE iid = ?', [$otherItem]));
        $this->assertSame(50, (int) $this->conn->fetchOne('SELECT progress FROM c_lp_view WHERE iid = ?', [$other]));
    }
}
