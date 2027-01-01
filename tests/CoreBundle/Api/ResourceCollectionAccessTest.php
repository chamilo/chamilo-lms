<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The generic collections of resource nodes and files are not filtered by what the user may read, so they must
 * stay closed to anyone but an administrator.
 */
class ResourceCollectionAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCollectionsAreForAdministratorsOnly(): void
    {
        $student = $this->createUser('collection_student');
        $admin = $this->createUser('collection_admin', 'collection_admin', '', 'ROLE_ADMIN');

        $studentToken = $this->getUserTokenFromUser($student);
        $adminToken = $this->getUserTokenFromUser($admin);

        foreach (['/api/resource_nodes', '/api/resource_files'] as $url) {
            $this->createClientWithCredentials($studentToken)->request('GET', $url);
            $this->assertResponseStatusCodeSame(403, $url);

            $this->createClientWithCredentials($adminToken)->request('GET', $url);
            $this->assertResponseStatusCodeSame(200, $url);
        }
    }
}
