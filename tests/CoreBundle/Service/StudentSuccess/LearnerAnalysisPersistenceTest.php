<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\StudentSuccess;

use Chamilo\CoreBundle\Controller\StudentSuccessLearnerUsageController;
use Chamilo\CoreBundle\Repository\StudentSuccessLearnerAnalysisRepository as History;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerSelfServiceSettings;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

use const PHP_URL_HOST;

final class LearnerAnalysisPersistenceTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use RawReportingFixturesTrait;

    public function testAcceptingTheNoticeAgainReplacesTheVersionAndDateOfTheSameContext(): void
    {
        self::bootKernel();
        $course = (int) $this->conn()->fetchOne('SELECT MIN(c_id) FROM access_url_rel_course WHERE access_url_id = 1');
        $user = $this->rawUser('noticeagain');
        $other = $this->rawUser('noticeother');
        $context = ['user' => $user, 'course' => $course, 'session' => 0, 'url' => 1];
        $history = new History($this->conn());
        $first = new DateTimeImmutable('2026-12-04 12:00:00', new DateTimeZone('UTC'));
        $later = new DateTimeImmutable('2026-12-05 08:30:00', new DateTimeZone('UTC'));

        $history->acceptNotice($context, 'v1', $first);
        $history->acceptNotice(['user' => $other] + $context, 'v1', $first);
        $history->acceptNotice($context, 'v2', $later);

        self::assertFalse($history->noticeAccepted($context, 'v1'), 'The old version no longer counts.');
        self::assertTrue($history->noticeAccepted($context, 'v2'));
        self::assertSame(['v2', '2026-12-05 08:30:00'], array_values($this->conn()->fetchNumeric('SELECT notice_version, accepted_at FROM student_success_learner_notice WHERE user_id = ? AND course_id = ?', [$user, $course])));
        self::assertSame(1, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM student_success_learner_notice WHERE user_id = ?', [$user]));
        self::assertTrue($history->noticeAccepted(['user' => $other] + $context, 'v1'), 'Another learner keeps their own acceptance.');
    }

    /**
     * The admin usage report counts the requests per status with portable conditional sums: a "SUM(a.status = ...)"
     * over a boolean expression does not exist on PostgreSQL.
     */
    public function testUsageReportCountsRequestsPerStatus(): void
    {
        self::bootKernel();
        $course = (int) $this->conn()->fetchOne('SELECT MIN(c_id) FROM access_url_rel_course WHERE access_url_id = 1');
        $user = $this->rawUser('usagecount');
        $day = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->format('Y-m-d');
        $created = $day.' 10:00:00';
        $history = new History($this->conn());
        $settings = ['max' => 10, 'period' => 'week', 'cooldown' => 0, 'budget' => 0, 'share' => false, 'retention' => 365, 'zone' => new DateTimeZone('UTC')];
        $context = ['user' => $user, 'course' => $course, 'session' => 0, 'url' => 1];
        $history->acceptNotice($context, LearnerSelfServiceSettings::noticeVersion($settings), new DateTimeImmutable($created, new DateTimeZone('UTC')));
        $ids = [];
        foreach (['completed', 'completed', 'failed'] as $status) {
            $ids[] = $history->reserve($context, $settings, ['audience' => 'standard', 'language' => 'en'], new DateTimeImmutable($created, new DateTimeZone('UTC')))['id'];
            $history->finish(end($ids), ['status' => $status, 'total_tokens' => 10, 'usage_estimated' => 'failed' === $status ? 0 : 1]);
            $this->conn()->update('student_success_learner_analysis', ['created_at' => $created], ['id' => end($ids)]);
        }

        $controller = self::getContainer()->get(StudentSuccessLearnerUsageController::class);
        $response = $controller->usage(Request::create('/ai/admin/student-success/learner-usage', 'GET', ['courseId' => $course, 'from' => $day, 'to' => $day], [], [], ['HTTP_HOST' => parse_url((string) $this->conn()->fetchOne('SELECT url FROM access_url WHERE id = 1'), PHP_URL_HOST) ?: 'localhost']));

        self::assertSame(200, $response->getStatusCode());
        $items = json_decode((string) $response->getContent(), true)['items'];
        self::assertCount(1, $items);
        self::assertSame([3, 2, 1, 0, 0], [(int) $items[0]['requests'], (int) $items[0]['completed'], (int) $items[0]['failed'], (int) $items[0]['rejected'], (int) $items[0]['pending']]);
        self::assertSame(30, (int) $items[0]['tokens']);
        self::assertSame(2, (int) $items[0]['estimated']);
        self::assertSame(1, (int) $items[0]['learners']);
    }

    public function testConsentReservationOwnershipAndDeletion(): void
    {
        self::bootKernel();
        $course = (int) $this->conn()->fetchOne('SELECT MIN(c_id) FROM access_url_rel_course WHERE access_url_id = 1');
        self::assertGreaterThan(0, $course, 'An installer demo course is required.');
        $user = $this->rawUser('learnercoach');
        $other = $this->rawUser('learnercoachother');
        $context = ['user' => $user, 'course' => $course, 'session' => 0, 'url' => 1];
        $otherContext = ['user' => $other] + $context;
        $history = new History($this->conn());
        $now = new DateTimeImmutable('2026-12-04 12:00:00', new DateTimeZone('UTC'));
        $settings = ['max' => 1, 'period' => 'week', 'cooldown' => 0, 'budget' => 0, 'share' => false, 'retention' => 365, 'zone' => new DateTimeZone('UTC')];
        $prompt = ['audience' => 'standard', 'language' => 'en'];
        $version = LearnerSelfServiceSettings::noticeVersion($settings);
        self::assertFalse($history->noticeAccepted($context, $version));
        self::assertSame('notice_required', $history->reserve($context, $settings, $prompt, $now)['quota']['blockedReason']);
        $history->acceptNotice($context, $version, $now);
        self::assertTrue($history->noticeAccepted($context, $version));
        self::assertFalse($history->noticeAccepted($otherContext, $version));
        $reservation = $history->reserve($context, $settings, $prompt, $now);
        self::assertNull($reservation['quota']['blockedReason']);
        self::assertSame('request_in_progress', $history->reserve($context, $settings, $prompt, $now)['quota']['blockedReason']);
        $id = $reservation['id'];
        $history->finish($id, ['status' => 'completed', 'result' => '{"summary":"Keep practising."}', 'completed_at' => History::date($now), 'total_tokens' => 100, 'usage_estimated' => 0]);
        self::assertSame($id, $history->get($context, $id)['id']);
        self::assertNull($history->get($otherContext, $id));
        self::assertSame([], $history->history($otherContext, 1)['items']);
        self::assertSame([], $history->history($context, 1, true)['items']);
        self::assertSame(0, $history->delete($otherContext, $id, $now));
        self::assertSame(1, $history->delete($context, $id, $now));
        self::assertNull($history->get($context, $id));
        self::assertSame([], $history->history($context, 1)['items']);
        self::assertSame('quota_exceeded', $history->reserve($context, $settings, $prompt, $now)['quota']['blockedReason']);
        self::assertNull($this->conn()->fetchOne('SELECT result FROM '.History::TABLE.' WHERE id = ?', [$id]));
        self::assertSame(1, $history->quota($context, $settings, $now)['used']);
        $shared = ['share' => true] + $settings;
        self::assertFalse($history->noticeAccepted($context, LearnerSelfServiceSettings::noticeVersion($shared)));
    }
}
