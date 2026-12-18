<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionExtraFileControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCreateCopyReplaceRemoveAndDownload(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $assets = self::getContainer()->get(AssetRepository::class);
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(8));
        $temp = [];
        $storedPaths = [];
        $fields = [];
        $makeUpload = static function (string $content, string $name, string $mime) use (&$temp): UploadedFile {
            $path = tempnam(sys_get_temp_dir(), 'qa-session-extra-');
            self::assertIsString($path);
            $temp[] = $path;
            file_put_contents($path, $content);

            return new UploadedFile($path, $name, $mime, null, true);
        };
        $data = static fn (): array => json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $pathFor = static function (int $sessionId, int $fieldId) use ($em, $assets, &$storedPaths): string {
            $em->clear();
            $row = $em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $fieldId, 'itemId' => $sessionId]);
            self::assertNotNull($row?->getAsset());
            $asset = $row->getAsset();
            self::assertMatchesRegularExpression('/^session-extra-[a-f0-9]{32}\.(txt|png)$/D', $asset->getTitle() ?? '');
            $path = (string) $assets->getStorage()->resolveUri($asset);
            self::assertNotSame('', $path);
            $storedPaths[$path] = true;
            self::assertTrue($assets->getFileSystem()->fileExists($path));

            return $path;
        };
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $adminId = (int) $admin->getId();
            $learner = $this->createUser('qaextra'.$suffix, '', '', 'ROLE_STUDENT');
            $learnerId = (int) $learner->getId();
            foreach (['a' => ExtraField::FIELD_TYPE_FILE, 'b' => ExtraField::FIELD_TYPE_FILE, 'img' => ExtraField::FIELD_TYPE_FILE_IMAGE] as $key => $type) {
                $variable = 'qa_extra_'.$key.'_'.$suffix;
                $field = (new ExtraField())->setItemType(ExtraField::SESSION_FIELD_TYPE)->setVariable($variable)
                    ->setValueType($type)->setDisplayText('QA extra '.$key)->setVisibleToSelf(true)->setChangeable(true)
                ;
                $em->persist($field);
                $em->flush();
                $fields[$key] = ['id' => (int) $field->getId(), 'variable' => $variable];
            }
            $a = 'extra_'.$fields['a']['variable'];
            $b = 'extra_'.$fields['b']['variable'];
            $img = 'extra_'.$fields['img']['variable'];
            $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAEAAAAAwCAIAAAAuKetIAAAAU0lEQVR4nO3PQQ3AIADAQEAIOhGGwIngcVnSU9DOfe74s6UDXjWgNaA1oDWgNaA1oDWgNaA1oDWgNaA1oDWgNaB9kwEBqodhIiAAAAAASUVORK5CYII=', true);
            $contentA = "First independent document.\n";
            $contentB = "Second independent document.\n";
            $replacement = "Replacement document.\n";
            $client->loginUser($admin);
            $query = '?cid=0&sid=0&gid=0';
            $create = '/admin/session-add-action'.$query;
            $payload = ['title' => 'QA extra source '.$suffix, 'access_mode' => 'duration', 'duration' => '15', 'coach_ids' => [(string) $adminId]];
            $client->request('POST', $create, $payload, [$a => $makeUpload($image, 'wrong.txt', 'text/plain')], $server);
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', $create, $payload, [
                $a => $makeUpload($contentA, 'same.txt', 'text/plain'),
                $b => $makeUpload($contentB, 'same.txt', 'text/plain'),
                $img => $makeUpload($image, 'picture.png', 'image/png'),
            ], $server);
            self::assertResponseStatusCodeSame(201);
            $source = $data()['id'];
            $sourceA = $pathFor($source, $fields['a']['id']);
            $sourceB = $pathFor($source, $fields['b']['id']);
            $sourceImage = $pathFor($source, $fields['img']['id']);
            self::assertNotSame($sourceA, $sourceB);
            self::assertSame($contentA, $assets->getFileSystem()->read($sourceA));
            self::assertSame($contentB, $assets->getFileSystem()->read($sourceB));
            $client->request('GET', '/admin/session-add-template-data/'.$source.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $template = $data();
            self::assertFalse($template['legacyRequired']);
            $definitions = array_column($template['extraFields']['fields'], null, 'variable');
            self::assertSame('same.txt', $definitions[$fields['a']['variable']]['fileName']);
            $download = $definitions[$fields['a']['variable']]['initialValue'];
            $client->request('GET', $download.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame($contentA, $client->getResponse()->getContent());
            self::assertStringContainsString('attachment', $client->getResponse()->headers->get('Content-Disposition') ?? '');
            $client->request('GET', $definitions[$fields['img']['variable']]['initialValue'].$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame('image/png', $client->getResponse()->headers->get('Content-Type'));
            $client->request('POST', $create, array_replace($payload, ['title' => 'QA extra copy '.$suffix, 'template_id' => (string) $source, $b.'_remove' => '1']), [], $server);
            self::assertResponseStatusCodeSame(201);
            $copy = $data()['id'];
            $copyA = $pathFor($copy, $fields['a']['id']);
            $copyImage = $pathFor($copy, $fields['img']['id']);
            self::assertNotSame($sourceA, $copyA);
            self::assertNotSame($sourceImage, $copyImage);
            self::assertSame($contentA, $assets->getFileSystem()->read($copyA));
            self::assertSame($image, $assets->getFileSystem()->read($copyImage));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field_values WHERE field_id = ? AND item_id = ?', [$fields['b']['id'], $copy]));
            $edit = '/admin/session-edit-data/'.$copy.$query;
            $editPayload = static function (array $state): array {
                $fields = $state['fields'];
                $parent = $fields['parent'];
                $coaches = array_column($fields['coach_ids'], 'id');
                unset($fields['parent'], $fields['coach_ids']);
                $fields = array_map(static fn (mixed $value): string => \is_bool($value) ? ($value ? '1' : '0') : (string) $value, $fields);
                $fields['parent_id'] = (string) ($parent['id'] ?? '');
                $fields['coach_ids'] = array_map('strval', $coaches);
                $fields['revision'] = $state['revision'];

                return $fields;
            };
            $client->request('GET', $edit, [], [], $server);
            self::assertResponseIsSuccessful();
            $state = $data();
            self::assertFalse($state['extraFields']['legacyRequired']);
            $client->request('POST', $edit, $editPayload($state) + ['changed_extra_fields' => [$fields['a']['variable']]], [$a => $makeUpload($replacement, 'same.txt', 'text/plain')], $server);
            self::assertResponseIsSuccessful();
            $newPath = $pathFor($copy, $fields['a']['id']);
            self::assertNotSame($copyA, $newPath);
            self::assertSame($replacement, $assets->getFileSystem()->read($newPath));
            self::assertSame($contentA, $assets->getFileSystem()->read($sourceA));
            $client->request('GET', $edit, [], [], $server);
            self::assertResponseIsSuccessful();
            $client->request('POST', $edit, $editPayload($data()) + ['changed_extra_fields' => [$fields['a']['variable']], $a.'_remove' => '1'], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM extra_field_values WHERE field_id = ? AND item_id = ?', [$fields['a']['id'], $copy]));
            self::assertSame($contentA, $assets->getFileSystem()->read($sourceA));
            $client->loginUser($em->find(User::class, $learnerId));
            $client->request('GET', $download.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            try {
                // Only delete paths belonging to this fixture, never shared legacy assets.
                foreach ($em->isOpen() ? $fields : [] as $field) {
                    foreach ($em->getRepository(ExtraFieldValues::class)->findBy(['field' => $field['id']]) as $row) {
                        $asset = $row->getAsset();
                        if (null !== $asset && preg_match('/^session-extra-[a-f0-9]{32}\.(txt|png)$/D', $asset->getTitle() ?? '')) {
                            $storedPaths[(string) $assets->getStorage()->resolveUri($asset)] = true;
                        }
                    }
                }
                foreach (array_keys($storedPaths) as $path) {
                    if ('' !== $path && $assets->getFileSystem()->fileExists($path)) {
                        $assets->getFileSystem()->delete($path);
                    }
                }
            } finally {
                if ($db->isTransactionActive()) {
                    $db->rollBack();
                }
                $em->clear();
                foreach ($temp as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        }
    }
}
