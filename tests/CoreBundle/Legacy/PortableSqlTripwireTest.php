<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

use const PREG_SPLIT_NO_EMPTY;

/**
 * The platform must run on databases other than MySQL/MariaDB, so MySQL-only SQL ("NOW()", "GROUP_CONCAT",
 * "INSERT IGNORE", "SHOW TABLES", "LIMIT a, b", ...) must not silently come back into public/ and src/. This scans
 * the tracked PHP files for those constructs with a line-based token list. The scan is deliberately crude (it also
 * matches JavaScript, PHP function names and prose), so every hit that is legitimate sits in ALLOWED with the reason,
 * keyed by file and token (never by line number, so unrelated edits do not break it). A new hit fails the test: either
 * make the SQL portable (the dialect class ReportSqlDialect, DQL, or Doctrine's platform) or add a reasoned entry. An
 * entry whose file no longer has the token fails too, so the list cannot rot.
 *
 * Not scanned: src/CoreBundle/Migrations (they run against the schema of their own time, on MySQL upgrades),
 * public/documentation, tests/scripts and public/plugin/MigrationMoodle (it queries the external Moodle database).
 */
final class PortableSqlTripwireTest extends TestCase
{
    private const SKIPPED_PATHS = ['/Migrations/', 'public/documentation', 'tests/scripts', 'public/plugin/MigrationMoodle/'];

    private const TOKENS = [
        'GROUP_CONCAT' => '/GROUP_CONCAT/i',
        'FROM_UNIXTIME/UNIX_TIMESTAMP' => '/FROM_UNIXTIME|UNIX_TIMESTAMP/i',
        'DATE_FORMAT/STR_TO_DATE' => '/DATE_FORMAT\(|STR_TO_DATE/i',
        'IFNULL' => '/\bIFNULL\(/i',
        'INSERT IGNORE/ON DUPLICATE/REPLACE INTO' => '/INSERT\s+IGNORE|ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO/i',
        'REGEXP/RLIKE' => '/\bREGEXP\b|\bRLIKE\b/i',
        'LIMIT a,b' => '/LIMIT\s+\d+\s*,\s*\d+/i',
        'SHOW TABLES/COLUMNS' => '/SHOW\s+(TABLES|COLUMNS|FULL|INDEX|CREATE)/i',
        'RAND()' => '/\bRAND\(\)/i',
        'FIND_IN_SET/CONCAT_WS' => '/FIND_IN_SET|CONCAT_WS/i',
        'DATE_ADD/DATE_SUB/DATEDIFF/TIMESTAMPDIFF' => '/DATE_ADD\(|DATE_SUB\(|DATEDIFF\(|TIMESTAMPDIFF\(/i',
        'ON UPDATE CURRENT_TIMESTAMP' => '/ON\s+UPDATE\s+CURRENT_TIMESTAMP/i',
        'information_schema' => '/information_schema/i',
        'CURDATE/NOW' => '/\bCURDATE\(|\bNOW\(\)/i',
        'MONTH()/YEAR() DQL' => '/\b(?:MONTH|YEAR)\s*\(/i',
        'backtick identifiers in SQL' => '/`\w+`/',
        'FOR UPDATE' => '/\bFOR UPDATE\b/',
        'GREATEST/LEAST' => '/\b(?:GREATEST|LEAST)\(/',
    ];

    private const JS_NOW = 'Not SQL: JavaScript Date.now() inside an inline script.';
    private const PHP_CLOCK_NOW = 'Not SQL: the PHP clock/helper method now() (a DateTimeImmutable), never sent to the database as a function.';
    private const PHP_RAND = 'Not SQL: the PHP function rand() used to build unique names or tokens.';
    private const PROSE = 'Not SQL: ordinary text (a label or a comment) that happens to contain the words.';

