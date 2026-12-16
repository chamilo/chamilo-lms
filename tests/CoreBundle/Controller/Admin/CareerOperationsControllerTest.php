<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class CareerOperationsControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testMembershipStatusAndPortalProtection(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $root = '/admin/career-management-data';
        $get = static function (string $path) use ($client, $server, $root): array {
            $client->request('GET', $root.$path, [], [], $server);
            self::assertResponseIsSuccessful();

            return json_decode($client->getInternalResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        $post = static function (string $path, array $data, int $code = 200) use ($client, $server, $root): void {
            $client->request('POST', $root.$path, [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame($code);
        };
        $payload = static fn (array $state, array $changes = []): array => array_replace([
            'revision' => $state['revision'], 'status' => $state['status'], 'careerId' => $state['careerId'], 'added' => [], 'removed' => [],
        ], $changes);
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $manager = $this->createUser('qa05operations'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $career = (new Career())->setTitle('QA05 operations '.$suffix);
            $otherCareer = (new Career())->setTitle('QA05 other career '.$suffix);
            $promotion = (new Promotion())->setTitle('QA05 target '.$suffix)->setDescription('')->setCareer($career);
            $other = (new Promotion())->setTitle('QA05 source '.$suffix)->setDescription('')->setCareer($otherCareer);
            foreach ([$career, $otherCareer, $promotion, $other] as $entity) {
                $em->persist($entity);
            }
            $session = $this->createSession('QA05 assigned '.$suffix);
            $session->setPromotion($promotion)->setVisibility(1);
            $available = $this->createSession('QA05 transferable '.$suffix);
            $available->setPromotion($other)->setVisibility(1)->setStatus(Session::STATUS_PROGRESS);
            $em->flush();
            $careerId = (int) $career->getId();
            $otherCareerId = (int) $otherCareer->getId();
            $promotionId = (int) $promotion->getId();
            $otherId = (int) $other->getId();
            $sessionId = (int) $session->getId();
            $availableId = (int) $available->getId();
            $lifecycle = $available->getStatus();
            $promotionPath = '/promotions/operations/'.$promotionId;
            $careerPath = '/careers/operations/'.$careerId;
            $client->loginUser($admin);

            $state = $get($promotionPath);
            self::assertContains($sessionId, array_column($state['assigned'], 'id'));
            $choices = array_column($state['available'], null, 'id');
            self::assertSame($otherId, $choices[$availableId]['promotionId']);
            $post($promotionPath, $payload($state, ['added' => [['id' => $availableId, 'promotionId' => null]]]), 409);
            $post($promotionPath, $payload($state, ['added' => [['id' => $availableId, 'promotionId' => $otherId]], 'removed' => [$sessionId]]));
            $em->clear();
            self::assertNull($em->find(Session::class, $sessionId)->getPromotion());
            self::assertSame($promotionId, $em->find(Session::class, $availableId)->getPromotion()->getId());
            $post($promotionPath, $payload($state, ['status' => 0]), 409);

            $state = $get($careerPath);
            $post($careerPath, $payload($state, ['status' => 0]));
            $em->clear();
            self::assertSame(0, $em->find(Career::class, $careerId)->getStatus());
            self::assertSame(0, $em->find(Promotion::class, $promotionId)->getStatus());
            self::assertSame(0, $em->find(Session::class, $availableId)->getVisibility());
            self::assertSame($lifecycle, $em->find(Session::class, $availableId)->getStatus());
            self::assertSame(1, $em->find(Session::class, $sessionId)->getVisibility());
            $post($careerPath, $payload($get($careerPath), ['status' => 1]));
            $em->clear();
            self::assertSame(1, $em->find(Promotion::class, $promotionId)->getStatus());
            self::assertSame(1, $em->find(Session::class, $availableId)->getVisibility());
            $post($promotionPath, $payload($get($promotionPath), ['status' => 0]));
            $em->clear();
            self::assertSame(1, $em->find(Career::class, $careerId)->getStatus());
            self::assertSame(0, $em->find(Promotion::class, $promotionId)->getStatus());
            self::assertSame(0, $em->find(Session::class, $availableId)->getVisibility());
            $post($promotionPath, $payload($get($promotionPath), ['status' => 1]));
            $em->clear();
            self::assertSame(1, $em->find(Session::class, $availableId)->getVisibility());
            $post($promotionPath, $payload($get($promotionPath), ['careerId' => $otherCareerId]));
            $em->clear();
            self::assertSame($otherCareerId, $em->find(Promotion::class, $promotionId)->getCareer()->getId());

            $foreignPortal = (new AccessUrl())->setUrl('https://qa05-operations-'.$suffix.'.example.org/')->setActive(1)
                ->setCreator($em->find(User::class, $admin->getId()))->setSuperior($em->find(AccessUrl::class, $portal->getId()))
            ;
            self::getContainer()->get(AccessUrlRepository::class)->create($foreignPortal);
            $foreign = (new Session())->setTitle('QA05 foreign operations '.$suffix)->addAccessUrl($foreignPortal)
                ->setPromotion($em->find(Promotion::class, $promotionId))->setVisibility(1)
            ;
            $shared = (new Session())->setTitle('QA05 shared operations '.$suffix)->addAccessUrl($em->find(AccessUrl::class, $portal->getId()))
                ->addAccessUrl($foreignPortal)->setVisibility(1)
            ;
            $em->persist($foreign);
            $em->persist($shared);
            $em->flush();
            $foreignId = (int) $foreign->getId();
            $sharedId = (int) $shared->getId();
            $state = $get($promotionPath);
            self::assertSame(1, $state['protectedCount']);
            self::assertNotContains($foreignId, array_column($state['assigned'], 'id'));
            self::assertNotContains($sharedId, array_column($state['available'], 'id'));
            $post($promotionPath, $payload($state, ['status' => 0]), 409);
            $post($promotionPath, $payload($state, ['careerId' => $careerId]), 409);
            $post($promotionPath, $payload($state, ['added' => [['id' => $sharedId, 'promotionId' => null]]]), 403);
            $post($promotionPath, $payload($state, ['removed' => [$availableId]]));
            $em->clear();
            self::assertSame($promotionId, $em->find(Session::class, $foreignId)->getPromotion()->getId());
            self::assertSame(1, $em->find(Session::class, $foreignId)->getVisibility());
            self::assertNull($em->find(Session::class, $availableId)->getPromotion());
            $client->loginUser($em->find(User::class, $manager->getId()));
            $client->request('GET', $root.$promotionPath, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $post($promotionPath, $payload($state), 403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
