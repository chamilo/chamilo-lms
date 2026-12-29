<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\PluginHelper;
use Chamilo\CoreBundle\State\CourseSettings\CourseSettingsPluginStore;
use Chamilo\PluginBundle\CourseSettings\BuyCoursesCourseSettings;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Legacy\BuyCoursesCharacterizationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * A course counts as paid while an active subscription's sale runs: it started (or has no start) and does not end
 * before now (UTC). The sale and subscription rows are raw fixtures of course id 990001.
 */
final class BuyCoursesActivePaidCourseWindowTest extends BuyCoursesCharacterizationTestCase
{
    use ChamiloTestTrait;

    private const COURSE_ID = 990001;

    private BuyCoursesCourseSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        // The real PluginHelper: the BuyCourses plugin is installed and active on access URL 1 for these tests.
        $this->conn()->executeStatement("INSERT INTO plugin (title, installed, installed_version, source) VALUES ('BuyCourses', 1, '1.0', 'third_party')");
        $this->conn()->executeStatement('INSERT INTO access_url_rel_plugin (plugin_id, url_id, active) VALUES (?, 1, 1)', [(int) $this->conn()->lastInsertId()]);
        $this->settings = new BuyCoursesCourseSettings(self::getContainer()->get(PluginHelper::class), self::getContainer()->get(CourseSettingsPluginStore::class), $this->conn());
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function utc(string $modifier): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify($modifier)->format('Y-m-d H:i:s');
    }

    private function paid(): bool
    {
        $course = $this->createStub(Course::class);
        $course->method('getId')->willReturn(self::COURSE_ID);

        return $this->settings->hasActivePaidCourse($course);
    }

    private function sale(?string $start, string $end, int $status = 1, string $subscriptionStatus = 'active', ?string $subscriptionDeleted = null): void
    {
        $this->conn()->executeStatement('DELETE FROM plugin_buycourses_subscription_course WHERE course_id = ?', [self::COURSE_ID]);
        $this->conn()->executeStatement(
            'INSERT INTO plugin_buycourses_service_sale (service_id, reference, currency_id, price, node_type, node_id, buyer_id, buy_date, date_start, date_end, status, payment_type)
             VALUES (1, ?, 1, 1, 1, 1, 1, ?, ?, ?, ?, 1)',
            ['bc-window', '2020-01-01 00:00:00', $start, $end, $status]
        );
        $sale = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            'INSERT INTO plugin_buycourses_subscription_course (service_sale_id, service_id, course_id, user_id, status, created_at, deleted_at) VALUES (?, 1, ?, 1, ?, ?, ?)',
            [$sale, self::COURSE_ID, $subscriptionStatus, '2020-01-01 00:00:00', $subscriptionDeleted]
        );
    }

    public function testARunningSaleMakesTheCoursePaid(): void
    {
        $this->sale($this->utc('-1 hour'), $this->utc('+1 hour'));
        self::assertTrue($this->paid());
    }

    public function testASaleWithoutStartDateIsRunning(): void
    {
        $this->sale(null, $this->utc('+1 hour'));
        self::assertTrue($this->paid());
    }

    public function testASaleThatHasNotStartedYetDoesNot(): void
    {
        $this->sale($this->utc('+1 hour'), $this->utc('+2 days'));
        self::assertFalse($this->paid());
    }

    public function testASaleThatEndedDoesNot(): void
    {
        $this->sale($this->utc('-2 days'), $this->utc('-1 hour'));
        self::assertFalse($this->paid());
    }

    public function testInactiveSaleOrSubscriptionDoNot(): void
    {
        $this->sale($this->utc('-1 hour'), $this->utc('+1 hour'), 0);
        self::assertFalse($this->paid());
        $this->sale($this->utc('-1 hour'), $this->utc('+1 hour'), 1, 'deleted');
        self::assertFalse($this->paid());
        $this->sale($this->utc('-1 hour'), $this->utc('+1 hour'), 1, 'active', '2020-02-02 00:00:00');
        self::assertFalse($this->paid());
    }
}
