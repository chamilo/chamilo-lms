<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Service\User\ProfileNotificationPreferences;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AccountNotificationPreferencesTest extends WebTestCase
{
    use ChamiloTestTrait;

    #[DataProvider('roles')]
    public function testProfilePreferencesRespectVisibilityAndPersistForCurrentUser(string $role): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());
        $previous = $settings->getSetting('profile.profile_fields_visibility', true);
        $settings->updateSetting('profile.profile_fields_visibility', '');
        $repo = self::getContainer()->get(ExtraFieldRepository::class);
        $fields = [];
        $original = [];

        try {
            foreach (ProfileNotificationPreferences::VARIABLES as $variable) {
                $field = $repo->findByVariable(ExtraField::USER_FIELD_TYPE, $variable);
                self::assertNotNull($field, 'The notification extra field must already exist.');
                $fields[$variable] = $field;
                $original[$variable] = [$field->isVisibleToSelf(), (bool) $field->isChangeable()];
            }
            $invitation = $fields['mail_notify_invitation']->setVisibleToSelf(true)->setChangeable(true);
            $message = $fields['mail_notify_message']->setVisibleToSelf(true)->setChangeable(false);
            $group = $fields['mail_notify_group_message']->setVisibleToSelf(false)->setChangeable(true);
            $user = $this->createUser('qa9033_'.bin2hex(random_bytes(5)), '', '', $role);
            self::assertNotNull($user);
            $other = $this->createUser('qa9033_other_'.bin2hex(random_bytes(5)));
            self::assertNotNull($other);
            $user->setStatus('ROLE_STUDENT' === $role ? 5 : 1);
            $uid = (int) $user->getId();
            $otherId = (int) $other->getId();
            foreach ([[$invitation, $uid, '0'], [$message, $uid, '8'], [$group, $uid, '1'], [$invitation, $otherId, '8']] as [$field, $itemId, $raw]) {
                $value = $em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $field, 'itemId' => $itemId]);
                $value ??= (new ExtraFieldValues())->setField($field)->setItemId($itemId);
                $em->persist($value->setFieldValue($raw));
            }
            $em->flush();
            $client->loginUser($user);
            $crawler = $client->request('GET', '/account/edit');
            self::assertResponseIsSuccessful();
            self::assertSame('0', $crawler->filter('#profile_mail_notify_invitation option[selected]')->attr('value'));
            self::assertSame('8', $crawler->filter('#profile_mail_notify_message option[selected]')->attr('value'));
            self::assertSelectorExists('#profile_mail_notify_message[disabled]');
            self::assertSelectorNotExists('#profile_mail_notify_group_message');

            $client->submitForm('Update profile', ['profile[mail_notify_invitation]' => '1']);
            self::assertResponseRedirects('/account/home');
            $crawler = $client->request('GET', '/account/edit');
            self::assertResponseIsSuccessful();
            self::assertSame('1', $crawler->filter('#profile_mail_notify_invitation option[selected]')->attr('value'));
            $connection = $this->getEntityManager()->getConnection();
            $read = static fn (int $fieldId, int $itemId) => $connection->fetchOne(
                'SELECT field_value FROM extra_field_values WHERE field_id = ? AND item_id = ?',
                [$fieldId, $itemId]
            );
            self::assertSame('1', $read((int) $invitation->getId(), $uid));
            self::assertSame('8', $read((int) $message->getId(), $uid));
            self::assertSame('8', $read((int) $invitation->getId(), $otherId));

            // Bypass the browser's choice/disabled-field restrictions with raw form data.
            $params = $crawler->selectButton('Update profile')->form()->getPhpValues();
            $params['profile']['mail_notify_invitation'] = '999';
            $params['profile']['mail_notify_message'] = '0';
            $params['profile']['mail_notify_group_message'] = '0';
            $client->request('POST', '/account/edit', $params);
            self::assertFalse($client->getResponse()->isRedirection());
            self::assertSame('1', $read((int) $invitation->getId(), $uid));
            self::assertSame('8', $read((int) $message->getId(), $uid));
            self::assertSame('1', $read((int) $group->getId(), $uid));
        } finally {
            $em = $this->getEntityManager();
            foreach ($original as $variable => [$visible, $editable]) {
                $field = $em->find(ExtraField::class, $fields[$variable]->getId());
                $field?->setVisibleToSelf($visible)->setChangeable($editable);
            }
            $em->flush();
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->setUrl($this->getAccessUrl());
            $settings->updateSetting('profile.profile_fields_visibility', $previous ?? '');
        }
    }

    public static function roles(): iterable
    {
        yield 'learner' => ['ROLE_STUDENT'];

        yield 'teacher' => ['ROLE_TEACHER'];
    }
}