    /**
     * @var array<string, array<string, string>> file => token => why the hit is legitimate
     */
    private const ALLOWED = [
        'public/main/exercise/export/aiken/aiken_import.inc.php' => ['CURDATE/NOW' => self::JS_NOW],
        'public/main/lp/scorm_api.php' => ['CURDATE/NOW' => self::JS_NOW],
        'src/CoreBundle/Component/Editor/Tiny/TinyEditor.php' => ['CURDATE/NOW' => self::JS_NOW],
        'src/CoreBundle/Service/Toolbox/ToolboxScormPackageBuilder.php' => ['CURDATE/NOW' => self::JS_NOW],
        'public/main/session/session_list_custom.php' => ['MONTH()/YEAR() DQL' => 'Not SQL: JavaScript date.js Date.today().next().month().'],
        'public/main/work/work_list_all.php' => ['REGEXP/RLIKE' => 'Not SQL: JavaScript variable named regexp (a client-side regular expression).'],
        'src/CoreBundle/Twig/Extension/ChamiloExtension.php' => ['REGEXP/RLIKE' => 'Not SQL: JavaScript new RegExp() in an inline script.'],
        'src/CourseBundle/Component/CourseCopy/CommonCartridge/Import/Lib/validateurlsyntax.php' => ['REGEXP/RLIKE' => 'Not SQL: a PHP variable named $regexp holding a preg pattern.'],
        'public/main/exercise/answer.class.php' => ['RAND()' => 'readOrderedBy(\'rand()\') is a sentinel the method itself recognises and turns into a PHP shuffle; no RAND() reaches the database.'],
        'public/main/inc/lib/add_course.lib.inc.php' => ['RAND()' => self::PHP_RAND],
        'public/main/inc/lib/nusoap/class.soapclient.php' => ['RAND()' => self::PHP_RAND],
        'public/main/inc/lib/security.lib.php' => ['RAND()' => self::PHP_RAND],
        'src/CoreBundle/Helpers/CourseHelper.php' => ['RAND()' => self::PHP_RAND],
        'public/main/gradebook/lib/be/category.class.php' => ['backtick identifiers in SQL' => 'Not SQL: a backticked word in a PHP comment that trails code on the same line.'],
        'public/main/lp/learnpath.class.php' => ['SHOW TABLES/COLUMNS' => 'Not SQL: the label get_lang(\'Show full description\').'],
        'src/CoreBundle/DataFixtures/SettingsCurrentFixtures.php' => ['SHOW TABLES/COLUMNS' => 'Not SQL: the title of a setting ("Show full skill name on skill wheel").'],
        'public/plugin/BuyCourses/src/buy_course_plugin.class.php' => [
            'DATE_FORMAT/STR_TO_DATE' => 'Not SQL: the PHP functions date_format() and date_add() on DateTime objects.',
            'DATE_ADD/DATE_SUB/DATEDIFF/TIMESTAMPDIFF' => 'Not SQL: the PHP functions date_format() and date_add() on DateTime objects.',
        ],
        'src/CoreBundle/Command/RepairQuizRelationsFromLegacyCommand.php' => ['information_schema' => 'Reads the EXTERNAL legacy 1.11 database (MySQL by definition) given on the command line, to check it exists and which columns it has; not the platform database.'],
        'src/CoreBundle/EventSubscriber/IntrusionDetectionSubscriber.php' => ['information_schema' => 'Not a query: a detection pattern that flags an SQL-injection attempt in a request.'],
        'src/CoreBundle/Controller/AccountController.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Controller/Admin/SkillAdministrationController.php' => ['CURDATE/NOW' => 'Not SQL: the private PHP method now(), which returns a UTC DateTime.'],
        'src/CoreBundle/Controller/SecurityController.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Controller/StudentSuccessLearnerController.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Controller/TwoFactorController.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Helpers/BuyCoursesPurchaseReminderHelper.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Security/TemporaryPasswordPolicy.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Security/TwoFactor/TotpVerifier.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Security/TwoFactor/TwoFactorCredentials.php' => ['CURDATE/NOW' => 'The SQL is portable (bound timestamp parameter); only the PHP clock->now() call matches.'],
        'src/CoreBundle/Security/TwoFactor/TwoFactorPolicy.php' => ['CURDATE/NOW' => 'The SQL is portable (bound timestamp parameter); only the PHP clock->now() call matches.'],
        'src/CoreBundle/Service/Badge/OpenBadge3IssuerService.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Service/StudentSuccess/StudentSuccessAnalysisStorage.php' => ['CURDATE/NOW' => self::PHP_CLOCK_NOW],
        'src/CoreBundle/Repository/SessionRepository.php' => ['DATE_ADD/DATE_SUB/DATEDIFF/TIMESTAMPDIFF' => 'DQL built-in DATE_SUB(date, n, \'DAY\'), which Doctrine translates for each platform; not native SQL.'],
        'src/CoreBundle/Controller/Admin/CareerManagementController.php' => ['FOR UPDATE' => 'Appended only on the MySQL platform (an instanceof AbstractMySQLPlatform guard); the other platforms get no clause.'],
        'src/CoreBundle/Controller/Admin/SessionCategoryAdminController.php' => ['FOR UPDATE' => 'Appended only on the MySQL platform (an instanceof AbstractMySQLPlatform guard); the other platforms get no clause.'],
        'src/CoreBundle/Doctrine/Dbal/SqlServerSqlRewriter.php' => ['GROUP_CONCAT' => 'Names the MySQL aggregate to recognise it in the SELECT list (it is not SQL that runs).'],
        'src/CoreBundle/Helpers/RowLock.php' => ['FOR UPDATE' => 'The per-platform row lock helper itself: the MySQL and PostgreSQL branches of the clause.'],
        'src/CoreBundle/Service/Reporting/ReportSqlDialect.php' => [
            'DATE_FORMAT/STR_TO_DATE' => 'The dialect class itself: the MySQL branch of a per-platform SQL fragment builder.',
            'DATE_ADD/DATE_SUB/DATEDIFF/TIMESTAMPDIFF' => 'The dialect class itself: the MySQL branch of a per-platform SQL fragment builder.',
            'FIND_IN_SET/CONCAT_WS' => 'The dialect class itself: the MySQL branch of a per-platform SQL fragment builder.',
            'FROM_UNIXTIME/UNIX_TIMESTAMP' => 'The dialect class itself: the MySQL branch of a per-platform SQL fragment builder.',
            'GROUP_CONCAT' => 'The dialect class itself: the MySQL branch of a per-platform SQL fragment builder.',
            'GREATEST/LEAST' => 'The dialect class itself: the MySQL and PostgreSQL branches of a per-platform SQL fragment builder.',
        ],
        'src/CoreBundle/Service/Reporting/ActivitiesAuditQuery.php' => ['REGEXP/RLIKE' => 'The MySQL branch of a per-platform match (PostgreSQL uses ~); other platforms disable the value search.'],
        'src/CoreBundle/Service/Reporting/SessionTimeLimit.php' => [
            'DATE_ADD/DATE_SUB/DATEDIFF/TIMESTAMPDIFF' => 'The MySQL fallback of the duration expression; other platforms go through the dialect class.',
            'GREATEST/LEAST' => 'The MySQL fallback of the duration expression; other platforms go through the dialect class.',
        ],
    ];

