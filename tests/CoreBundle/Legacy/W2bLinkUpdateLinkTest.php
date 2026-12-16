<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Database;
use Doctrine\DBAL\Connection;
use Link;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Link::updateLink() (public/main/inc/lib/link.lib.php): changes the URL of one link, and refuses an empty URL.
 */
final class W2bLinkUpdateLinkTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/link/link.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function link(string $url, string $title = 'w2b link'): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_link (url, title, description, target) VALUES (?, ?, 'desc', '_blank')",
            [$url, $title]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function url(int $iid): string
    {
        return (string) $this->conn()->fetchOne('SELECT url FROM c_link WHERE iid = ?', [$iid]);
    }

    public function testTheUrlOfThatLinkOnlyIsChanged(): void
    {
        $target = $this->link('https://old.example/a');
        $other = $this->link('https://other.example/b');

        $this->assertTrue((bool) (new Link())->updateLink($target, 'https://new.example/c'));

        $this->assertSame('https://new.example/c', $this->url($target));
        $this->assertSame('https://other.example/b', $this->url($other));
        $this->assertSame('w2b link', $this->conn()->fetchOne('SELECT title FROM c_link WHERE iid = ?', [$target]));
        $this->assertSame('desc', $this->conn()->fetchOne('SELECT description FROM c_link WHERE iid = ?', [$target]));
    }

    public function testAnEmptyUrlIsRefusedAndNothingChanges(): void
    {
        $target = $this->link('https://old.example/a');

        $this->assertFalse((new Link())->updateLink($target, ''));

        $this->assertSame('https://old.example/a', $this->url($target));
    }

    public function testTheIdIsCastToAnInteger(): void
    {
        $target = $this->link('https://old.example/a');
        $other = $this->link('https://other.example/b');

        (new Link())->updateLink($target.' OR 1=1', 'https://new.example/c');

        $this->assertSame('https://new.example/c', $this->url($target));
        $this->assertSame('https://other.example/b', $this->url($other));
    }

    public function testQuotesAndWildcardsInTheUrlAreStoredAsIs(): void
    {
        $target = $this->link('https://old.example/a');
        $url = "https://new.example/?q=it's%20100%&x='; DROP TABLE c_link; --";

        (new Link())->updateLink($target, $url);

        $this->assertSame($url, $this->url($target));
    }

    public function testAnUnknownLinkChangesNothing(): void
    {
        $target = $this->link('https://old.example/a');

        (new Link())->updateLink(999999999, 'https://new.example/c');

        $this->assertSame('https://old.example/a', $this->url($target));
    }
}
