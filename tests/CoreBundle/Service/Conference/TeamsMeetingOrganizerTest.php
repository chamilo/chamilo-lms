<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Conference;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AzureAuthenticatorHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Service\Conference\TeamsMeetingApplicationService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A Teams meeting is created in the organizer's Microsoft account with application permissions, so the organizer
 * address must not be one the user can simply type in their profile.
 */
final class TeamsMeetingOrganizerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSelfEditableProfileEmailIsNotTrusted(): void
    {
        $this->setChangeableOptions('name,email');

        $this->expectException(AccessDeniedHttpException::class);
        $this->organizerOf($this->createUser('teams_org_'.uniqid()));
    }

    public function testEmailRecordedByMicrosoftSignInIsUsed(): void
    {
        $this->setChangeableOptions('name,email');
        $user = $this->createUser('teams_org_'.uniqid());

        $container = self::getContainer();
        $field = $this->getEntityManager()->getRepository(ExtraField::class)->findOneBy([
            'variable' => AzureAuthenticatorHelper::EXTRA_FIELD_ORGANISATION_EMAIL,
            'itemType' => ExtraField::USER_FIELD_TYPE,
        ]);
        $this->assertNotNull($field);
        $container->get(ExtraFieldValuesRepository::class)->updateItemData($field, $user, 'tenant@example.com');

        $this->assertSame('tenant@example.com', $this->organizerOf($user));
    }

    public function testProfileEmailIsTrustedWhenUsersCannotChangeIt(): void
    {
        $this->setChangeableOptions('name');
        $user = $this->createUser('teams_org_'.uniqid());

        $this->assertSame($user->getEmail(), $this->organizerOf($user));
    }

    public function testUserCannotPatchTheirEmailWhenItIsNotChangeable(): void
    {
        $user = $this->createUser('teams_org_'.uniqid());
        $token = $this->getUserTokenFromUser($user);
        $patch = fn (string $email) => $this->createClientWithCredentials($token)->request(
            'PATCH',
            '/api/users/'.$user->getId(),
            ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['email' => $email]],
        );

        // Otherwise the API refuses the change for another reason: only the profile page can ask for the password.
        self::getContainer()->get(SettingsManager::class)->updateSetting('profile.allow_users_to_change_email_with_no_password', 'true');

        $this->setChangeableOptions('name');
        $patch('someone.else@example.com');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->setChangeableOptions('name,email');
        $patch('own.new@example.com');
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    private function organizerOf(User $user): string
    {
        self::getContainer()->get('security.token_storage')
            ->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()))
        ;
        $service = self::getContainer()->get(TeamsMeetingApplicationService::class);

        return (new ReflectionMethod($service, 'normalizeOrganizer'))->invoke($service, $user);
    }

    private function setChangeableOptions(string $options): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('profile.changeable_options', explode(',', $options));
    }
}
