<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationScope;
use Chamilo\CoreBundle\Service\Gradebook\GradebookRootCategoryFactory;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class SkillGradebookAdministrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAssociationsPreserveExistingRowsAndRequireCertificatesAndFreshRevisions(): void
    {
        $client = self::createClient();
        $container = self::getContainer();
        $settings = $container->get(SettingsManager::class);
        $previous = $settings->getSetting('skill.allow_skills_tool');
        $admin = $this->getAdmin();
        $em = $this->getEntityManager();
        $portal = $this->getAccessUrl();
        $prefix = 'QA09C-'.bin2hex(random_bytes(5));
        $course = $this->createCourse($prefix);
        $factory = $container->get(GradebookRootCategoryFactory::class);
        $root = $factory->create($course, null, $admin)->setTitle($prefix.' root');
        $child = $factory->create($course, null, $admin)->setTitle($prefix.' child')->setParent($root);
        $skill = (new Skill())->setTitle($prefix.' old')->setShortCode($prefix.'-old')->setAccessUrlId((int) $portal->getId())->setUpdatedAt(new DateTime());
        $new = (new Skill())->setTitle($prefix.' new')->setShortCode($prefix.'-new')->setAccessUrlId((int) $portal->getId())->setUpdatedAt(new DateTime());
        $document = (new CDocument())
            ->setTitle($prefix.'.html')->setFiletype('certificate')->setParent($course)->setCreator($admin)
            ->setUploadFile(CreateUploadedFileHelper::fromString($prefix.'.html', 'text/html', '<html><body>QA certificate</body></html>'))
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PENDING)
        ;
        $container->get(CDocumentRepository::class)->create($document);
        $root->setDocument($document);
        $relation = (new SkillRelGradebook())->setSkill($skill)->setGradeBookCategory($root)->setType('historical');
        foreach ([$root, $child, $skill, $new, $relation] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $rootId = (int) $root->getId();
        $courseId = (int) $course->getId();
        $childId = (int) $child->getId();
        $oldId = (int) $skill->getId();
        $newId = (int) $new->getId();
        $relationId = (int) $relation->getId();
        $connection = $em->getConnection();
        $endpoint = '/admin/skill-gradebook-data';
        $read = static fn (): array => json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $post = static function (int $id, array $payload) use ($client, $endpoint): void {
            $client->jsonRequest('POST', $endpoint.'/'.$id, $payload, ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        };

        try {
            $settings->updateSetting('skill.allow_skills_tool', 'true');
            // Exercise the real DQL portal predicate, including its correlated session condition.
            $query = $em->createQueryBuilder()->select('g.id')->from(GradebookCategory::class, 'g')->where('g.id = :id')->setParameter('id', $rootId);
            $restricted = clone $query;
            SkillAdministrationScope::restrictGradebooks($restricted, [(int) $portal->getId()]);
            self::assertSame($rootId, (int) $restricted->getQuery()->getSingleScalarResult());
            $denied = clone $query;
            SkillAdministrationScope::restrictGradebooks($denied, []);
            self::assertSame([], $denied->getQuery()->getArrayResult());
            $foreign = clone $query;
            SkillAdministrationScope::restrictGradebooks($foreign, [2147483647]);
            self::assertSame([], $foreign->getQuery()->getArrayResult());

            $client->loginUser($admin);
            $client->request('GET', $endpoint);
            self::assertResponseIsSuccessful();
            self::assertContains($rootId, array_column($read()['items'], 'id'));
            self::assertNotContains($childId, array_column($read()['items'], 'id'));
            $client->request('GET', $endpoint.'/'.$rootId);
            self::assertResponseIsSuccessful();
            $item = $read()['item'];
            self::assertTrue($item['hasCertificate']);
            self::assertSame([$oldId], $item['skillIds']);
            $post($rootId, ['skillIds' => [$oldId, $newId], 'revision' => $item['revision']]);
            self::assertResponseIsSuccessful();
            self::assertSame('historical', $connection->fetchOne('SELECT type FROM skill_rel_gradebook WHERE id = ?', [$relationId]));
            self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM skill_rel_gradebook WHERE gradebook_id = ?', [$rootId]));
            $client->request('GET', $endpoint.'/'.$rootId);
            $fresh = $read()['item'];
            $post($rootId, ['skillIds' => [$oldId], 'revision' => $fresh['revision']]);
            self::assertResponseIsSuccessful();
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM skill_rel_gradebook WHERE gradebook_id = ?', [$rootId]));
            // A non-root category is not editable from the global screen.
            $client->request('GET', $endpoint.'/'.$childId);
            self::assertResponseStatusCodeSame(404);
            // A root category without a certificate is also not writable.
            $connection->update('gradebook_category', ['parent_id' => null], ['id' => $childId]);
            $client->request('GET', $endpoint.'/'.$childId);
            self::assertResponseIsSuccessful();
            $uncertified = $read()['item'];
            self::assertFalse($uncertified['hasCertificate']);
            $post($childId, ['skillIds' => [$newId], 'revision' => $uncertified['revision']]);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM skill_rel_gradebook WHERE gradebook_id = ?', [$childId]));
            $post($rootId, ['skillIds' => [], 'revision' => $fresh['revision']]);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM skill_rel_gradebook WHERE gradebook_id = ?', [$rootId]));
        } finally {
            // Only remove the isolated test's own associations and definitions. The test DB is disposable.
            $connection->delete('skill_rel_gradebook', ['gradebook_id' => $rootId]);
            $connection->delete('gradebook_category', ['id' => $childId]);
            $connection->delete('gradebook_category', ['id' => $rootId]);
            $connection->delete('skill', ['id' => $oldId]);
            $connection->delete('skill', ['id' => $newId]);
            // A rejected transaction closes the ORM manager. Restore using a fresh kernel.
            self::ensureKernelShutdown();
            self::bootKernel();
            $freshContainer = self::getContainer();
            $freshContainer->get(SettingsManager::class)->updateSetting('skill.allow_skills_tool', $previous);
            $courseRepo = $freshContainer->get(CourseRepository::class);
            $createdCourse = $courseRepo->find($courseId);
            if ($createdCourse instanceof Course) {
                $courseRepo->deleteCourse($createdCourse);
            }
        }
    }

    public function testAnonymousAccessIsDenied(): void
    {
        $client = self::createClient();
        $client->request('GET', '/admin/skill-gradebook-data');
        self::assertContains($client->getResponse()->getStatusCode(), [302, 303, 401, 403]);
    }
}
