<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The blog, learning path and Dropbox creators must place the new node inside the course that
 * authorized the request. A teacher of course A passes their own cid while pointing the parent
 * (or the body cid) at course B; the node would otherwise land in B's path and subtree while its
 * link stays in A. Each denied case has a positive twin in the own course, which proves the 403
 * comes from the parent check and not from a teacher the test failed to set up. The learning
 * path ignores the body cid and stays in A. The blog, link, link category and glossary creators
 * must also ignore a parent passed in the query.
 */
final class CustomCreatorParentNodeScopeApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @return array{teacher: User, course: Course, foreignCourse: Course}
     */
    private function bootstrapScenario(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('CCPA'.$suffix);
        $foreignCourse = $this->createCourse('CCPB'.$suffix);
        $teacher = $this->createUser('ccp_teacher_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        return ['teacher' => $teacher, 'course' => $course, 'foreignCourse' => $foreignCourse];
    }

    private function nodeId(Course $course): int
    {
        return (int) $course->getResourceNode()?->getId();
    }

    private function query(Course $course): string
    {
        return '?cid='.$course->getId().'&sid=0&gid=0';
    }

    private function postBlog(array $ctx, int $parentNodeId): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'POST',
            '/api/c_blogs'.$this->query($ctx['course']),
            ['json' => [
                'title' => 'ccp blog',
                'parentResourceNodeId' => $parentNodeId,
                'resourceLinkList' => [['visibility' => 2]],
            ]],
        );
    }

    private function postLearningPath(array $ctx, Course $bodyCourse): ?int
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'POST',
            '/api/learning_paths'.$this->query($ctx['course']),
            ['json' => ['title' => 'ccp lp', 'cid' => (int) $bodyCourse->getId(), 'lpType' => 1, 'visibility' => 1]],
        );

        return 201 === $response->getStatusCode() ? (int) $response->toArray()['iid'] : null;
    }

    private function postDropboxFile(array $ctx, int $parentNodeId): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'POST',
            '/api/c_dropbox_files/upload'.$this->query($ctx['course']),
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => [
                        'filetype' => 'file',
                        'description' => 'ccp',
                        'recipients' => ['self'],
                        'parentResourceNodeId' => (string) $parentNodeId,
                    ],
                    'files' => ['uploadFile' => $this->getUploadedFile()],
                ],
            ],
        );
    }

    public function testTeacherCanCreateBlogUnderOwnCourse(): void
    {
        $ctx = $this->bootstrapScenario('blgok');

        $this->postBlog($ctx, $this->nodeId($ctx['course']));
        $this->assertResponseStatusCodeSame(201);
    }

    public function testTeacherCannotCreateBlogUnderNodeOfAnotherCourse(): void
    {
        $ctx = $this->bootstrapScenario('blgko');

        $before = $this->countChildNodes($ctx['foreignCourse']);

        $this->postBlog($ctx, $this->nodeId($ctx['foreignCourse']));
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame($before, $this->countChildNodes($ctx['foreignCourse']));
    }

    /**
     * Without a parent in the body, ResourceListener used to take parentResourceNodeId from the
     * query, which no creator checked. The creator must place the node under its own course.
     */
    #[DataProvider('provideCreatorsWithoutBodyParent')]
    public function testParentFromTheQueryIsIgnoredWithoutBodyParent(string $uri, array $payload): void
    {
        $ctx = $this->bootstrapScenario('qry'.substr(md5($uri), 0, 4));

        $ownBefore = $this->countChildNodes($ctx['course']);
        $foreignBefore = $this->countChildNodes($ctx['foreignCourse']);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'POST',
            $uri.$this->query($ctx['course']).'&parentResourceNodeId='.$this->nodeId($ctx['foreignCourse']),
            ['json' => $payload],
        );
        $this->assertResponseStatusCodeSame(201);

        $this->assertSame($foreignBefore, $this->countChildNodes($ctx['foreignCourse']));
        $this->assertSame($ownBefore + 1, $this->countChildNodes($ctx['course']));
    }

    public static function provideCreatorsWithoutBodyParent(): iterable
    {
        yield 'blog' => ['/api/c_blogs', [
            'title' => 'ccp blog',
            'resourceLinkList' => [['visibility' => 2]],
        ]];

        yield 'link' => ['/api/links', [
            'url' => 'https://example.com/',
            'title' => 'ccp link',
            'target' => '_self',
            'description' => '',
            'category' => 0,
            'parentResourceNodeId' => 0,
            'resourceLinkList' => [['visibility' => 2]],
        ]];

        yield 'link category' => ['/api/link_categories', [
            'category_title' => 'ccp category',
            'description' => '',
            'parentResourceNodeId' => 0,
            'resourceLinkList' => json_encode([['visibility' => 2]]),
        ]];

        yield 'glossary' => ['/api/glossaries', [
            'title' => 'ccp term',
            'description' => 'ccp definition',
            'resourceLinkList' => json_encode([['visibility' => 2]]),
        ]];
    }

    public function testTeacherCanCreateLearningPathInOwnCourse(): void
    {
        $ctx = $this->bootstrapScenario('lpok');

        $iid = $this->postLearningPath($ctx, $ctx['course']);
        $this->assertResponseStatusCodeSame(201);

        $lp = $this->getEntityManager()->find(CLp::class, $iid);
        $this->assertSame($this->nodeId($ctx['course']), (int) $lp?->getResourceNode()?->getParent()?->getId());
    }

    public function testLearningPathIgnoresTheCourseInTheBody(): void
    {
        $ctx = $this->bootstrapScenario('lpko');

        $before = $this->countChildNodes($ctx['foreignCourse']);

        $iid = $this->postLearningPath($ctx, $ctx['foreignCourse']);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame($before, $this->countChildNodes($ctx['foreignCourse']));

        $lp = $this->getEntityManager()->find(CLp::class, $iid);
        $this->assertSame($this->nodeId($ctx['course']), (int) $lp?->getResourceNode()?->getParent()?->getId());
    }

    public function testTeacherCanUploadDropboxFileUnderOwnCourse(): void
    {
        $ctx = $this->bootstrapScenario('dbxok');

        $this->postDropboxFile($ctx, $this->nodeId($ctx['course']));
        $this->assertResponseStatusCodeSame(201);
    }

    public function testTeacherCannotUploadDropboxFileUnderNodeOfAnotherCourse(): void
    {
        $ctx = $this->bootstrapScenario('dbxko');

        $before = $this->countChildNodes($ctx['foreignCourse']);

        $this->postDropboxFile($ctx, $this->nodeId($ctx['foreignCourse']));
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame($before, $this->countChildNodes($ctx['foreignCourse']));
    }

    private function countChildNodes(Course $course): int
    {
        return (int) $this->getEntityManager()
            ->getRepository(ResourceNode::class)
            ->count(['parent' => $this->nodeId($course)])
        ;
    }
}
