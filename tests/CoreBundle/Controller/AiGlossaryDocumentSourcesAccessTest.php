<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The glossary document picker lists every document of a course, unpublished ones included, so it
 * must be limited to the courses the teacher can edit. Being a teacher somewhere must not reveal the
 * drafts of an open course the teacher only visits.
 */
final class AiGlossaryDocumentSourcesAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string URI = '/ai/glossary_document_sources';

    public function testTeacherOfAnotherCourseCannotListItsDocuments(): void
    {
        // Any user can enter an open course, but only its teachers see a document that is not published.
        $victimCourse = $this->createCourse('AI glossary open victim course');
        $victimTeacher = $this->createTeacherOf($victimCourse, 'ai_glossary_victim_teacher');
        $this->createTextDocument($victimCourse, $victimTeacher, 'ai-glossary-victim-draft.txt', ResourceLink::VISIBILITY_DRAFT);

        $attackerCourse = $this->createCourse('AI glossary attacker course');
        $attacker = $this->createTeacherOf($attackerCourse, 'ai_glossary_attacker');

        $response = $this->listDocumentSources($attacker, $victimCourse);

        $this->assertResponseStatusCodeSame(403);
        $this->assertStringNotContainsString('ai-glossary-victim-draft', $response->getContent(false));
    }

    public function testTeacherOfTheCourseListsItsDocuments(): void
    {
        $course = $this->createCourse('AI glossary own course');
        $teacher = $this->createTeacherOf($course, 'ai_glossary_own_teacher');
        $this->createTextDocument($course, $teacher, 'ai-glossary-own-draft.txt', ResourceLink::VISIBILITY_DRAFT);

        $response = $this->listDocumentSources($teacher, $course);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('ai-glossary-own-draft', $response->getContent());
    }

    private function listDocumentSources(User $user, Course $course): ResponseInterface
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            self::URI,
            [
                'headers' => ['Accept' => 'application/json'],
                'query' => ['cid' => $course->getId()],
            ]
        );
    }

    private function createTeacherOf(Course $course, string $username): User
    {
        $teacher = $this->createUser($username, '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return $teacher;
    }

    private function createTextDocument(Course $course, User $creator, string $title, int $visibility): void
    {
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($title)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course, null, null, $visibility)
        ;

        /** @var CDocumentRepository $repository */
        $repository = self::getContainer()->get(CDocumentRepository::class);
        $repository->create($document);
        $repository->addFileFromString($document, $title, 'text/plain', 'glossary source', true);
    }
}
