<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The dates are the same as with the legacy functions, in the time zone of the platform or of the user.
 */
final class DateTimeHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private SettingsManager $settings;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        $request = Request::create('/');
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        Container::setRequest($request);
        Container::setSession($session);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());

        $this->settings = $container->get(SettingsManager::class);
        $this->settings->setUrl($this->getAccessUrl());
        $this->user = $this->createUser('date_time_user');
        $this->user->setTimezone('Asia/Tokyo');
        $this->getEntityManager()->flush();
        $container->get('security.token_storage')->setToken(
            new UsernamePasswordToken($this->user, 'main', $this->user->getRoles())
        );
    }

    #[DataProvider('provideTimezones')]
    public function testTheDatesAreThoseOfTheLegacyFunctions(string $platform, string $useUsersTimezone, string $expected): void
    {
        $this->settings->updateSetting('platform.timezone', $platform);
        $this->settings->updateSetting('profile.use_users_timezone', $useUsersTimezone);

        // The legacy function keeps the time zone in the session until the next login.
        ChamiloSession::erase('system_timezone');
        ChamiloSession::write('_user', ['id' => $this->user->getId(), 'user_id' => $this->user->getId()]);

        self::assertSame($expected, DateTimeHelper::resolveTimezone());
        self::assertSame(api_get_timezone(), DateTimeHelper::resolveTimezone());

        $utcDates = ['2026-01-15 03:30:00', '2026-07-15 23:30:00', '2026-03-29 01:00:00', 1700000000, '1700000000', new DateTime('2026-10-25 00:30:00'), 'wrong'];
        foreach ($utcDates as $date) {
            self::assertSame(api_get_local_time($date), DateTimeHelper::localTimeYmdHis($date));
        }

        $localDates = ['2026-01-15 03:30', '2026-07-15T23:30', '2026-03-29 02:30:00', '2026-01-15T03:30:00+02:00', '1700000000', '', '0000-00-00 00:00:00', null, 'wrong'];
        foreach ($localDates as $date) {
            $legacy = api_get_utc_datetime($date, true, true);
            $new = DateTimeHelper::localToUtc($date);
            self::assertSame($legacy?->format('c'), $new?->format('c'), 'Local date: '.$date);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTimezones(): iterable
    {
        yield 'platform' => ['America/Lima', 'false', 'America/Lima'];

        yield 'user' => ['America/Lima', 'true', 'Asia/Tokyo'];

        yield 'with daylight saving time' => ['Europe/Paris', 'false', 'Europe/Paris'];
    }

    public function testTheCurrentDateIsInUtc(): void
    {
        self::assertEqualsWithDelta(time(), strtotime(DateTimeHelper::nowUtc().' UTC'), 2);
    }
}
