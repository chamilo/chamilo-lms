<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class SkillBadgeAdministrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testValidReplacementAndInvalidImagePreservePreviousAsset(): void
    {
        if (!\extension_loaded('gd')) {
            self::markTestSkipped('GD is required.');
        }
        $client = self::createClient();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        $portal = $this->getAccessUrl();
        $admin = $this->getAdmin();
        $settings = $container->get(SettingsManager::class);
        $previous = $settings->getSetting('skill.allow_skills_tool');
        $skill = (new Skill())->setTitle('QA09D-'.bin2hex(random_bytes(6)))
            ->setShortCode('QA09D')->setAccessUrlId((int) $portal->getId())->setUpdatedAt(new DateTime())
        ;
        $em->persist($skill);
        $em->flush();
        $id = (int) $skill->getId();
        $endpoint = rtrim($portal->getUrl(), '/').'/admin/skill-badge-data/'.$id;
        $studio = rtrim($portal->getUrl(), '/').'/admin/skill-badge-studio/'.$id;
        $read = static fn (): array => json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        try {
            $settings->updateSetting('skill.allow_skills_tool', 'true');
            $client->loginUser($admin);
            $client->request('GET', $endpoint);
            self::assertResponseIsSuccessful();
            self::assertSame('', $read()['asset']);
            $image = imagecreatetruecolor(200, 200);
            ob_start();
            imagepng($image);
            $png = (string) ob_get_clean();
            $file = CreateUploadedFileHelper::fromString('badge.png', 'image/png', $png);
            $client->request('POST', $endpoint, [], ['image' => $file], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            self::assertResponseIsSuccessful();
            $first = $read()['asset'];
            self::assertNotSame('', $first);
            $file = CreateUploadedFileHelper::fromString('fake.png', 'image/png', 'not an image');

            try {
                $client->request('POST', $endpoint, [], ['image' => $file], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
                self::assertResponseStatusCodeSame(422);
            } finally {
                if (is_file($file->getPathname())) {
                    unlink($file->getPathname());
                }
            }
            $client->request('GET', $endpoint);
            self::assertSame($first, $read()['asset']);
            $old = $this->getEntityManager()->find(Skill::class, $id)->getAsset();
            $oldId = $old->getId();
            $client->request('POST', $studio, ['badge_studio_image' => 'data:image/png;base64,'.base64_encode($png)], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            self::assertResponseStatusCodeSame(303);
            $client->request('GET', $endpoint);
            self::assertResponseIsSuccessful();
            self::assertNotSame($first, $read()['asset']);
            $repo = self::getContainer()->get(AssetRepository::class);
            $historical = $repo->find($oldId);
            self::assertNotNull($historical);
            self::assertTrue($repo->assetFileExists($historical));
            $learner = $this->createUser('qa09d-denied-'.bin2hex(random_bytes(5)), '', '', 'ROLE_STUDENT');
            $client->loginUser($learner);
            $client->request('GET', $endpoint);
            self::assertResponseStatusCodeSame(403);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting('skill.allow_skills_tool', $previous);
        }
    }
}
