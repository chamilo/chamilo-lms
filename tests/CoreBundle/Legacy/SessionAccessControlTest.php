<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * An id taken from a request must be checked against what the CURRENT user may manage, not only against the
 * session the page was protected for: the legacy session pages post lists of session and category ids next to
 * their own id. These tests pin the guard helpers of SessionManager and the page-level pins that use them.
 * Fixtures are raw prepared inserts, tagged "sa2_".
 */
final class SessionAccessControlTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => $this->getAdmin()->getId()]);
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = new Request();
        $request->setSession($httpSession);
        Container::setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        $this->loginAs($this->getAdmin()->getId());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    // ---------------------------------------------------------------- helpers

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function fresh(): void
    {
        $this->getEntityManager()->clear();
    }

    private function one(string $sql, array $params = []): mixed
    {
        return $this->conn()->fetchOne($sql, $params);
    }

    private function loginAs(int $userId): void
    {
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        Container::getSession()->set('_user', ['id' => $userId]);
        $this->fresh();
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
        $this->fresh();
    }

    private function rawUser(string $suffix, string $role = 'ROLE_STUDENT', int $status = 5): int
    {
        $name = 'sa2_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, ?, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com', 'First'.$suffix, 'Last'.$suffix, json_encode([$role]), $status]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);

        return $id;
    }

    private function rawSession(string $title, array $extra = []): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status,
                access_start_date, access_end_date, session_category_id, position, description)
             VALUES (?, 0, 0, 0, ?, ?, ?, ?, ?, 0, ?)',
            [
                'sa2_'.$title,
                $extra['visibility'] ?? 1,
                $extra['status'] ?? 0,
                $extra['start'] ?? null,
                $extra['end'] ?? null,
                $extra['category'] ?? null,
                $extra['description'] ?? '',
            ]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (!($extra['no_url'] ?? false)) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function rawCourse(string $title): int
    {
        $code = strtoupper('sa2_'.$title.'_'.getmypid().'_'.(++$this->seq));
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES ((SELECT MIN(id) FROM language), ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            ['sa2_'.$title, $code, $code, $code]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function rel(int $sessionId, int $userId, int $type): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, ?, 0, NOW())',
            [$sessionId, $userId, $type]
        );
    }

    private array $users = [];

    private function fixture(): array
    {
        $this->setSetting('session.allow_session_admins_to_manage_all_sessions', 'false');
        $this->setSetting('session.allow_teachers_to_create_sessions', 'false');
        $this->users = [
            'owner' => $this->rawUser('own', 'ROLE_SESSION_MANAGER', 3),
            'other' => $this->rawUser('oth', 'ROLE_SESSION_MANAGER', 3),
            'student' => $this->rawUser('stu'),
        ];
        $mine = $this->rawSession('mine');
        $theirs = $this->rawSession('theirs');
        $this->rel($mine, $this->users['owner'], Session::SESSION_ADMIN);
        $this->rel($theirs, $this->users['other'], Session::SESSION_ADMIN);

        return [$mine, $theirs];
    }

    private function actAs(string $role): void
    {
        $this->loginAs('admin' === $role ? $this->getAdmin()->getId() : $this->users[$role]);
    }

    public function testCanManageSessionIdFollowsTheSessionAdminOfThatSession(): void
    {
        [$mine, $theirs] = $this->fixture();
        $out = [];
        foreach (['admin', 'owner', 'other', 'student'] as $role) {
            $this->actAs($role);
            $out[$role] = [
                SessionManager::canManageSessionId($mine),
                SessionManager::canManageSessionId($theirs),
            ];
        }
        $this->actAs('admin');

        $this->assertSame(
            [
                'admin' => [true, true],
                'owner' => [true, false],
                'other' => [false, true],
                'student' => [false, false],
            ],
            $out
        );
        $this->assertFalse(SessionManager::canManageSessionId(0));
        $this->assertFalse(SessionManager::canManageSessionId(999999999), 'An unknown session is nobody\'s.');
    }

    public function testManageAllSettingOpensEverySessionToSessionAdmins(): void
    {
        [$mine, $theirs] = $this->fixture();
        $this->setSetting('session.allow_session_admins_to_manage_all_sessions', 'true');
        $this->actAs('owner');

        $this->assertTrue(SessionManager::canManageSessionId($theirs));
        $this->actAs('student');
        $this->assertFalse(SessionManager::canManageSessionId($theirs), 'A learner is never a manager.');
        $this->actAs('admin');
    }

    /**
     * The legacy pages of a session send the administrators to Vue, but only for the sessions that Vue can change.
     */
    public function testOnlyTheSessionsOfThisUrlAreManagedInVue(): void
    {
        [$mine] = $this->fixture();
        $course = $this->rawCourse('vue');
        $this->conn()->executeStatement('INSERT INTO access_url_rel_course (access_url_id, c_id) VALUES (1, ?)', [$course]);
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, nbr_users, position) VALUES (?, ?, 0, 0)', [$mine, $course]);
        $inVue = static fn (int $id): bool => SessionManager::isManagedInVue(api_get_session_entity($id));

        foreach (['admin' => true, 'owner' => true, 'student' => false] as $role => $expected) {
            $this->actAs($role);
            $this->assertSame($expected, $inVue($mine), $role);
        }

        $this->actAs('admin');
        $this->assertFalse(SessionManager::isManagedInVue(null));
        $this->assertFalse($inVue($this->rawSession('nourl', ['no_url' => true])));

        // Shared with another access URL.
        $this->conn()->executeStatement("INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl) VALUES ('http://sa2.invalid/', 1, '', 1, 1, 2, 0)");
        $url = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, ?)', [$mine, $url]);
        $this->fresh();
        $this->assertFalse($inVue($mine));

        // Only here again, but with a course that is not.
        $this->conn()->executeStatement('DELETE FROM access_url_rel_session WHERE access_url_id = ?', [$url]);
        $this->conn()->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ?', [$course]);
        $this->fresh();
        $this->assertFalse($inVue($mine));
    }

    public function testFilterManageableSessionIdsDropsForeignAndGarbageIds(): void
    {
        [$mine, $theirs] = $this->fixture();
        $this->actAs('owner');

        $this->assertSame(
            [$mine],
            SessionManager::filterManageableSessionIds([(string) $mine, $theirs, 0, 'x', $mine, 999999999])
        );
        $this->assertSame([], SessionManager::filterManageableSessionIds($mine), 'Not a list: nothing.');
        $this->assertSame([], SessionManager::filterManageableSessionIds(null));
        $this->actAs('admin');
        $this->assertSame([$mine, $theirs], SessionManager::filterManageableSessionIds([$mine, $theirs]));
    }

    private function category(string $title, ?int $urlId = 1): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_category (access_url_id, title, date_start) VALUES (?, ?, \'2030-01-01\')',
            [$urlId, 'sa2_'.$title.'_'.(++$this->seq)]
        );

        return (int) $this->conn()->lastInsertId();
    }

    public function testCategoryDeletionNeedsEverySessionInItToBeManageable(): void
    {
        [$mine, $theirs] = $this->fixture();
        $empty = $this->category('empty');
        $mixed = $this->category('mixed');
        $ownOnly = $this->category('own');
        $mine2 = $this->rawSession('mine2');
        $this->rel($mine2, $this->users['owner'], Session::SESSION_ADMIN);
        $this->conn()->executeStatement('UPDATE session SET session_category_id = ? WHERE id IN (?, ?)', [$mixed, $mine, $theirs]);
        $this->conn()->executeStatement('UPDATE session SET session_category_id = ? WHERE id = ?', [$ownOnly, $mine2]);

        $out = [];
        foreach (['admin', 'owner', 'student'] as $role) {
            $this->actAs($role);
            $out[$role] = [
                SessionManager::canDeleteSessionCategory($empty),
                SessionManager::canDeleteSessionCategory($mixed),
                SessionManager::canDeleteSessionCategory($ownOnly),
            ];
        }
        $this->actAs('admin');

        $this->assertSame(
            [
                'admin' => [true, true, true],
                'owner' => [true, false, true],
                'student' => [false, false, false],
            ],
            $out,
            'A session admin may only drop a category whose sessions he manages (the sessions are deleted or unlinked).'
        );
    }

    public function testCategoryOfAnotherAccessUrlCannotBeDeleted(): void
    {
        $this->fixture();
        $foreign = $this->category('foreign', null);
        $this->actAs('admin');

        $this->assertFalse(SessionManager::canDeleteSessionCategory($foreign), 'Even for a platform admin.');
        $this->assertFalse(SessionManager::canDeleteSessionCategory(0));
    }

    private function page(string $relative): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/'.$relative);
    }

    /**
     * The old endpoint is now a navigation-only entry point; the POST controller has integration tests.
     */
    public function testCategoryListCannotDeleteFromLegacyRequest(): void
    {
        $source = $this->page('session/session_category_list.php');
        $this->assertStringContainsString('api_protect_admin_script(true)', $source);
        $this->assertStringContainsString('api_protect_limit_for_session_admin()', $source);
        $this->assertStringContainsString('http_response_code(405)', $source);
        $this->assertStringContainsString("isset(\$_GET['action'])", $source);
        $this->assertStringNotContainsString('SessionManager::delete_session_category(', $source);
        $this->assertStringContainsString('/admin/session-categories', $source);
    }

    /**
     * Source-level pin: these pages are protected for ONE session id (or only for the role) but act on lists of
     * session / course ids from the body. A session admin of one session could copy the students of any session,
     * enrol the coaches of any session as TEACHERS of any course, or move any session into a category.
     */
    public function testPagesActingOnPostedIdListsScopeThemToWhatTheUserManages(): void
    {
        $students = $this->page('session/add_students_to_session.php');
        $this->assertStringContainsString("filterManageableSessionIds(\$_POST['sessions'] ?? [])", $students);
        $this->assertStringContainsString("filterManageableSessionIds(\$_POST['sessions_destination'] ?? [])", $students);
        $this->assertStringNotContainsString("= \$_POST['sessions'] ?? [];", $students);

        $teachers = $this->page('session/add_teachers_to_session.php');
        $this->assertStringContainsString("filterManageableSessionIds(\$_POST['sessions'])", $teachers);
        $this->assertStringContainsString('array_intersect(', $teachers, 'Teacher courses of a non-admin are limited to this session.');

        $category = $this->page('session/add_many_session_to_category.php');
        $this->assertStringContainsString('api_protect_admin_script(true)', $category);
        $this->assertStringContainsString('http_response_code(405)', $category);
        $this->assertStringNotContainsString('SessionManager::setSessionsCategory(', $category);
        $this->assertStringContainsString('/admin/session-category-assign', $category);
    }

    /**
     * Source-level pin: the overview ran its delete / move / add_user_to_url actions on a plain GET without a
     * token, and add_user_to_url (giving ANY user id access to the URL) only needed the right to manage this
     * session, which a general coach has.
     */
    public function testSessionOverviewActionsNeedTheTokenAndUrlAccessNeedsAPlatformAdmin(): void
    {
        $source = $this->page('session/resume_session.php');

        $this->assertStringContainsString("!Security::check_token('post')", $source);
        $this->assertLessThan(
            strpos($source, 'switch ($action)'),
            strpos($source, "!Security::check_token('post')"),
            'The token is checked before any action runs.'
        );
        $this->assertSame(1, substr_count($source, 'name="sec_token"'), 'one form builder: move up, move down, delete course, delete user.');
        $this->assertStringNotContainsString('sec_token=', $source, 'no data-changing link carries the token in a query string.');
        $this->assertStringContainsString('Security::get_existing_token()', $source);
        $this->assertMatchesRegularExpression(
            "/case 'add_user_to_url':\\s*\\/\\/[^\n]*\n\\s*if \\(!api_is_platform_admin\\(\\)\\) \\{\\s*api_not_allowed\\(true\\);/",
            $source
        );
    }

    /**
     * The "update existing sessions" import matched sessions BY NAME: a session admin without manage-all
     * overwrote (dates, users, courses) the sessions of other admins.
     */
    public function testCsvImportUpdateSkipsSessionsTheUserDoesNotManage(): void
    {
        [$mine, $theirs] = $this->fixture();
        $this->conn()->executeStatement('UPDATE session SET description = ?, show_description = 0 WHERE id IN (?, ?)', ['orig', $mine, $theirs]);
        $csv = tempnam(sys_get_temp_dir(), 'sa2');
        file_put_contents(
            $csv,
            "SessionName,DateStart,DateEnd,SessionDescription\n".
            "sa2_mine,2031-01-01,2031-02-01,changed\n".
            "sa2_theirs,2031-01-01,2031-02-01,changed\n"
        );

        $this->actAs('owner');

        try {
            $result = SessionManager::importCSV($csv, true, $this->users['owner']);
        } finally {
            unlink($csv);
        }
        $this->fresh();
        $this->actAs('admin');

        $this->assertSame('changed', $this->one('SELECT description FROM session WHERE id = ?', [$mine]));
        $this->assertSame('orig', $this->one('SELECT description FROM session WHERE id = ?', [$theirs]), 'Not his session.');
        $this->assertNotEmpty($result['error_message'], 'The skipped session is reported.');
        $this->assertStringContainsString('sa2_theirs', (string) $result['error_message']);
    }

    public function testSessionEditOnlyAcceptsAManagedParentSession(): void
    {
        $source = $this->page('session/session_edit.php');
        $this->assertStringContainsString('SessionManager::canManageSessionId($parentId)', $source);
        $this->assertStringContainsString('$parentId === (int) $id', $source);
    }

    public function testXmlImportUpdateGuardIsInPlace(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/lib/sessionmanager.lib.php');
        $xml = substr($source, (int) strpos($source, 'public static function importXML'));
        $this->assertMatchesRegularExpression(
            '/if \(\$updateSession && \$mySession\) \{\s*\$sessionId = \$mySession\[\'id\'\];\s*if \(!self::canImportOverwriteSession/',
            $xml
        );
    }

    /**
     * Source-level pin: user/resume_session.php (tutors assigning students) changes data only through POST forms
     * carrying the token of the session, and add_user_to_url stays closed to the general coach.
     */
    public function testTutorSessionOverviewActionsNeedTheTokenAndUrlAccessNeedsAPlatformAdmin(): void
    {
        $source = $this->page('user/resume_session.php');

        $this->assertLessThan(
            strpos($source, 'switch ($action)'),
            strpos($source, "!Security::check_token('post')"),
            'The token is checked before any action runs.'
        );
        $this->assertStringContainsString('Security::get_existing_token()', $source);
        $this->assertStringContainsString("\$_POST['action']", $source);
        $this->assertStringNotContainsString("&sec_token='.\$token", $source, 'no data-changing link is left.');
        $this->assertSame(1, substr_count($source, 'name="sec_token"'), 'one form builder for delete user and add_user_to_url.');
        $this->assertMatchesRegularExpression(
            "/case 'add_user_to_url':\\s*\\/\\/[^\n]*\n\\s*if \\(!api_is_platform_admin\\(\\)\\) \\{\\s*api_not_allowed\\(true\\);/",
            $source
        );
    }

    /**
     * Source-level pin: the scheduled announcements page is open to every session admin and edited / deleted any
     * announcement id (of any session) on a GET without token; the hidden session_id of the form decided which
     * session a new announcement was saved into.
     */
    public function testScheduledAnnouncementsAreBoundToTheManagedSession(): void
    {
        $source = $this->page('session/scheduled_announcement.php');
        $this->assertStringContainsString('SessionManager::canManageSessionId($sessionId)', $source);
        $this->assertStringContainsString('Location: /admin/session-scheduled-announcements/', $source);
        $this->assertStringNotContainsString('sendPendingMessages(', $source);
    }

    /**
     * Source-level pin: the session reports of model.ajax.php and the session export were open to every session
     * admin for any session id, whether or not he manages it.
     */
    public function testSessionReportsAndExportAreLimitedToManagedSessions(): void
    {
        $ajax = $this->page('inc/ajax/model.ajax.php');
        foreach (['get_session_lp_progress', 'get_session_progress', 'get_exercise_progress', 'get_session_access_overview', 'get_survey_overview', 'get_exercise_grade'] as $report) {
            $this->assertMatchesRegularExpression(
                "/\\\$action, \\[[^\\]]*'".$report."'[^\\]]*\\], true\\)\\s*&& !api_is_platform_admin\\(\\)/",
                $ajax,
                $report.' is gated by the managed-session check.'
            );
        }
        $this->assertStringContainsString('SessionManager::canManageSessionId($reportSessionId)', $ajax);
    }

    /**
     * getSessionsFollowedByUser() rows come straight from the session table, whose name column is now title:
     * the anonymisation page read and wrote the removed column (an SQL error on "Anonymize user's sessions").
     */
    public function testFollowedSessionRowsCarryTheTitleTheAnonymisationPageReads(): void
    {
        $this->fixture();
        $boss = $this->rawUser('anonstu');
        $session = $this->rawSession('anon');
        $this->rel($session, $boss, Session::STUDENT);

        $rows = SessionManager::getSessionsFollowedByUser($boss);

        $this->assertCount(1, $rows);
        $this->assertSame('sa2_anon', $rows[array_key_first($rows)]['title']);
        $this->assertArrayNotHasKey('name', $rows[array_key_first($rows)], 'The page must not read name.');
    }

    /**
     * Source-level pin: the page admits session admins, anonymises irreversibly and had no token; a session
     * admin could wipe a platform admin account.
     */
    public function testAnonymisationImportIsProtectedAndUsesTheTitleColumn(): void
    {
        $source = $this->page('admin/user_anonymize_import.php');
        $controller = (string) file_get_contents(__DIR__.'/../../../src/CoreBundle/Controller/Admin/UserAnonymizeImportController.php');
        $service = (string) file_get_contents(__DIR__.'/../../../src/CoreBundle/Service/Admin/UserAnonymizeImportService.php');

        $this->assertStringContainsString('Location: ../../admin/user-anonymize-import', $source);
        $this->assertStringNotContainsString('->anonymize(', $source);
        $this->assertStringContainsString("name: 'admin_user_anonymize_import_process', methods: ['POST']", $controller);
        $this->assertStringContainsString("'session.allow_delete_user_for_session_admin'", $controller);
        $this->assertStringContainsString('$job[\'confirmed\']', $controller);
        $this->assertStringContainsString('self::isProtected($target, $actor)', $service);
        $this->assertStringContainsString('LockMode::PESSIMISTIC_WRITE', $service);
        $this->assertStringContainsString('UPDATE session SET title = :title', $service);
        $this->assertStringContainsString('SELECT COUNT(*) FROM session_rel_user', $service);
        $this->assertStringNotContainsString('UPDATE session SET name', $service);
    }

    /**
     * Source-level pin: unsubscribing courses or users from a session was a GET link (or a form) without a
     * token, and the user subscription page accepted a course id that is not in the session.
     */
    public function testSessionCourseListsCheckTheTokenAndTheCourseBelongsToTheSession(): void
    {
        foreach (['session/session_course_list.php', 'session/session_course_user_list.php'] as $page) {
            $source = $this->page($page);
            $this->assertLessThan(
                strpos($source, "'delete' === \$action) {\n    if"),
                strpos($source, 'Security::get_existing_token()'),
                $page
            );
            $this->assertStringContainsString("if ('delete' === \$action) {\n    if (!Security::check_token('post')) {", $source, $page);
            $this->assertSame(2, substr_count($source, 'name="sec_token"'), $page.': the bulk form and the row form carry the token.');
            $this->assertStringNotContainsString('sec_token=', $source, $page.': no link carries the token.');
            $this->assertStringNotContainsString('$_REQUEST', $source, $page);
            $this->assertStringNotContainsString("\$_GET['idChecked']", $source, $page);
        }

        $source = $this->page('session/add_users_to_session_course.php');
        $this->assertStringContainsString('$sessionHasCourse', $source);
        $this->assertLessThan(
            strpos($source, '$xajax->processRequests();'),
            strpos($source, '$sessionHasCourse = false;'),
            'The course is checked before the AJAX search runs too.'
        );
    }

    /**
     * Source-level pin: get_description (public when the catalogue is) echoed the session title unescaped.
     */
    public function testSessionDescriptionAnswerEscapesTheTitle(): void
    {
        $source = $this->page('inc/ajax/session.ajax.php');

        $this->assertStringContainsString("'<h2>'.api_htmlentities(\$sessionInfo['title']).'</h2>'", $source);
        $this->assertStringNotContainsString("'<h2>'.\$sessionInfo['name']", $source);
    }

    // ------------------------------------------------- access URL scoping ("su_")

    /**
     * Makes the install multi-URL: root URL 1 plus a child URL B. Returns the id of B. The current URL of the
     * request stays 1. Rolled back with the test transaction.
     */
    private function multiUrl(): int
    {
        $this->conn()->executeStatement('UPDATE access_url SET lft = 1, rgt = 4, tree_root = 1 WHERE id = 1');
        $this->conn()->executeStatement(
            'INSERT INTO access_url (parent_id, tree_root, lft, lvl, rgt, url, description, active, created_by)
             VALUES (1, 1, 2, 1, 3, \'http://su-b.example.com/\', \'su_b\', 1, 1)'
        );
        $this->fresh();

        return (int) $this->conn()->lastInsertId();
    }

    private function sessionOnUrl(string $title, int $urlId): int
    {
        $id = $this->rawSession($title, ['no_url' => true]);
        $this->conn()->executeStatement(
            'INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, ?)',
            [$id, $urlId]
        );

        return $id;
    }

    /**
     * @return array<string, bool> can edit, per session name
     */
    private function canEdit(array $sessions): array
    {
        $out = [];
        foreach ($sessions as $name => $id) {
            $out[$name] = SessionManager::cantEditSession(api_get_session_entity($id));
        }

        return $out;
    }

    private function urlFixture(): array
    {
        $urlB = $this->multiUrl();
        $this->setSetting('session.allow_session_admins_to_manage_all_sessions', 'true');
        $this->setSetting('session.allow_teachers_to_create_sessions', 'false');

        return [
            'urlB' => $urlB,
            'sessions' => [
                'inA' => $this->sessionOnUrl('su_a', 1),
                'inB' => $this->sessionOnUrl('su_b', $urlB),
                'noUrl' => $this->rawSession('su_none', ['no_url' => true]),
            ],
        ];
    }

    public function testSuRootAdminManagesEverySessionOfEveryUrl(): void
    {
        $f = $this->urlFixture();
        $this->actAs('admin');
        $this->assertSame(['inA' => true, 'inB' => true, 'noUrl' => true], $this->canEdit($f['sessions']));
    }

    public function testSuScopedAdminIsLimitedToTheSessionsOfItsManagedUrls(): void
    {
        $f = $this->urlFixture();
        $scoped = $this->rawUser('scoped', 'ROLE_ADMIN', 1);
        $this->conn()->executeStatement('UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?', [$f['urlB'], $scoped]);
        $this->loginAs($scoped);
        // PINNED: a session without any URL row belongs to no URL (the lists INNER JOIN access_url_rel_session).
        $this->assertSame(['inA' => false, 'inB' => true, 'noUrl' => false], $this->canEdit($f['sessions']));
    }

    public function testSuSessionAdminWithManageAllIsLimitedToTheCurrentUrl(): void
    {
        $f = $this->urlFixture();
        $sa = $this->rawUser('sa', 'ROLE_SESSION_MANAGER', 3);
        $this->loginAs($sa);
        $this->assertSame(['inA' => true, 'inB' => false, 'noUrl' => false], $this->canEdit($f['sessions']));
    }

    public function testSuGeneralCoachCannotEditHisSessionOfAnotherUrl(): void
    {
        $f = $this->urlFixture();
        $this->setSetting('session.allow_teachers_to_create_sessions', 'true');
        $coach = $this->rawUser('coach', 'ROLE_TEACHER', 1);
        $this->rel($f['sessions']['inA'], $coach, Session::GENERAL_COACH);
        $this->rel($f['sessions']['inB'], $coach, Session::GENERAL_COACH);
        $this->loginAs($coach);
        $this->assertSame(['inA' => true, 'inB' => false], $this->canEdit([
            'inA' => $f['sessions']['inA'],
            'inB' => $f['sessions']['inB'],
        ]));
    }

    public function testSuSingleUrlInstallKeepsEverySessionReachableEvenWithoutUrlRow(): void
    {
        $this->setSetting('session.allow_session_admins_to_manage_all_sessions', 'true');
        $noUrl = $this->rawSession('su_single', ['no_url' => true]);
        $sa = $this->rawUser('sasingle', 'ROLE_SESSION_MANAGER', 3);
        foreach ([$this->getAdmin()->getId(), $sa] as $userId) {
            $this->loginAs($userId);
            $this->assertTrue(SessionManager::cantEditSession(api_get_session_entity($noUrl)));
        }
    }

    public function testSuPagesWithoutASessionAreNotAffected(): void
    {
        $this->urlFixture();
        $sa = $this->rawUser('sanull', 'ROLE_SESSION_MANAGER', 3);
        $this->loginAs($sa);
        $this->assertTrue(SessionManager::cantEditSession(null, false), 'session_add.php must stay reachable.');
    }
}
