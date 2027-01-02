<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The general certificate of the current user, "My custom certificate" in the user menu.
 */
final class GeneralCertificateTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAUserWithoutCertificateGetsNone(): void
    {
        $user = $this->createUser('general'.uniqid());
        $this->client->loginUser($user);

        $this->assertFalse($this->hasCertificate());
        $this->client->request('GET', '/certificates/general.pdf');
        $this->assertResponseStatusCodeSame(404);
        $repository = self::getContainer()->get(GradebookCertificateRepository::class);
        $this->assertNull($repository->getCertificateByUserId(null, (int) $user->getId()), 'Nothing is created.');
    }

    public function testDownloadsTheUpdatedCertificate(): void
    {
        $user = $this->createUser('general'.uniqid());
        $this->client->loginUser($user);
        $this->client->request('GET', '/certificates/general');
        $repository = self::getContainer()->get(GradebookCertificateRepository::class);
        $repository->upsertCertificateResource(0, (int) $user->getId(), 100.0, '<html><body>Old content</body></html>');

        $this->assertTrue($this->hasCertificate());
        $this->client->request('GET', '/certificates/general.pdf');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

        $repository = self::getContainer()->get(GradebookCertificateRepository::class);
        $html = $repository->getResourceFileContent($repository->getCertificateByUserId(null, (int) $user->getId()));
        $this->assertStringNotContainsString('Old content', $html);
        $this->assertStringContainsString((string) $user->getLastname(), $html);
    }

    public function testAnonymousVisitorsHaveToLogIn(): void
    {
        foreach (['/certificates/general', '/certificates/general.pdf'] as $url) {
            $this->client->request('GET', $url);
            $this->assertContains($this->client->getResponse()->getStatusCode(), [302, 401]);
        }
    }

    private function hasCertificate(): bool
    {
        $this->client->request('GET', '/certificates/general');
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['hasCustomCertificate'];
    }
}
