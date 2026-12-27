<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\FormatHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use IntlDateFormatter;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The helpers used in src give what the api_*() functions they replaced give in the legacy pages.
 */
final class LanguageNameDateMatchLegacyTest extends WebTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::createClient();
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
    }

    public function testNames(): void
    {
        $helper = self::getContainer()->get(NameConventionHelper::class);

        foreach (['en_US', 'es', 'fr_FR', 'hu', 'zh_CN', 'ja', 'xx'] as $locale) {
            $this->useLocale($locale);
            $this->assertSame($locale, LanguageHelper::getRequestLocale());
            $this->assertSame(api_is_western_name_order(), $helper->isFirstNameFirst(), $locale);
            $this->assertSame((bool) api_sort_by_first_name(), $helper->isSortedByFirstName(), $locale);
            foreach ([['Ana', 'Paz'], ['', 'Paz'], ['Ana', ''], [' José  Luis', 'Núñez, Jr.']] as [$first, $last]) {
                $this->assertSame(api_get_person_name($first, $last), NameConventionHelper::formatName($first, $last), $locale);
            }
        }
    }

    public function testDates(): void
    {
        foreach (['en_US', 'es', 'fr_FR', 'ar'] as $locale) {
            $this->useLocale($locale);
            foreach (['2026-01-05 00:30:00', '2026-07-31 23:59:59', '2024-02-29 12:00:00'] as $date) {
                $this->assertSame(
                    api_convert_and_format_date($date),
                    DateTimeHelper::formatLocal($date, IntlDateFormatter::FULL, IntlDateFormatter::SHORT)
                );
                $this->assertSame(
                    api_convert_and_format_date($date, DATE_FORMAT_SHORT),
                    DateTimeHelper::formatLocal($date, IntlDateFormatter::LONG, IntlDateFormatter::NONE)
                );
                $this->assertSame(
                    api_format_date(substr($date, 0, 10), DATE_FORMAT_LONG, 'de'),
                    DateTimeHelper::format(substr($date, 0, 10), IntlDateFormatter::FULL, IntlDateFormatter::NONE, 'de')
                );
            }
        }
        $this->assertSame('', DateTimeHelper::formatLocal(null, IntlDateFormatter::FULL, IntlDateFormatter::SHORT));

        foreach ([0, 59, 3600, 86399, 360000] as $seconds) {
            $this->assertSame(api_time_to_hms($seconds), FormatHelper::formatDuration($seconds));
        }
    }

    public function testLanguages(): void
    {
        $languages = self::getContainer()->get(LanguageRepository::class);

        $this->assertSame(api_get_languages(), $languages->getAllAvailableToArray());
        $this->assertSame(api_get_languages_with_platform_default(), $languages->getAllAvailableToArray(true, true));
        $this->assertSame(api_get_platform_default_isocode(), $languages->getPlatformDefaultIso());
        foreach (['en_US', 'fr_FR', 'spanish', 'french', 'unknown', ''] as $value) {
            $this->assertSame(api_get_language_id($value), $languages->findByIsoCodeOrEnglishName($value)?->getId(), $value);
        }
    }

    private function useLocale(string $locale): void
    {
        $request = Request::create('/');
        $request->setLocale($locale);
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        // Another test may have left its own request here, which wins over the stack.
        Container::$request = null;
    }
}
