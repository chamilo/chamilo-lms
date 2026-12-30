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

/**
 * The application sets the dates of an answer (Gedmo) on every platform: the database has no default for them.
 */
final class CSurveyAnswerUpdatedAtPersistenceTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnUpdateRefreshesUpdatedAtAndKeepsCreatedAt(): void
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
        $this->assertNotNull($answer->getCreatedAt());
        $this->assertNotNull($answer->getUpdatedAt());

        $this->changeAnswerDatedAs($answer, '2000-01-01 00:00:00');

        $this->assertSame('2000-01-01 00:00:00', $answer->getCreatedAt()->format('Y-m-d H:i:s'));
        $this->assertGreaterThan(new DateTime('2020-01-01', new DateTimeZone('UTC')), $answer->getUpdatedAt());

        // An answer older than the columns: its creation date is unknown, and an update must not invent one.
        $this->changeAnswerDatedAs($answer, null);

        $this->assertNull($answer->getCreatedAt());
        $this->assertNotNull($answer->getUpdatedAt());
    }

    private function changeAnswerDatedAs(CSurveyAnswer $answer, ?string $date): void
    {
        $em = $this->getEntityManager();
        $em->getConnection()->update('c_survey_answer', ['created_at' => $date, 'updated_at' => $date], ['iid' => $answer->getIid()]);
        $em->refresh($answer);

        $answer->setValue($answer->getValue() + 1);
        $em->flush();
        $em->refresh($answer);
    }
}
