<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Fhaculty\Graph\Graph;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class StudentCareerDiagramControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testLearnerResultsAreScopedAndExternalIdentifiersAreSupported(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $portalId = $portal->getId();
        $settings = self::getContainer()->get(SettingsManager::class);
        $keys = ['session.allow_career_diagram', 'platform.use_career_external_id_as_identifier_in_diagrams', 'workflows.hrm_allow_access_to_all_students'];
        $original = [];
        foreach ($keys as $key) {
            $original[$key] = $settings->getSetting($key, true);
        }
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
            $settings->updateSetting($keys[0], 'true');
            $settings->updateSetting($keys[1], 'false');
            $settings->updateSetting($keys[2], 'false');
            $adminId = (int) $this->getAdmin()->getId();
            $learner = $this->createUser('qadiagramlearner'.$suffix, '', '', 'ROLE_STUDENT');
            $other = $this->createUser('qadiagramother'.$suffix, '', '', 'ROLE_STUDENT');
            $hrm = $this->createUser('qadiagramhrm'.$suffix, '', '', 'ROLE_HR');
            $learner->setStatus(CourseRelUser::STUDENT);
            $other->setStatus(CourseRelUser::STUDENT);
            $learnerId = (int) $learner->getId();
            $otherId = (int) $other->getId();
            $hrmId = (int) $hrm->getId();
            $career = (new Career())->setTitle('QA diagram '.$suffix);
            $emptyCareer = (new Career())->setTitle('QA empty '.$suffix);
            $em->persist($career);
            $em->persist($emptyCareer);
            $em->flush();
            $careerId = (int) $career->getId();
            $emptyId = (int) $emptyCareer->getId();
            $graph = new Graph();
            $vertex = $graph->createVertex(101);
            $vertex->setGroup(1);
            foreach (['graphviz.label' => 'QA course', 'DefinedColor' => '', 'Notes' => 'QA notes', 'Row' => '1', 'Column' => '1', 'Group' => '1:Year 1', 'SubGroup' => '', 'DrawArrowFrom' => '', 'Connections' => '', 'LinkedElement' => ''] as $name => $value) {
                $vertex->setAttribute($name, $value);
            }
            $externalId = 'QA EXT & '.$suffix;
            $serialized = serialize($graph);
            foreach (['career_diagram' => $serialized, 'external_career_id' => $externalId] as $variable => $value) {
                $field = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => ExtraField::CAREER_FIELD_TYPE, 'variable' => $variable]);
                if (!$field instanceof ExtraField) {
                    $field = (new ExtraField())->setItemType(ExtraField::CAREER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXTAREA)->setVariable($variable)->setDisplayText($variable);
                    $em->persist($field);
                }
                $em->persist((new ExtraFieldValues())->setField($field)->setItemId($careerId)->setFieldValue($value));
            }
            $em->flush();
            $history = serialize([101 => [1001 => ['Icon' => '1', 'Description' => 'QA passed', 'Period' => '2026-1', 'TeacherUsername' => 'QA Trainer', 'ScoreText' => 'Score', 'ScoreValue' => '18', 'BgColor' => 'green', 'Color' => 'white']]]);
            foreach ([[$learnerId, $careerId, $history], [$otherId, $careerId, serialize([101 => [1001 => ['Icon' => '0', 'ScoreValue' => '7']]])], [$learnerId, $emptyId, null]] as [$uid, $cid, $data]) {
                $db->insert('user_career', ['user_id' => $uid, 'career_id' => $cid, 'extra_data' => $data, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
            }
            $login = static function (int $id) use ($client, $em): void {
                $em->clear();
                $client->loginUser($em->find(User::class, $id));
            };
            $get = static function (array $query, int $status = 200) use ($client, $server): array {
                $client->request('GET', '/global-reporting/career-diagram-data?'.http_build_query($query + ['cid' => 0, 'sid' => 0, 'gid' => 0]), [], [], $server);
                self::assertResponseStatusCodeSame($status);

                return 200 === $status ? json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR) : [];
            };
            $login($learnerId);
            $result = $get(['career_id' => $careerId]);
            self::assertFalse($result['unavailable']);
            self::assertSame('18', $result['nodes'][0]['results'][0]['score']);
            self::assertSame('QA Trainer', $result['nodes'][0]['results'][0]['teacher']);
            self::assertSame('green', $result['nodes'][0]['backgroundColor']);
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            $get(['career_id' => $careerId, 'user_id' => $otherId], 403);
            $get(['career_id' => $careerId, 'user_id' => ['invalid']], 403);
            self::assertSame([], $get(['career_id' => $emptyId])['nodes']);
            $login($otherId);
            self::assertSame('7', $get(['career_id' => $careerId])['nodes'][0]['results'][0]['score']);
            $get(['career_id' => $emptyId], 403);
            $login($hrmId);
            $get(['career_id' => $careerId, 'user_id' => $learnerId], 403);
            $em->clear();
            $relation = (new UserRelUser())->setUser($em->find(User::class, $learnerId))
                ->setFriend($em->find(User::class, $hrmId))->setRelationType(UserRelUser::USER_RELATION_TYPE_RRHH)
            ;
            $em->persist($relation);
            $em->flush();
            self::assertSame('18', $get(['career_id' => $careerId, 'user_id' => $learnerId])['nodes'][0]['results'][0]['score']);
            $get(['career_id' => $careerId, 'user_id' => $otherId], 403);
            $settings->updateSetting($keys[2], 'true');
            self::assertSame('7', $get(['career_id' => $careerId, 'user_id' => $otherId])['nodes'][0]['results'][0]['score']);
            $login($adminId);
            self::assertSame('18', $get(['career_id' => $careerId, 'user_id' => $learnerId])['nodes'][0]['results'][0]['score']);
            $db->delete('access_url_rel_user', ['user_id' => $otherId, 'access_url_id' => $portalId]);
            $get(['career_id' => $careerId, 'user_id' => $otherId], 403);
            $login($learnerId);
            $settings->updateSetting($keys[1], 'true');
            self::assertSame('18', $get(['career_id' => $externalId])['nodes'][0]['results'][0]['score']);
            $get(['career_id' => $careerId], 403);
            $settings->updateSetting($keys[0], 'false');
            $get(['career_id' => $externalId], 403);
            self::assertSame($history, $db->fetchOne('SELECT extra_data FROM user_career WHERE user_id = ? AND career_id = ?', [$learnerId, $careerId]));
        } finally {
            foreach ($original as $key => $value) {
                $settings->updateSetting($key, $value);
            }
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
