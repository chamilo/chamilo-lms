<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\GradebookCalculationMode;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Gradebook\GradebookCertificateGenerator;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DocumentManager;

/**
 * The certificate template of a gradebook reaches every learner of the course, so it must be a document
 * of that course. The operations on a category follow the rules of the category itself.
 */
final class GradebookCertificateTemplateSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @return array{course: Course, otherCourse: Course, teacher: User, otherTeacher: User, student: User, rootId: int, childId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Tpl '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Tpl Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_tpl_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $otherTeacher = $this->createUser('gb_tpl_other_'.$suffix, '', '', 'ROLE_TEACHER');
        $student = $this->createUser('gb_tpl_student_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $otherCourse->addUserAsTeacher($otherTeacher);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        $root = $this->newCategory($course, 'Root');
        $child = $this->newCategory($course, 'Child')->setParent($root);
        $em = $this->getEntityManager();
        $em->persist($root);
        $em->persist($child);
        $em->flush();

        return [
            'course' => $course,
            'otherCourse' => $otherCourse,
            'teacher' => $teacher,
            'otherTeacher' => $otherTeacher,
            'student' => $student,
            'rootId' => (int) $root->getId(),
            'childId' => (int) $child->getId(),
        ];
    }

    private function newCategory(Course $course, string $title): GradebookCategory
    {
        return (new GradebookCategory())
            ->setTitle($title)
            ->setCourse($course)
            ->setUser($this->getUser('admin'))
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked(0)
        ;
    }

