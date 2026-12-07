<?php

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use ChamiloSession;
use VirtualDatabase;

/**
 * Pins the language lookup of VirtualDatabase::w_api_get_course_locale() (CStudio plugin). The course language is
 * always the isocode of an existing language row, so the lookup returns it; the platform default is the fallback when
 * there is no course.
 */
final class CStudioVirtualDatabaseTier3CharacterizationTest extends PluginCharacterizationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/0_dal/dal.vdatabase.php';
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_real_cid');
        ChamiloSession::erase('_cid');
        ChamiloSession::erase('_course');
        parent::tearDown();
    }

    private function enterCourseWithLanguage(string $isocode): void
    {
        $languageId = (int) $this->conn->fetchOne('SELECT id FROM language WHERE isocode = ?', [$isocode]);
        $this->assertGreaterThan(0, $languageId);
        $this->conn->executeStatement('UPDATE course SET language_id = ? WHERE id = 1', [$languageId]);
        $code = (string) $this->conn->fetchOne('SELECT code FROM course WHERE id = 1');
        ChamiloSession::write('_real_cid', 1);
        ChamiloSession::write('_cid', $code);
        ChamiloSession::write('_course', api_get_course_info($code));
        self::getContainer()->get('doctrine')->getManager()->clear();
    }

    public function testCourseLanguageIsResolvedThroughTheLanguageTable(): void
    {
        $this->enterCourseWithLanguage('bn_BD');

        $this->assertSame('bn_BD', (new VirtualDatabase())->w_api_get_course_locale());
    }

    public function testAnAliasLanguageResolvesToItsIsocode(): void
    {
        $this->enterCourseWithLanguage('fr_FR');

        $this->assertSame('fr_FR', (new VirtualDatabase())->w_api_get_course_locale());
    }

    private function language(int $id, string $englishName, string $isocode): void
    {
        $this->conn->executeStatement(
            'INSERT INTO language (id, original_name, english_name, isocode, available) VALUES (?, ?, ?, ?, 0)',
            [$id, 'zz_'.$englishName, $englishName, $isocode]
        );
    }

    public function testAHyphenatedIsocodeResolvesToItself(): void
    {
        $this->language(900013, 'zz_third', 'ZZ-Cc');
        $this->enterCourseWithLanguage('ZZ-Cc');

        $this->assertSame('ZZ-Cc', (new VirtualDatabase())->w_api_get_course_locale());
    }

    public function testTheFirstLanguageRowMatchingByEnglishNameWinsOverTheCourseOwnRow(): void
    {
        $this->language(900011, 'zz_cc', 'zz_Aa');
        $this->language(900013, 'zz_third', 'ZZ-Cc');
        $this->enterCourseWithLanguage('ZZ-Cc');

        $this->assertSame('zz_Aa', (new VirtualDatabase())->w_api_get_course_locale(), 'english name, lower-cased and with the hyphen turned into an underscore');
    }

    public function testTheFirstLanguageRowMatchingTheIsocodeWithAnUnderscoreWins(): void
    {
        $this->language(900010, 'zz_first', 'zz_cc');
        $this->language(900013, 'zz_third', 'ZZ-Cc');
        $this->enterCourseWithLanguage('ZZ-Cc');

        $this->assertSame('zz_cc', (new VirtualDatabase())->w_api_get_course_locale(), 'the isocode compared case-insensitively with its hyphen as an underscore');
    }

    public function testTheEnglishNameIsComparedCaseInsensitivelyAsIs(): void
    {
        $this->language(900012, 'zz-cc', 'zz_Bb');
        $this->language(900013, 'zz_third', 'ZZ-Cc');
        $this->enterCourseWithLanguage('ZZ-Cc');

        $this->assertSame('zz_Bb', (new VirtualDatabase())->w_api_get_course_locale(), 'the database collation ignores the case');
    }

    public function testALaterRowDoesNotWinOverTheCourseOwnRow(): void
    {
        $this->language(900013, 'zz_third', 'ZZ-Cc');
        $this->language(900014, 'zz_cc', 'zz_Dd');
        $this->enterCourseWithLanguage('ZZ-Cc');

        $this->assertSame('ZZ-Cc', (new VirtualDatabase())->w_api_get_course_locale());
    }

    public function testWithoutCourseThePlatformDefaultIsUsed(): void
    {
        $this->assertSame(api_get_platform_default_isocode() ?: 'en_US', (new VirtualDatabase())->w_api_get_course_locale());
    }
}
