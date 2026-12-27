<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\SearchEngineField;
use Chamilo\CoreBundle\Entity\SearchEngineFieldValue;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * The course that a request names, and the rows that a course relation opens, must be the ones
 * that the access check approved: neither a wider set nor a narrower one.
 */
final class AccessScopeFollowUpTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testANumericCidReqNamesTheCourseWithThatCode(): void
    {
        $byId = $this->createCourse('Scope by id '.uniqid());
        $byCode = $this->createCourse('Scope by code '.uniqid());
        $byCode->setCode((string) $byId->getId());
        $this->getEntityManager()->flush();

        $helper = self::getContainer()->get(CourseFromRequestHelper::class);
        $number = (string) $byId->getId();

        $this->assertSame($byCode->getId(), $helper->resolveCourse(new Request(['cidReq' => $number]))?->getId());
        $this->assertSame($byId->getId(), $helper->resolveCourse(new Request(['cid' => $number]))?->getId());
        $this->assertSame(
            $byId->getId(),
            $helper->resolveCourse(new Request(['cid' => $number, 'cidReq' => $number]))?->getId()
        );
    }

    /**
     * The course whose roles the user gets and the course the documents are matched against must be the same one.
     */
    public function testANumericCidReqGivesNoRightsOnTheCourseWithThatId(): void
    {
        $teacher = $this->createUser('scope_code_'.uniqid(), '', '', 'ROLE_TEACHER');
        $foreign = $this->createCourse('Scope foreign '.uniqid());
        $own = $this->createCourse('Scope own '.uniqid());
        $own->setCode((string) $foreign->getId());
        $own->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();

        $foreignUri = '/api/documents/'.$this->createDocument($foreign)->getIid().'?cidReq='.$foreign->getId();
        $ownUri = '/api/documents/'.$this->createDocument($own)->getIid().'?cidReq='.$own->getCode();
        $token = $this->getUserTokenFromUser($teacher);

        foreach (['GET', 'DELETE'] as $method) {
            $this->createClientWithCredentials($token)->request($method, $foreignUri);
            $this->assertResponseStatusCodeSame(403);
        }

        $this->createClientWithCredentials($token)->request('GET', $ownUri);
        $this->assertResponseIsSuccessful();
    }

    public function testSearchFieldValuesAreLimitedToTheRequestedNode(): void
    {
        $em = $this->getEntityManager();
        $teacher = $this->createUser('scope_sefv_'.uniqid(), '', '', 'ROLE_TEACHER');
        $own = $this->createCourse('Scope own '.uniqid());
        $own->addUserAsTeacher($teacher);
        $foreign = $this->createCourse('Scope foreign '.uniqid());

        $field = (new SearchEngineField())->setCode('~')->setTitle('Scope');
        $em->persist($field);
        foreach (['own value' => $own, 'foreign value' => $foreign] as $value => $course) {
            $em->persist(
                (new SearchEngineFieldValue())
                    ->setField($field)
                    ->setResourceNode($course->getResourceNode())
                    ->setValue($value)
            );
        }
        $em->flush();

        // The creator of a node may view it, so the check of the extension passes.
        $own->getResourceNode()->setCreator($teacher);
        $em->flush();

        // The search filter drops a value under a string key, but the extension reads it.
        foreach (['resourceNode=', 'resourceNode[x]='] as $filter) {
            $response = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
                'GET',
                '/api/search_engine_field_values?'.$filter.$own->getResourceNode()->getId()
            );

            $this->assertResponseIsSuccessful();
            $this->assertStringContainsString('own value', $response->getContent());
            $this->assertStringNotContainsString('foreign value', $response->getContent());
        }
    }

    public function testAClosedCourseOpensItsSessionGradebookToTheSessionCoachesOnly(): void
    {
        $em = $this->getEntityManager();
        $suffix = uniqid();
        $sessionLearner = $this->createUser('scope_gb_session_'.$suffix);
        $courseLearner = $this->createUser('scope_gb_course_'.$suffix);
        $courseCoach = $this->createUser('scope_gb_coach_'.$suffix);

        $course = $this->createCourse('Scope closed '.$suffix);
        $course->setVisibility(Course::CLOSED);
        $course->addUserAsStudent($courseLearner);

        $session = $this->createSession('Scope session '.$suffix);
        $session->addCourse($course);
        $session->addUserInCourse(Session::STUDENT, $sessionLearner, $course);
        $session->addUserInCourse(Session::COURSE_COACH, $courseCoach, $course);

        $categories = [];
        foreach (['base' => null, 'session' => $session] as $name => $categorySession) {
            $category = (new GradebookCategory())
                ->setTitle('Scope '.$name)
                ->setCourse($course)
                ->setSession($categorySession)
                ->setWeight(100)
                ->setVisible(true)
                ->setLocked(0)
            ;
            $em->persist($category);
            $categories[$name] = $category;
        }
        $em->flush();

        $this->assertSame(200, $this->requestStatus($courseCoach, $categories['session']));
        $this->assertSame(403, $this->requestStatus($courseCoach, $categories['base']));
        $this->assertSame(403, $this->requestStatus($sessionLearner, $categories['session']));
        $this->assertSame(403, $this->requestStatus($sessionLearner, $categories['base']));
        $this->assertSame(403, $this->requestStatus($courseLearner, $categories['base']));
        $this->assertSame(403, $this->requestStatus($courseLearner, $categories['session']));
    }

    public function testAGeneralCoachWhoCoachesOneCourseReadsTheTrackingOfTheOthers(): void
    {
        $em = $this->getEntityManager();
        $suffix = uniqid();
        $coach = $this->createUser('scope_trk_coach_'.$suffix, '', '', 'ROLE_TEACHER');
        $courseCoach = $this->createUser('scope_trk_cc_'.$suffix, '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('scope_trk_learner_'.$suffix);

        $coached = $this->createCourse('Scope coached '.$suffix);
        $other = $this->createCourse('Scope other '.$suffix);

        $session = $this->createSession('Scope tracking '.$suffix);
        $session->addCourse($coached)->addCourse($other)->addGeneralCoach($coach);
        $session->addUserInCourse(Session::COURSE_COACH, $coach, $coached);
        $session->addUserInCourse(Session::COURSE_COACH, $courseCoach, $coached);
        $session->addUserInCourse(Session::STUDENT, $learner, $other);
        $em->flush();

        $uri = '/api/tracking/user_gradebook_result_in_course_and_session?userId='.$learner->getId()
            .'&courseId='.$other->getId().'&sessionId='.$session->getId().'&sid='.$session->getId();

        foreach ([200 => $coach, 403 => $courseCoach] as $status => $user) {
            $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
            $client->request('GET', $uri);
            $this->assertResponseStatusCodeSame($status);
        }
    }

    private function createDocument(Course $course): CDocument
    {
        $document = (new CDocument())
            ->setFiletype('folder')
            ->setTitle('Scope document')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($document);

        return $document;
    }

    private function requestStatus(object $user, GradebookCategory $category): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/gradebook_categories/'.$category->getId())
            ->getStatusCode()
        ;
    }
}
