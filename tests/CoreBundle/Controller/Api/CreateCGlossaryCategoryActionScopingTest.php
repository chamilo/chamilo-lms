<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CGlossaryCategory;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * CreateCGlossaryCategoryAction used to take the target course from the query `cid`, or else from
 * the JSON body `cid`, while the security check (ROLE_CURRENT_COURSE_TEACHER/SESSION_TEACHER) is
 * granted from the request context CidReqListener resolves (cid or the legacy cidReq). A teacher
 * could therefore pass the security check on their own course (via cidReq) and still have the
 * category written into a victim course named in the body.
 */
final class CreateCGlossaryCategoryActionScopingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCategoryIsCreatedInTheAuthorizedCourseNotTheOneNamedInTheBody(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $ownCourse = $this->createCourse('Glossary Category Own');
        $ownCourse->setVisibility(Course::REGISTERED);
        $victimCourse = $this->createCourse('Glossary Category Victim');
        $victimCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('cglosscat_teacher');
        $ownCourse->addUserAsTeacher($teacher);
        $courseRepo->update($ownCourse);
        $courseRepo->update($victimCourse);

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher));

        // The attacker is a teacher of their own course only, addressed through cidReq (which
        // CidReqListener accepts just like cid), and names the victim course in the body.
        $response = $client->request(
            'POST',
            '/api/glossary_categories?cidReq='.$ownCourse->getCode(),
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => json_encode(['cid' => $victimCourse->getId(), 'title' => 'injected-category']),
            ]
        );

        $this->assertSame(201, $response->getStatusCode());
        $iid = (int) $response->toArray()['iid'];

        $category = $this->getEntityManager()->find(CGlossaryCategory::class, $iid);
        $this->assertNotNull($category);
        $courseOfLink = $category->getFirstResourceLink()?->getCourse();
        $this->assertSame(
            $ownCourse->getId(),
            $courseOfLink?->getId(),
            'The category must be written into the course that authorized the request, never the one named in the body.'
        );
    }

    public function testTeacherCanStillCreateACategoryInTheirOwnCourseByCid(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $ownCourse = $this->createCourse('Glossary Category Legit');
        $ownCourse->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('cglosscat_legit_teacher');
        $ownCourse->addUserAsTeacher($teacher);
        $courseRepo->update($ownCourse);

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher));
        $response = $client->request(
            'POST',
            '/api/glossary_categories?cid='.$ownCourse->getId(),
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => json_encode(['title' => 'legit-category']),
            ]
        );

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('legit-category', $response->toArray()['title']);
    }
}
