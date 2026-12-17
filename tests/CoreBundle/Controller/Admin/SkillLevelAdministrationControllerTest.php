<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Level;
use Chamilo\CoreBundle\Entity\SkillLevelProfile;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class SkillLevelAdministrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testProfileAndLevelLifecycle(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $profileId = null;
        $levelIds = [];
        $prefix = 'QA09A1-'.bin2hex(random_bytes(6));
        $endpoint = '/admin/skill-level-data/';

        try {
            $data = $this->post($client, $endpoint.'profiles/0', ['title' => $prefix]);
            self::assertResponseStatusCodeSame(201);
            $profileId = (int) $data['id'];
            foreach (['First', 'Second'] as $title) {
                $data = $this->post($client, $endpoint.'levels/0', [
                    'title' => $title, 'shortTitle' => $title, 'description' => '<b>Plain text</b>', 'profileId' => $profileId,
                ]);
                self::assertResponseStatusCodeSame(201);
                $levelIds[] = (int) $data['id'];
            }
            $this->post($client, $endpoint.'profiles/'.$profileId.'/delete', []);
            self::assertResponseStatusCodeSame(409);
            $this->post($client, $endpoint.'levels/'.$levelIds[1].'/move', ['direction' => 'up']);
            self::assertResponseIsSuccessful();
            $client->request('GET', $endpoint.'profiles/'.$profileId);
            self::assertResponseIsSuccessful();
            $profile = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['item'];
            self::assertSame(array_reverse($levelIds), array_column($profile['levels'], 'id'));
            self::assertSame('<b>Plain text</b>', $profile['levels'][0]['description']);
            $this->post($client, $endpoint.'profiles/'.$profileId, ['title' => $prefix.' edited']);
            self::assertResponseIsSuccessful();
            foreach ($levelIds as $levelId) {
                $this->post($client, $endpoint.'levels/'.$levelId.'/delete', []);
                self::assertResponseIsSuccessful();
            }
            $levelIds = [];
            $this->post($client, $endpoint.'profiles/'.$profileId.'/delete', []);
            self::assertResponseIsSuccessful();
            $profileId = null;
        } finally {
            // Only remove rows created by this test, even if an assertion failed.
            $em = $this->getEntityManager();
            foreach ($levelIds as $id) {
                $level = $em->find(Level::class, $id);
                if ($level instanceof Level) {
                    $em->remove($level);
                }
            }
            $em->flush();
            if (null !== $profileId) {
                $profile = $em->find(SkillLevelProfile::class, $profileId);
                if ($profile instanceof SkillLevelProfile && str_starts_with($profile->getTitle(), $prefix)) {
                    $em->remove($profile);
                    $em->flush();
                }
            }
        }
    }

    public function testInvalidInputCannotCreateProfile(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $this->post($client, '/admin/skill-level-data/profiles/0', ['title' => '  ']);
        self::assertResponseStatusCodeSame(422);
        $this->post($client, '/admin/skill-level-data/profiles/0', ['title' => 'Test', 'id' => 1]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testUnauthenticatedAccessIsDenied(): void
    {
        $client = self::createClient();
        $client->request('GET', '/admin/skill-level-data/profiles');
        self::assertContains($client->getResponse()->getStatusCode(), [302, 303, 401, 403]);
    }

    private function post(KernelBrowser $client, string $uri, array $body): array
    {
        $client->jsonRequest('POST', $uri, $body, ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
