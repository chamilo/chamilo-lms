<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Event;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\SidebarMenuBuildEvent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Any plugin can add entries to the left sidebar menu, and the page renders their URL as a link. The
 * event is the only gate between what a plugin (or the data it reads) sends and that link: an entry
 * that could run script or leave the site through a disguised URL must never be accepted.
 */
class SidebarMenuBuildEventTest extends TestCase
{
    public function testKeepsTheValidEntriesInTheOrderTheyWereAdded(): void
    {
        $event = $this->createEvent();
        $event->addItem(['label' => ' Remote service ', 'url' => '/plugin/UserRemoteService/iframe.php?serviceId=1', 'icon' => 'mdi-web']);
        $event->addItem([
            'label' => 'Tools',
            'items' => [
                ['label' => 'External site', 'url' => 'https://example.org/page?x=1'],
            ],
        ]);

        $this->assertSame(
            [
                ['label' => 'Remote service', 'url' => '/plugin/UserRemoteService/iframe.php?serviceId=1', 'icon' => 'mdi-web', 'items' => []],
                ['label' => 'Tools', 'url' => '', 'icon' => '', 'items' => [
                    ['label' => 'External site', 'url' => 'https://example.org/page?x=1', 'icon' => ''],
                ]],
            ],
            $event->getItems()
        );
    }

    public function testGivesSubscribersTheUserTheMenuIsBuiltFor(): void
    {
        $user = new User();
        $event = new SidebarMenuBuildEvent(['user' => $user]);

        $this->assertSame($user, $event->getUser());
    }

    #[DataProvider('unsafeUrls')]
    public function testRejectsAnUrlThatIsNeitherAPathNorAnHttpUrl(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createEvent()->addItem(['label' => 'Entry', 'url' => $url]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeUrls(): iterable
    {
        yield 'script' => ['javascript:alert(1)'];

        yield 'script in upper case' => ['JavaScript:alert(1)'];

        yield 'data URL' => ['data:text/html;base64,PHNjcmlwdD4='];

        yield 'protocol-relative URL, which leaves the site' => ['//evil.example/'];

        yield 'backslash, which browsers read as a slash' => ['/\evil.example/'];

        yield 'whitespace hiding a scheme' => [' /x javascript:alert(1)'];

        yield 'tab inside the scheme' => ["java\tscript:alert(1)"];

        yield 'http URL without host' => ['http:///path'];

        yield 'path without leading slash' => ['plugin/x/index.php'];
    }

    public function testRejectsAnUnsafeUrlInASubEntry(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createEvent()->addItem(['label' => 'Group', 'items' => [['label' => 'Entry', 'url' => 'javascript:alert(1)']]]);
    }

    /**
     * The page turns the icon into a class attribute: only an MDI class name may get there.
     */
    public function testRejectsAnIconThatIsNotAnMdiClass(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createEvent()->addItem(['label' => 'Entry', 'url' => '/x', 'icon' => 'mdi-web" onclick="alert(1)']);
    }

    /**
     * A key the menu does not render (e.g. "target") would be silently ignored: refuse it so the
     * plugin developer knows.
     */
    public function testRejectsAKeyTheMenuDoesNotRender(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createEvent()->addItem(['label' => 'Entry', 'url' => '/x', 'target' => '_blank']);
    }

    public function testRejectsAnEntryWithoutLabel(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createEvent()->addItem(['label' => '  ', 'url' => '/x']);
    }

    public function testRejectsAnEntryThatLeadsNowhere(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createEvent()->addItem(['label' => 'Entry']);
    }

    /**
     * The sidebar shows one level of sub-entries.
     */
    public function testRejectsSubEntriesOfASubEntry(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createEvent()->addItem([
            'label' => 'Group',
            'items' => [['label' => 'Sub-group', 'url' => '/x', 'items' => [['label' => 'Entry', 'url' => '/y']]]],
        ]);
    }

    public function testAnInvalidEntryLeavesTheEntriesAlreadyAdded(): void
    {
        $event = $this->createEvent();
        $event->addItem(['label' => 'Entry', 'url' => '/x']);

        try {
            $event->addItem(['label' => 'Bad', 'url' => 'javascript:alert(1)']);
        } catch (InvalidArgumentException) {
        }

        $this->assertCount(1, $event->getItems());
        $this->assertSame('Entry', $event->getItems()[0]['label']);
    }

    private function createEvent(): SidebarMenuBuildEvent
    {
        return new SidebarMenuBuildEvent(['user' => new User()]);
    }
}
