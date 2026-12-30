<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Direct tests of utf8_sort() (array.lib.php): the order follows the language of the user, whatever
 * the locales of the server. It used to depend on them, and the list stayed unsorted without them.
 */
final class ArrayLibUtf8SortTest extends KernelTestCase
{
    private ?Request $previousRequest = null;

    public static function setUpBeforeClass(): void
    {
        if (!\function_exists('utf8_sort')) {
            require_once __DIR__.'/../../../public/main/inc/lib/array.lib.php';
        }
        if (!\function_exists('api_get_language_isocode')) {
            require_once __DIR__.'/../../../public/main/inc/lib/internationalization.lib.php';
        }
    }

    protected function setUp(): void
    {
        // Container::getRequest() gives no request, so no language, without a container.
        self::bootKernel();
        Container::setContainer(self::getContainer());
        $this->previousRequest = Container::$request;
    }

    protected function tearDown(): void
    {
        Container::$request = $this->previousRequest;
        parent::tearDown();
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('languages')]
    public function testTitlesFollowTheRulesOfTheLanguageOfTheUser(string $locale, array $expected): void
    {
        $this->useLocale($locale);

        $sorted = utf8_sort(['Zoo', 'école', 'Été', 'abc', 'Ärm', 'Bus']);

        $this->assertSame($expected, array_values($sorted));
    }

    public static function languages(): iterable
    {
        yield 'French: an accented letter is next to its base letter' => [
            'fr_FR',
            ['abc', 'Ärm', 'Bus', 'école', 'Été', 'Zoo'],
        ];

        yield 'Swedish: Ä is a letter of its own, after Z' => [
            'sv_SE',
            ['abc', 'Bus', 'école', 'Été', 'Zoo', 'Ärm'],
        ];
    }

    public function testKeysStayWithTheirValues(): void
    {
        $this->useLocale('en_US');

        // The caller finds each course again by its id, which is the key.
        $this->assertSame([12 => 'abc', 7 => 'école', 3 => 'Zoo'], utf8_sort([3 => 'Zoo', 7 => 'école', 12 => 'abc']));
    }

    private function useLocale(string $locale): void
    {
        $request = new Request();
        $request->setLocale($locale);
        Container::setRequest($request);
    }
}
