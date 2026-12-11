<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OpenBadge3OperationalSafetyTest extends TestCase
{
    public function testPortableFilenameUsesImmutableTitleAndCredentialIdentifier(): void
    {
        $record = $this->record('QA 2281 - Data Literacy');
        self::assertSame('open-badge3-qa-2281-data-literacy-3-aaaaaaaaaaaa.jwt', $record->getDownloadFilename('jwt'));
        self::assertSame('open-badge3-qa-2281-data-literacy-3-aaaaaaaaaaaa.png', $record->getDownloadFilename('png'));
        $record->revoke(new DateTimeImmutable());
        self::assertSame('open-badge3-qa-2281-data-literacy-3-aaaaaaaaaaaa.jwt', $record->getDownloadFilename('jwt'));
        self::assertSame('abc.def.ghi', $record->getJwt());
    }

    public function testFilenameCannotInjectPathOrHeaders(): void
    {
        $record = $this->record("../../file\r\nX-Test: value\".exe");
        self::assertMatchesRegularExpression('/\A[a-z0-9-]+\.png\z/D', $record->getDownloadFilename('png'));
        self::assertLessThanOrEqual(110, \strlen($this->record(str_repeat('x', 300))->getDownloadFilename('png')));
        self::assertSame('open-badge3-credential-3-aaaaaaaaaaaa.png', $this->record('你好')->getDownloadFilename('png'));
        $this->expectException(InvalidArgumentException::class);
        $record->getDownloadFilename('../jwt');
    }

    public function testChangedAcademicContextRequiresReview(): void
    {
        $uuid = '00000000-0000-4000-8000-000000000001';
        $source = ['sourceId' => 3, 'sourceStatus' => 1, 'ownerId' => 75, 'userId' => 75, 'ownerUuid' => $uuid, 'userUuid' => $uuid, 'skillId' => 162, 'courseId' => null, 'sessionId' => null, 'validationStatus' => 0, 'issuedSkillId' => 162, 'issuedCourseId' => 0, 'issuedSessionId' => 0];
        self::assertFalse(OpenBadge3IssuerService::sourceRequiresReview($source));
        self::assertTrue(OpenBadge3IssuerService::sourceRequiresReview(array_replace($source, ['skillId' => 163])));
        self::assertTrue(OpenBadge3IssuerService::sourceRequiresReview(array_replace($source, ['courseId' => 86, 'validationStatus' => 1])));
        self::assertTrue(OpenBadge3IssuerService::sourceRequiresReview(array_replace($source, ['sourceId' => null, 'userId' => null, 'userUuid' => null, 'skillId' => null])));
    }

    private function record(string $title): OpenBadge3IssuedCredential
    {
        return new OpenBadge3IssuedCredential(str_repeat('a', 64), $this->createStub(OpenBadge3Issuer::class), 3, 75, '00000000-0000-4000-8000-000000000001', 42, 'abc.def.ghi', str_repeat('b', 64), ['name' => $title], 'fixture', new DateTimeImmutable(), 162, 0, 0);
    }
}
