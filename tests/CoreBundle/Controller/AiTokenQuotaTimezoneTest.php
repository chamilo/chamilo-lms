<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Controller\AiController;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The AI requests are saved in UTC, but the day of the daily limit starts at midnight in the time zone of PHP.
 */
final class AiTokenQuotaTimezoneTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private string $previousTimezone;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->previousTimezone = date_default_timezone_get();
        self::getContainer()->get(SettingsManager::class)->updateSetting(
            'ai_helpers.ai_providers',
            '{"quota_test":{"daily_token_limit":100,"token_cost":10}}'
        );
        $this->user = $this->createUser('ai_quota');
        self::getContainer()->get('security.token_storage')
            ->setToken(new UsernamePasswordToken($this->user, 'main', $this->user->getRoles()))
        ;
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
        parent::tearDown();
    }

    public function testARequestOfTodayCountsForTheDailyLimit(): void
    {
        // The first half hour of the day in Tokyo is still the previous day in UTC.
        date_default_timezone_set('Asia/Tokyo');
        $this->saveRequest(new DateTimeImmutable('today 00:30'));

        self::assertNotNull($this->callController('getAiTokenQuotaExceededMessage', 'quota_test', 'text'));
    }

    public function testARequestOfYesterdayDoesNotCountForTheDailyLimit(): void
    {
        // The last half hour of the day in Lima is already the next day in UTC.
        date_default_timezone_set('America/Lima');
        $this->saveRequest(new DateTimeImmutable('yesterday 23:30'));

        self::assertNull($this->callController('getAiTokenQuotaExceededMessage', 'quota_test', 'text'));
    }

    public function testAnEstimatedUseIsSavedInUtc(): void
    {
        date_default_timezone_set('Asia/Tokyo');
        $this->callController('logEstimatedAiTokenUsage', 'quota_test', 'video_generator', 'A prompt', 'video');

        $saved = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT requested_at FROM ai_requests WHERE user_id = ?',
            [$this->user->getId()]
        );
        self::assertIsString($saved);
        self::assertEqualsWithDelta(time(), (new DateTimeImmutable($saved, new DateTimeZone('UTC')))->getTimestamp(), 60);
    }

    private function saveRequest(DateTimeImmutable $date): void
    {
        $this->getEntityManager()->getConnection()->insert('ai_requests', [
            'user_id' => $this->user->getId(),
            'tool_name' => 'glossary',
            'requested_at' => $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'request_text' => 'A prompt',
            'total_tokens' => 100,
            'ai_provider' => 'quota_test',
        ]);
    }

    private function callController(string $method, string ...$arguments): mixed
    {
        return (new ReflectionMethod(AiController::class, $method))
            ->invoke(self::getContainer()->get(AiController::class), ...$arguments)
        ;
    }
}
