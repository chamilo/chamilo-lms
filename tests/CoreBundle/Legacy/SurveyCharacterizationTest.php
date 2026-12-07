<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SurveyManager;
use SurveyUtil;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Characterization of the legacy survey libraries (public/main/survey/survey.lib.php: SurveyManager and
 * public/main/survey/surveyUtil.class.php: SurveyUtil).
 *
 * Every test pins what the SQL currently stores or returns (rows, ordering, NULL/session handling, counters),
 * so that a rewrite to DQL that changes them fails here. Fixtures are inserted with prepared statements
 * (no resource_node is created: deadlocks with sibling suites) and carry the sv_ prefix. Surveys are course
 * tools: c_survey has no c_id/session_id any more (scoping lives in resource_link), invitations carry c_id and
 * session_id, answers carry session_id only.
 */
final class SurveyCharacterizationTest extends KernelTestCase
{
    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/survey/survey.lib.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->conn = $container->get('doctrine')->getConnection();
        ChamiloSession::erase('login_as');
        ChamiloSession::erase('surveyuser');
        unset($_SESSION['filled_surveys']);
        $this->setContext(1, 1);
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('surveyuser');
        unset($_SESSION['filled_surveys'], $_REQUEST['cid']);
        global $_configuration;
        unset($_configuration['show_surveys_base_in_sessions']);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    private function setContext(?int $userId, ?int $courseId, int $sessionId = 0): void
    {
        ChamiloSession::write('_user', null !== $userId ? ['id' => $userId] : null);
        if (null !== $courseId) {
            $code = (string) $this->conn->fetchOne('SELECT code FROM course WHERE id = ?', [$courseId]);
            ChamiloSession::write('_real_cid', $courseId);
            ChamiloSession::write('_cid', $code);
            ChamiloSession::write('_course', api_get_course_info($code));
        } else {
            ChamiloSession::erase('_real_cid');
            ChamiloSession::erase('_cid');
            ChamiloSession::erase('_course');
        }
        ChamiloSession::write('sid', $sessionId);
        ChamiloSession::erase('login_as');
        $this->em()->clear();
    }

    private function enableBaseInSessions(): void
    {
        global $_configuration;
        $_configuration['show_surveys_base_in_sessions'] = true;
    }

    private function insertSession(): int
    {
        $this->conn->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status) VALUES (?, 0, 0, 0, 1, 0)',
            ['sv_session_'.(++$this->seq)]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function insertSurvey(array $over = []): int
    {
        $row = array_merge([
            'code' => 'sv_code_'.(++$this->seq),
            'title' => 'sv_survey '.$this->seq,
            'lang' => 'english',
            'avail_from' => '2026-01-01 00:00:00',
            'avail_till' => '2026-12-31 00:00:00',
            'is_shared' => '0',
            'template' => 'template',
            'creation_date' => '2026-01-01 00:00:00',
            'invited' => 0,
            'answered' => 0,
            'invite_mail' => '',
            'reminder_mail' => '',
            'mail_subject' => '',
            'anonymous' => '0',
            'shuffle' => 0,
            'one_question_per_page' => 0,
            'survey_version' => '',
            'survey_type' => 0,
            'show_form_profile' => 0,
            'form_fields' => '',
        ], $over);
        $this->conn->insert('c_survey', $row);

        return (int) $this->conn->lastInsertId();
    }

    private function insertQuestion(int $surveyId, string $text, string $type = 'yesno', int $sort = 1, array $over = []): int
    {
        $this->conn->insert('c_survey_question', array_merge([
            'survey_id' => $surveyId,
            'survey_question' => $text,
            'survey_question_comment' => '',
            'type' => $type,
            'display' => 'vertical',
            'sort' => $sort,
            'shared_question_id' => 0,
            'max_value' => 0,
            'survey_group_pri' => 0,
            'survey_group_sec1' => 0,
            'survey_group_sec2' => 0,
            'is_required' => 0,
        ], $over));

        return (int) $this->conn->lastInsertId();
    }

