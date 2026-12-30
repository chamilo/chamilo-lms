<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Fhaculty\Graph\Graph;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class CareerExtraFieldsControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testScopedExtraFieldsAndReadOnlyDiagram(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $settings = self::getContainer()->get(SettingsManager::class);
        $setting = 'session.allow_career_diagram';
        $original = $settings->getSetting($setting, true);
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $root = '/admin/career-management-data/careers';
        $get = static function (string $path) use ($client, $server, $root): array {
            $client->request('GET', $root.$path, [], [], $server);
            self::assertResponseIsSuccessful();

            return json_decode($client->getInternalResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        $post = static function (string $path, array $data, int $status = 200) use ($client, $server, $root): array {
            $client->request('POST', $root.$path, [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame($status);

            return json_decode($client->getInternalResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        $suffix = bin2hex(random_bytes(4));
        $textVariable = 'qa05careertext'.$suffix;
        $dateVariable = 'qa05careerdate'.$suffix;
        $db->beginTransaction();

        try {
            $settings->updateSetting($setting, 'true');
            $admin = $this->getAdmin();
            $manager = $this->createUser('qa05careerextra'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $managerId = (int) $manager->getId();
            $text = (new ExtraField())->setItemType(ExtraField::CAREER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXT)->setVariable($textVariable)->setDisplayText('QA text');
            $date = (new ExtraField())->setItemType(ExtraField::CAREER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_DATE)->setVariable($dateVariable)->setDisplayText('QA date');
            $other = (new ExtraField())->setItemType(ExtraField::SESSION_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXT)->setVariable($textVariable)->setDisplayText('QA unrelated field');
            $graphField = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => ExtraField::CAREER_FIELD_TYPE, 'variable' => 'career_diagram']);
            if (!$graphField instanceof ExtraField) {
                $graphField = (new ExtraField())->setItemType(ExtraField::CAREER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXTAREA)->setVariable('career_diagram')->setDisplayText('Career diagram');
                $em->persist($graphField);
            }
            foreach ([$text, $date, $other] as $field) {
                $em->persist($field);
            }
            $em->flush();
            $textId = (int) $text->getId();
            $dateId = (int) $date->getId();
            $otherId = (int) $other->getId();
            $graphId = (int) $graphField->getId();
            $client->loginUser($admin);
            $form = $get('/form/0');
            $defs = array_column($form['extraFields']['fields'], null, 'variable');
            self::assertArrayHasKey($textVariable, $defs);
            self::assertArrayHasKey($dateVariable, $defs);
            self::assertArrayNotHasKey('career_diagram', $defs);
            $fields = ['title' => 'QA05 extras '.$suffix, 'description' => '', 'status' => 1];
            $careerId = $post('/form/0', $fields + ['extraRevision' => $form['extraFields']['revision'], 'extraFields' => [$textVariable => 'Original', $dateVariable => '2026-11-27']], 201)['id'];
            $read = static fn (int $fieldId): mixed => $db->fetchOne('SELECT field_value FROM extra_field_values WHERE field_id = ? AND item_id = ?', [$fieldId, $careerId]);
            self::assertSame('Original', $read($textId));
            self::assertSame('2026-11-27', $read($dateId));
            $em->clear();
            $graph = new Graph();
            $vertex = $graph->createVertex(101);
            $vertex->setGroup(1);
            foreach (['graphviz.label' => 'QA course', 'DefinedColor' => '', 'Notes' => 'QA notes', 'Row' => '1', 'Column' => '1', 'Group' => '1:Year 1', 'SubGroup' => '', 'DrawArrowFrom' => '', 'Connections' => '', 'LinkedElement' => ''] as $name => $value) {
                $vertex->setAttribute($name, $value);
            }
            $serialized = serialize($graph);
            $em->persist((new ExtraFieldValues())->setField($em->find(ExtraField::class, $graphId))->setItemId($careerId)->setFieldValue($serialized));
            $em->persist((new ExtraFieldValues())->setField($em->find(ExtraField::class, $otherId))->setItemId($careerId)->setFieldValue('Unrelated'));
            $em->flush();
            $form = $get('/form/'.$careerId);
            $payload = [...$form['fields'], 'revision' => $form['revision'], 'extraRevision' => $form['extraFields']['revision']];
            $post('/form/'.$careerId, $payload + ['extraFields' => ['career_diagram' => 'corruption']], 422);
            $post('/form/'.$careerId, $payload + ['extraFields' => [$textVariable => 'Edited']]);
            self::assertSame('Edited', $read($textId));
            self::assertSame('2026-11-27', $read($dateId));
            self::assertSame($serialized, $read($graphId));
            self::assertSame('Unrelated', $read($otherId));
            $post('/form/'.$careerId, $payload + ['extraFields' => [$textVariable => 'Stale']], 409);
            $form = $get('/form/'.$careerId);
            $payload = [...$form['fields'], 'revision' => $form['revision'], 'extraRevision' => $form['extraFields']['revision']];
            $post('/form/'.$careerId, $payload + ['extraFields' => [$dateVariable => '']]);
            self::assertFalse($read($dateId));
            $diagram = $get('/diagram/'.$careerId);
            self::assertFalse($diagram['unavailable']);
            self::assertSame('QA course', $diagram['nodes'][0]['title']);
            self::assertSame($serialized, $read($graphId));
            $settings->updateSetting($setting, 'false');
            $client->request('GET', $root.'/diagram/'.$careerId, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $settings->updateSetting($setting, 'true');
            $em->clear();
            $client->loginUser($em->find(User::class, $managerId));
            $client->request('GET', $root.'/diagram/'.$careerId, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $root.'/form/'.$careerId, [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode($payload + ['extraFields' => [$textVariable => 'Denied']], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(403);
        } finally {
            $settings->updateSetting($setting, $original);
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
