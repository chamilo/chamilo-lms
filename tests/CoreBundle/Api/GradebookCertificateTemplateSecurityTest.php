<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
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
            'DELETE' === $method ? [] : ['headers' => ['Content-Type' => 'application/ld+json'], 'json' => $json],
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
        Container::setContainer(self::getContainer());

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
     * The gradebook controller is outside the API, so it only knows the session of the user.
     */
    private function sessionClient(User $user): Client
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername());
    }

    private function setDefaultCertificate(Client $client, Course $course, int $documentId, string $method = 'PATCH'): void
    {
        $client->request($method, '/gradebook/set_default_certificate/'.$course->getId().'/'.$documentId);
    }

    public function testATeacherOnlySetsATemplateOfTheCourse(): void
    {
        $ctx = $this->bootstrap('set');
        $course = $this->getCourse($ctx['course']->getId());
        $group = $this->createGroup('Group', $course);
        $foreignId = $this->storeTemplate($ctx['otherCourse'], 'file', 'foreign');
        $groupId = $this->storeTemplate($course, 'certificate', 'group', $group);
        $ownId = $this->storeTemplate($course, 'certificate', 'own');

        $client = $this->sessionClient($ctx['teacher']);
        foreach ([$foreignId, $groupId] as $documentId) {
            $this->setDefaultCertificate($client, $course, $documentId);
            $this->assertResponseStatusCodeSame(403);
            $this->assertNull($this->freshCategory($ctx['rootId'])->getDocument());
        }

        $this->setDefaultCertificate($client, $course, $ownId);
        $this->assertResponseIsSuccessful();
        $this->assertSame($ownId, $this->freshCategory($ctx['rootId'])->getDocument()?->getIid());
    }

    /**
     * A page of another site can make the browser of a teacher send a GET request.
     */
    public function testALinkDoesNotSetTheTemplate(): void
    {
        $ctx = $this->bootstrap('link');
        $ownId = $this->storeTemplate($ctx['course'], 'certificate', 'own');

        $this->setDefaultCertificate($this->sessionClient($ctx['teacher']), $ctx['course'], $ownId, 'GET');

        $this->assertResponseStatusCodeSame(405);
        $this->assertNull($this->freshCategory($ctx['rootId'])->getDocument());
    }

    /**
     * The teacher role is global: it says nothing about the course of the category.
     */
    public function testATeacherOfAnotherCourseCannotChangeOrDeleteACategory(): void
    {
        $ctx = $this->bootstrap('other');
        $client = $this->client($ctx['otherTeacher']);

        $this->request($client, 'PUT', $ctx['otherCourse'], $ctx['childId'], ['certificateValidityPeriod' => 30]);
        $this->assertResponseStatusCodeSame(403);
        $this->request($client, 'DELETE', $ctx['otherCourse'], $ctx['childId']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertNull($this->freshCategory($ctx['childId'])?->getCertificateValidityPeriod());
        $this->assertNotNull($this->freshCategory($ctx['childId']));
    }

    /**
     * A locked gradebook is final for its teacher.
     */
    public function testOnlyAnAdministratorDeletesALockedCategory(): void
    {
        $ctx = $this->bootstrap('locked');
        $this->lockCategory($ctx['childId']);

        $this->request($this->client($ctx['teacher']), 'DELETE', $ctx['course'], $ctx['childId']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->freshCategory($ctx['childId']));

        $admin = $this->createUser('gb_tpl_admin_locked', '', '', 'ROLE_ADMIN');
        $this->request($this->client($admin), 'DELETE', $ctx['course'], $ctx['childId']);
        $this->assertResponseStatusCodeSame(204);
    }

    /**
     * The validity period belongs to the category form, which checks the platform settings.
     */
    public function testTheGenericUpdateDoesNotChangeTheTemplateOrTheValidityPeriod(): void
    {
        $ctx = $this->bootstrap('generic');
        $documentId = $this->storeTemplate($ctx['otherCourse'], 'certificate', 'private');

        $this->request($this->client($ctx['teacher']), 'PUT', $ctx['course'], $ctx['childId'], [
            'document' => '/api/documents/'.$documentId,
            'certificateValidityPeriod' => 30,
        ]);

        $category = $this->freshCategory($ctx['childId']);
        $this->assertNull($category->getDocument());
        $this->assertNull($category->getCertificateValidityPeriod());
    }
}
