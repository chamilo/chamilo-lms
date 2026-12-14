<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use DropboxLink;
use Evaluation;
use ReflectionMethod;
use ReflectionProperty;
use Result;
use ResultTable;
use ScoreDisplay;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The custom score display settings of a gradebook category (gradebook/lib/scoredisplay.class.php), the result
 * attempt table (gradebook/lib/fe/resulttable.class.php) and the dropbox link (gradebook/lib/be/dropboxlink.class.php).
 */
final class GradebookScoreDisplayAttemptTest extends KernelTestCase
{
    use ChamiloTestTrait;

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
        $this->context(1, 0);
    }

    protected function tearDown(): void
    {
        foreach (['_user', 'sid', '_real_cid', '_cid', '_course'] as $key) {
            ChamiloSession::erase($key);
        }
        self::getContainer()->get('security.token_storage')->setToken(null);
        parent::tearDown();
    }

    private function context(int $courseId, int $sessionId): void
    {
        $code = 1 === $courseId ? 'AIACT' : 'USINGCHAMILO';
        ChamiloSession::write('_user', ['id' => 1, 'user_id' => 1]);
        ChamiloSession::write('_real_cid', $courseId);
        ChamiloSession::write('_cid', $code);
        ChamiloSession::write('_course', api_get_course_info($code));
        ChamiloSession::write('sid', $sessionId);
        ChamiloSession::write('gid', 0);
        ChamiloSession::erase('studentview');
        Container::getEntityManager()->clear();
        $user = $this->getUser('admin');
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    private function category(int $courseId = 1, ?int $sessionId = null): int
    {
        $this->conn->insert('gradebook_category', [
            'title' => 'sd_cat_'.(++$this->seq),
            'description' => '',
            'user_id' => 1,
            'c_id' => $courseId,
            'parent_id' => null,
            'session_id' => $sessionId,
            'weight' => 100,
            'visible' => 1,
            'locked' => 0,
            'generate_certificates' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function display(int $categoryId, float $score, string $label, float $colorPercent = 0): void
    {
        $this->conn->insert('gradebook_score_display', [
            'score' => $score,
            'display' => $label,
            'category_id' => $categoryId,
            'score_color_percent' => $colorPercent,
        ]);
    }

    private function call(string $method, array $args = []): mixed
    {
        $reflection = new ReflectionMethod(ScoreDisplay::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(new ScoreDisplay(), $args);
    }

    private function sessionId(): int
    {
        return (int) $this->createSession('sd_session_'.(++$this->seq))->getId();
    }

    public function testCurrentCategoryIsTheCategoryOfTheCourseWithoutSessionForABaseContext(): void
    {
        $sessionId = $this->sessionId();
        $this->category(1, $sessionId);
        $this->category(2);
        $this->category(1);
        $this->category(1);

        $this->context(1, 0);

        // The platform may hold other categories of that course already: only check the one created here is found.
        $found = (int) $this->call('get_current_gradebook_category_id');
        self::assertGreaterThan(0, $found);
        self::assertSame(
            (int) $this->conn->fetchOne('SELECT MIN(id) FROM gradebook_category WHERE c_id = 1 AND session_id IS NULL'),
            $found
        );
    }

    public function testCurrentCategoryInASessionIsTheOneOfThatSession(): void
    {
        $sessionId = $this->sessionId();
        $otherSession = $this->sessionId();
        $this->category(1);
        $this->category(1, $otherSession);
        $inSession = $this->category(1, $sessionId);

        $this->context(1, $sessionId);

        self::assertSame($inSession, (int) $this->call('get_current_gradebook_category_id'));
    }

    public function testCurrentCategoryIsZeroWhenTheCourseHasNone(): void
    {
        $sessionId = $this->sessionId();
        $this->context(1, $sessionId);

        self::assertSame(0, (int) $this->call('get_current_gradebook_category_id'));
    }

    public function testCustomDisplaysOfACategoryAreOrderedByScoreAndKeepTheRowShape(): void
    {
        $cat = $this->category();
        $other = $this->category();
        $this->display($cat, 80, 'Good', 40);
        $this->display($cat, 50, 'Failed', 40);
        $this->display($other, 10, 'foreign', 0);

        $rows = $this->call('get_custom_displays', [$cat]);

        self::assertSame(['Failed', 'Good'], array_column($rows, 'display'));
        self::assertSame([50.0, 80.0], array_map('floatval', array_column($rows, 'score')));
        self::assertEqualsCanonicalizing(['id', 'score', 'display', 'category_id', 'score_color_percent'], array_keys($rows[0]));
        self::assertSame($cat, (int) $rows[0]['category_id']);
        self::assertSame([], $this->call('get_custom_displays', [$this->category()]));
    }

    public function testScoreColorPercentIsTheOneOfTheCategoryOrNull(): void
    {
        $cat = $this->category();
        $this->display($cat, 50, 'Failed', 65);

        self::assertSame(65, $this->call('get_score_color_percent', [$cat]));
        self::assertNull($this->call('get_score_color_percent', [$this->category()]));
        self::assertNull($this->call('get_score_color_percent', [0]));
    }

    public function testUpdatingTheDisplaysReplacesOnlyThoseOfTheGivenCategory(): void
    {
        $cat = $this->category();
        $other = $this->category();
        $this->display($cat, 50, 'old', 10);
        $this->display($cat, 60, 'old2', 10);
        $this->display($other, 70, 'keep', 10);

        (new ScoreDisplay())->updateCustomScoreDisplaySettings(
            [['score' => 90, 'display' => 'new']],
            33,
            $cat
        );

        $rows = $this->conn->fetchAllAssociative('SELECT display, score_color_percent FROM gradebook_score_display WHERE category_id = ?', [$cat]);
        self::assertSame([['display' => 'new', 'score_color_percent' => 33.0]], array_map(static fn ($r) => ['display' => $r['display'], 'score_color_percent' => (float) $r['score_color_percent']], $rows));
        self::assertSame(['keep'], $this->conn->fetchFirstColumn('SELECT display FROM gradebook_score_display WHERE category_id = ?', [$other]));
    }

    public function testUpdatingTheDisplaysWithoutCategoryUsesTheCurrentOne(): void
    {
        $sessionId = $this->sessionId();
        $inSession = $this->category(1, $sessionId);
        $this->display($inSession, 50, 'old', 10);
        $this->context(1, $sessionId);

        (new ScoreDisplay())->updateCustomScoreDisplaySettings([['score' => 90, 'display' => 'new']]);

        self::assertSame(['new'], $this->conn->fetchFirstColumn('SELECT display FROM gradebook_score_display WHERE category_id = ?', [$inSession]));
    }

    public function testResultAttemptTableListsTheAttemptsOfTheResultNewestFirst(): void
    {
        $cat = $this->category();
        $this->conn->insert('gradebook_evaluation', [
            'c_id' => 1, 'category_id' => $cat, 'title' => 'sd_eval', 'description' => '', 'created_at' => '2020-01-01 00:00:00',
            'weight' => 10, 'max' => 20, 'visible' => 1, 'type' => 'evaluation', 'locked' => 0,
        ]);
        $eval = (int) $this->conn->lastInsertId();
        $resultIds = [];
        foreach ([1, 2] as $ignored) {
            $this->conn->insert('gradebook_result', ['evaluation_id' => $eval, 'user_id' => 1, 'score' => 5, 'created_at' => '2020-01-01 00:00:00']);
            $resultIds[] = (int) $this->conn->lastInsertId();
        }
        foreach ([[$resultIds[0], 11, 'older', '2020-01-01 10:00:00'], [$resultIds[0], 12, 'newer', '2020-03-01 10:00:00'], [$resultIds[0], 13, 'tie', '2020-03-01 10:00:00'], [$resultIds[1], 99, 'foreign', '2020-04-01 10:00:00']] as [$rid, $score, $comment, $date]) {
            $this->conn->insert('gradebook_result_attempt', ['result_id' => $rid, 'score' => $score, 'comment' => $comment, 'created_at' => $date, 'updated_at' => $date]);
        }
        $attemptIds = $this->conn->fetchFirstColumn('SELECT id FROM gradebook_result_attempt WHERE result_id = ? ORDER BY id', [$resultIds[0]]);

        $result = new Result();
        $result->set_id($resultIds[0]);
        $html = ResultTable::getResultAttemptTable($result, 'https://example.test/view?x=1');

        self::assertLessThan(strpos($html, 'older'), strpos($html, 'newer'));
        // Same creation date: the later attempt comes first.
        self::assertLessThan(strpos($html, 'newer'), strpos($html, 'tie'));
        self::assertStringNotContainsString('foreign', $html);
        self::assertStringContainsString('result_attempt_id='.$attemptIds[0], $html);
        self::assertStringContainsString('result_attempt_id='.$attemptIds[1], $html);
        self::assertStringContainsString('result_attempt_id='.$attemptIds[2], $html);
        self::assertStringContainsString('<td>12</td>', $html);

        $withoutUrl = ResultTable::getResultAttemptTable($result);
        self::assertStringNotContainsString('result_attempt_id', $withoutUrl);

        $none = new Result();
        $none->set_id($resultIds[1] + 1000000);
        self::assertStringNotContainsString('<td>', ResultTable::getResultAttemptTable($none));
        self::assertSame('', ResultTable::getResultAttemptTable(null));
    }

    public function testDropboxLinkHasNoViewUrl(): void
    {
        $evaluation = new Evaluation();
        $evaluation->set_name('sd dropbox eval');
        $link = new DropboxLink();
        $property = new ReflectionProperty(DropboxLink::class, 'evaluation');
        $property->setAccessible(true);
        $property->setValue($link, $evaluation);

        self::assertNull($link->get_view_url(1));
    }
}
