<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Mailer;

use Chamilo\CoreBundle\Service\Mailer\MailQueueReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MailQueueReaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mailq_'.uniqid();
        mkdir($this->directory.'/mail', 0o777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testThereAreNoErrorsWithoutTheFileOfTheQueue(): void
    {
        self::assertSame([], (new MailQueueReader($this->directory))->getErrors());
    }

    public function testTheLastErrorsAreFirst(): void
    {
        file_put_contents(
            $this->directory.'/mail/mailq',
            "25m  2.9K 1WBumL-0002xg-FF <chamilo@example.com>\n          first@example.com\n\n"
            ." 3h  1.2K 1WBumM-0002xg-AA <chamilo@example.com>\n          second@example.com\n"
        );
        file_put_contents(
            $this->directory.'/mail/1WBumL-0002xg-FF',
            "Header\n2014-02-07 12:00:00 Connection refused\n"
        );

        self::assertSame(
            [
                ['code' => '1WBumM-0002xg-AA', 'time' => '3h', 'mail' => 'second@example.com'],
                ['code' => '1WBumL-0002xg-FF', 'reason' => 'Connection refused', 'time' => '25m', 'mail' => 'first@example.com'],
            ],
            (new MailQueueReader($this->directory))->getErrors()
        );
    }
}
