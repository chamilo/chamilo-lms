<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Document\DocumentRecycleBin;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
/*
 * The recycle bin of the documents tool, through the API and with real stored files.
 */
use DateTime;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class CDocumentRecycleBinTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testPermanentDeleteRemovesTheStoredFile(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('purge');
        $document = $this->fileIn('purge.txt', [$course], $teacher);
        $file = $document->getResourceNode()->getResourceFiles()->first();
        $path = (string) self::getContainer()->get(ResourceNodeRepository::class)->getFilename($file);
        $this->assertTrue($this->isStored($path), 'The file must exist before the test deletes it.');

        $token = $this->getUserTokenFromUser($teacher);
        $this->assertSame(204, $this->delete($token, $document, $course));
        $this->assertTrue($this->isStored($path), 'A document in the bin must keep its file.');

        $entry = $this->onlyEntry($token, $course);
        $this->assertSame(200, $this->binAction($token, $entry, 'purge', $course));
        $this->assertFalse($this->isStored($path), 'Permanent deletion must free the storage.');
        $this->assertSame([], $this->entries($token, $course));
    }

    public function testRestoredTopLevelFileIsListedAgain(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('restore');
        $document = $this->fileIn('restore.txt', [$course], $teacher);

        $this->assertDeleteAndRestoreListsAgain($course, $teacher, $document, 'restore.txt');
    }

    /**
     * Certificates and other tools create a separate "documents root" node. The documents tool lists
     * the children of the course node, so a restored file must go back there.
     */
    public function testRestoredTopLevelFileIsListedAgainWhenTheCourseHasADocumentsRoot(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('restore_root');
        $this->addDocumentsRoot($course);
        $document = $this->fileIn('restore-root.txt', [$course], $teacher);

        $this->assertDeleteAndRestoreListsAgain($course, $teacher, $document, 'restore-root.txt');
    }

    /**
     * A coach manages one session of the course, not the content of the course itself.
     */
    public function testSessionCoachCannotPurgeADocumentOfTheBaseCourse(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('coach');
        // On an open course the coach would only get the roles of a visitor.
        $course->setVisibility(Course::REGISTERED);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $this->addDocumentsRoot($course);
        $coach = $this->createUser('bin_session_coach', '', '', 'ROLE_TEACHER');
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $session = $this->createSession('Recycle bin session');
        // A new session is read only for its coaches.
        $session
            ->setAccessStartDate(new DateTime('-1 month'))
            ->setAccessEndDate(new DateTime('+1 month'))
            ->setCoachAccessStartDate(new DateTime('-1 month'))
            ->setCoachAccessEndDate(new DateTime('+1 month'))
            ->setVisibility(Session::AVAILABLE)
        ;
        $session->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);
        $sessionRepo->update($session);

        // A folder has no stored file, so the outcome depends on the permission alone.
        $folder = $this->folderIn('base-course-folder', $course, $teacher);
        $teacherToken = $this->getUserTokenFromUser($teacher);
        $this->assertSame(204, $this->delete($teacherToken, $folder, $course));
        $entry = $this->onlyEntry($teacherToken, $course);

        $coachToken = $this->getUserTokenFromUser($coach);
        // Control: the coach does reach the recycle bin of the session, so a refusal is about this entry.
        $this->createClientWithCredentials($coachToken)->request(
            'GET',
            '/api/documents/recycle-bin?cid='.$course->getId().'&sid='.$session->getId(),
        );
        $this->assertResponseIsSuccessful();

        $status = $this->binAction($coachToken, $entry, 'purge', $course, $session);

        $this->assertContains($status, [403, 404], 'A session coach must not purge base course content.');
        $this->assertCount(1, $this->entries($teacherToken, $course));

        // What belongs to their session alone is theirs to manage.
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $course->getId());
        $session = $em->find(Session::class, $session->getId());
        $coach = $em->find(User::class, $coach->getId());
        $own = (new CDocument())
            ->setFiletype('folder')
            ->setTitle('session-folder')
            ->setParent($course)
            ->setCreator($coach)
            ->addCourseLink($course, $session)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($own);
        $query = '?cid='.$course->getId().'&sid='.$session->getId();
        $this->createClientWithCredentials($this->getUserToken([], true))->request('DELETE', '/api/documents/'.$own->getIid().$query);
        $this->assertResponseStatusCodeSame(204);
        $listed = $this->createClientWithCredentials($coachToken)
            ->request('GET', '/api/documents/recycle-bin'.$query)
            ->toArray()['items']
        ;
        $this->assertSame(['session-folder'], array_column($listed, 'title'));
        $this->assertSame(200, $this->binAction($coachToken, $listed[0]['id'], 'purge', $course, $session));
    }

    /**
     * Deleting a shared document in one course must not give its teacher rights in the other course.
     */
    public function testDeletingInOneCourseGivesNoRightsOnTheCopyOfAnotherCourse(): void
    {
        [$courseA, $teacherA] = $this->courseWithTeacher('shared_a');
        [$courseB] = $this->courseWithTeacher('shared_b');
        // Not created by the teacher: a creator keeps every right on a document, in any course.
        $document = $this->fileIn('shared.txt', [$courseA, $courseB], $this->getAdmin());
        $adminToken = $this->getUserToken([], true);
        $token = $this->getUserTokenFromUser($teacherA);

        // Control: without the recycle bin entry, the teacher of A has no such right in B.
        $this->assertSame(403, $this->delete($token, $document, $courseB));

        $this->assertSame(204, $this->delete($adminToken, $document, $courseA));
        $this->assertSame(403, $this->delete($token, $document, $courseB));
    }

    public function testPermanentlyDeletingAFolderDeletesItsContent(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('folder_purge');
        $this->addDocumentsRoot($course);
        $folder = $this->folderIn('parent-folder', $course, $teacher);
        // A folder inside: it has no stored file, so this does not depend on how files are removed.
        $child = $this->folderIn('child-folder', $course, $teacher, $folder);
        $childId = (int) $child->getIid();
        $token = $this->getUserTokenFromUser($teacher);

        $this->assertSame(204, $this->delete($token, $folder, $course));
        $this->assertSame(200, $this->binAction($token, $this->onlyEntry($token, $course), 'purge', $course));

        $status = $this->createClientWithCredentials($token)
            ->request('GET', '/api/documents/'.$childId.'?cid='.$course->getId())
            ->getStatusCode()
        ;
        $this->assertSame(404, $status, 'The content of a permanently deleted folder must be gone too.');
    }

    public function testRestoringAFolderLeavesFilesDeletedBeforeItInTheBin(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('nested');
        // Keeps this test independent of how a course without this node is restored.
        $this->addDocumentsRoot($course);
        $folder = $this->folderIn('nested-folder', $course, $teacher);
        $file = $this->fileIn('exam-answers.txt', [$course], $teacher, $folder);
        $fileNodeId = (int) $file->getResourceNode()->getId();
        $token = $this->getUserTokenFromUser($teacher);

        $this->assertSame(204, $this->delete($token, $file, $course));
        $this->assertSame(204, $this->delete($token, $folder, $course));

        $folderEntries = array_filter(
            $this->entries($token, $course),
            static fn (array $entry): bool => 'nested-folder' === $entry['title'],
        );
        $this->assertCount(1, $folderEntries);
        $this->assertSame(200, $this->binAction($token, (int) reset($folderEntries)['id'], 'restore', $course));

        $live = $this->getEntityManager()->getRepository(ResourceLink::class)->count([
            'resourceNode' => $fileNodeId,
            'deletedAt' => null,
        ]);
        $this->assertSame(0, $live, 'A file deleted on its own must not be published again with its folder.');
    }

    public function testPurgingAFolderAlsoRemovesWhatWasDeletedFromItBefore(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('leftover');
        $folder = $this->folderIn('leftover-folder', $course, $teacher);
        $file = $this->fileIn('leftover.txt', [$course], $teacher, $folder);
        $fileId = (int) $file->getIid();
        $token = $this->getUserTokenFromUser($teacher);
        $this->assertSame(204, $this->delete($token, $file, $course));
        $this->assertSame(204, $this->delete($token, $folder, $course));
        $ids = array_column($this->entries($token, $course), 'id', 'title');
        $this->assertCount(2, $ids);

        $this->assertSame(200, $this->binAction($token, $ids['leftover-folder'], 'purge', $course));

        $this->assertSame([], $this->entries($token, $course));
        $this->assertNull(self::getContainer()->get(CDocumentRepository::class)->find($fileId));
    }

    /**
     * The date names a deletion, and it is stored in UTC whatever the time zone of PHP is.
     */
    public function testDeletionsOfTheSameSecondStayApartWhenPhpIsNotInUtc(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            [$course, $teacher] = $this->courseWithTeacher('timezone');
            $folder = $this->folderIn('parent', $course, $teacher);
            $children = [];
            foreach (['first', 'second', 'third'] as $title) {
                $children[] = $this->folderIn($title, $course, $teacher, $folder);
            }
            $token = $this->getUserTokenFromUser($teacher);
            foreach ($children as $child) {
                $this->assertSame(204, $this->delete($token, $child, $course));
            }
            // Take the next seconds too: the folder meets one of them even if the clock moves on.
            $now = time();
            foreach ($children as $delay => $child) {
                $this->getEntityManager()->getConnection()->executeStatement(
                    'UPDATE resource_link SET deleted_at = ? WHERE resource_node_id = ?',
                    [gmdate('Y-m-d H:i:s', $now + $delay), $child->getResourceNode()->getId()],
                );
            }

            $this->assertSame(204, $this->delete($token, $folder, $course));

            $this->assertEqualsCanonicalizing(
                ['parent', 'first', 'second', 'third'],
                array_column($this->entries($token, $course), 'title'),
            );
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testThePurgeCommandRemovesOnlyExpiredDocuments(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('command');
        $old = $this->fileIn('old.txt', [$course], $teacher);
        $recent = $this->fileIn('recent.txt', [$course], $teacher);
        [$oldId, $oldNode, $recentId] = [(int) $old->getIid(), (int) $old->getResourceNode()->getId(), (int) $recent->getIid()];
        $token = $this->getUserTokenFromUser($teacher);
        $this->assertSame(204, $this->delete($token, $old, $course));
        $this->assertSame(204, $this->delete($token, $recent, $course));
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE resource_link SET deleted_at = '2000-01-01 00:00:00' WHERE resource_node_id = ?",
            [$oldNode],
        );
        $this->getEntityManager()->clear();

        $stats = self::getContainer()->get(DocumentRecycleBin::class)->run(24, 100, true, 0);

        $this->assertSame(1, $stats['document_recycle_bin']['purged']);
        $this->assertNull(self::getContainer()->get(CDocumentRepository::class)->find($oldId));
        $this->assertNotNull(self::getContainer()->get(CDocumentRepository::class)->find($recentId));
    }

    public function testPurgingInOneCourseKeepsTheBinOfAnotherCourse(): void
    {
        [$courseA] = $this->courseWithTeacher('both_a');
        [$courseB] = $this->courseWithTeacher('both_b');
        $document = $this->fileIn('both.txt', [$courseA, $courseB], $this->getAdmin());
        $token = $this->getUserToken([], true);
        $this->assertSame(204, $this->delete($token, $document, $courseA));
        $this->assertSame(204, $this->delete($token, $document, $courseB));

        $this->assertSame(200, $this->binAction($token, $this->onlyEntry($token, $courseA), 'purge', $courseA));

        $this->assertSame([], $this->entries($token, $courseA));
        $this->assertSame(200, $this->binAction($token, $this->onlyEntry($token, $courseB), 'restore', $courseB));
    }

    public function testAnyTeacherOfTheCourseCanPurgeAndItIsLogged(): void
    {
        [$course, $author] = $this->courseWithTeacher('author');
        $other = $this->createUser('bin_teacher_other');
        $course->addUserAsTeacher($other);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $document = $this->fileIn('theirs.txt', [$course], $author);
        $documentId = (int) $document->getIid();
        $this->assertSame(204, $this->delete($this->getUserTokenFromUser($author), $document, $course));
        $token = $this->getUserTokenFromUser($other);

        $this->assertSame(200, $this->binAction($token, $this->onlyEntry($token, $course), 'purge', $course));

        $log = $this->getEntityManager()->getConnection()->fetchAssociative(
            "SELECT default_user_id, c_id, default_value FROM track_e_default WHERE default_event_type = 'document_purged' ORDER BY default_id DESC",
        );
        $this->assertSame([(int) $other->getId(), (int) $course->getId()], [(int) $log['default_user_id'], (int) $log['c_id']]);
        $this->assertSame(['iid' => $documentId, 'title' => 'theirs.txt'], unserialize($log['default_value']));
    }

    public function testDeletingWithoutACourseIsRefusedForASharedDocument(): void
    {
        [$courseA] = $this->courseWithTeacher('nocid_a');
        [$courseB] = $this->courseWithTeacher('nocid_b');
        $document = $this->fileIn('nocid.txt', [$courseA, $courseB], $this->getAdmin());
        $token = $this->getUserToken([], true);

        $this->createClientWithCredentials($token)->request('DELETE', '/api/documents/'.$document->getIid());

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([], $this->entries($token, $courseA));
        $this->assertSame([], $this->entries($token, $courseB));
    }

    public function testTheContentOfADeletedCourseIsStillPurged(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('gone');
        $document = $this->fileIn('gone.txt', [$course], $teacher);
        [$documentId, $nodeId, $courseId] = [(int) $document->getIid(), (int) $document->getResourceNode()->getId(), (int) $course->getId()];
        $this->assertSame(204, $this->delete($this->getUserTokenFromUser($teacher), $document, $course));
        $db = $this->getEntityManager()->getConnection();
        $db->executeStatement("UPDATE resource_link SET deleted_at = '2000-01-01 00:00:00' WHERE resource_node_id = ?", [$nodeId]);
        $db->executeStatement("UPDATE course SET deleted_at = '2000-01-01 00:00:00' WHERE id = ?", [$courseId]);
        $this->getEntityManager()->clear();

        self::getContainer()->get(DocumentRecycleBin::class)->run(24, 100, true, 0);

        $this->assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM c_document WHERE iid = ?', [$documentId]));
    }

    public function testDeletingACourseRemovesTheFilesOfItsRecycleBin(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('course_delete');
        $document = $this->fileIn('course-delete.txt', [$course], $teacher);
        $file = $document->getResourceNode()->getResourceFiles()->first();
        $path = (string) self::getContainer()->get(ResourceNodeRepository::class)->getFilename($file);
        $courseId = (int) $course->getId();
        $this->assertSame(204, $this->delete($this->getUserTokenFromUser($teacher), $document, $course));
        $this->getEntityManager()->clear();

        $request = new Request();
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        self::getContainer()->get(CourseHelper::class)->deleteCourse($this->getEntityManager()->find(Course::class, $courseId), true);

        $this->assertFalse($this->isStored($path));
    }

    public function testADeletedFolderIsNotReusedAndNoLongerACertificateTemplate(): void
    {
        [$course, $teacher] = $this->courseWithTeacher('reuse');
        $folder = $this->folderIn('chat_conversations', $course, $teacher);
        $template = $this->fileIn('certificate.html', [$course], $teacher);
        $category = (new GradebookCategory())->setTitle('Scores')->setCourse($course)->setUser($teacher)->setWeight(100)->setVisible(true)->setDocument($template);
        $this->getEntityManager()->persist($category);
        $this->getEntityManager()->flush();
        [$folderNodeId, $categoryId] = [(int) $folder->getResourceNode()->getId(), (int) $category->getId()];
        $token = $this->getUserTokenFromUser($teacher);
        $this->assertSame(204, $this->delete($token, $folder, $course));
        $this->assertSame(204, $this->delete($token, $template, $course));

        $em = $this->getEntityManager();
        $em->clear();
        $repo = self::getContainer()->get(CDocumentRepository::class);
        $courseNode = $em->find(Course::class, $course->getId())->getResourceNode();

        $this->assertNotSame($folderNodeId, $repo->findChildDocumentFolderByTitle($courseNode, 'chat_conversations')?->getId());
        $this->assertNotSame($folderNodeId, $repo->findChildNodeByTitle($courseNode, 'chat_conversations')?->getId());
        $this->assertNull($em->find(GradebookCategory::class, $categoryId)->getDocument());
    }

    private function assertDeleteAndRestoreListsAgain(
        Course $course,
        User $teacher,
        CDocument $document,
        string $title,
    ): void {
        $token = $this->getUserTokenFromUser($teacher);
        $this->assertContains($title, $this->topLevelTitles($token, $course));

        $this->assertSame(204, $this->delete($token, $document, $course));
        $this->assertNotContains($title, $this->topLevelTitles($token, $course));

        $entry = $this->onlyEntry($token, $course);
        $this->assertSame(200, $this->binAction($token, $entry, 'restore', $course));
        $this->assertContains($title, $this->topLevelTitles($token, $course));
    }

    /**
     * @return array{Course, User}
     */
    private function courseWithTeacher(string $suffix): array
    {
        $course = $this->createCourse('Recycle bin '.$suffix);
        $teacher = $this->createUser('bin_teacher_'.$suffix);
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return [$course, $teacher];
    }

    /**
     * @param list<Course> $courses the first one holds the document, the others share it
     */
    private function fileIn(string $title, array $courses, User $creator, ?CDocument $parent = null): CDocument
    {
        $repo = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($title)
            ->setParent($parent ?? $courses[0])
            ->setCreator($creator)
        ;
        foreach ($courses as $course) {
            $document->addCourseLink($course);
        }
        $repo->create($document);
        $repo->addFileFromString($document, $title, 'text/plain', 'content of '.$title, true);

        return $document;
    }

    private function folderIn(string $title, Course $course, User $creator, ?CDocument $parent = null): CDocument
    {
        $folder = (new CDocument())
            ->setFiletype('folder')
            ->setTitle($title)
            ->setParent($parent ?? $course)
            ->setCreator($creator)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($folder);

        return $folder;
    }

    /**
     * Same node as CDocumentRepository::ensureCourseDocumentsRootNode(), which needs a browser session.
     */
    private function addDocumentsRoot(Course $course): void
    {
        $em = $this->getEntityManager();
        $node = (new ResourceNode())
            ->setTitle('Documents')
            ->setResourceType(self::getContainer()->get(CDocumentRepository::class)->getResourceType())
            ->setCreator($this->getAdmin())
            ->setParent($course->getResourceNode())
        ;
        $node->addResourceLink((new ResourceLink())->setCourse($course)->setVisibility(ResourceLink::VISIBILITY_PUBLISHED));
        $em->persist($node);
        $em->flush();
    }

    private function isStored(string $path): bool
    {
        return self::getContainer()->get(ResourceNodeRepository::class)->getFileSystem()->fileExists($path);
    }

    private function delete(string $token, CDocument $document, Course $course): int
    {
        return $this->createClientWithCredentials($token)->request(
            'DELETE',
            '/api/documents/'.$document->getIid().'?cid='.$course->getId(),
        )->getStatusCode();
    }

    private function binAction(string $token, int $entry, string $action, Course $course, ?Session $session = null): int
    {
        $query = '?cid='.$course->getId().(null !== $session ? '&sid='.$session->getId() : '');

        return $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/documents/recycle-bin/'.$entry.'/'.$action.$query,
        )->getStatusCode();
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function entries(string $token, Course $course): array
    {
        return $this->createClientWithCredentials($token)->request(
            'GET',
            '/api/documents/recycle-bin?cid='.$course->getId(),
        )->toArray()['items'];
    }

    private function onlyEntry(string $token, Course $course): int
    {
        $entries = $this->entries($token, $course);
        $this->assertCount(1, $entries);

        return (int) $entries[0]['id'];
    }

    /**
     * @return list<string>
     */
    private function topLevelTitles(string $token, Course $course): array
    {
        $payload = $this->createClientWithCredentials($token)->request('GET', '/api/documents', [
            'query' => [
                'cid' => $course->getId(),
                'loadNode' => 1,
                'resourceNode.parent' => $course->getResourceNode()->getId(),
            ],
        ])->toArray();

        return array_column($payload['hydra:member'], 'title');
    }
}
