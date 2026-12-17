<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class CareerDashboardControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testDashboardRespectsStatusPortalAndSessionManagerScope(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $settings = self::getContainer()->get(SettingsManager::class);
        $readSetting = 'session.allow_session_admin_read_careers';
        $allSetting = 'session.allow_session_admins_to_manage_all_sessions';
        $originalRead = $settings->getSetting($readSetting, true);
        $originalAll = $settings->getSetting($allSetting, true);
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $load = static function () use ($client, $server): array {
            $client->request('GET', '/admin/career-dashboard-data?cid=0&sid=0&gid=0', [], [], $server);
            self::assertResponseIsSuccessful();

            return json_decode($client->getInternalResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $settings->updateSetting($readSetting, 'true');
            $settings->updateSetting($allSetting, 'false');
            $admin = $this->getAdmin();
            $manager = $this->createUser('qa05careeradmin'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $learner = $this->createUser('qa05careerlearner'.$suffix, '', '', 'ROLE_STUDENT');
            $career = (new Career())->setTitle('QA05 career '.$suffix)->setDescription('<p>QA description</p>');
            $archived = (new Career())->setTitle('QA05 archived career '.$suffix)->setStatus(Career::CAREER_STATUS_INACTIVE);
            $promotion = (new Promotion())->setTitle('QA05 promotion '.$suffix)->setDescription('')->setCareer($career);
            $empty = (new Promotion())->setTitle('QA05 empty promotion '.$suffix)->setDescription('')->setCareer($career);
            $inactive = (new Promotion())->setTitle('QA05 inactive promotion '.$suffix)->setDescription('')->setCareer($career)->setStatus(Promotion::PROMOTION_STATUS_INACTIVE);
            foreach ([$career, $archived, $promotion, $empty, $inactive] as $entity) {
                $em->persist($entity);
            }
            $course = $this->createCourse('QA05 career course '.$suffix);
            $session = $this->createSession('QA05 career session '.$suffix);
            $session->setPromotion($promotion)->addCourse($course)->addSessionAdmin($manager);
            $other = $this->createSession('QA05 other career session '.$suffix);
            $other->setPromotion($promotion);
            $foreignPortal = (new AccessUrl())->setUrl('https://qa05-career-'.$suffix.'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($portal);
            self::getContainer()->get(AccessUrlRepository::class)->create($foreignPortal);
            $foreign = (new Session())->setTitle('QA05 foreign career session '.$suffix)->addAccessUrl($foreignPortal)->setPromotion($promotion);
            $em->persist($foreign);
            $em->flush();

            $client->loginUser($admin);
            $data = $load();
            self::assertTrue($data['canManage']);
            $careers = array_column($data['items'], null, 'id');
            self::assertArrayHasKey($career->getId(), $careers);
            self::assertArrayNotHasKey($archived->getId(), $careers);
            $promotions = array_column($careers[$career->getId()]['promotions'], null, 'id');
            self::assertArrayHasKey($empty->getId(), $promotions);
            self::assertSame([], $promotions[$empty->getId()]['sessions']);
            self::assertArrayNotHasKey($inactive->getId(), $promotions);
            $sessions = array_column($promotions[$promotion->getId()]['sessions'], null, 'id');
            self::assertArrayHasKey($session->getId(), $sessions);
            self::assertArrayHasKey($other->getId(), $sessions);
            self::assertArrayNotHasKey($foreign->getId(), $sessions);
            self::assertSame([(int) $course->getId()], array_column($sessions[$session->getId()]['courses'], 'id'));

            $client->loginUser($manager);
            $data = $load();
            self::assertFalse($data['canManage']);
            $careers = array_column($data['items'], null, 'id');
            $promotions = array_column($careers[$career->getId()]['promotions'], null, 'id');
            self::assertArrayNotHasKey($empty->getId(), $promotions);
            self::assertSame([(int) $session->getId()], array_column($promotions[$promotion->getId()]['sessions'], 'id'));

            $settings->updateSetting($readSetting, 'false');
            $client->request('GET', '/admin/career-dashboard-data', [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($learner);
            $client->request('GET', '/admin/career-dashboard-data', [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            $settings->updateSetting($readSetting, $originalRead);
            $settings->updateSetting($allSetting, $originalAll);
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
