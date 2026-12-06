<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use SurveyManager;

/**
 * SurveyManager::getAnswerRowsOfSurvey(): the answers read by the "Export by class" action of survey/survey_list.php,
 * which filtered c_survey_answer by c_id (the column is gone: the course is the one of the survey).
 */
final class W23SurveyAnswerRowsTest extends KernelTestCase
{
    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/survey/survey_list.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function survey(): int
    {
        $this->conn->insert('c_survey', [
            'code' => 'w23sa_'.(++$this->seq).uniqid(), 'title' => 'w23 survey', 'lang' => 'english',
            'avail_from' => '2026-01-01 00:00:00', 'avail_till' => '2026-12-31 00:00:00', 'is_shared' => '0',
            'template' => 'template', 'creation_date' => '2026-01-01 00:00:00', 'invited' => 0, 'answered' => 0,
            'invite_mail' => '', 'reminder_mail' => '', 'mail_subject' => '', 'anonymous' => '0', 'shuffle' => 0,
            'one_question_per_page' => 0, 'survey_version' => '', 'survey_type' => 0, 'show_form_profile' => 0,
            'form_fields' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function question(int $surveyId): int
    {
        $this->conn->insert('c_survey_question', [
            'survey_id' => $surveyId, 'survey_question' => 'w23 q', 'survey_question_comment' => '', 'type' => 'yesno',
            'display' => 'vertical', 'sort' => 1, 'shared_question_id' => 0, 'max_value' => 0, 'survey_group_pri' => 0,
            'survey_group_sec1' => 0, 'survey_group_sec2' => 0, 'is_required' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function answer(int $surveyId, int $questionId, string $user, string $option, int $value): void
    {
        $this->conn->insert('c_survey_answer', [
            'survey_id' => $surveyId, 'question_id' => $questionId, 'option_id' => $option, 'value' => $value,
            'user' => $user, 'session_id' => null, 'c_lp_item_id' => 0,
        ]);
    }

    public function testOnlyTheAnswersOfThatSurveyAreReturnedInSavingOrder(): void
    {
        $survey = $this->survey();
        $other = $this->survey();
        $q = $this->question($survey);
        $otherQ = $this->question($other);
        $this->answer($survey, $q, '12', '5', 1);
        $this->answer($other, $otherQ, '12', '9', 7);
        $this->answer($survey, $q, 'invitation-code', '6', 2);

        $this->assertSame(
            [
                ['user' => '12', 'question_id' => $q, 'option_id' => '5', 'value' => 1],
                ['user' => 'invitation-code', 'question_id' => $q, 'option_id' => '6', 'value' => 2],
            ],
            SurveyManager::getAnswerRowsOfSurvey($survey)
        );
        $this->assertSame([], SurveyManager::getAnswerRowsOfSurvey(987654321));
    }
}
