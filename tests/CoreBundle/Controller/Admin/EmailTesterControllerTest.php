<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Helpers\ThemeHelper;
use Chamilo\CoreBundle\Service\Mailer\MassMailingTransportSelector;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use const JSON_THROW_ON_ERROR;

final class EmailTesterControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    #[DataProvider('deliveryCases')]
    public function testDeliveryFeedbackWithoutSendingRealEmail(string $dsn, bool $fail, string $flashType, string $message): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $settings = $container->get(SettingsManager::class);
        $portal = $this->getAccessUrl();
        self::assertNotNull($portal);
        $settings->setUrl($portal);
        $previousSender = $settings->getSetting('mail.mailer_from_email', true);
        $selectorSettings = $this->createStub(SettingsManager::class);
        $selectorSettings->method('getSetting')->willReturnCallback(static fn (string $name): string => 'mail.mailer_dsn' === $name ? $dsn : '');
        $selector = new MassMailingTransportSelector($selectorSettings);
        $mailer = $this->createMock(MailerInterface::class);
        $expectation = $mailer->expects('null://null' === $dsn ? self::never() : self::once())->method('send');
        if ($fail) {
            $expectation->willThrowException(new TransportException('Simulated transport failure'));
        }

        // Replace the actual helper with one that cannot open a network transport.
        $container->set(MassMailingTransportSelector::class, $selector);
        $container->set(MailHelper::class, new MailHelper(
            $mailer,
            $this->createStub(BodyRendererInterface::class),
            $container->get(ThemeHelper::class),
            $container->get(ValidatorInterface::class),
            $settings,
            $selector,
            $container->get('translator'),
        ));

        try {
            $settings->updateSetting('mail.mailer_from_email', 'qa08c-sender@example.test');
            $client->loginUser($this->getAdmin());
            $crawler = $client->request('GET', '/admin/email_tester');
            self::assertResponseIsSuccessful();
            self::assertSame('null://null' === $dsn ? 'false' : 'true', $crawler->filter('[data-testid="email-tester-transport"]')->attr('data-configured'));
            self::assertStringNotContainsString('qa08c-secret', $crawler->filter('#sectionMainContent')->html());
            $form = $crawler->filter('form[data-testid="email-tester-form"]')->form([
                'test_email[destination]' => 'qa08c-recipient@example.test',
                'test_email[subject]' => 'QA08C email tester',
                'test_email[content]' => 'A message for the mocked mailer.',
            ]);
            $client->submit($form, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            self::assertResponseRedirects('/admin/email_tester', 303);
            $crawler = $client->followRedirect();
            self::assertResponseIsSuccessful();
            $flashes = json_decode((string) $crawler->filter('#app')->attr('data-flashes'), true, 512, JSON_THROW_ON_ERROR);
            self::assertContains($container->get(TranslatorInterface::class)->trans($message), $flashes[$flashType] ?? []);
            if ('error' === $flashType) {
                self::assertArrayNotHasKey('success', $flashes);
            }
        } finally {
            $settings->setUrl($portal);
            $settings->updateSetting('mail.mailer_from_email', $previousSender ?? '');
        }
    }

    public static function deliveryCases(): iterable
    {
        yield 'disabled transport' => ['null://null', false, 'error', 'E-mail settings need to be configured'];

        yield 'transport failure' => ['smtp://qa08c:qa08c-secret@example.test', true, 'error', 'The test email could not be sent. Check the e-mail settings and server logs.'];

        yield 'accepted message' => ['smtp://qa08c:qa08c-secret@example.test', false, 'success', 'The mailer accepted the test email. Check the destination mailbox to confirm delivery.'];
    }
}