    private function storeTemplate(Course $course, string $filetype, string $html, ?CGroup $group = null): int
    {
        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->getCourse($course->getId());

        $document = (new CDocument())
            ->setFiletype($filetype)
            ->setTitle('Template '.$html)
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course, null, $group)
        ;
        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, 'template.html', 'text/html', '<p>'.$html.'</p>');
        $this->getEntityManager()->flush();

        return (int) $document->getIid();
    }

    private function freshCategory(int $id): ?GradebookCategory
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(GradebookCategory::class)->find($id);
    }

    /**
     * Attaches a document straight in the database, as the platform allowed before the check existed.
     */
    private function categoryWithDocument(int $categoryId, int $documentId): GradebookCategory
    {
        $category = $this->freshCategory($categoryId);
        $em = $this->getEntityManager();
        $category->setDocument($em->getRepository(CDocument::class)->find($documentId));
        $em->flush();

        return $category;
    }

    private function lockCategory(int $id): void
    {
        $this->freshCategory($id)->setLocked(1);
        $this->getEntityManager()->flush();
    }

    private function client(User $user): Client
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user));
    }

    /**
     * @param array<string, mixed> $json
     */
    private function request(Client $client, string $method, Course $course, int $categoryId, array $json = []): void
    {
        $client->request(
            $method,
            '/api/gradebook_categories/'.$categoryId.'?cid='.$course->getId(),
            'DELETE' === $method ? [] : ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => $json],
        );
    }

    /**
     * Some certificates are made by the legacy code, which finds the template by itself.
     */
    public function testTheLegacyCodeOnlyReadsATemplateOfTheCourse(): void
    {
        $ctx = $this->bootstrap('legacy');
        $courseId = (int) $ctx['course']->getId();
        Database::setManager($this->getEntityManager());

        $this->categoryWithDocument($ctx['rootId'], $this->storeTemplate($ctx['otherCourse'], 'certificate', 'foreign'));
        $this->assertNull(DocumentManager::get_default_certificate_id($courseId, -1));

        // The migration from 1.11 keeps the type "file" of a certificate template: the course must still use it.
        $this->categoryWithDocument($ctx['rootId'], $ownId = $this->storeTemplate($ctx['course'], 'file', 'own'));
        $this->assertSame($ownId, DocumentManager::get_default_certificate_id($courseId, -1));
    }

    /**
     * Deleting the root category removes the whole gradebook, scores included.
     */
    public function testTheRootCategoryCannotBeDeleted(): void
    {
        $ctx = $this->bootstrap('root');
        $client = $this->client($ctx['teacher']);

        $this->request($client, 'DELETE', $ctx['course'], $ctx['rootId']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->freshCategory($ctx['rootId']));

        $this->request($client, 'DELETE', $ctx['course'], $ctx['childId']);
        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->freshCategory($ctx['childId']));
    }

    /**
     * @return array{id: int, title: string, system: bool, attachedDocumentId: int|null, fallback: bool}|null
     */
    private function templateSummaryWith(int $categoryId, int $documentId): ?array
    {
        $category = $this->categoryWithDocument($categoryId, $documentId);

        return self::getContainer()->get(GradebookCertificateGenerator::class)->getTemplateSummary($category);
    }

    public function testTheGeneratorReadsATemplateMigratedFromAnOldVersion(): void
    {
        $ctx = $this->bootstrap('migrated');

        $summary = $this->templateSummaryWith($ctx['rootId'], $documentId = $this->storeTemplate($ctx['course'], 'file', 'migrated'));

        $this->assertSame($documentId, $summary['id'] ?? null);
        $this->assertFalse($summary['fallback']);
    }

    public function testTheGeneratorDoesNotReadATemplateOfAnotherCourseOrOfAGroup(): void
    {
        $ctx = $this->bootstrap('generator');

        $summary = $this->templateSummaryWith($ctx['rootId'], $this->storeTemplate($ctx['otherCourse'], 'certificate', 'foreign'));
        $this->assertSame(0, $summary['id'] ?? null, 'The platform template replaces a document of another course.');

        $course = $this->getCourse($ctx['course']->getId());
        $group = $this->createGroup('Group', $course);
        $summary = $this->templateSummaryWith($ctx['rootId'], $this->storeTemplate($course, 'certificate', 'group', $group));
        $this->assertSame(0, $summary['id'] ?? null, 'The certificate goes to the whole course, not to one group.');
    }

    public function testTheOverviewDoesNotShowTheTitleOfATemplateOfAnotherCourse(): void
    {
        $ctx = $this->bootstrap('overview');
        $this->categoryWithDocument($ctx['rootId'], $this->storeTemplate($ctx['otherCourse'], 'certificate', 'foreign'));

        $response = $this->client($ctx['student'])->request(
            'GET',
            '/api/gradebook/overview?cid='.$ctx['course']->getId().'&node='.$ctx['course']->getResourceNode()->getId(),
            ['headers' => ['Accept' => 'application/json']],
        );

        $this->assertResponseIsSuccessful();
        $this->assertTrue($response->toArray()['hasGradebook']);
        $this->assertStringNotContainsString('foreign', $response->getContent());
    }

    /**
     * The template and the validity period have their own action, which checks the course and the platform
     * settings. The generic update must not be a way around it.
     */
    public function testTheGenericUpdateCannotChangeTheTemplateOrTheValidityPeriod(): void
    {
        $ctx = $this->bootstrap('generic');
        $documentId = $this->storeTemplate($ctx['otherCourse'], 'certificate', 'private');

        $this->request($this->client($ctx['teacher']), 'PATCH', $ctx['course'], $ctx['rootId'], [
            'document' => '/api/documents/'.$documentId,
            'certificateValidityPeriod' => 30,
        ]);
        $this->assertResponseIsSuccessful();

        $category = $this->freshCategory($ctx['rootId']);
        $this->assertNull($category->getDocument());
        $this->assertNull($category->getCertificateValidityPeriod());
    }

    /**
     * A locked gradebook is final: the category actions refuse the teacher, so the generic operations must too.
     */
    public function testOnlyAnAdministratorChangesALockedCategory(): void
    {
        $ctx = $this->bootstrap('locked');
        $this->lockCategory($ctx['childId']);

        $client = $this->client($ctx['teacher']);
        $this->request($client, 'PATCH', $ctx['course'], $ctx['childId'], ['calculationMode' => 'points_sum']);
        $this->assertResponseStatusCodeSame(403);
        $this->request($client, 'DELETE', $ctx['course'], $ctx['childId']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(GradebookCalculationMode::WEIGHTED_AVERAGE, $this->freshCategory($ctx['childId'])->getCalculationMode());

        $admin = $this->createUser('gb_tpl_admin_locked', '', '', 'ROLE_ADMIN');
        $this->request($this->client($admin), 'PATCH', $ctx['course'], $ctx['childId'], ['calculationMode' => 'points_sum']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(GradebookCalculationMode::POINTS_SUM, $this->freshCategory($ctx['childId'])->getCalculationMode());
    }
}
