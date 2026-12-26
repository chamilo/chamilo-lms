<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

use const JSON_THROW_ON_ERROR;

/**
 * What a user asks for in "Personal data" and the terms that he or she accepts are kept in extra fields.
 */
final class SocialPrivacyRequestTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $learner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->learner = $this->createUser('privacy_learner');
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('privacy.disable_gdpr', 'false');
        $settings->updateSetting('admin.administrator_email', 'admin@example.com');
        $settings->updateSetting('registration.allow_terms_conditions', 'true');
        $this->client->loginUser($this->learner);
    }

    public function testTheRequestsAndTheirReasonsAreSaved(): void
    {
        foreach (['delete_account' => 'I leave', 'delete_legal' => 'I do not agree'] as $type => $reason) {
            $this->post('/social-network/handle-privacy-request', ['explanation' => $reason, 'requestType' => $type]);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        }
        // Asking again changes the reason: there is only one request of each kind.
        $this->post('/social-network/handle-privacy-request', ['explanation' => 'I really leave', 'requestType' => 'delete_account']);

        self::assertSame(['1'], $this->values('request_for_delete_account'));
        self::assertSame(['I really leave'], $this->values('request_for_delete_account_justification'));
        self::assertSame(['1'], $this->values('request_for_legal_agreement_consent_removal'));
        self::assertSame(['I do not agree'], $this->values('request_for_legal_agreement_consent_removal_justification'));
    }

    public function testTheCommandRemindsOfTheRequestsOfMoreThanAWeek(): void
    {
        $this->post('/social-network/handle-privacy-request', ['explanation' => 'I leave', 'requestType' => 'delete_account']);
        self::assertStringNotContainsString('(privacy_learner)', $this->runCommand());

        $this->getEntityManager()->getConnection()->update(
            'extra_field_values',
            ['updated_at' => '2020-01-01 00:00:00'],
            ['item_id' => $this->learner->getId()]
        );
        self::assertStringContainsString('(privacy_learner)', $this->runCommand());
    }

    public function testTheTermsThatAreAcceptedAreSaved(): void
    {
        $languageId = (int) self::getContainer()->get(LanguageRepository::class)
            ->findByIsoCode($this->learner->getLocale())
            ->getId()
        ;
        $terms = (new Legal())
            ->setLanguageId($languageId)
            ->setVersion(97)
            ->setContent('Terms')
            ->setType(0)
            ->setChanges('')
            ->setDate(time())
        ;
        $this->getEntityManager()->persist($terms);
        $this->getEntityManager()->flush();

        $this->post('/social-network/send-legal-term', ['userId' => $this->learner->getId()]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $values = $this->values('legal_accept');
        self::assertCount(1, $values);
        self::assertMatchesRegularExpression('/^97:'.$languageId.':\d{10}$/', $values[0]);
    }

    /**
     * @param array<string, int|string|null> $data
     */
    private function post(string $path, array $data): void
    {
        $this->client->request(
            'POST',
            $path,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            content: json_encode($data, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return list<string|null>
     */
    private function values(string $variable): array
    {
        $field = self::getContainer()->get(ExtraFieldRepository::class)->findByVariable(ExtraField::USER_FIELD_TYPE, $variable);
        self::assertNotNull($field, $variable);
        $values = [];
        foreach (self::getContainer()->get(ExtraFieldValuesRepository::class)->findBy(['field' => $field, 'itemId' => $this->learner->getId()]) as $value) {
            $values[] = $value->getFieldValue();
        }

        return $values;
    }

    private function runCommand(): string
    {
        $command = (new Application(self::$kernel))->find('app:process-user-data-requests');
        $tester = new CommandTester($command);
        $tester->execute(['--debug' => true]);

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