    public function testSelfTestScannerFlagsMysqlOnlySqlAndNothingElse(): void
    {
        $this->assertSame(['CURDATE/NOW'], self::scanSource('$sql = "SELECT NOW()";'));
        $this->assertSame(['GROUP_CONCAT'], self::scanSource('SELECT GROUP_CONCAT(name) FROM t'));
        $this->assertSame(['INSERT IGNORE/ON DUPLICATE/REPLACE INTO'], self::scanSource('INSERT IGNORE INTO t (a) VALUES (1)'));
        $this->assertSame(['LIMIT a,b'], self::scanSource('SELECT a FROM t LIMIT 10, 20'));
        $this->assertSame(['CURDATE/NOW'], self::scanSource("// fine\n\$x = 'select now()';"), 'Only the code line is flagged.');
        $this->assertSame([], self::scanSource('// SELECT NOW()'), 'A // comment is skipped.');
        $this->assertSame([], self::scanSource(" * GROUP_CONCAT( in a docblock\n/* INSERT IGNORE */\n# REPLACE INTO"), 'Docblock, block and # comment lines are skipped.');
        // A JavaScript Date.now() is a known false positive: the scan flags it and the allowlist documents it.
        $this->assertSame(['CURDATE/NOW'], self::scanSource('var t = Date.now();'));
        $this->assertSame([], self::scanSource('SELECT a FROM t LIMIT 10 OFFSET 20'), 'Portable pagination is not flagged.');
        $this->assertSame(['CURDATE/NOW', 'GROUP_CONCAT'], self::scanSource("NOW()\nGROUP_CONCAT(x)"), 'Tokens are reported once each, sorted.');
    }

