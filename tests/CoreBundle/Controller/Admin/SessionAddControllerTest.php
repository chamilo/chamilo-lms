<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionAddControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCreationAndAuthorization(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $db = $this->getEntityManager()->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $teacher = $this->createUser('qa05teacher'.$suffix, '', '', 'ROLE_TEACHER');
            $manager = $this->createUser('qa05manager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $client->loginUser($admin);
            $client->request('GET', '/admin/session-add-data?cid=0&sid=0&gid=0', [], [], $server);
            self::assertResponseIsSuccessful();
            $options = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($options['extraFields']['legacyRequired']);
            $path = '/admin/session-add-action?cid=0&sid=0&gid=0';
            $payload = ['title' => 'QA 05A1 dates '.$suffix, 'access_mode' => 'dates', 'access_start_date' => '2099-01-01T09:00', 'access_end_date' => '2099-01-30T09:00', 'coach_ids' => [(string) $teacher->getId()]];
            $client->request('POST', $path, $payload, [], $server);
            self::assertResponseStatusCodeSame(201);
            $id = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame($payload['title'], $db->fetchOne('SELECT title FROM session WHERE id = ?', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE id = ? AND access_start_date < access_end_date', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM access_url_rel_session WHERE session_id = ? AND access_url_id = ?', [$id, $portal->getId()]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $teacher->getId(), Session::GENERAL_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $admin->getId(), Session::SESSION_ADMIN]));
            $client->request('POST', $path, $payload, [], $server);
            self::assertResponseStatusCodeSame(400);
            $payload = ['title' => 'QA 05A1 duration '.$suffix, 'access_mode' => 'duration', 'duration' => '30'];
            $client->request('POST', $path, $payload, [], $server);
            self::assertResponseStatusCodeSame(201);
            $id = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE id = ? AND duration = 30 AND access_start_date IS NULL AND access_end_date IS NULL AND display_start_date IS NULL AND display_end_date IS NULL AND coach_access_start_date IS NULL AND coach_access_end_date IS NULL', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $admin->getId(), Session::GENERAL_COACH]));
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting('session.enable_auto_reinscription', 'true');
            $settings->updateSetting('session.enable_session_replication', 'true');
            $client->request('POST', $path, array_replace($payload, [
                'title' => 'QA 05A1 replication '.$suffix,
                'days_to_reinscription' => '5',
                'days_to_new_repetition' => '7',
                'validity_in_days' => '60',
                'last_repetition' => '1',
            ]), [], $server);
            self::assertResponseStatusCodeSame(201);
            $repeatedId = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE id = ? AND days_to_reinscription = 5 AND days_to_new_repetition = 7 AND validity_in_days = 60 AND last_repetition = 1', [$repeatedId]));
            $client->request('POST', $path, ['title' => 'Invalid '.$suffix, 'access_mode' => 'duration', 'duration' => '0'], [], $server);
            self::assertResponseStatusCodeSame(400);
            $client->loginUser($manager);
            $client->request('GET', '/admin/session-add-data?cid=0&sid=0&gid=0', [], [], $server);
            self::assertResponseIsSuccessful();
            $client->request('POST', $path, ['title' => 'QA 05A1 manager '.$suffix, 'access_mode' => 'duration', 'duration' => '15', 'coach_ids' => [(string) $manager->getId()]], [], $server);
            self::assertResponseStatusCodeSame(201);
            $managerSession = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$managerSession, $manager->getId(), Session::SESSION_ADMIN]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$managerSession, $manager->getId(), Session::GENERAL_COACH]));
            $client->loginUser($teacher);
            $client->request('GET', '/admin/session-add-data?cid=0&sid=0&gid=0', [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $path, $payload, [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    public function testTheExtraFieldsOfTheFormAreExplainedAndTheRetiredOnesAreGone(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());

        $client->request('GET', '/admin/session-add-data');

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $fields = array_column($data['extraFields']['fields'], null, 'variable');
        self::assertSame('Show this session folded by default in the classic course list.', $fields['collapsed']['helperText']);
        self::assertArrayNotHasKey('image', $fields);
        self::assertArrayNotHasKey('session_career', $fields);
    }

    public function testCreationWithPictureKeepsAuthenticatedSession(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(8));
        $title = 'QA session picture '.$suffix;
        $copyTitle = $title.' template';
        $withoutPictureTitle = $title.' no picture';
        $tagVariable = 'qa_session_tags_'.$suffix;
        $fileVariable = 'qa_session_file_'.$suffix;
        $path = tempnam(sys_get_temp_dir(), 'qa-session-picture-');
        self::assertIsString($path);
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAEAAAAAwCAIAAAAuKetIAAAAU0lEQVR4nO3PQQ3AIADAQEAIOhGGwIngcVnSU9DOfe74s6UDXjWgNaA1oDWgNaA1oDWgNaA1oDWgNaA1oDWgNaA1oDWgNaA1oDWgNaA1oDWgNaB9kwEBqodhIiAAAAAASUVORK5CYII=', true));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $tagField = (new ExtraField())->setItemType(ExtraField::SESSION_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TAG)
                ->setVariable($tagVariable)->setDisplayText('QA tags')->setVisibleToSelf(true)->setChangeable(true)
            ;
            $emptyFile = (new ExtraField())->setItemType(ExtraField::SESSION_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_FILE)
                ->setVariable($fileVariable)->setDisplayText('QA empty file')->setVisibleToSelf(true)->setChangeable(true)
            ;
            $em->persist($tagField);
            $em->persist($emptyFile);
            $em->flush();
            $tagId = (int) $tagField->getId();
            $client->loginUser($admin);
            $client->request('GET', '/admin/session-add-data?cid=0&sid=0&gid=0', [], [], $server);
            self::assertResponseIsSuccessful();
            $payload = [
                'title' => $title,
                'access_mode' => 'duration',
                'duration' => '15',
                'coach_ids' => [(string) $admin->getId()],
                'extra_'.$tagVariable => ['alpha', 'beta'],
            ];
            $client->request('POST', '/admin/session-add-action?cid=0&sid=0&gid=0', $payload, [
                'picture' => new UploadedFile($path, 'qa-picture.png', 'image/png', null, true),
            ], $server);
            self::assertResponseStatusCodeSame(201);
            $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('warning', $result);
            $id = (int) $result['id'];
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE title = ?', [$title]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE id = ? AND image_id IS NOT NULL', [$id]));
            // A subsequent authenticated request must also work with the stored picture.
            $client->request('GET', '/admin/session-edit-data/'.$id.'?cid=0&sid=0&gid=0', [], [], $server);
            self::assertResponseIsSuccessful();
            $state = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertNotEmpty($state['pictureUrl']);
            $client->request('GET', '/admin/session-add-template-data/'.$id.'?cid=0&sid=0&gid=0', [], [], $server);
            self::assertResponseIsSuccessful();
            $template = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($template['legacyRequired']);
            self::assertSame($state['pictureUrl'], $template['pictureUrl']);
            self::assertSame('15', $template['fields']['duration']);
            $fields = array_column($template['extraFields']['fields'], null, 'variable');
            self::assertSame(['alpha', 'beta'], $fields[$tagVariable]['initialValue']);
            self::assertSame('', $fields[$fileVariable]['initialValue']);
            $client->request('POST', '/admin/session-add-action?cid=0&sid=0&gid=0', array_replace($payload, [
                'title' => $copyTitle, 'template_id' => (string) $id,
            ]), [], $server);
            self::assertResponseStatusCodeSame(201);
            $copy = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('warning', $copy);
            $copyId = (int) $copy['id'];
            $em->clear();
            $sourceAsset = $em->find(Session::class, $id)?->getImage();
            $copiedAsset = $em->find(Session::class, $copyId)?->getImage();
            self::assertNotNull($sourceAsset);
            self::assertNotNull($copiedAsset);
            self::assertNotSame($sourceAsset->getId()->toRfc4122(), $copiedAsset->getId()->toRfc4122());
            self::assertNotSame($sourceAsset->getTitle(), $copiedAsset->getTitle());
            $repository = self::getContainer()->get(AssetRepository::class);
            $sourcePath = (string) $repository->getStorage()->resolveUri($sourceAsset);
            $copyPath = (string) $repository->getStorage()->resolveUri($copiedAsset);
            self::assertNotSame($sourcePath, $copyPath);
            self::assertTrue($repository->getFileSystem()->fileExists($sourcePath));
            self::assertTrue($repository->getFileSystem()->fileExists($copyPath));
            self::assertSame($repository->getFileSystem()->read($sourcePath), $repository->getFileSystem()->read($copyPath));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field_rel_tag WHERE field_id = ? AND item_id = ?', [$tagId, $copyId]));
            $client->request('POST', '/admin/session-add-action?cid=0&sid=0&gid=0', array_replace($payload, [
                'title' => $withoutPictureTitle, 'template_id' => (string) $id, 'delete_picture' => '1',
            ]), [], $server);
            self::assertResponseStatusCodeSame(201);
            $withoutPicture = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('warning', $withoutPicture);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE id = ? AND image_id IS NULL', [(int) $withoutPicture['id']]));
            self::assertTrue($repository->getFileSystem()->fileExists($sourcePath));
        } finally {
            try {
                // Rollback does not remove uploaded files. Clean only this test's unique assets.
                foreach ([$title, $copyTitle, $withoutPictureTitle] as $sessionTitle) {
                    $id = $db->fetchOne('SELECT id FROM session WHERE title = ?', [$sessionTitle]);
                    if (false === $id) {
                        continue;
                    }
                    $session = $em->find(Session::class, (int) $id);
                    $asset = $session?->getImage();
                    if (null !== $asset && preg_match('/^session-picture-[a-f0-9]{32}\.png$/D', $asset->getTitle() ?? '')) {
                        $repository = self::getContainer()->get(AssetRepository::class);
                        $storedPath = (string) $repository->getStorage()->resolveUri($asset);
                        if ('' !== $storedPath && $repository->getFileSystem()->fileExists($storedPath)) {
                            $repository->getFileSystem()->delete($storedPath);
                        }
                    }
                }
            } finally {
                if ($db->isTransactionActive()) {
                    $db->rollBack();
                }
                $em->clear();
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
