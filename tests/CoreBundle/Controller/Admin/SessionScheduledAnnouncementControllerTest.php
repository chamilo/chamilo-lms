<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionScheduledAnnouncementControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testSchedulesAreManagedInTheAuthorizedSessionOnly(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $db = $this->getEntityManager()->getConnection();
        $setting = ['access_url' => $portal->getId(), 'category' => 'announcement', 'variable' => 'allow_scheduled_announcements'];
        $em = $this->getEntityManager();
        $originalName = 'qa-announcement-'.bin2hex(random_bytes(12)).'.txt';
        $temporaryPaths = [];
        $db->beginTransaction();

        try {
            $attachmentField = $em->getRepository(ExtraField::class)->findOneBy([
                'itemType' => ExtraField::SCHEDULED_ANNOUNCEMENT,
                'variable' => 'attachment',
            ]);
            if (null === $attachmentField) {
                $attachmentField = (new ExtraField())->setItemType(ExtraField::SCHEDULED_ANNOUNCEMENT)
                    ->setVariable('attachment')->setDisplayText('Attachment')->setValueType(ExtraField::FIELD_TYPE_FILE)
                ;
                $em->persist($attachmentField);
            }
            self::assertSame(ExtraField::FIELD_TYPE_FILE, $attachmentField->getValueType());
            $em->flush();
            $attachmentFieldId = $attachmentField->getId();
            $db->update('settings', ['selected_value' => 'true'], $setting);
            $db->update('settings', ['selected_value' => 'false'], ['access_url' => $portal->getId(), 'category' => 'session', 'variable' => 'allow_session_admins_to_manage_all_sessions']);
            $session = $this->createSession('QA B33 V2 duration');
            $session->setDuration(30)->setAccessStartDate(null)->setAccessEndDate(null);
            $fixed = $this->createSession('QA B33 V2 fixed');
            $fixed->setDuration(0)->setAccessStartDate(new DateTime('2099-01-01 UTC'))->setAccessEndDate(new DateTime('2099-02-01 UTC'));
            $this->getEntityManager()->flush();
            $sessionId = $session->getId();
            $fixedId = $fixed->getId();
            $base = '/admin/session-announcements-data/'.$sessionId;
            $fixedBase = '/admin/session-announcements-data/'.$fixedId;
            $client->loginUser($this->getAdmin());
            $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
            if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
                $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
                if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                    $server['HTTPS'] = 'on';
                }
            }
            $client->request('GET', $base, [], [], $server);
            self::assertResponseIsSuccessful();
            $payload = ['mode' => 'enrollment', 'days' => '0', 'subject' => 'Welcome', 'message' => '<p>Welcome</p>'];
            $client->request('POST', $base, $payload, [], $server);
            self::assertResponseStatusCodeSame(201);
            $id = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM relative_scheduled_announcement WHERE announcement_id = ?', [$id]));
            $client->request('POST', $fixedBase.'/'.$id, $payload, [], $server);
            self::assertResponseStatusCodeSame(400); // Enrollment schedules are not valid for fixed sessions.
            $client->request('DELETE', $fixedBase.'/'.$id, [], [], $server);
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', $base.'/'.$id, array_replace($payload, ['subject' => 'Updated']), [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame('Updated', $db->fetchOne('SELECT subject FROM scheduled_announcements WHERE id = ?', [$id]));
            $client->request('POST', $base, array_replace($payload, ['days' => '31']), [], $server);
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', $fixedBase, ['mode' => 'session', 'reference' => 'start', 'direction' => 'after', 'days' => '2', 'subject' => 'Fixed', 'message' => '<p>Fixed</p>'], [], $server);
            self::assertResponseStatusCodeSame(201);
            $fixedAnnouncement = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            self::assertSame('2099-01-03 00:00:00', $db->fetchOne('SELECT date FROM scheduled_announcements WHERE id = ?', [$fixedAnnouncement]));
            $client->request('POST', $fixedBase.'/'.$id, ['mode' => 'fixed', 'date' => '2099-01-02T00:00:00Z', 'subject' => 'Foreign', 'message' => '<p>Foreign</p>'], [], $server);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $base, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([$id], array_column($data['items'], 'id'));
            $client->request('DELETE', $base.'/'.$id, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM relative_scheduled_announcement WHERE announcement_id = ?', [$id]));
            // The same client filename must never overwrite another announcement's contents.
            $upload = static function (string $content) use ($originalName, &$temporaryPaths): UploadedFile {
                $path = tempnam(sys_get_temp_dir(), 'qa-announcement-');
                self::assertNotFalse($path);
                $temporaryPaths[] = $path;
                self::assertSame(\strlen($content), file_put_contents($path, $content));

                return new UploadedFile($path, $originalName, 'text/plain', null, true);
            };
            $fixedPayload = ['mode' => 'fixed', 'date' => '2099-01-03T00:00:00Z', 'subject' => 'Attachment regression', 'message' => '<p>Attachment regression</p>'];
            $firstContent = 'First announcement attachment: original content.';
            $secondContent = 'Second announcement attachment: different content.';
            $replacementContent = 'Replacement for the first announcement attachment.';
            $client->request('POST', $fixedBase.'/'.$fixedAnnouncement, $fixedPayload, ['attachment' => $upload($firstContent)], $server);
            self::assertResponseIsSuccessful();
            $client->request('POST', $fixedBase, $fixedPayload, ['attachment' => $upload($secondContent)], $server);
            self::assertResponseStatusCodeSame(201);
            $secondId = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            $repository = self::getContainer()->get(AssetRepository::class);
            $filesystem = $repository->getFileSystem();
            $storedPath = static function (int $announcementId) use ($em, $repository, $attachmentFieldId): string {
                $em->clear();
                $value = $em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $attachmentFieldId, 'itemId' => $announcementId]);
                self::assertNotNull($value?->getAsset());
                $path = (string) $repository->getStorage()->resolveUri($value->getAsset());
                self::assertNotSame('', $path);

                return $path;
            };
            $firstPath = $storedPath($fixedAnnouncement);
            $secondPath = $storedPath($secondId);
            self::assertNotSame($firstPath, $secondPath);
            self::assertSame($firstContent, $filesystem->read($firstPath));
            self::assertSame($secondContent, $filesystem->read($secondPath));
            $client->request('GET', $fixedBase, [], [], $server);
            self::assertResponseIsSuccessful();
            $items = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], null, 'id');
            self::assertSame($originalName, $items[$fixedAnnouncement]['attachment']['name']);
            self::assertSame($originalName, $items[$secondId]['attachment']['name']);
            self::assertNotSame($items[$fixedAnnouncement]['attachment']['url'], $items[$secondId]['attachment']['url']);
            $client->request('POST', $fixedBase.'/'.$fixedAnnouncement, $fixedPayload, ['attachment' => $upload($replacementContent)], $server);
            self::assertResponseIsSuccessful();
            $replacementPath = $storedPath($fixedAnnouncement);
            self::assertNotSame($firstPath, $replacementPath);
            self::assertNotSame($secondPath, $replacementPath);
            self::assertSame($replacementContent, $filesystem->read($replacementPath));
            self::assertSame($secondContent, $filesystem->read($secondPath));
            $client->request('POST', $fixedBase.'/'.$fixedAnnouncement, $fixedPayload + ['removeAttachment' => '1'], [], $server);
            self::assertResponseIsSuccessful();
            $client->request('GET', $fixedBase, [], [], $server);
            self::assertResponseIsSuccessful();
            $items = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], null, 'id');
            self::assertNull($items[$fixedAnnouncement]['attachment']);
            self::assertSame($originalName, $items[$secondId]['attachment']['name']);
            self::assertSame($secondContent, $filesystem->read($secondPath));
            $manager = $this->createUser('b33_v2_manager', '', '', 'ROLE_SESSION_MANAGER');
            $client->loginUser($manager);
            $client->request('GET', $base, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $student = $this->createUser('b33_v2_student', '', '', 'ROLE_STUDENT');
            $client->loginUser($student);
            $client->request('GET', $base, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $base.'/run', [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            try {
                // The database transaction does not roll back Flysystem writes.
                // Clean only files bearing this run's unpredictable original filename.
                $em->clear();
                $repository = self::getContainer()->get(AssetRepository::class);
                foreach ($repository->findBy(['category' => Asset::EXTRA_FIELD, 'originalName' => $originalName]) as $asset) {
                    $title = $asset->getTitle() ?? '';
                    if ($title !== $originalName && $title !== $asset->getId()->toRfc4122().'-'.$originalName) {
                        continue;
                    }
                    $path = (string) $repository->getStorage()->resolveUri($asset);
                    if ('' !== $path && $repository->getFileSystem()->fileExists($path)) {
                        $repository->getFileSystem()->delete($path);
                    }
                }
            } finally {
                if ($db->isTransactionActive()) {
                    $db->rollBack();
                }
                $em->clear();
                foreach ($temporaryPaths as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        }
    }
}
