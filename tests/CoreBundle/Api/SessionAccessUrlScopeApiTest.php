<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * An admin of one access URL does not read, update or delete the sessions of another one through the API. A global
 * admin manages the sessions of their URL and of its children. The tests run on the first access URL.
 */
final class SessionAccessUrlScopeApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnAdminCannotReachTheSessionOfAnotherAccessUrl(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $childUrl = (new AccessUrl())
            ->setUrl('https://session-api-scope-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($childUrl);

        $otherUrlSession = (new Session())
            ->setTitle('session of another url '.$suffix)
            ->addGeneralCoach($this->getAdmin())
            ->addAccessUrl($childUrl)
        ;
        self::getContainer()->get(SessionRepository::class)->update($otherUrlSession);
        $currentUrlSession = $this->createSession('session of the current url '.$suffix);
        $otherUrlSessionIri = '/api/sessions/'.$otherUrlSession->getId();

        $urlAdmin = $this->createUser('session_scope_url_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $urlAdminClient = $this->createClientWithCredentials($this->getUserTokenFromUser($urlAdmin));

        $urlAdminClient->request('GET', $otherUrlSessionIri);
        $this->assertResponseStatusCodeSame(403);

        $urlAdminClient->request('PATCH', $otherUrlSessionIri, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['description' => 'changed'],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $urlAdminClient->request('DELETE', $otherUrlSessionIri);
        $this->assertResponseStatusCodeSame(403);

        $urlAdminClient->request('GET', '/api/sessions/'.$currentUrlSession->getId());
        $this->assertResponseIsSuccessful();

        // The fixture admin is a global admin of the first (root) access URL.
        $globalAdminClient = $this->createClientWithCredentials($this->getUserToken([], true));
        $globalAdminClient->request('GET', $otherUrlSessionIri);
        $this->assertResponseIsSuccessful();
    }
}
