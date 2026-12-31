<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\SessionLoginTrait;

/**
 * ctrl-m-z-05: POST /search/xapian/demo-index was only gated by the controller's class-level
 * ROLE_USER check, letting any logged-in user add demo documents to the shared search index.
 */
final class SearchControllerXapianAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use SessionLoginTrait;

    public function testXapianDemoIndexRequiresAdmin(): void
    {
        $student = $this->createUser('scxapian_student_'.uniqid());

        $this->createClientWithCredentials($this->getUserTokenFromUser($student))->request(
            'POST',
            '/search/xapian/demo-index'
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testXapianDemoIndexStillReachableForAdmin(): void
    {
        $admin = $this->createUser('scxapian_admin_'.uniqid(), '', '', 'ROLE_ADMIN');

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'POST',
            '/search/xapian/demo-index'
        );

        // Not over-blocked: an admin still reaches the controller action. Whether indexing itself
        // succeeds depends on the Xapian PHP extension being installed, which is environment
        // specific -- only the access-control outcome is asserted here.
        $this->assertNotSame(403, $response->getStatusCode());
    }
}
