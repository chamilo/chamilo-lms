<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SysAnnouncement;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class CareerStructureControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCopyAndDeletePreserveAcademicRecords(): void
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
        $post = static function (string $path, array $data, int $code = 200) use ($client, $server, $root): array {
            $client->request('POST', $root.$path, [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame($code);

            return json_decode($client->getInternalResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $adminId = (int) $admin->getId();
            $manager = $this->createUser('qa05structure'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $managerId = (int) $manager->getId();
            $learner = $this->createUser('qa05learner'.$suffix);
            $learnerId = (int) $learner->getId();
            $career = (new Career())->setTitle('QA05 career '.$suffix);
            $promotion = (new Promotion())->setTitle('QA05 promotion '.$suffix)->setDescription('')->setCareer($career);
            $em->persist($career);
            $em->persist($promotion);
            $course = $this->createCourse('QA05 course '.$suffix);
            $session = $this->createSession('QA05 model '.$suffix);
            $past = new DateTime('2020-01-01 00:00:00');
            $session->setPromotion($promotion)->setVisibility(1)->setStatus(Session::STATUS_PROGRESS)
                ->setAccessStartDate($past)->setAccessEndDate($past)
                ->setDisplayStartDate($past)->setDisplayEndDate($past)
                ->setCoachAccessStartDate($past)->setCoachAccessEndDate($past)
                ->addCourse($course)->addUserInSession(Session::STUDENT, $learner)
            ;
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            $em->flush();
            $careerId = (int) $career->getId();
            $promotionId = (int) $promotion->getId();
            $sessionId = (int) $session->getId();
            $courseId = (int) $course->getId();
            $portalId = (int) $portal->getId();
            $careerPath = '/careers/structure/'.$careerId;
            $promotionPath = '/promotions/structure/'.$promotionId;
            $client->loginUser($admin);

            $state = $get($careerPath);
            self::assertSame(1, $state['promotionCount']);
            self::assertSame(1, $state['sessionCount']);
            $post($careerPath.'/delete', ['revision' => $state['revision']], 409);
            $post($careerPath.'/copy', ['revision' => 'stale'], 409);
            $copyCareerId = $post($careerPath.'/copy', ['revision' => $state['revision']], 201)['id'];
            self::assertNotSame($careerId, $copyCareerId);
            $copyPromotionId = (int) $db->fetchOne('SELECT id FROM promotion WHERE career_id = ?', [$copyCareerId]);
            self::assertGreaterThan(0, $copyPromotionId);
            self::assertNotSame($promotionId, $copyPromotionId);
            $copySessionId = (int) $db->fetchOne('SELECT id FROM session WHERE promotion_id = ?', [$copyPromotionId]);
            self::assertGreaterThan(0, $copySessionId);
            self::assertNotSame($sessionId, $copySessionId);
            self::assertSame($courseId, (int) $db->fetchOne('SELECT c_id FROM session_rel_course WHERE session_id = ?', [$copySessionId]));
            self::assertSame($portalId, (int) $db->fetchOne('SELECT access_url_id FROM access_url_rel_session WHERE session_id = ?', [$copySessionId]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ?', [$copySessionId, $learnerId]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ?', [$copySessionId, $learnerId]));
            self::assertSame($promotionId, (int) $db->fetchOne('SELECT promotion_id FROM session WHERE id = ?', [$sessionId]));

            $secondPromotionId = $post($promotionPath.'/copy', ['revision' => $get($promotionPath)['revision']], 201)['id'];
            self::assertNotSame($promotionId, $secondPromotionId);
            self::assertSame($careerId, (int) $db->fetchOne('SELECT career_id FROM promotion WHERE id = ?', [$secondPromotionId]));
            $secondSessionId = (int) $db->fetchOne('SELECT id FROM session WHERE promotion_id = ?', [$secondPromotionId]);
            self::assertGreaterThan(0, $secondSessionId);
            self::assertNotSame($copySessionId, $secondSessionId);

            // Reject deletion before any linked announcements can be cascaded.
            $em->clear();
            $announcement = (new SysAnnouncement())->setTitle('QA announcement '.$suffix)->setContent('Keep me')
                ->setDateStart($past)->setDateEnd($past)->setUrl($em->find(AccessUrl::class, $portalId))
                ->setPromotion($em->find(Promotion::class, $copyPromotionId))
            ;
            $em->persist($announcement);
            $em->flush();
            $announcementId = (int) $announcement->getId();
            $copyPath = '/promotions/structure/'.$copyPromotionId;
            $post($copyPath.'/delete', ['revision' => $get($copyPath)['revision']], 409);
            $em->clear();
            $announcement = $em->find(SysAnnouncement::class, $announcementId);
            self::assertInstanceOf(SysAnnouncement::class, $announcement);
            $em->remove($announcement);
            $em->flush();
            $post($copyPath.'/delete', ['revision' => $get($copyPath)['revision']]);
            self::assertFalse($db->fetchOne('SELECT id FROM promotion WHERE id = ?', [$copyPromotionId]));
            self::assertSame($copySessionId, (int) $db->fetchOne('SELECT id FROM session WHERE id = ? AND promotion_id IS NULL', [$copySessionId]));
            self::assertSame($courseId, (int) $db->fetchOne('SELECT c_id FROM session_rel_course WHERE session_id = ?', [$copySessionId]));

            // Deleting a career removes only values for the career field type, not other
            // entities that happen to have the same numeric item ID.
            $field = (new ExtraField())->setItemType(ExtraField::CAREER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXT)
                ->setVariable('qa05career'.$suffix)->setDisplayText('QA career field')
            ;
            $otherField = (new ExtraField())->setItemType(ExtraField::SESSION_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXT)
                ->setVariable('qa05session'.$suffix)->setDisplayText('QA session field')
            ;
            $value = (new ExtraFieldValues())->setField($field)->setItemId($copyCareerId)->setFieldValue('Career value');
            $otherValue = (new ExtraFieldValues())->setField($otherField)->setItemId($copyCareerId)->setFieldValue('Keep');
            foreach ([$field, $otherField, $value, $otherValue] as $item) {
                $em->persist($item);
            }
            $em->flush();
            $valueId = (int) $value->getId();
            $otherValueId = (int) $otherValue->getId();
            $copyCareerPath = '/careers/structure/'.$copyCareerId;
            $post($copyCareerPath.'/delete', ['revision' => $get($copyCareerPath)['revision']]);
            self::assertFalse($db->fetchOne('SELECT id FROM career WHERE id = ?', [$copyCareerId]));
            self::assertFalse($db->fetchOne('SELECT id FROM extra_field_values WHERE id = ?', [$valueId]));
            self::assertSame('Keep', $db->fetchOne('SELECT field_value FROM extra_field_values WHERE id = ?', [$otherValueId]));
            self::assertSame($sessionId, (int) $db->fetchOne('SELECT id FROM session WHERE id = ?', [$sessionId]));
            self::assertSame($promotionId, (int) $db->fetchOne('SELECT promotion_id FROM session WHERE id = ?', [$sessionId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ?', [$sessionId, $learnerId]));

            $em->clear();
            $foreignPortal = (new AccessUrl())->setUrl('https://qa05-structure-'.$suffix.'.example.org/')->setActive(1)
                ->setCreator($em->find(User::class, $adminId))->setSuperior($em->find(AccessUrl::class, $portalId))
            ;
            self::getContainer()->get(AccessUrlRepository::class)->create($foreignPortal);
            $foreign = (new Session())->setTitle('QA05 foreign '.$suffix)->addAccessUrl($foreignPortal)
                ->setPromotion($em->find(Promotion::class, $promotionId))
            ;
            $em->persist($foreign);
            $em->flush();
            $foreignId = (int) $foreign->getId();
            $state = $get($promotionPath);
            $post($promotionPath.'/copy', ['revision' => $state['revision']], 409);
            $post($promotionPath.'/delete', ['revision' => $state['revision']], 409);
            self::assertSame($promotionId, (int) $db->fetchOne('SELECT promotion_id FROM session WHERE id = ?', [$foreignId]));
            $client->loginUser($em->find(User::class, $managerId));
            $client->request('GET', $root.$promotionPath, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $root.$promotionPath.'/delete', [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode(['revision' => $state['revision']], JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
