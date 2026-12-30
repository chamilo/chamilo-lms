<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use UserManager;

/**
 * The login page keeps a student out until the Terms and Conditions are accepted: /api/authentication_token must not
 * be a way around it.
 */
final class ApiLoginTermsAndConditionsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testStudentWithPendingTermsGetsNoToken(): void
    {
        $username = 'api_terms_'.uniqid();
        $this->createUser($username, role: 'ROLE_STUDENT');
        $this->publishTerms();

        $this->requestToken($username);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testTeacherStillGetsAToken(): void
    {
        $username = 'api_terms_teacher_'.uniqid();
        $this->createUser($username, role: 'ROLE_TEACHER');
        $this->publishTerms();

        $this->requestToken($username);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testStudentGetsATokenOnceTheTermsAreAccepted(): void
    {
        $username = 'api_terms_accepted_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_STUDENT');
        $legal = $this->publishTerms();

        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        UserManager::update_extra_field_value(
            $user->getId(),
            'legal_accept',
            $legal->getVersion().':'.$legal->getLanguageId().':'.time()
        );

        $this->requestToken($username);
        $this->assertResponseStatusCodeSame(200);
    }

    private function publishTerms(): Legal
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('registration.allow_terms_conditions', 'true');
        $settings->updateSetting('workflows.load_term_conditions_section', 'login');

        $language = $this->getEntityManager()->getRepository(Language::class)->findOneBy(['isocode' => 'en_US']);
        self::assertNotNull($language);

        $legal = (new Legal())
            ->setLanguageId((int) $language->getId())
            ->setVersion(1000)
            ->setType(0)
            ->setChanges('')
            ->setDate(time())
            ->setContent('<p>Terms</p>')
        ;
        $this->getEntityManager()->persist($legal);
        $this->getEntityManager()->flush();

        return $legal;
    }

    private function requestToken(string $username): void
    {
        self::createClient()->request('POST', '/api/authentication_token', [
            'json' => ['username' => $username, 'password' => $username],
        ]);
    }
}
