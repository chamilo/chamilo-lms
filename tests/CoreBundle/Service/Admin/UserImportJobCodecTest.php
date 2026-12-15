<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\UserImportJobCodec;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UserImportJobCodecTest extends TestCase
{
    public function testStateIsAuthenticatedAndEncrypted(): void
    {
        $codec = new UserImportJobCodec('test-secret');
        $job = ['pending' => [['Password' => 'test-password', 'UserName' => 'test-user']], 'cursor' => 0];
        $first = $codec->encode($job);
        self::assertSame($job, $codec->decode($first));
        self::assertNotSame($first, $codec->encode($job));
        self::assertStringNotContainsString('test-password', $first);
        self::assertStringNotContainsString('test-password', (string) base64_decode($first));
        $raw = (string) base64_decode($first);
        $raw[30] = \chr(\ord($raw[30]) ^ 1);
        $this->expectException(InvalidArgumentException::class);
        $codec->decode(base64_encode($raw));
    }

    public function testWrongApplicationSecretCannotDecodeState(): void
    {
        $encoded = (new UserImportJobCodec('first-secret'))->encode(['cursor' => 0]);
        $this->expectException(InvalidArgumentException::class);
        (new UserImportJobCodec('another-secret'))->decode($encoded);
    }
}
