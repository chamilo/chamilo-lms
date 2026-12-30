<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SessionSubscriptionFieldsTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTheCreationFormStoresTheFieldsOnlyWhileTheFeatureIsEnabled(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $this->setting('session_subscription_requests_enabled', 'true');
        $this->setting('session_subscription_request_require_induction', 'true');
        $induction = $this->createSession('ssf induction '.bin2hex(random_bytes(4)));
        $induction->setAccessEndDate(null);
        $this->getEntityManager()->flush();
        $title = 'ssf '.bin2hex(random_bytes(4));

        $client->request('GET', '/admin/session-add-data');
        self::assertStringContainsString('"subscriptionRequests":{"requireInduction":true}', (string) $client->getResponse()->getContent());

        $client->request('POST', '/admin/session-add-action', [
            'title' => $title,
            'access_mode' => 'duration',
            'duration' => '10',
            'subscription_request_mode' => '2',
            'seats' => '12',
            'teaching_hours' => '30',
            'cost' => '99.50',
            'subscription_terms' => 'Accept me',
            'induction_session_id' => (string) $induction->getId(),
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(201);

        $this->getEntityManager()->clear();
        $session = $this->getEntityManager()->getRepository(Session::class)->findOneBy(['title' => $title]);
        self::assertSame(Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN, $session->getSubscriptionRequestMode());
        self::assertSame(12, $session->getSeats());
        self::assertSame(30, $session->getTeachingHours());
        self::assertSame(99.5, $session->getCost());
        self::assertSame('Accept me', $session->getSubscriptionTerms());
        self::assertSame($induction->getId(), $session->getInductionSession()?->getId());

        // The picker's search, on both forms, and the edit form that shows the saved choice.
        foreach (['/admin/session-add-search-data', '/admin/session-edit-search-data/'.$session->getId()] as $search) {
            $client->request('GET', $search.'?type=induction&q=ssf');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($induction->getTitle(), (string) $client->getResponse()->getContent());
        }
        $client->request('GET', '/admin/session-edit-data/'.$session->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($induction->getTitle(), (string) $client->getResponse()->getContent());
    }

    public function testClosedSessionsCannotBeChosenAsInductionAndNothingIsOfferedWhenDisabled(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $this->setting('session_subscription_requests_enabled', 'true');
        $this->setting('session_subscription_request_require_induction', 'true');
        $closed = $this->createSession('ssf closed '.bin2hex(random_bytes(4)));
        $closed->setAccessEndDate(new DateTime('-1 day'));
        $this->getEntityManager()->flush();
        $closedId = (int) $closed->getId();
        $title = 'ssf '.bin2hex(random_bytes(4));

        $client->request('POST', '/admin/session-add-action', [
            'title' => $title,
            'access_mode' => 'duration',
            'duration' => '10',
            'induction_session_id' => (string) $closedId,
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(400);
        self::assertNull($this->getEntityManager()->getRepository(Session::class)->findOneBy(['title' => $title]));

        $this->setting('session_subscription_requests_enabled', 'false');
        $client->request('GET', '/admin/session-add-data');
        self::assertStringContainsString('"subscriptionRequests":null', (string) $client->getResponse()->getContent());
    }

    public function testCopyingASessionKeepsTheFields(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $source = $this->createSession('ssf source '.bin2hex(random_bytes(4)));
        $source->setSubscriptionRequestMode(Session::SUBSCRIPTION_REQUEST_ADMIN)->setSeats(7)->setCost(15.25);
        $source->setAccessStartDate(null)->setAccessEndDate(null)->setDisplayStartDate(null)->setDisplayEndDate(null)
            ->setCoachAccessStartDate(null)->setCoachAccessEndDate(null)
        ;
        $this->getEntityManager()->flush();
        $client->request('POST', '/admin/session-list-data-action', [
            'action' => 'copy',
            'sessionIds' => [$source->getId()],
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        $copyTitle = $source->getTitle();

        $this->getEntityManager()->clear();
        $copy = $this->getEntityManager()->getRepository(Session::class)
            ->createQueryBuilder('s')
            ->where('s.title LIKE :title AND s.title <> :original')
            ->setParameter('title', $copyTitle.'%')
            ->setParameter('original', $copyTitle)
            ->getQuery()
            ->getSingleResult()
        ;
        self::assertSame(Session::SUBSCRIPTION_REQUEST_ADMIN, $copy->getSubscriptionRequestMode());
        self::assertSame(7, $copy->getSeats());
        self::assertSame(15.25, $copy->getCost());
    }

    private function setting(string $variable, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.'.$variable, $value);
    }
}
