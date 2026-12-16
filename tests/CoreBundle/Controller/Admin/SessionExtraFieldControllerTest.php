<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionExtraFieldControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testSessionDefinitionsOptionsAndStoredValues(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $base = '/admin/session-extra-field-data';
        $query = '?cid=0&sid=0&gid=0';
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $manager = $this->createUser('qa05fields'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $student = $this->createUser('qa05student'.$suffix, '', '', 'ROLE_STUDENT');
            $session = $this->createSession('QA05I4 '.$suffix);
            $foreign = (new ExtraField())->setItemType(ExtraField::COURSE_FIELD_TYPE)->setVariable('qa05foreign_'.$suffix)->setValueType(1)->setDisplayText('Course-only field');
            $em->persist($foreign);
            $em->flush();
            // A real option belonging to another field must never be accepted.
            $foreignOption = (new ExtraFieldOptions())->setField($foreign)->setDisplayText('Foreign option')->setValue('foreign');
            $em->persist($foreignOption);
            $em->flush();
            $client->loginUser($admin);
            $request = static function (string $method, string $path, ?array $payload = null, array $headers = []) use ($client, $query, $server): array {
                $client->request($method, $path.$query, [], [], array_replace($server, $headers), null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));
                $response = $client->getResponse();

                return json_decode((string) $response->getContent(), true) ?? [];
            };
            $payload = ['displayText' => 'QA 05I4 department', 'variable' => 'qa05_department_'.$suffix, 'valueType' => 4, 'description' => '<p>Department</p>', 'helperText' => 'Choose a department', 'defaultValue' => '', 'fieldOrder' => 45, 'visibleToSelf' => true, 'visibleToOthers' => false, 'changeable' => true, 'filter' => true, 'possibleValues' => 'Sales;Support'];
            $created = $request('POST', $base.'/0', $payload);
            self::assertResponseStatusCodeSame(201);
            $id = (int) $created['id'];
            $detail = $request('GET', $base.'/'.$id);
            self::assertResponseIsSuccessful();
            self::assertSame($payload['variable'], $detail['field']['variable']);
            self::assertSame(45, $detail['field']['fieldOrder']);
            self::assertTrue($detail['field']['filter']);
            self::assertCount(2, $detail['options']);
            self::assertSame(['Sales', 'Support'], array_column($detail['options'], 'displayText'));
            $from = $detail['options'][0]['id'];
            $to = $detail['options'][1]['id'];
            // Use a configured non-default language, even if it is disabled in the test fixture.
            $language = $em->getRepository(Language::class)->createQueryBuilder('l')
                ->where('l.isocode <> :locale')->setParameter('locale', self::getContainer()->getParameter('locale'))
                ->orderBy('l.id', 'ASC')->setMaxResults(1)->getQuery()->getOneOrNullResult()
            ;
            self::assertInstanceOf(Language::class, $language);
            $languageId = $language->getId();
            $db->update('language', ['available' => 1], ['id' => $languageId]);
            $em->refresh($language);
            $translationPath = $base.'/'.$id.'/translations/0';
            $optionTranslationPath = $base.'/'.$id.'/translations/'.$from;
            $translation = $request('GET', $translationPath);
            self::assertResponseIsSuccessful();
            self::assertSame($payload['displayText'], $translation['displayText']);
            self::assertArrayHasKey($languageId, array_column($translation['translations'], null, 'id'));
            $translationPayload = ['revision' => $translation['revision'], 'translations' => [['id' => $languageId, 'value' => 'Translated department']]];
            $savedTranslation = $request('POST', $translationPath, $translationPayload);
            self::assertResponseIsSuccessful();
            self::assertSame('Translated department', array_column($savedTranslation['translations'], 'value', 'id')[$languageId]);
            $request('POST', $translationPath, $translationPayload);
            self::assertResponseStatusCodeSame(409);
            $request('POST', $translationPath, ['revision' => $savedTranslation['revision'], 'translations' => [['id' => $languageId, 'value' => '']]]);
            self::assertResponseIsSuccessful();
            $reloaded = $request('GET', $translationPath);
            self::assertSame('Translated department', array_column($reloaded['translations'], 'value', 'id')[$languageId]);
            $request('POST', $translationPath, ['revision' => $reloaded['revision'], 'translations' => [['id' => 0, 'value' => 'Invalid']]]);
            self::assertResponseStatusCodeSame(422);
            $request('POST', $translationPath, ['revision' => $reloaded['revision'], 'translations' => [['id' => $languageId, 'value' => 'No']]], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseStatusCodeSame(403);
            $optionTranslation = $request('GET', $optionTranslationPath);
            self::assertResponseIsSuccessful();
            $request('POST', $optionTranslationPath, ['revision' => $optionTranslation['revision'], 'translations' => [['id' => $languageId, 'value' => 'Translated sales']]]);
            self::assertResponseIsSuccessful();
            $reloadedOption = $request('GET', $optionTranslationPath);
            self::assertSame('Translated sales', array_column($reloadedOption['translations'], 'value', 'id')[$languageId]);
            self::assertSame('Sales', $reloadedOption['displayText']);
            $request('GET', $base.'/'.$id.'/translations/'.$foreignOption->getId());
            self::assertResponseStatusCodeSame(404);
            $request('GET', $base.'/'.$foreign->getId().'/translations/0');
            self::assertResponseStatusCodeSame(404);
            $client->loginUser($student);
            $request('GET', $translationPath);
            self::assertResponseStatusCodeSame(403);
            $request('POST', $translationPath, ['revision' => $reloaded['revision'], 'translations' => []]);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($admin);
            $workflowPath = $base.'/'.$id.'/workflow/'.STUDENT;
            $matrix = $request('GET', $workflowPath);
            self::assertResponseIsSuccessful();
            self::assertSame([], $matrix['transitions']);
            $transition = $from.':'.$to;
            $saved = $request('POST', $workflowPath, ['revision' => $matrix['revision'], 'transitions' => [$transition]]);
            self::assertResponseIsSuccessful();
            self::assertSame([$transition], $saved['transitions']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field_option_rel_field_option WHERE field_id = ? AND role_id = ? AND related_field_option_id = ? AND field_option_id = ?', [$id, STUDENT, $from, $to]));
            $trainerPath = $base.'/'.$id.'/workflow/'.COURSEMANAGER;
            $otherRole = $request('GET', $trainerPath);
            self::assertResponseIsSuccessful();
            self::assertSame([], $otherRole['transitions']);
            $trainerTransition = $to.':'.$from;
            $trainerSaved = $request('POST', $trainerPath, ['revision' => $otherRole['revision'], 'transitions' => [$trainerTransition]]);
            self::assertResponseIsSuccessful();
            self::assertSame([$trainerTransition], $trainerSaved['transitions']);
            $request('POST', $workflowPath, ['revision' => $matrix['revision'], 'transitions' => []]);
            self::assertResponseStatusCodeSame(409);
            $request('POST', $workflowPath, ['revision' => $saved['revision'], 'transitions' => [$from.':'.$foreignOption->getId()]]);
            self::assertResponseStatusCodeSame(422);
            $request('POST', $workflowPath, ['revision' => $saved['revision'], 'transitions' => []], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseStatusCodeSame(403);
            $request('GET', $base.'/'.$id.'/workflow/999');
            self::assertResponseStatusCodeSame(404);
            $request('GET', $base.'/'.$foreign->getId().'/workflow/'.STUDENT);
            self::assertResponseStatusCodeSame(404);
            $client->loginUser($student);
            $request('GET', $workflowPath);
            self::assertResponseStatusCodeSame(403);
            $request('POST', $workflowPath, ['revision' => $saved['revision'], 'transitions' => []]);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($admin);
            $cleared = $request('POST', $workflowPath, ['revision' => $saved['revision'], 'transitions' => []]);
            self::assertResponseIsSuccessful();
            self::assertSame([], $cleared['transitions']);
            $trainerMatrix = $request('GET', $trainerPath);
            self::assertSame([$trainerTransition], $trainerMatrix['transitions']);
            $request('POST', $trainerPath, ['revision' => $trainerMatrix['revision'], 'transitions' => []]);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field_option_rel_field_option WHERE field_id = ?', [$id]));
            $detail = $request('GET', $base.'/'.$id);
            $request('POST', $base.'/0', $payload);
            self::assertResponseStatusCodeSame(422);
            $request('GET', $base.'/'.$foreign->getId());
            self::assertResponseStatusCodeSame(404);
            $request('POST', $base.'/'.$foreign->getId(), $payload);
            self::assertResponseStatusCodeSame(404);
            $request('POST', $base.'/'.$id, $payload, ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseStatusCodeSame(403);
            $option = $request('POST', $base.'/'.$id.'/options/0', ['revision' => $detail['revision'], 'displayText' => 'Operations', 'value' => 'operations', 'optionOrder' => 3, 'priority' => '2', 'priorityMessage' => 'Info']);
            self::assertResponseStatusCodeSame(201);
            $updated = $request('GET', $base.'/'.$id);
            self::assertCount(3, $updated['options']);
            $request('POST', $base.'/'.$id, array_replace($payload, ['revision' => $detail['revision']]));
            self::assertResponseStatusCodeSame(409);
            $request('POST', $base.'/'.$id, array_replace($payload, ['revision' => $updated['revision'], 'helperText' => 'Updated help', 'fieldOrder' => 46]));
            self::assertResponseIsSuccessful();
            $definition = $request('GET', '/admin/session-add-data');
            self::assertResponseIsSuccessful();
            $fields = array_column($definition['extraFields']['fields'], null, 'variable');
            self::assertArrayHasKey($payload['variable'], $fields);
            self::assertSame('Updated help', $fields[$payload['variable']]['helperText']);
            $field = $em->find(ExtraField::class, $id);
            $value = (new ExtraFieldValues())->setField($field)->setItemId($session->getId())->setFieldValue('operations');
            $em->persist($value);
            $em->flush();
            $detail = $request('GET', $base.'/'.$id);
            self::assertSame(1, $detail['valueCount']);
            $request('POST', $base.'/'.$id.'/options/'.$option['id'].'/delete', ['revision' => $detail['revision'], 'confirmed' => true]);
            self::assertResponseStatusCodeSame(422);
            $request('POST', $base.'/'.$id, array_replace($payload, ['revision' => $detail['revision'], 'valueType' => 1]));
            self::assertResponseStatusCodeSame(422);
            $request('POST', $base.'/'.$id.'/delete', ['revision' => $detail['revision']]);
            self::assertResponseStatusCodeSame(422);
            foreach ([$manager, $student] as $user) {
                $client->loginUser($user);
                $request('GET', $base);
                self::assertResponseStatusCodeSame(403);
                $request('POST', $base.'/'.$id.'/delete', ['revision' => $detail['revision'], 'confirmed' => true]);
                self::assertResponseStatusCodeSame(403);
            }
            $client->loginUser($admin);
            $request('POST', $base.'/'.$id.'/delete', ['revision' => $detail['revision'], 'confirmed' => true]);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field WHERE id = ?', [$id]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field_values WHERE field_id = ?', [$id]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field_options WHERE field_id = ?', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field WHERE id = ?', [$foreign->getId()]));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
