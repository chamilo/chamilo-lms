<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Entity;

use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use ReflectionProperty;

/**
 * updated_at is declared "ON UPDATE CURRENT_TIMESTAMP" for MySQL/MariaDB only (SQLite and PostgreSQL have no such
 * thing): the application sets it, through the PreUpdate callback, on every platform.
 */
final class CSurveyAnswerUpdatedAtPersistenceTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnUpdateSetsUpdatedAtFromTheApplication(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('surveyanswerupdatedat');
        $teacher = $this->createUser('surveyanswerupdatedat_teacher');

        $survey = (new CSurvey())
            ->setTitle('survey')
            ->setCode('surveyupdatedat')
            ->setParent($course)
            ->setCreator($teacher)
        ;
        $em->persist($survey);
        $question = (new CSurveyQuestion())
            ->setSurvey($survey)
            ->setSurveyQuestion('hola?')
            ->setIsMandatory(false)
            ->setDisplay('display')
            ->setSort(0)
            ->setSharedQuestionId(0)
            ->setSurveyQuestionComment('')
            ->setMaxValue(100)
            ->setSurveyGroupPri(0)
            ->setSurveyGroupSec1(0)
            ->setSurveyGroupSec2(0)
            ->setType('type')
        ;
        $em->persist($question);
        $answer = (new CSurveyAnswer())
            ->setSurvey($survey)
            ->setQuestion($question)
            ->setOptionId('1')
            ->setValue(1)
            ->setUser('student')
            ->setSessionId(null)
        ;
        $em->persist($answer);
        $em->flush();
        $this->assertNotNull($answer->getUpdatedAt(), 'set when the answer is created');

        // An old value that only the callback can replace: a database default cannot reach the entity in memory.
        $old = new DateTime('2000-01-01 00:00:00', new DateTimeZone('UTC'));
        $this->setUpdatedAt($answer, $old);
        $answer->setValue(2);
        $em->flush();

        $this->assertGreaterThan(
            new DateTime('2020-01-01', new DateTimeZone('UTC')),
            $answer->getUpdatedAt(),
            'an update of the answer must refresh updatedAt'
        );
    }

    private function setUpdatedAt(CSurveyAnswer $answer, DateTime $value): void
    {
        $property = new ReflectionProperty(CSurveyAnswer::class, 'updatedAt');
        $property->setValue($answer, $value);
    }
}
