<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use AbstractLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use GradebookUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\UuidV4;

/**
 * Access control of the legacy gradebook pages (public/main/gradebook, inc/ajax/gradebook.ajax.php).
 *
 * The pages take category/evaluation/link/result/certificate ids from the request and used to read or write
 * them whatever their course. GradebookUtils::{category,evaluation,link,result,certificate}BelongsToCourse()
 * are the guard predicates (tested here for behaviour); the pages call them through
 * protectElementInCurrentCourse(), which ends the request (api_not_allowed) and therefore is pinned at source
 * level. Fixtures (prefix "ga_") are prepared inserts on courses 1/2.
 */
final class GradebookAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const GRADEBOOK_DIR = __DIR__.'/../../../public/main/gradebook/';

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/gradebook/index.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $_GET = [];
        $_POST = [];
        ChamiloSession::write('_user', ['id' => 1, 'user_id' => 1]);
        Container::getEntityManager()->clear();
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    private function cat(int $courseId, int $sessionId = 0): int
    {
        $this->conn->insert('gradebook_category', [
            'title' => 'ga_cat_'.(++$this->seq),
            'description' => '',
            'user_id' => 1,
            'c_id' => $courseId,
            'parent_id' => null,
            'session_id' => $sessionId ?: null,
            'weight' => 100,
            'visible' => 1,
            'locked' => 0,
            'generate_certificates' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function evaluation(int $categoryId, int $courseId): int
    {
        $this->conn->insert('gradebook_evaluation', [
            'c_id' => $courseId,
            'category_id' => $categoryId,
            'title' => 'ga_eval_'.(++$this->seq),
            'description' => '',
            'created_at' => '2020-01-01 00:00:00',
            'weight' => 10,
            'max' => 20,
            'visible' => 1,
            'type' => 'evaluation',
            'locked' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function link(int $categoryId, int $courseId): int
    {
        $this->conn->insert('gradebook_link', [
            'ref_id' => 5, // an existing resource node (offset 5+), the table has a foreign key on it
            'c_id' => $courseId,
            'category_id' => $categoryId,
            'type' => 1,
            'created_at' => '2020-01-01 00:00:00',
            'weight' => 10,
            'visible' => 1,
            'locked' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function session(): int
    {
        $this->conn->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status) VALUES (?, 0, 0, 0, 1, 0)',
            ['ga_session_'.(++$this->seq)]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function user(int $status = 5): int
    {
        $name = 'ga_user_'.(++$this->seq).'_'.substr(md5((string) microtime(true)), 0, 6);
        $this->conn->executeStatement(
            "INSERT INTO user (username, username_canonical, locale, password, timezone, email, email_canonical,
                locked, expired, credentials_expired, salt, roles, status, active, uuid, created_at, updated_at,
                firstname, lastname, official_code)
             VALUES (?, ?, 'en_US', 'x', 'UTC', ?, ?, 0, 0, 0, 'x', '[]', ?, 1, ?,
                '2001-01-01 00:00:00', '2001-01-01 00:00:00', 'F', 'L', ?)",
            [$name, $name, $name.'@example.com', $name.'@example.com', $status, UuidV4::v4()->toBinary(), 'GA'.$this->seq]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function subscribe(int $userId, int $courseId, int $status): void
    {
        $this->conn->executeStatement(
            'INSERT INTO course_rel_user (user_id, c_id, status, relation_type, sort, user_course_cat, is_tutor, progress)
             VALUES (?, ?, ?, 0, 0, 0, 0, 0)',
            [$userId, $courseId, $status]
        );
    }

    /**
     * Switches the current user for both identity sources canManageGradebookItem() relies on: the legacy
     * session (api_get_user_id(), read by api_is_coach() and CourseManager::isCourseTeacher()) and the
     * security token (api_is_platform_admin(), read by SessionManager::canManageSessionId()).
     */
    private function actAs(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_user', ['id' => $user->getId(), 'user_id' => $user->getId()]);
    }

    public function testProtectElementInCurrentCourseStopsTheRequestForElementsOfAnotherCourse(): void
    {
        // The page guard every gradebook page calls: without a token the viewer is not a platform admin.
        ChamiloSession::write('_real_cid', 1);
        $mineCat = $this->cat(1);
        $theirCat = $this->cat(2);
        $mineEval = $this->evaluation($mineCat, 1);
        $theirEval = $this->evaluation($theirCat, 2);
        $mineLink = $this->link($mineCat, 1);
        $theirLink = $this->link($theirCat, 2);

        try {
            GradebookUtils::protectElementInCurrentCourse('CATE', $mineCat);
            GradebookUtils::protectElementInCurrentCourse('CATE', 0);
            GradebookUtils::protectElementInCurrentCourse('EVAL', $mineEval);
            GradebookUtils::protectElementInCurrentCourse('LINK', (string) $mineLink);

            foreach ([['CATE', $theirCat], ['EVAL', $theirEval], ['LINK', $theirLink], ['CATE', 999999999], ['EVAL', 0], ['OTHER', $mineCat]] as [$kind, $id]) {
                try {
                    GradebookUtils::protectElementInCurrentCourse($kind, $id);
                    $this->fail($kind.' '.$id.' must be refused');
                } catch (NotAllowedException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            ChamiloSession::erase('_real_cid');
        }
    }

    public function testProtectElementInCurrentCourseStopsTheRequestForElementsOfAnotherSession(): void
    {
        // A session coach may edit the course inside its session (allow_coach_to_edit_course_session), but only
        // the gradebook of that session: never the one of the base course nor the one of another session.
        $sessionA = $this->session();
        $sessionB = $this->session();
        $baseCat = $this->cat(1);
        $catA = $this->cat(1, $sessionA);
        $catB = $this->cat(1, $sessionB);
        ChamiloSession::write('_real_cid', 1);
        ChamiloSession::write('sid', $sessionA);

        try {
            GradebookUtils::protectElementInCurrentCourse('CATE', $catA);
            GradebookUtils::protectElementInCurrentCourse('EVAL', $this->evaluation($catA, 1));
            GradebookUtils::protectElementInCurrentCourse('LINK', $this->link($catA, 1));

            foreach ([['CATE', $baseCat], ['CATE', $catB], ['EVAL', $this->evaluation($baseCat, 1)], ['LINK', $this->link($catB, 1)]] as [$kind, $id]) {
                try {
                    GradebookUtils::protectElementInCurrentCourse($kind, $id);
                    $this->fail($kind.' '.$id.' of another session must be refused');
                } catch (NotAllowedException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            ChamiloSession::erase('_real_cid');
            ChamiloSession::erase('sid');
        }
    }

    public function testGuardsMatchTheSessionOfTheCategory(): void
    {
        // Same rule as the API (GradebookContextResolver::sameCategoryContext()): same course and same session,
        // 0 being the base course, which does not reach the categories of its sessions either.
        $sessionA = $this->session();
        $sessionB = $this->session();
        $baseCat = $this->cat(1);
        $catA = $this->cat(1, $sessionA);
        $evalA = $this->evaluation($catA, 1);
        $linkA = $this->link($catA, 1);
        $this->conn->insert('gradebook_result', [
            'evaluation_id' => $evalA,
            'user_id' => 1,
            'score' => 12,
            'created_at' => '2020-01-01 00:00:00',
        ]);
        $resultA = (int) $this->conn->lastInsertId();
        $certificates = [];
        foreach ([$baseCat, $catA] as $categoryId) {
            $this->conn->insert('gradebook_certificate', [
                'cat_id' => $categoryId,
                'user_id' => 1,
                'score_certificate' => 50,
                'created_at' => '2020-01-01 00:00:00',
                'publish' => 0,
            ]);
            $certificates[$categoryId] = (int) $this->conn->lastInsertId();
        }

        $this->assertTrue(GradebookUtils::categoryBelongsToCourse($catA, 1, $sessionA));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($catA, 1, $sessionB), 'another session');
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($catA, 1, 0), 'the base course does not reach a session category');
        $this->assertTrue(GradebookUtils::categoryBelongsToCourse($baseCat, 1, 0));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($baseCat, 1, $sessionA), 'a session does not reach the base course');

        $this->assertTrue(GradebookUtils::evaluationBelongsToCourse($evalA, 1, $sessionA));
        $this->assertFalse(GradebookUtils::evaluationBelongsToCourse($evalA, 1, $sessionB));
        $this->assertFalse(GradebookUtils::evaluationBelongsToCourse($evalA, 1, 0));
        $this->assertTrue(GradebookUtils::linkBelongsToCourse($linkA, 1, $sessionA));
        $this->assertFalse(GradebookUtils::linkBelongsToCourse($linkA, 1, 0));
        $this->assertTrue(GradebookUtils::resultBelongsToCourse($resultA, 1, $sessionA));
        $this->assertFalse(GradebookUtils::resultBelongsToCourse($resultA, 1, 0));

        // The certificate page deletes by id: a coach of session A must not delete one of the base course.
        $this->assertTrue(GradebookUtils::certificateBelongsToCourse($certificates[$catA], 1, $sessionA));
        $this->assertFalse(GradebookUtils::certificateBelongsToCourse($certificates[$catA], 1, $sessionB));
        $this->assertTrue(GradebookUtils::certificateBelongsToCourse($certificates[$baseCat], 1, 0));
        $this->assertFalse(GradebookUtils::certificateBelongsToCourse($certificates[$baseCat], 1, $sessionA), 'a session coach cannot delete a base course certificate');
    }

    public function testProtectElementInCurrentCourseDoesNotRestrictAPlatformAdministrator(): void
    {
        $admin = $this->getUser('admin');
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        ChamiloSession::write('_real_cid', 1);
        $theirCat = $this->cat(2);

        try {
            GradebookUtils::protectElementInCurrentCourse('CATE', $theirCat);
            $this->addToAssertionCount(1);
        } finally {
            ChamiloSession::erase('_real_cid');
        }
    }

    public function testCategoryBelongsToCourseOnlyForItsOwnCourse(): void
    {
        $inOne = $this->cat(1);
        $inTwo = $this->cat(2);

        $this->assertTrue(GradebookUtils::categoryBelongsToCourse($inOne, 1, 0));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($inOne, 2, 0), 'a teacher of course 2 must not reach it');
        $this->assertTrue(GradebookUtils::categoryBelongsToCourse($inTwo, 2, 0));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($inTwo, 1, 0));
    }

    public function testNoGuardAcceptsAnEmptyIdOrAnEmptyCourse(): void
    {
        $cat = $this->cat(1);
        $eval = $this->evaluation($cat, 1);
        $link = $this->link($cat, 1);

        $this->assertFalse(GradebookUtils::categoryBelongsToCourse(0, 1, 0));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse($cat, 0, 0), 'no course context is never a match');
        $this->assertFalse(GradebookUtils::evaluationBelongsToCourse($eval, 0, 0));
        $this->assertFalse(GradebookUtils::linkBelongsToCourse($link, 0, 0));
        $this->assertFalse(GradebookUtils::categoryBelongsToCourse(2000000000, 1, 0));
        $this->assertFalse(GradebookUtils::evaluationBelongsToCourse(-3, 1, 0));
    }

    public function testEvaluationAndLinkBelongToTheCourseTheyWereCreatedIn(): void
    {
        $cat = $this->cat(1);
        $eval = $this->evaluation($cat, 1);
        $foreignEval = $this->evaluation($cat, 2);
        $link = $this->link($cat, 1);
        $foreignLink = $this->link($cat, 2);

        $this->assertTrue(GradebookUtils::evaluationBelongsToCourse($eval, 1, 0));
        $this->assertFalse(GradebookUtils::evaluationBelongsToCourse($eval, 2, 0));
        $this->assertTrue(GradebookUtils::evaluationBelongsToCourse($foreignEval, 2, 0));
        $this->assertFalse(GradebookUtils::evaluationBelongsToCourse($foreignEval, 1, 0));
        $this->assertTrue(GradebookUtils::linkBelongsToCourse($link, 1, 0));
        $this->assertFalse(GradebookUtils::linkBelongsToCourse($link, 2, 0));
        $this->assertTrue(GradebookUtils::linkBelongsToCourse($foreignLink, 2, 0));
        $this->assertFalse(GradebookUtils::linkBelongsToCourse($foreignLink, 1, 0));
    }

    public function testResultBelongsToTheCourseOfItsEvaluation(): void
    {
        $cat = $this->cat(1);
        $eval = $this->evaluation($cat, 1);
        $this->conn->insert('gradebook_result', [
            'evaluation_id' => $eval,
            'user_id' => 1,
            'score' => 12,
            'created_at' => '2020-01-01 00:00:00',
        ]);
        $resultId = (int) $this->conn->lastInsertId();

        $this->assertTrue(GradebookUtils::resultBelongsToCourse($resultId, 1, 0));
        $this->assertFalse(GradebookUtils::resultBelongsToCourse($resultId, 2, 0));
        $this->assertFalse(GradebookUtils::resultBelongsToCourse(0, 1, 0));
    }

    public function testCertificateBelongsToTheCourseOfItsCategory(): void
    {
        $cat = $this->cat(1);
        $this->conn->insert('gradebook_certificate', [
            'cat_id' => $cat,
            'user_id' => 1,
            'score_certificate' => 50,
            'created_at' => '2020-01-01 00:00:00',
            'publish' => 0,
        ]);
        $certificateId = (int) $this->conn->lastInsertId();

        $this->assertTrue(GradebookUtils::certificateBelongsToCourse($certificateId, 1, 0));
        $this->assertFalse(GradebookUtils::certificateBelongsToCourse($certificateId, 2, 0), 'teacher of another course cannot delete it');
        $this->assertFalse(GradebookUtils::certificateBelongsToCourse($certificateId, 0, 0));
    }

    public function testApplyTaughtCoursesKeepsOnlyTaughtOrCoachedCourses(): void
    {
        $cat = $this->cat(1);
        $this->evaluation($cat, 1);
        $teacher = $this->user(1);
        $this->subscribe($teacher, 1, 1);
        $learner = $this->user(5);
        $this->subscribe($learner, 1, 5);
        $coach = $this->user(1);
        $this->conn->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position)
             VALUES (?, 0, 0, 0, 1, 0, 0)',
            ['ga_session']
        );
        $sessionId = (int) $this->conn->lastInsertId();
        $this->conn->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, 2, ?, 2, 1, 0, 0)',
            [$sessionId, $coach]
        );
        $count = function (int $userId, int $courseId): int {
            $qb = $this->conn->createQueryBuilder()
                ->select('COUNT(*)')
                ->from('gradebook_evaluation')
                ->where('c_id = :course')
                ->setParameter('course', $courseId)
            ;
            GradebookUtils::applyTaughtCourses($qb, $userId);

            return (int) $qb->executeQuery()->fetchOne();
        };

        $this->assertSame(1, $count($teacher, 1));
        $this->assertSame(0, $count($teacher, 2), 'a course the user does not teach');
        $this->assertSame(0, $count($learner, 1), 'a learner teaches nothing');
        $this->assertSame(0, $count($coach, 1));
        $this->evaluation($cat, 2);
        $this->assertSame(1, $count($coach, 2), 'the coach of a session course');
        $this->assertSame(0, $count($this->user(1), 1));
    }

    public function testLinkLoadWithAUserSelectsTheLinksOfTheCoursesTheUserTeaches(): void
    {
        // AbstractLink::load() filtered on a user_id column that gradebook_link no longer has and threw.
        $cat = $this->cat(1);
        $taught = $this->link($cat, 1);
        $other = $this->link($cat, 2);
        $teacher = $this->user(1);
        $this->subscribe($teacher, 1, 1);

        $ids = array_map(static fn (AbstractLink $l): int => (int) $l->get_id(), AbstractLink::load(null, null, null, $teacher, null, $cat));
        $this->assertSame([$taught], $ids);
        $this->assertNotContains($other, $ids);
        $this->assertSame([], AbstractLink::load(null, null, null, $this->user(5), null, $cat));
    }

    /**
     * @param string[] $needles
     */
    #[DataProvider('pageGuards')]
    public function testPagesGuardTheIdsOfTheRequest(string $page, array $needles): void
    {
        $source = (string) file_get_contents(self::GRADEBOOK_DIR.$page);
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $source, $page.' must contain '.$needle);
        }
    }

    /**
     * The pages are procedural and end the request on denial: pin the guards at source level.
     *
     * @return iterable<string, array{string, string[]}>
     */
    public static function pageGuards(): iterable
    {
        $cat = 'protectElementInCurrentCourse(\'CATE\'';
        $eval = 'protectElementInCurrentCourse(\'EVAL\'';
        $link = 'protectElementInCurrentCourse(\'LINK\'';

        yield 'index lock/unlock/delete/move/stats' => ['index.php', [$cat, $eval, $link, 'GradebookUtils::block_students();']];

        yield 'flat view' => ['gradebook_flatview.php', [$cat]];

        yield 'view result' => ['gradebook_view_result.php', [$eval, 'check_token(\'get\')', 'GradebookUtils::block_students();']];

        yield 'statistics' => ['gradebook_statistics.php', [$eval, 'api_protect_course_script(true)']];

        yield 'user stats' => ['user_stats.php', [$cat, 'api_protect_course_script(true)']];

        yield 'summary' => ['gradebook_display_summary.php', [$cat]];

        yield 'personal stats' => ['personal_stats.php', [$cat, 'api_protect_course_script(true)', 'api_block_anonymous_users']];

        yield 'certificates' => ['gradebook_display_certificate.php', [$cat, 'certificateBelongsToCourse', '$isBossOnly']];
    }

    public function testAjaxActionsGuardTheCategoryAndTheArchiveLookupIsRestricted(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/gradebook.ajax.php');
        $this->assertSame(4, substr_count($source, "protectElementInCurrentCourse('CATE'"), 'comment, weight, export, verify');
        $verify = substr($source, (int) strpos($source, "case 'verify_export_all_certificates'"));
        $this->assertStringContainsString('api_is_allowed_to_edit', $verify);
        $this->assertStringNotContainsString("\$_GET['cidReq']", $verify, 'the archive of another course cannot be asked for');
    }

    public function testDestructiveGetLinksCarryAToken(): void
    {
        $this->assertStringContainsString('sec_token=', (string) file_get_contents(self::GRADEBOOK_DIR.'lib/fe/resulttable.class.php'));
        $this->assertStringContainsString('sec_token=', (string) file_get_contents(self::GRADEBOOK_DIR.'lib/fe/displaygradebook.php'));
    }

    /**
     * gradebook.php ("my personal gradebook") runs with $cidReset set, so it has no ambient course/session
     * at all and protectElementInCurrentCourse() does not apply there. GradebookUtils::canManageGradebookItem()
     * is the guard its own actions use instead, scoped to the course/session/owner of the loaded object itself.
     */
    public function testCanManageGradebookItemAllowsAnAdminRegardlessOfCourseSessionOrOwner(): void
    {
        $admin = $this->getUser('admin');
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );

        $this->assertTrue(GradebookUtils::canManageGradebookItem(2, 0, 999999));
        $this->assertTrue(GradebookUtils::canManageGradebookItem(null, null, 999999), 'a personal item of another user');
    }

    public function testCanManageGradebookItemRequiresBeingATeacherOfTheSpecificCourse(): void
    {
        $teacher = $this->createUser('gb_teacher');
        $this->subscribe((int) $teacher->getId(), 1, 1);
        $this->actAs($teacher);

        $this->assertTrue(GradebookUtils::canManageGradebookItem(1, 0, null));
        $this->assertFalse(GradebookUtils::canManageGradebookItem(2, 0, null), 'not a teacher of course 2');

        $student = $this->createUser('gb_student');
        $this->subscribe((int) $student->getId(), 1, 5);
        $this->actAs($student);

        $this->assertFalse(GradebookUtils::canManageGradebookItem(1, 0, null), 'subscribed as a student, not a teacher');
    }

    public function testCanManageGradebookItemAllowsTheCourseCoachOfTheSpecificSessionOnly(): void
    {
        $coach = $this->createUser('gb_coach');
        $sessionA = $this->session();
        $sessionB = $this->session();
        $this->conn->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, 1, ?, 2, 1, 0, 0)',
            [$sessionA, $coach->getId()]
        );
        $this->actAs($coach);

        $this->assertTrue(GradebookUtils::canManageGradebookItem(1, $sessionA, null));
        $this->assertFalse(GradebookUtils::canManageGradebookItem(1, $sessionB, null), 'not a coach of session B');
    }

    public function testCanManageGradebookItemScopesASessionAdminToTheSessionsTheyManage(): void
    {
        $sessionAdmin = $this->createUser('gb_session_admin', '', '', 'ROLE_SESSION_MANAGER');
        $sessionA = $this->createSession('gb_session_a');
        $sessionB = $this->createSession('gb_session_b');
        $sessionA->addSessionAdmin($sessionAdmin);
        self::getContainer()->get(SessionRepository::class)->update($sessionA);
        $this->actAs($sessionAdmin);

        $this->assertTrue(GradebookUtils::canManageGradebookItem(1, (int) $sessionA->getId(), null));
        $this->assertFalse(
            GradebookUtils::canManageGradebookItem(1, (int) $sessionB->getId(), null),
            'a session admin of session A must not manage session B'
        );
    }

    public function testCanManageGradebookItemOnlyTheOwnerMayManageAPersonalItemWithNoCourse(): void
    {
        $owner = $this->createUser('gb_owner');
        $stranger = $this->createUser('gb_stranger');

        $this->actAs($owner);
        $this->assertTrue(GradebookUtils::canManageGradebookItem(null, null, (int) $owner->getId()));

        $this->actAs($stranger);
        $this->assertFalse(GradebookUtils::canManageGradebookItem(null, null, (int) $owner->getId()));
    }
}
