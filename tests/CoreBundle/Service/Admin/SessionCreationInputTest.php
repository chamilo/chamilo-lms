<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\SessionCreationInput;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionCreationInputTest extends TestCase
{
    public function testDatesAndCoaches(): void
    {
        $input = SessionCreationInput::parse([
            'access_start_date' => '2027-01-01T08:30',
            'access_end_date' => '2027-02-01T18:30',
            'coach_ids' => ['8', '8', '9'],
            'send_subscription_notification' => '1',
        ], false, false);
        self::assertSame('2027-01-01 08:30', $input['access_start_date']);
        self::assertSame('2027-02-01 18:30', $input['access_end_date']);
        self::assertNull($input['duration']);
        self::assertSame([8, 9], $input['coach_ids']);
        self::assertTrue($input['send_subscription_notification']);
    }

    public function testDurationAndDisabledSettings(): void
    {
        $input = SessionCreationInput::parse([
            'access_mode' => 'duration', 'duration' => '30',
            'access_start_date' => '2027-01-01T09:00',
            'days_to_reinscription' => '4', 'days_to_new_repetition' => '7',
            'validity_in_days' => '60', 'last_repetition' => '1',
        ], false, false);
        self::assertSame(30, $input['duration']);
        foreach (SessionCreationInput::DATE_PAIRS as $pair) {
            foreach ($pair as $key) {
                self::assertNull($input[$key]);
            }
        }
        self::assertNull($input['days_to_reinscription']);
        self::assertNull($input['days_to_new_repetition']);
        self::assertNull($input['validity_in_days']);
        self::assertFalse($input['last_repetition']);
    }

    public function testEnabledSettings(): void
    {
        $input = SessionCreationInput::parse(['days_to_reinscription' => '4', 'days_to_new_repetition' => '7', 'validity_in_days' => '60', 'last_repetition' => '1'], true, true);
        self::assertSame(4, $input['days_to_reinscription']);
        self::assertSame(7, $input['days_to_new_repetition']);
        self::assertSame(60, $input['validity_in_days']);
        self::assertTrue($input['last_repetition']);
    }

    public function testEditRetainsUnchangedHistoricalDates(): void
    {
        $dates = ['access_start_date' => '2027-01-01T08:30', 'access_end_date' => '2027-01-01T08:30'];
        $input = SessionCreationInput::parse($dates, false, false, $dates);
        self::assertSame('2027-01-01 08:30', $input['access_start_date']);
        self::assertSame('2027-01-01 08:30', $input['access_end_date']);
        $this->expectException(InvalidArgumentException::class);
        SessionCreationInput::parse(array_replace($dates, ['access_end_date' => '2026-12-01T08:30']), false, false, $dates);
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInput(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        SessionCreationInput::parse($data, true, true);
    }

    public static function invalidInputs(): iterable
    {
        yield 'invalid date' => [['access_start_date' => '2027-02-30T10:00']];

        yield 'reverse dates' => [['access_start_date' => '2027-02-01T10:00', 'access_end_date' => '2027-01-01T10:00']];

        yield 'equal coach dates' => [['coach_access_start_date' => '2027-01-01T10:00', 'coach_access_end_date' => '2027-01-01T10:00']];

        yield 'mode' => [['access_mode' => 'unknown']];

        yield 'duration' => [['access_mode' => 'duration', 'duration' => '0']];

        yield 'coach' => [['coach_ids' => ['0']]];

        yield 'category' => [['session_category' => '-1']];

        yield 'visibility' => [['session_visibility' => '4']];

        yield 'status' => [['status' => '9']];

        yield 'flag' => [['notify_boss' => 'yes']];

        yield 'validity' => [['validity_in_days' => '366']];
    }
}
