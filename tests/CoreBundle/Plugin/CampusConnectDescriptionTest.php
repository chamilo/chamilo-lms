<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\PluginBundle\CampusConnect\CourseExchange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/CourseExchange.php';

final class CampusConnectDescriptionTest extends TestCase
{
    #[DataProvider('descriptions')]
    public function testDescriptionIsPlainTextAndEscapedForDisplay(string $input, string $expected): void
    {
        $actual = CourseExchange::descriptionText($input);
        self::assertSame($expected, $actual);
        $escaped = htmlspecialchars($actual, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        self::assertStringNotContainsString('<', $escaped);
        self::assertStringNotContainsString('>', $escaped);
    }

    public static function descriptions(): iterable
    {
        $markup = '<b>Organisation:</b> <br/><b>Term:</b> <br/><b>Course type:</b> <br/>';
        $encoded = htmlspecialchars($markup, ENT_QUOTES, 'UTF-8');

        yield ['Independent Moodle course.', 'Independent Moodle course.'];

        yield [$markup, 'Organisation:  Term:  Course type:'];

        yield [$encoded, 'Organisation:  Term:  Course type:'];

        yield [htmlspecialchars($encoded, ENT_QUOTES, 'UTF-8'), 'Organisation:  Term:  Course type:'];

        yield ['<p>One</p><p>Two &amp; three</p>', 'One  Two & three'];

        yield ['&lt;img src=x onerror=alert(1)&gt;Text', 'Text'];

        yield ['<img src=x onerror=alert(1)>Text', 'Text'];

        yield ['2 &lt; 3 and 5 &gt; 4', '2 < 3 and 5 > 4'];
    }
}
