<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\StudentSuccess;

use Chamilo\CoreBundle\Repository\StudentSuccessLearnerAnalysisRepository as History;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerSelfServiceSettings;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LearnerAnalysisPersistenceTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use RawReportingFixturesTrait;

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
