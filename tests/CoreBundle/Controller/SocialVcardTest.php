<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The business card of a user.
 */
final class SocialVcardTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->owner = $this->createUser('card'.uniqid());
        $this->owner->setFirstname('José')->setLastname('Pérez')->setPhone('555 123')->setEmail('jose@example.com');
        $this->getEntityManager()->flush();
    }

    public function testDownloadsTheCard(): void
    {
        $this->showEmails('false');
        $this->client->loginUser($this->owner);
        $card = $this->card();

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'text/vcard; charset=utf-8');
        $this->assertResponseHeaderSame('Content-Disposition', 'attachment; filename="Jose-Perez.vcf"');
        $this->assertStringContainsString("N:Pérez;José;;;\r\nFN:José Pérez\r\n", $card);
        $this->assertStringContainsString('TEL;TYPE=CELL:555 123', $card);
        $this->assertStringNotContainsString('jose@example.com', $card);

        $this->showEmails('true');
        $this->assertStringContainsString('EMAIL:jose@example.com', $this->card());
    }

    public function testOnlyTheContactsAndTheAdministratorsGetIt(): void
    {
        $viewer = $this->createUser('viewer'.uniqid());
        $this->client->loginUser($viewer);
        $this->card();
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('', $this->profileLink(), 'The button is hidden too.');

        $em = $this->getEntityManager();
        $em->persist((new UserRelUser())
            ->setUser($em->getReference(User::class, $viewer->getId()))
            ->setFriend($em->getReference(User::class, $this->owner->getId()))
            ->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND));
        $em->flush();
        $this->card();
        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('/social-network/vcard/'.$this->owner->getId(), $this->profileLink());

        $this->client->loginUser($this->getAdmin());
        $this->card();
        $this->assertResponseIsSuccessful();
    }

    private function card(): string
    {
        $this->client->request('GET', '/social-network/vcard/'.$this->owner->getId());

        return (string) $this->client->getResponse()->getContent();
    }

    private function profileLink(): string
    {
        $this->client->request('GET', '/social-network/user-profile/'.$this->owner->getId());
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['vCardUserLink'];
    }

    private function showEmails(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('display.show_email_addresses', $value);
    }
}
