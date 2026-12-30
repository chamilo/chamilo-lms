<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261229110000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class Version20261229110000Test extends KernelTestCase
{
    /**
     * The form has one choice: a list from 1.11 would become "No" on the first save of the security settings.
     */
    #[DataProvider('storedValues')]
    public function testKeepsTheAccessOfTheStoredValue(string $stored, string $expected): void
    {
        self::bootKernel();

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->delete('settings', ['variable' => 'showonline']);
        $connection->insert('settings', [
            'variable' => 'showonline',
            'category' => 'display',
            'title' => "Who's Online",
            'selected_value' => $stored,
            'access_url' => 1,
            'access_url_changeable' => 0,
        ]);

        (new Version20261229110000($connection, new NullLogger()))->up(new Schema());

        self::assertSame(
            [['category' => 'security', 'selected_value' => $expected]],
            $connection->fetchAllAssociative("SELECT category, selected_value FROM settings WHERE variable = 'showonline'")
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function storedValues(): iterable
    {
        yield 'every level' => ['course,users,world', 'world'];

        yield 'two levels' => ['course,users', 'users'];

        yield 'one level' => ['course', 'course'];
    }
}
