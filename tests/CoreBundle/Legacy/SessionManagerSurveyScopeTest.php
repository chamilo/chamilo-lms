<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The survey overview of a session report only reads a survey of the requested course.
 */
final class SessionManagerSurveyScopeTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testASurveyOnlyBelongsToItsOwnCourse(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());

        $course = $this->createCourse('survey_scope_own');
        $other = $this->createCourse('survey_scope_other');

        $survey = (new CSurvey())
            ->setCode('survey_scope')
            ->setTitle('survey_scope')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $em = $this->getEntityManager();
        $em->persist($survey);
        $em->flush();
        $surveyId = (int) $survey->getIid();

        $this->assertTrue(SessionManager::surveyBelongsToCourseSession($surveyId, (int) $course->getId(), 0));
        $this->assertFalse(SessionManager::surveyBelongsToCourseSession($surveyId, (int) $other->getId(), 0));
        $this->assertFalse(SessionManager::surveyBelongsToCourseSession(0, (int) $course->getId(), 0));
    }
}
