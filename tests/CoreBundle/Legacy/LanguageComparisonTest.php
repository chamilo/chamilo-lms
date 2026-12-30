<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use TableSort;

use const SORT_ASC;
use const SORT_DESC;

/**
 * The comparison functions of internationalization.lib.php follow the rules of a language. They used to
 * compare bytes: capitals before lowercase letters, and accented letters after "z".
 */
final class LanguageComparisonTest extends KernelTestCase
{
    private ?Request $previousRequest = null;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        $this->previousRequest = Container::$request;
        $this->useLocale('en_US');

        if (!\function_exists('api_strcmp')) {
            require_once __DIR__.'/../../../public/main/inc/lib/internationalization.lib.php';
        }
    }

    protected function tearDown(): void
    {
        Container::$request = $this->previousRequest;
        parent::tearDown();
    }

    public function testNamesAreInAlphabeticalOrder(): void
    {
        $names = ['Zoé', 'Émilie', 'alice', 'Eric', 'Bob'];
        usort($names, 'api_strcmp');

        $this->assertSame(['alice', 'Bob', 'Émilie', 'Eric', 'Zoé'], $names);
    }

    public function testTheLanguageIsTheOneOfTheUserUnlessItIsGiven(): void
    {
        // Ä is a variant of A, except in Swedish, where it comes after Z.
        $this->assertLessThan(0, api_strcmp('Ärm', 'Zoo'));
        $this->assertGreaterThan(0, api_strcmp('Ärm', 'Zoo', 'sv_SE'));
        $this->assertGreaterThan(0, api_strnatcmp('Ärm', 'Zoo', 'sv_SE'));

        $this->useLocale('sv_SE');
        $this->assertGreaterThan(0, api_strcmp('Ärm', 'Zoo'));
    }

    public function testOnlyStrcasecmpIgnoresTheCase(): void
    {
        $this->assertSame(0, api_strcasecmp('ÉCOLE', 'école'));
        $this->assertNotSame(0, api_strcmp('ÉCOLE', 'école'));
    }

    public function testLowercaseCoversAccentedLetters(): void
    {
        $this->assertSame('électricité', api_strtolower('ÉLECTRICITÉ'));
    }

    #[DataProvider('naturalOrder')]
    public function testNaturalOrder(string $first, string $second): void
    {
        $this->assertLessThan(0, api_strnatcmp($first, $second));
        $this->assertGreaterThan(0, api_strnatcmp($second, $first));
    }

    public static function naturalOrder(): iterable
    {
        yield 'numbers by value' => ['Cours 9', 'Cours 10'];

        yield 'number with a leading zero' => ['Cours 08', 'Cours 9'];

        yield 'accented letter' => ['économie 2', 'Zoologie 1'];

        // Scores in the tables of results are text: "7.05 / 20" is lower than "7.4 / 20".
        yield 'decimals that start with a zero' => ['7.05 / 20', '7.4 / 20'];

        yield 'decimals that start with more zeros' => ['7.005', '7.05'];

        yield 'decimals with a comma' => ['7,05 %', '7,4 %'];

        yield 'spaces around the text of a cell' => ['Bus', "\n  Zoo"];
    }

    public function testArraySortsKeepTheKeys(): void
    {
        $sorted = $titles = [1 => 'zoo', 2 => 'été 10', 3 => 'été 9', 4 => 'abc'];
        api_natsort($sorted);
        $this->assertSame([4 => 'abc', 3 => 'été 9', 2 => 'été 10', 1 => 'zoo'], $sorted);

        api_natrsort($titles);
        $this->assertSame([1 => 'zoo', 2 => 'été 10', 3 => 'été 9', 4 => 'abc'], $titles);
    }

    public function testTablesSortedOnATextColumn(): void
    {
        $rows = [['Zoologie'], ['économie'], ['<b>Électricité</b>'], ['art moderne']];
        $expected = ['art moderne', 'économie', '<b>Électricité</b>', 'Zoologie'];

        $this->assertSame($expected, array_column(TableSort::sort_table($rows, 0, SORT_ASC), 0));
        $this->assertSame(array_reverse($expected), array_column(TableSort::sort_table($rows, 0, SORT_DESC), 0));
    }

    private function useLocale(string $locale): void
    {
        $request = new Request();
        $request->setLocale($locale);
        Container::setRequest($request);
    }
}
