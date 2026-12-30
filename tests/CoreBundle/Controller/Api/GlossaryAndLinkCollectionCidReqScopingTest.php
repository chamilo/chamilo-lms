<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Repository\CGlossaryRepository;
use Chamilo\CourseBundle\Repository\CLinkRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * GetGlossaryCollectionController and GetLinksCollectionController used to take the course only
 * from the `cid` query parameter, while the request context (and so the ROLE_CURRENT_COURSE_STUDENT
 * security check) is resolved by CidReqListener from `cid` OR the legacy `cidReq` (course code).
 * A request with `cidReq` only therefore passed the security check as a member of some course, but
 * the controller's own `$course` stayed null, and getResourcesByCourse(null, ...) returned every
 * course's rows unfiltered.
 */
final class GlossaryAndLinkCollectionCidReqScopingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @return array{courseA: Course, courseB: Course, studentA: User}
     */
    private function bootstrapScenario(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $courseA = $this->createCourse('CidReq Scoping Course A '.$suffix);
        $courseA->setVisibility(Course::REGISTERED);
        $courseB = $this->createCourse('CidReq Scoping Course B '.$suffix);
        $courseB->setVisibility(Course::REGISTERED);

        $teacherB = $this->createUser('cidreq_teacher_b_'.$suffix);
        $studentA = $this->createUser('cidreq_student_a_'.$suffix);

        $courseA->addUserAsStudent($studentA);
        $courseB->addUserAsTeacher($teacherB);
        $courseRepo->update($courseA);
        $courseRepo->update($courseB);

        /** @var CGlossaryRepository $glossaryRepo */
        $glossaryRepo = self::getContainer()->get(CGlossaryRepository::class);
        $term = (new CGlossary())
            ->setTitle('SECRET-term-'.$suffix)
            ->setDescription('secret of course B')
            ->setParent($courseB)
            ->setCreator($teacherB)
            ->addCourseLink($courseB)
        ;
        $glossaryRepo->create($term);

        /** @var CLinkRepository $linkRepo */
        $linkRepo = self::getContainer()->get(CLinkRepository::class);
        $link = (new CLink())
            ->setUrl('https://example.org/secret-'.$suffix)
            ->setTitle('SECRET-link-'.$suffix)
            ->setDescription('secret link of course B')
            ->setParent($courseB)
            ->setCreator($teacherB)
            ->addCourseLink($courseB)
        ;
        $linkRepo->create($link);

        return [
            'courseA' => $courseA,
            'courseB' => $courseB,
            'studentA' => $studentA,
        ];
    }

    public function testGlossaryCollectionViaCidReqIsScopedToTheOwnCourse(): void
    {
        $ctx = $this->bootstrapScenario('glossary');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['studentA']));

        // Legitimate flow: addressing the own course by cid still works and is correctly empty.
        $response = $client->request('GET', '/api/glossaries?cid='.$ctx['courseA']->getId());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame([], $response->toArray());

        // The vulnerable path: addressing the own course by the legacy cidReq must stay scoped
        // to that course too, never fall back to every course's terms.
        $response = $client->request('GET', '/api/glossaries?cidReq='.$ctx['courseA']->getCode());
        $this->assertResponseStatusCodeSame(200);
        $titles = array_column($response->toArray(), 'title');
        $this->assertSame([], $titles, 'A cidReq-only request must not leak another course\'s glossary terms.');
    }

    public function testLinksCollectionViaCidReqIsScopedToTheOwnCourse(): void
    {
        $ctx = $this->bootstrapScenario('links');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['studentA']));

        $response = $client->request('GET', '/api/links?cidReq='.$ctx['courseA']->getCode());
        $this->assertResponseStatusCodeSame(200);
        $data = $response->toArray();
        $this->assertArrayNotHasKey('linksWithoutCategory', $data, 'A cidReq-only request must not leak another course\'s links.');
    }

    public function testCollectionsRefuseAMissingCourseContext(): void
    {
        $ctx = $this->bootstrapScenario('missing');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['studentA']));

        // With no cid/cidReq at all, CourseContextRoleListener grants neither contextual role,
        // so the operation's own security expression already denies the request before the
        // controller's requireDoctrineCourseEntity() would otherwise do so.
        $client->request('GET', '/api/glossaries');
        $this->assertResponseStatusCodeSame(403);
    }
}
