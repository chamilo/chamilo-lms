<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A file variant replaces what a resource delivers, so only administrators add one.
 */
class ResourceFileAddVariantSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAUserCannotAddAVariantToAResource(): void
    {
        $course = $this->createCourse('Variant access');
        $user = $this->createUser('variant_user');
        $path = tempnam(sys_get_temp_dir(), 'variant_');
        file_put_contents($path, 'variant');

        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/resource_files/add_variant',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => ['resourceNodeId' => $course->getResourceNode()->getId()],
                    'files' => ['file' => new UploadedFile($path, 'variant.txt', 'text/plain', null, true)],
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }
}