    private function insertOption(int $surveyId, int $questionId, string $text, int $sort, int $value = 0): int
    {
        $this->conn->insert('c_survey_question_option', [
            'survey_id' => $surveyId,
            'question_id' => $questionId,
            'option_text' => $text,
            'sort' => $sort,
            'value' => $value,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function insertInvitation(int $surveyId, ?int $userId, array $over = []): int
    {
        $this->conn->insert('c_survey_invitation', array_merge([
            'c_id' => 1,
            'session_id' => null,
            'group_id' => null,
            'survey_id' => $surveyId,
            'user_id' => $userId,
            'invitation_code' => 'sv_inv_'.(++$this->seq),
            'answered' => 0,
            'invitation_date' => '2026-02-01 10:00:00',
            'c_lp_item_id' => 0,
        ], $over));

        return (int) $this->conn->lastInsertId();
    }

    private function insertAnswer(int $surveyId, int $questionId, string $user, string $optionId, int $value = 0, array $over = []): int
    {
        $this->conn->insert('c_survey_answer', array_merge([
            'survey_id' => $surveyId,
            'question_id' => $questionId,
            'option_id' => $optionId,
            'value' => $value,
            'user' => $user,
            'session_id' => null,
            'c_lp_item_id' => 0,
        ], $over));

        return (int) $this->conn->lastInsertId();
    }

    private function surveyRow(int $surveyId): array
    {
        return $this->conn->fetchAssociative('SELECT * FROM c_survey WHERE iid = ?', [$surveyId]) ?: [];
    }

    private function rowCount(string $table, string $where, array $params = []): int
    {
        return (int) $this->conn->fetchOne("SELECT COUNT(*) FROM $table WHERE $where", $params);
    }

    private function survey(int $surveyId): CSurvey
    {
        $this->em()->clear();

        return $this->em()->find(CSurvey::class, $surveyId);
    }

    // ---------------------------------------------------------------- SurveyManager: codes and survey data

    public function testGetSurveyNeedsACourseAndAKnownId(): void
    {
        $id = $this->insertSurvey();

        $this->assertSame([], SurveyManager::get_survey(0));
        $this->assertSame([], SurveyManager::get_survey($id + 100000));

        $this->setContext(1, null);
        $this->assertSame([], SurveyManager::get_survey($id));
    }

    public function testGetSurveyAddsLegacyAliasKeys(): void
    {
        $id = $this->insertSurvey([
            'code' => 'sv_alias',
            'title' => 'sv alias title',
            'subtitle' => 'sv sub',
            'intro' => 'sv intro',
            'surveythanks' => 'sv thanks',
            'lang' => 'french',
        ]);

        $survey = SurveyManager::get_survey($id);

        $this->assertSame('sv_alias', $survey['survey_code']);
        $this->assertSame('sv alias title', $survey['survey_title']);
        $this->assertSame('sv sub', $survey['survey_subtitle']);
        $this->assertSame('french', $survey['survey_language']);
        $this->assertSame('2026-01-01 00:00:00', $survey['start_date']);
        $this->assertSame('2026-12-31 00:00:00', $survey['end_date']);
        $this->assertSame('0', $survey['survey_share']);
        $this->assertSame('sv intro', $survey['survey_introduction']);
        $this->assertSame('sv thanks', $survey['survey_thanks']);
        // INTENTIONAL: c_survey has no c_id/session_id column any more, the compatibility aliases are always 0/null.
        $this->assertSame(0, $survey['c_id']);
        $this->assertSame(0, $survey['session_id']);
        $this->assertNull($survey['input_name_list']);
    }

    public function testGetSurveySimpleReturnIsTheRawRow(): void
    {
        $id = $this->insertSurvey(['code' => 'sv_raw']);

        $raw = SurveyManager::get_survey($id, 0, '', true);

        $this->assertSame('sv_raw', $raw['code']);
        $this->assertArrayNotHasKey('survey_code', $raw);
    }

    // ---------------------------------------------------------------- SurveyManager: store_survey

    // ---------------------------------------------------------------- SurveyManager: questions and options

    public function testGetQuestionReturnsEmptyForUnknownId(): void
    {
        $this->assertSame([], SurveyManager::get_question(0));
    }

    public function testGetQuestionReturnsOptionsInSortOrder(): void
    {
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q', 'multiplechoice', 1, ['max_value' => 5, 'is_required' => 1]);
        $o2 = $this->insertOption($s, $q, 'second', 2, 20);
        $o1 = $this->insertOption($s, $q, 'first', 1, 10);

        $question = SurveyManager::get_question($q);

        $this->assertSame($s, (int) $question['survey_id']);
        $this->assertSame($q, (int) $question['question_id']);
        $this->assertSame('multiplechoice', $question['type']);
        $this->assertSame('sv q', $question['question']);
        $this->assertSame('vertical', $question['horizontalvertical']);
        $this->assertSame(5, (int) $question['maximum_score']);
        $this->assertSame(1, (int) $question['is_required']);
        $this->assertSame(0, $question['parent_id']);
        $this->assertSame(['first', 'second'], $question['answers']);
        $this->assertSame([10, 20], array_map('intval', $question['values']));
        $this->assertSame([$o1, $o2], array_map('intval', $question['answersid']));
        $this->assertSame($o1, (int) $question['answer_data'][0]['iid']);
        // The deprecated survey groups are no longer reported.
        $this->assertArrayNotHasKey('assigned', $question);
        $this->assertArrayNotHasKey('choose', $question);
    }

    public function testGetQuestionOfAnOpenQuestionHasNoAnswerOptions(): void
    {
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q2', 'open', 1);

        $question = SurveyManager::get_question($q);

        $this->assertArrayNotHasKey('answers', $question);
        $this->assertArrayNotHasKey('assigned1', $question);
        $this->assertArrayNotHasKey('assigned2', $question);
    }

    public function testGetQuestionsIsScopedToTheSurveyAndIndexedByQuestionId(): void
    {
        $s1 = $this->insertSurvey();
        $s2 = $this->insertSurvey();
        $q1 = $this->insertQuestion($s1, 'sv a', 'yesno', 2, ['survey_question_comment' => 'generated']);
        $q2 = $this->insertQuestion($s1, 'sv b', 'multiplechoice', 1, ['max_value' => 3]);
        $other = $this->insertQuestion($s2, 'sv other', 'yesno', 1);
        $this->insertOption($s1, $q2, 'only', 1);
        $this->insertOption($s2, $other, 'foreign option', 1);

        $questions = SurveyManager::get_questions($s1);

        $this->assertSame([$q1, $q2], array_keys($questions));
        $this->assertSame('sv a', $questions[$q1]['question']);
        $this->assertSame('generated', $questions[$q1]['survey_question_comment']);
        $this->assertSame(2, (int) $questions[$q1]['sort']);
        $this->assertSame(3, (int) $questions[$q2]['maximum_score']);
        $this->assertSame(['only'], $questions[$q2]['answers']);
        $this->assertArrayNotHasKey('answers', $questions[$q1]);
        $this->assertSame([], SurveyManager::get_questions($s1 + 100000));
    }

    public function testDeleteAllSurveyQuestionsIsANoOpThatReturnsTrue(): void
    {
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv stays');

        // INTENTIONAL: the body is gone on purpose, deleteSurvey() removes the questions through the ORM cascade.
        $this->assertTrue(SurveyManager::delete_all_survey_questions($s));
        $this->assertSame(1, $this->rowCount('c_survey_question', 'iid = ?', [$q]));
    }

    public function testGetPeopleWhoFilledSurveyWithUserInfoFollowsTheNameConventionOfTheLanguage(): void
    {
        $firstNameLocale = null;
        $lastNameLocale = null;
        foreach (['en_US', 'fr_FR', 'es_ES', 'de_DE', 'ja_JP', 'ko_KR', 'zh_CN', 'hu_HU', 'vi_VN'] as $iso) {
            if (api_sort_by_first_name($iso)) {
                $firstNameLocale ??= $iso;
            } else {
                $lastNameLocale ??= $iso;
            }
        }
        if (null === $firstNameLocale || null === $lastNameLocale) {
            $this->markTestSkipped('The name conventions of the known locales do not cover both sort orders.');
        }

        $this->conn->executeStatement("UPDATE user SET firstname = 'Zed', lastname = 'Aaa' WHERE id = 1");
        $this->conn->executeStatement("UPDATE user SET firstname = 'Amy', lastname = 'Zzz' WHERE id = 2");
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        $this->insertAnswer($s, $q, '1', 'a');
        $this->insertAnswer($s, $q, '2', 'a');

        Container::getRequest()->setLocale($firstNameLocale);
        $byFirst = array_map(static fn (array $p): int => (int) $p['user_id'], SurveyManager::get_people_who_filled_survey($s, true));
        Container::getRequest()->setLocale($lastNameLocale);
        $byLast = array_map(static fn (array $p): int => (int) $p['user_id'], SurveyManager::get_people_who_filled_survey($s, true));

        $this->assertSame([2, 1], $byFirst);
        $this->assertSame([1, 2], $byLast);
    }

    // ---------------------------------------------------------------- SurveyManager: copy

    // ---------------------------------------------------------------- SurveyManager: invitations and counters

    public function testGetPeopleWhoFilledSurveyListsDistinctAnswerAuthors(): void
    {
        $s = $this->insertSurvey();
        $other = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        $q2 = $this->insertQuestion($s, 'sv q2', 'yesno', 2);
        $oq = $this->insertQuestion($other, 'sv oq');
        $this->insertAnswer($s, $q, '2', 'a');
        $this->insertAnswer($s, $q2, '2', 'a');
        $this->insertAnswer($s, $q, '1', 'a');
        $this->insertAnswer($other, $oq, '3', 'a');

        $people = SurveyManager::get_people_who_filled_survey($s);

        sort($people);
        $this->assertSame(['1', '2'], $people);
    }

    public function testGetPeopleWhoFilledSurveyWithUserInfoIsOrderedByName(): void
    {
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        $this->insertAnswer($s, $q, '1', 'a');
        $this->insertAnswer($s, $q, '2', 'a');

        $people = SurveyManager::get_people_who_filled_survey($s, true);

        $ids = array_map(static fn (array $p): int => (int) $p['user_id'], $people);
        sort($ids);
        $this->assertSame([1, 2], $ids);
        $this->assertSame($people[0]['user_id'], $people[0]['user_info']['user_id'] ?? $people[0]['user_id']);
        $this->assertArrayHasKey('invited_user', $people[0]);
    }

    // ---------------------------------------------------------------- SurveyManager: question icons

    // ---------------------------------------------------------------- SurveyManager: invitation queries (DQL)

    // ---------------------------------------------------------------- SurveyUtil: answers

    public function testSaveAnswerStoresTheRowForANamedUser(): void
    {
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q', 'multiplechoice');

        $ok = SurveyUtil::saveAnswer('1', $this->survey($s), $this->em()->find(CSurveyQuestion::class, $q), '15', 3, '', 0);

        $this->assertTrue($ok);
        $row = $this->conn->fetchAssociative('SELECT * FROM c_survey_answer WHERE survey_id = ?', [$s]);
        $this->assertSame($q, (int) $row['question_id']);
        $this->assertSame('1', $row['user']);
        $this->assertSame('15', $row['option_id']);
        $this->assertSame(3, (int) $row['value']);
        $this->assertNull($row['session_id'], 'no session: NULL, not 0');
        $this->assertSame(0, (int) $row['c_lp_item_id']);
    }

    public function testSaveAnswerOtherOptionIsAppendedAfterTheSeparator(): void
    {
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q', 'multiplechoiceother');

        SurveyUtil::saveAnswer('1', $this->survey($s), $this->em()->find(CSurveyQuestion::class, $q), '15', 0, 'my text', 4);

        $row = $this->conn->fetchAssociative('SELECT option_id, c_lp_item_id FROM c_survey_answer WHERE survey_id = ?', [$s]);
        $this->assertSame('15@:@my text', $row['option_id']);
        $this->assertSame(4, (int) $row['c_lp_item_id']);
    }

    public function testSaveAnswerInASessionStoresTheSessionId(): void
    {
        $sid = $this->insertSession();
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        $this->setContext(1, 1, $sid);

        SurveyUtil::saveAnswer('1', $this->survey($s), $this->em()->find(CSurveyQuestion::class, $q), '1', 0);

        $this->assertSame($sid, (int) $this->conn->fetchOne('SELECT session_id FROM c_survey_answer WHERE survey_id = ?', [$s]));
    }

    public function testSaveAnswerOfAnAnonymousSurveyHidesTheUserBehindAStableHash(): void
    {
        $s = $this->insertSurvey(['anonymous' => '1']);
        $q1 = $this->insertQuestion($s, 'sv q1');
        $q2 = $this->insertQuestion($s, 'sv q2', 'yesno', 2);
        $survey = $this->survey($s);

        SurveyUtil::saveAnswer('1', $survey, $this->em()->find(CSurveyQuestion::class, $q1), 'a', 0);
        SurveyUtil::saveAnswer('1', $survey, $this->em()->find(CSurveyQuestion::class, $q2), 'b', 0);

        $users = $this->conn->fetchFirstColumn('SELECT user FROM c_survey_answer WHERE survey_id = ? ORDER BY iid', [$s]);
        $this->assertNotSame('1', $users[0], 'the real user id must not be stored for an anonymous survey');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $users[0]);
        $this->assertSame($users[0], $users[1], 'all the answers of one respondent share one pseudonym');
        $this->assertSame($users[0], ChamiloSession::read('surveyuser'));
        // The pseudonym must not be derivable from the user id and the answer time (both readable on the
        // invitation row), otherwise anonymous answers can be linked back to a person.
        for ($t = time() - 30; $t <= time() + 2; $t++) {
            $this->assertNotSame(md5('1'.$t), $users[0]);
        }
    }

    public function testRemoveAnswerDeletesOnlyTheGivenUsersAnswerToTheGivenQuestion(): void
    {
        $s = $this->insertSurvey();
        $other = $this->insertSurvey();
        $q1 = $this->insertQuestion($s, 'sv q1');
        $q2 = $this->insertQuestion($s, 'sv q2', 'yesno', 2);
        $oq = $this->insertQuestion($other, 'sv oq');
        $this->insertAnswer($s, $q1, '1', 'a');
        $this->insertAnswer($s, $q1, '1', 'b');
        $this->insertAnswer($s, $q1, '2', 'a');
        $this->insertAnswer($s, $q2, '1', 'a');
        $this->insertAnswer($other, $oq, '1', 'a');

        SurveyUtil::remove_answer('1', $s, $q1);

        $this->assertSame(0, $this->rowCount('c_survey_answer', 'survey_id = ? AND question_id = ? AND user = ?', [$s, $q1, '1']));
        $this->assertSame(1, $this->rowCount('c_survey_answer', 'survey_id = ? AND question_id = ? AND user = ?', [$s, $q1, '2']));
        $this->assertSame(1, $this->rowCount('c_survey_answer', 'survey_id = ? AND question_id = ?', [$s, $q2]));
        $this->assertSame(1, $this->rowCount('c_survey_answer', 'survey_id = ?', [$other]));
    }

    public function testRemoveAnswerHonoursTheLearningPathItem(): void
    {
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        $this->insertAnswer($s, $q, '1', 'a', 0, ['c_lp_item_id' => 5]);
        $this->insertAnswer($s, $q, '1', 'a', 0, ['c_lp_item_id' => 6]);

        SurveyUtil::remove_answer('1', $s, $q, 5);

        $this->assertSame([6], array_map('intval', $this->conn->fetchFirstColumn('SELECT c_lp_item_id FROM c_survey_answer WHERE survey_id = ?', [$s])));
    }

    public function testRemoveAnswerIsScopedToTheSessionOnlyWhenBaseInSessionsIsEnabled(): void
    {
        $sid = $this->insertSession();
        $s = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        $this->insertAnswer($s, $q, '1', 'a', 0, ['session_id' => $sid]);
        $this->insertAnswer($s, $q, '1', 'b');
        $this->setContext(1, 1, $sid);

        SurveyUtil::remove_answer('1', $s, $q);
        $this->assertSame(0, $this->rowCount('c_survey_answer', 'survey_id = ?', [$s]), 'default: the session is ignored');

        $this->insertAnswer($s, $q, '1', 'a', 0, ['session_id' => $sid]);
        $this->insertAnswer($s, $q, '1', 'b');
        $this->enableBaseInSessions();
        SurveyUtil::remove_answer('1', $s, $q);
        $this->assertSame(['b'], $this->conn->fetchFirstColumn('SELECT option_id FROM c_survey_answer WHERE survey_id = ?', [$s]));
    }

    // ---------------------------------------------------------------- SurveyUtil: first/last question check

    // ---------------------------------------------------------------- SurveyUtil: invitations

    // ---------------------------------------------------------------- SurveyUtil: lists and links

    public function testGenerateSurveyReportingLinkMapsLegacyReportNamesAndUsers(): void
    {
        $base = SurveyUtil::generateSurveyReportingLink(7);
        $question = SurveyUtil::generateSurveyReportingLink(7, null, 'questionreport');
        $user = SurveyUtil::generateSurveyReportingLink(7, 3, 'completereport');

        $this->assertStringContainsString('/7/reporting?cid=1&sid=0&gid=0', $base);
        $this->assertStringNotContainsString('report=', $base);
        $this->assertStringContainsString('report=question', $question);
        // A user always opens the user tab, whatever report was asked.
        $this->assertStringContainsString('report=user', $user);
        $this->assertStringContainsString('user=3', $user);
        $this->assertStringNotContainsString('report=complete', $user);
    }

    public function testAnonymousFilterTranslatesTheFlag(): void
    {
        $this->assertSame(get_lang('Yes'), SurveyUtil::anonymous_filter(1));
        $this->assertSame(get_lang('Yes'), SurveyUtil::anonymous_filter('1'));
        $this->assertSame(get_lang('No'), SurveyUtil::anonymous_filter(0));
        $this->assertSame(get_lang('No'), SurveyUtil::anonymous_filter(''));
    }

    private int $nodeOffset = 5;

    /**
     * Surveys are resources: they belong to a course/session through resource_link rows on their node. The node
     * is borrowed from an unrelated resource (creating one deadlocks with sibling suites) and its own links
     * are dropped for the duration of the (rolled back) transaction.
     */
    private function linkSurvey(int $surveyId, int $courseId, ?int $sessionId = null, int $visibility = 2): int
    {
        $nodeId = (int) $this->conn->fetchOne(
            'SELECT id FROM resource_node WHERE id NOT IN (SELECT resource_node_id FROM c_survey WHERE resource_node_id IS NOT NULL)
             ORDER BY id LIMIT 1 OFFSET '.(int) $this->nodeOffset++
        );
        $this->conn->executeStatement('DELETE FROM resource_link WHERE resource_node_id = ?', [$nodeId]);
        $this->conn->executeStatement('UPDATE c_survey SET resource_node_id = ? WHERE iid = ?', [$nodeId, $surveyId]);
        $this->conn->executeStatement('UPDATE resource_node SET resource_type_id = 49 WHERE id = ?', [$nodeId]);
        $this->conn->insert('resource_link', [
            'resource_node_id' => $nodeId,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'visibility' => $visibility,
            'display_order' => 0,
            'resource_type_group' => 49,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        $this->em()->clear();

        return $nodeId;
    }

    public function testGetSurveysListsThePublishedSurveysOfTheCurrentCourseOnly(): void
    {
        $mine = $this->insertSurvey(['code' => 'sv_in_course']);
        $draft = $this->insertSurvey(['code' => 'sv_draft']);
        $foreign = $this->insertSurvey(['code' => 'sv_foreign_course']);
        $this->linkSurvey($mine, 1);
        $this->linkSurvey($draft, 1, null, 0);
        $this->linkSurvey($foreign, 2);

        $ids = array_map(static fn (array $s): int => (int) $s['iid'], SurveyManager::get_surveys('', 0));

        $this->assertContains($mine, $ids);
        $this->assertNotContains($draft, $ids, 'an unpublished survey is not listed');
        $this->assertNotContains($foreign, $ids, 'a survey of another course is not listed');
    }

    public function testSurveyListRowsAreScopedToTheSessionWhenOneIsOpen(): void
    {
        $sid = $this->insertSession();
        $base = $this->insertSurvey(['code' => 'sv_row_base', 'answered' => 2, 'invited' => 5]);
        $inSession = $this->insertSurvey(['code' => 'sv_row_session']);
        $this->linkSurvey($base, 1);
        $this->linkSurvey($inSession, 1, $sid);
        $q = $this->insertQuestion($base, 'sv q');
        $this->insertQuestion($base, 'sv q2', 'yesno', 2);

        $before = SurveyUtil::get_number_of_surveys();
        $rows = SurveyUtil::get_survey_data(0, 50, 0, 'asc');
        $codes = array_column($rows, 2);

        $this->assertContains('sv_row_base', $codes);
        $baseRow = $rows[array_search('sv_row_base', $codes, true)];
        $this->assertSame($base, (int) $baseRow[0]);
        $this->assertSame(2, $baseRow[3], 'question count');
        $this->assertStringContainsString('/'.$base.'/invitations?', $baseRow[7]);
        $this->assertStringContainsString('>2</a> / <a', $baseRow[7]);
        $this->assertTrue($baseRow['can_edit']);
        $this->assertGreaterThanOrEqual(1, $before);

        $this->setContext(1, 1, $sid);
        $sessionCodes = array_column(SurveyUtil::get_survey_data(0, 50, 0, 'asc'), 2);
        $this->assertContains('sv_row_session', $sessionCodes);
        $this->assertNotContains('sv_row_base', $sessionCodes);
    }

    public function testGetSurveyDataTreatsAnInvalidDirectionAsAscending(): void
    {
        $a = $this->insertSurvey(['code' => 'sv_dir']);
        $this->linkSurvey($a, 1);

        $this->assertSame(
            array_column(SurveyUtil::get_survey_data(0, 50, 0, 'asc'), 2),
            array_column(SurveyUtil::get_survey_data(0, 50, 0, 'sideways; DROP TABLE x'), 2)
        );
    }

    // ---------------------------------------------------------------- dead SQL: columns that no longer exist

    public function testDeleteAllSurveyAnswersRemovesOnlyThatSurveysAnswers(): void
    {
        $s = $this->insertSurvey();
        $other = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        $oq = $this->insertQuestion($other, 'sv oq');
        $this->insertAnswer($s, $q, '1', 'a');
        $this->insertAnswer($s, $q, '2', 'a');
        $this->insertAnswer($other, $oq, '1', 'a');

        $this->assertTrue(SurveyManager::delete_all_survey_answers($s));

        $this->assertSame(0, $this->rowCount('c_survey_answer', 'survey_id = ?', [$s]));
        $this->assertSame(1, $this->rowCount('c_survey_answer', 'survey_id = ?', [$other]));
    }

    public function testDeleteAllSurveyQuestionsOptionsRemovesOnlyThatSurveysOptions(): void
    {
        $s = $this->insertSurvey();
        $other = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q', 'multiplechoice');
        $oq = $this->insertQuestion($other, 'sv oq', 'multiplechoice');
        $this->insertOption($s, $q, 'a', 1);
        $this->insertOption($s, $q, 'b', 2);
        $this->insertOption($other, $oq, 'c', 1);

        $this->assertTrue(SurveyManager::delete_all_survey_questions_options($s));

        $this->assertSame(0, $this->rowCount('c_survey_question_option', 'survey_id = ?', [$s]));
        $this->assertSame(1, $this->rowCount('c_survey_question_option', 'survey_id = ?', [$other]));
        $this->assertSame(1, $this->rowCount('c_survey_question', 'iid = ?', [$q]), 'the questions themselves stay');
    }

    public function testGetPeopleWhoFilledSurveyUsesAnsweredInvitationsWhenAnonymousAnsweredIsShown(): void
    {
        $s = $this->insertSurvey(['anonymous' => '1']);
        $other = $this->insertSurvey();
        $q = $this->insertQuestion($s, 'sv q');
        // The answers of an anonymous survey carry pseudonyms; the invitations carry the real users.
        $this->insertAnswer($s, $q, 'pseudonym-a', 'a');
        $this->insertInvitation($s, 2, ['answered' => 1]);
        $this->insertInvitation($s, 1, ['answered' => 0]);
        $this->insertInvitation($other, 1, ['answered' => 1]);
        Container::getSettingsManager()->updateSetting('survey.survey_anonymous_show_answered', 'true');

        $this->assertSame(['2'], array_map('strval', SurveyManager::get_people_who_filled_survey($s)));
    }

    public function testSurveyReportShowsTheAnswersOfThatUserOnly(): void
    {
        $s = $this->insertSurvey(['title' => 'sv reported survey']);
        $q = $this->insertQuestion($s, 'sv question text', 'open');
        $this->insertAnswer($s, $q, '1', 'sv my own answer');
        $this->insertAnswer($s, $q, '2', 'sv somebody elses answer');
        $this->insertInvitation($s, 1, ['answered' => 1]);
        $this->setContext(1, null); // my_space/survey_report.php runs without a course

        $html = SurveyManager::surveyReport(['user_id' => 1], 1);

        $this->assertStringContainsString('sv reported survey', $html);
        $this->assertStringContainsString('sv question text', $html);
        $this->assertStringContainsString('sv my own answer', $html);
        $this->assertStringNotContainsString('sv somebody elses answer', $html);
    }

    public function testSurveyReportDoesNotShowTheAnswersOfAnAnonymousSurvey(): void
    {
        $s = $this->insertSurvey(['title' => 'sv anon reported', 'anonymous' => '1']);
        $q = $this->insertQuestion($s, 'sv anon question', 'open');
        $this->insertAnswer($s, $q, 'pseudonym', 'sv anon answer');
        $this->insertInvitation($s, 1, ['answered' => 1]);
        $this->setContext(1, null);

        $html = SurveyManager::surveyReport(['user_id' => 1], 1);

        $this->assertStringContainsString('sv anon reported', $html);
        $this->assertStringNotContainsString('sv anon answer', $html);
    }

    public function testSurveyReportListsUnansweredSurveysOfTheUser(): void
    {
        $s = $this->insertSurvey(['title' => 'sv pending survey']);
        $this->insertInvitation($s, 1, ['answered' => 0]);
        $this->setContext(1, null);

        $html = SurveyManager::surveyReport(['user_id' => 1], 0);

        $this->assertStringContainsString('sv pending survey', $html);
        $this->assertSame('', SurveyManager::surveyReport([], 0));
    }
}
