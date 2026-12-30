<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use MySpace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * my_space/admin.php lists the administrators with their names and e-mail. Those values are stored as typed, so a
 * name such as "<script>" must come out escaped, in the cells and in the mailto: link.
 */
final class MySpaceAdministratorRowsTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/my_space/admin.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
    }

    public function testNamesAndEmailAreEscapedInTheCellsAndInTheLink(): void
    {
        $html = MySpace::renderAdministratorRows([[
            'user_id' => 1,
            'firstname' => '<script>alert(1)</script>',
            'lastname' => '"><img src=x onerror=alert(2)>',
            'email' => "x'><script>alert(3)</script>@example.com",
        ]], true);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('<td>&lt;script&gt;alert(1)&lt;/script&gt;</td>', $html);
        $this->assertStringContainsString('<td>&quot;&gt;&lt;img src=x onerror=alert(2)&gt;</td>', $html);
        $this->assertStringContainsString("<a href='mailto:x&#039;&gt;&lt;script&gt;alert(3)&lt;/script&gt;@example.com'>", $html);
    }

    public function testTheOrderOfTheNamesAndTheRepeatedHeaderEveryTwentyRows(): void
    {
        $admins = [];
        for ($i = 1; $i <= 22; $i++) {
            $admins[] = ['user_id' => $i, 'firstname' => 'F'.$i, 'lastname' => 'L'.$i, 'email' => 'a'.$i.'@example.com'];
        }

        $western = MySpace::renderAdministratorRows($admins, true);
        $this->assertStringContainsString('<td>F1</td><td>L1</td>', $western);
        $eastern = MySpace::renderAdministratorRows($admins, false);
        $this->assertStringContainsString('<td>L1</td><td>F1</td>', $eastern);

        $this->assertSame(1, substr_count($western, '<th>'.get_lang('First name').'</th>'), 'one header row, before the 21st row');
        $this->assertLessThan(strpos($western, '<td>F21</td>'), strpos($western, '<th>'));
        $this->assertGreaterThan(strpos($western, '<td>F20</td>'), strpos($western, '<th>'));
        $this->assertStringContainsString('<tr class="row_odd"><td>F1</td>', $western);
        $this->assertStringContainsString('<tr class="row_even"><td>F2</td>', $western);
        $this->assertSame('', MySpace::renderAdministratorRows([], true));
    }

    public function testThePagePrintsTheRowsThroughTheEscapingMethodOnly(): void
    {
        $page = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/admin.php');

        $this->assertStringContainsString('MySpace::renderAdministratorRows(', $page);
        $this->assertStringNotContainsString('<td>$firstname</td>', $page);
        $this->assertStringNotContainsString("mailto:'.\$email", $page);
    }
}
