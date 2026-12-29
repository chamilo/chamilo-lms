<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Files sent to /api/resource_files are attached to nothing, so no disk quota counts them: their
 * size and the volume each user may send are limited.
 */
final class ResourceFileUploadApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testLearnerCanUploadAnAttachment(): void
    {
        $user = $this->createUser('upload_learner');
        $this->resetLimiter($user);

        $this->upload($user, $this->getUploadedFile());

        $this->assertResponseStatusCodeSame(201);
    }

    public function testFileAboveTheAttachmentSizeIsRefused(): void
    {
        $user = $this->createUser('upload_large');
        $this->resetLimiter($user);

        $path = (string) tempnam(sys_get_temp_dir(), 'large');
        $handle = fopen($path, 'w');
        ftruncate($handle, 20971521);
        fclose($handle);

        $this->upload($user, new UploadedFile($path, 'large.bin', null, null, true));

        $this->assertResponseStatusCodeSame(413);
        @unlink($path);
    }

    public function testUserCannotExceedTheDailyVolume(): void
    {
        $user = $this->createUser('upload_flood');
        $this->resetLimiter($user);
        self::getContainer()->get('limiter.resource_file_upload')->create((string) $user->getId())->consume(500);

        $this->upload($user, $this->getUploadedFile());

        $this->assertResponseStatusCodeSame(429);
    }

    private function resetLimiter(User $user): void
    {
        self::getContainer()->get('limiter.resource_file_upload')->create((string) $user->getId())->reset();
    }

    private function upload(User $user, UploadedFile $file): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', '/api/resource_files', [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['file' => $file]],
        ]);
    }
}
