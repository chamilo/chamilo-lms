<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Conference;

use Chamilo\CoreBundle\Service\Conference\BbbAnalyticsReport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

final class BbbAnalyticsReportTest extends TestCase
{
    private static function payload(): array
    {
        return [
            'version' => '1.0', 'meeting_id' => 'remote-123', 'internal_meeting_id' => 'internal-456',
            'data' => [
                'start' => '2026-12-04T12:00:00+01:00', 'finish' => '2026-12-04T13:00:00+01:00', 'duration' => 3600,
                'metadata' => ['analytics_callback_url' => 'private', 'is_breakout' => 'false'],
                'files' => ['private.pdf'], 'polls' => [['answer' => 'private']],
                'attendees' => [
                    ['name' => 'QA Learner', 'ext_user_id' => 'private', 'moderator' => false, 'duration' => 1800.0,
                        'engagement' => ['chats' => 0, 'talk_time' => 60, 'secret' => 'private'], 'sessions' => ['private']],
                ],
            ],
        ];
    }

    public function testNormalizesOnlyAllowlistedDataAndPreservesUnknownMetrics(): void
    {
        $report = BbbAnalyticsReport::parse(json_encode(self::payload(), JSON_THROW_ON_ERROR), 'remote-123', 'internal-456');
        self::assertSame('2026-12-04 11:00:00', $report['start']);
        self::assertSame(3600, $report['duration']);
        self::assertSame(1800, $report['attendees'][0]['duration']);
        self::assertSame(0, $report['attendees'][0]['engagement']['chats']);
        self::assertSame(60, $report['attendees'][0]['engagement']['talk_time']);
        self::assertNull($report['attendees'][0]['engagement']['poll_votes']);
        self::assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testEmptyMeetingIsNotAnImportFailure(): void
    {
        $payload = self::payload();
        $payload['data']['attendees'] = [];
        self::assertSame([], BbbAnalyticsReport::parse(json_encode($payload, JSON_THROW_ON_ERROR), 'remote-123', 'internal-456')['attendees']);
    }

    #[DataProvider('invalidReports')]
    public function testRejectsInvalidReport(string $variant): void
    {
        $payload = self::payload();
        $remote = 'remote-123';
        $internal = 'internal-456';

        switch ($variant) {
            case 'wrong remote': $remote = 'remote-other';

                break;

            case 'wrong internal': $internal = 'internal-other';

                break;

            case 'missing local internal': $internal = '';

                break;

            case 'wrong version': $payload['version'] = '2.0';

                break;

            case 'breakout': $payload['data']['metadata']['is_breakout'] = 'true';

                break;

            case 'invalid date': $payload['data']['start'] = '2026-02-30T10:00:00Z';

                break;

            case 'reversed dates': $payload['data']['finish'] = '2026-12-03T10:00:00Z';

                break;

            case 'negative metric': $payload['data']['attendees'][0]['engagement']['chats'] = -1;

                break;

            case 'wrong moderator': $payload['data']['attendees'][0]['moderator'] = 'false';

                break;

            case 'missing duration': unset($payload['data']['attendees'][0]['duration']);

                break;

            case 'too many attendees': $payload['data']['attendees'] = array_fill(0, BbbAnalyticsReport::MAX_ATTENDEES + 1, []);

                break;

            case 'malformed': $payload = null;

                break;
        }
        $json = 'malformed' === $variant ? '{bad json' : json_encode($payload, JSON_THROW_ON_ERROR);
        $this->expectException(InvalidArgumentException::class);
        BbbAnalyticsReport::parse($json, $remote, $internal);
    }

    public static function invalidReports(): iterable
    {
        foreach (['wrong remote', 'wrong internal', 'missing local internal', 'wrong version', 'breakout', 'invalid date', 'reversed dates', 'negative metric', 'wrong moderator', 'missing duration', 'too many attendees', 'malformed'] as $variant) {
            yield $variant => [$variant];
        }
    }
}
