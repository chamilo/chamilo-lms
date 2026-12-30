<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SessionAboutSubscriptionTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testASessionIsRequestedFromItsPresentationPage(): void
    {
        $client = self::createClient();
        $this->setting('true');
        $session = $this->requestableSession();
        $session->setSubscriptionTerms('Be there');
        $this->getEntityManager()->flush();
        $student = $this->createUser('about_student');
        $client->loginUser($student);
        $url = '/sessions/'.$session->getId().'/request-subscription';
        $server = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];

        $crawler = $client->request('GET', '/sessions/'.$session->getId().'/about');
        self::assertCount(1, $crawler->filter('button[name="request_subscription"]'));

        // The terms have to be accepted.
        $client->request('POST', $url, [], [], $server);
        self::assertResponseRedirects();
        self::assertSame(0, $this->countRequests($session));

        $client->request('POST', $url, ['terms_accepted' => '1'], [], $server);
        self::assertResponseRedirects();
        self::assertSame(1, $this->countRequests($session));

        // A pending request is shown instead of the button.
        $crawler = $client->request('GET', '/sessions/'.$session->getId().'/about');
        self::assertCount(0, $crawler->filter('button[name="request_subscription"]'));
        self::assertStringContainsString('Waiting for', $crawler->filter('#about-session aside')->text());
    }

    public function testTheButtonIsNotOfferedWhenTheFeatureIsOff(): void
    {
        $client = self::createClient();
        $this->setting('false');
        $session = $this->requestableSession();
        $client->loginUser($this->createUser('about_off'));

        $crawler = $client->request('GET', '/sessions/'.$session->getId().'/about');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('button[name="request_subscription"]'));
    }

    private function countRequests(Session $session): int
    {
        return $this->getEntityManager()->getRepository(SessionSubscriptionRequest::class)->count(['session' => $session->getId()]);
    }

    private function requestableSession(): Session
    {
        $session = $this->createSession('about '.bin2hex(random_bytes(4)));
        $session->setSubscriptionRequestMode(Session::SUBSCRIPTION_REQUEST_ADMIN);
        $session->setAccessStartDate(null)->setAccessEndDate(null);
        $this->getEntityManager()->flush();

        return $session;
    }

    private function setting(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.session_subscription_requests_enabled', $value);
    }
}