    public function testNoUnlistedMysqlOnlySqlInPublicAndSrc(): void
    {
        $unlisted = [];
        foreach (self::scanTree() as $file => $tokens) {
            foreach ($tokens as $token) {
                if (!isset(self::ALLOWED[$file][$token])) {
                    $unlisted[] = $file.' => '.$token;
                }
            }
        }

        $this->assertSame(
            [],
            $unlisted,
            "MySQL-only SQL found. Make it portable (ReportSqlDialect, DQL, bound PHP dates) or, if it is not SQL or is intentional, add it to ALLOWED with the reason:\n".implode("\n", $unlisted)
        );
    }

    public function testEveryAllowlistEntryStillMatches(): void
    {
        $found = self::scanTree();
        $stale = [];
        foreach (self::ALLOWED as $file => $tokens) {
            foreach ($tokens as $token => $reason) {
                $this->assertNotSame('', trim($reason), $file.' '.$token.' needs a reason.');
                $this->assertArrayHasKey($token, self::TOKENS, $file.': unknown token '.$token);
                if (!\in_array($token, $found[$file] ?? [], true)) {
                    $stale[] = $file.' => '.$token;
                }
            }
        }

        $this->assertSame([], $stale, "Allowlist entries that no longer match anything (remove them):\n".implode("\n", $stale));
    }

    /**
     * @return list<string> the sorted names of the tokens found in the non-comment lines of $source
     */
    private static function scanSource(string $source): array
    {
        $found = [];
        foreach (preg_split('/\R/', $source) ?: [] as $line) {
            if (str_starts_with(trim($line), '//') || str_starts_with(trim($line), '*') || str_starts_with(trim($line), '/*') || str_starts_with(trim($line), '#')) {
                continue;
            }
            foreach (self::TOKENS as $name => $pattern) {
                if (1 === preg_match($pattern, $line)) {
                    $found[$name] = true;
                }
            }
        }
        $names = array_keys($found);
        sort($names);

        return $names;
    }

    /**
     * @return array<string, list<string>> relative file => tokens it contains, for the tracked PHP files in scope
     */
    private static function scanTree(): array
    {
        $root = \dirname(__DIR__, 3);
        $output = shell_exec('cd '.escapeshellarg($root).' && git ls-files -- \'public/*.php\' \'src/*.php\' 2>/dev/null');
        if (!\is_string($output) || '' === trim($output)) {
            // The scan reads the tracked files: a copy of the sources without git (a container, a tarball) cannot run it.
            self::markTestSkipped('git ls-files returned no file: the portability scan needs a git checkout.');
        }

        $result = [];
        foreach (preg_split('/\R/', trim($output), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $file) {
            foreach (self::SKIPPED_PATHS as $skipped) {
                if (str_contains($file, $skipped)) {
                    continue 2;
                }
            }
            $source = @file_get_contents($root.'/'.$file);
            if (false === $source) {
                continue;
            }
            $tokens = self::scanSource($source);
            if ([] !== $tokens) {
                $result[$file] = $tokens;
            }
        }

        return $result;
    }
}
