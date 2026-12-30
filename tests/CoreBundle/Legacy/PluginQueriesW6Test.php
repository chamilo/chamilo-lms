<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use BlockCourse;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\ExerciseFocused\Traits\ReportingFilterTrait;
use Chamilo\PluginBundle\H5pImport\H5pImporter\H5pImplementation;
use ChamiloSession;
use CheckExtraFieldAuthorsCompanyPlugin;
use CourseLegalPlugin;
use CustomCertificatePlugin;
use DateTime;
use ExerciseMonitoringPlugin;
use ExtraField;
use GradingElectronicPlugin;
use Justification;
use PauseTraining;
use PENSPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use RegisterCourseWidget;
use SearchCourseWidget;
use SurveyExportCsvPlugin;
use SurveyExportTxtPlugin;

/**
 * Pins the queries of the small plugins that moved from inline SQL to DBAL/DQL with bound parameters:
 * CheckExtraFieldAuthorCompany, Justification (code check and delete), SearchCourse, SurveyExportCsv and
 * SurveyExportTxt, CourseLegal, CustomCertificate (image release), ExerciseMonitoring, Pens, PauseTraining and the
 * Dashboard course block. The page scripts delegate to these methods.
 *
 * Fixture tag: w6_ (courses 1 and 2 and the admin user 1 are the fixed fixtures, rolled back by DAMA).
 */
final class PluginQueriesW6Test extends PluginCharacterizationTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The schema tool of a plugin install() also generates the session handler table (php_session): left over from
        // an earlier class, it makes the install fail with "table already exists".
        PluginTestDatabase::pdo()->exec('DROP TABLE IF EXISTS php_session');
        self::ensurePluginTables(['plugin_h5p_import_library'], 'H5pImport', 'H5pImport/H5pImportPlugin.php', 'H5pImportPlugin');
        self::ensurePluginTables(['plugin_pens'], 'Pens', 'Pens/lib/PENSPlugin.php', 'PENSPlugin');
        self::ensurePluginTables(['plugin_exercisemonitoring_log'], 'ExerciseMonitoring', 'ExerciseMonitoring/src/ExerciseMonitoringPlugin.php', 'ExerciseMonitoringPlugin');
        self::ensurePluginTables(['plugin_customcertificate'], 'CustomCertificate', 'CustomCertificate/src/CustomCertificatePlugin.php', 'CustomCertificatePlugin', 'database.php');
    }

    /**
     * The plugin tables created for this class have foreign keys to user and sit in the schema the audits of other classes
     * read (UserMergeHelperHardeningTest, the learning path recycle bin dependency check): they go when the class ends.
     */
    public static function tearDownAfterClass(): void
    {
        $pdo = PluginTestDatabase::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec('DROP TABLE IF EXISTS plugin_h5p_import_results, plugin_h5p_import_rel_libraries, plugin_h5p_import_library, plugin_h5p_import, plugin_pens, plugin_exercisemonitoring_log, plugin_customcertificate, php_session');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $plugins = api_get_path(SYS_PLUGIN_PATH);

        require_once $plugins.'CheckExtraFieldAuthorCompany/CheckExtraFieldAuthorsCompanyPlugin.php';

        require_once $plugins.'Justification/Justification.php';

        require_once $plugins.'SearchCourse/lib/search_course_widget.class.php';

        require_once $plugins.'SearchCourse/lib/register_course_widget.class.php';

        require_once $plugins.'SurveyExportCsv/SurveyExportCsvPlugin.php';

        require_once $plugins.'SurveyExportTxt/SurveyExportTxtPlugin.php';

        require_once $plugins.'CourseLegal/CourseLegalPlugin.php';

        require_once $plugins.'CustomCertificate/src/CustomCertificatePlugin.php';

        require_once $plugins.'Pens/lib/PENSPlugin.php';

        require_once $plugins.'PauseTraining/PauseTraining.php';

        require_once api_get_path(SYS_CODE_PATH).'dashboard/block.class.php';

        require_once $plugins.'Dashboard/block_course/block_course.class.php';
    }

    // ------------------------------------------------- CheckExtraFieldAuthorCompany

    public function testCompanyOptionsAreCreatedOnceInOrder(): void
    {
        $plugin = CheckExtraFieldAuthorsCompanyPlugin::create();
        $plugin->saveCompanyField();
        $fieldId = (int) $this->conn->fetchOne("SELECT id FROM extra_field WHERE variable = 'company' AND item_type = 1");

        $plugin->setCompanyExtrafieldData();
        $plugin->setCompanyExtrafieldData();

        $options = $this->conn->fetchAllAssociative(
            'SELECT option_value, display_text, option_order, priority FROM extra_field_options WHERE field_id = ? ORDER BY option_order',
            [$fieldId]
        );
        $this->assertSame(
            [['Company 1', 'Company 1', 1, null], ['Company 2', 'Company 2', 2, null], ['Company 3', 'Company 3', 3, null]],
            array_map(static fn (array $row): array => [$row['option_value'], $row['display_text'], (int) $row['option_order'], $row['priority']], $options),
            'the three options exist once each after two runs'
        );
    }

    public function testAnExistingCompanyOptionIsKeptAsIs(): void
    {
        $plugin = CheckExtraFieldAuthorsCompanyPlugin::create();
        $plugin->saveCompanyField();
        $fieldId = (int) $this->conn->fetchOne("SELECT id FROM extra_field WHERE variable = 'company' AND item_type = 1");
        $this->conn->insert('extra_field_options', ['field_id' => $fieldId, 'option_value' => 'Company 2', 'display_text' => 'Renamed', 'option_order' => 9]);

        $plugin->setCompanyExtrafieldData();

        $this->assertSame('Renamed', $this->conn->fetchOne("SELECT display_text FROM extra_field_options WHERE field_id = ? AND option_value = 'Company 2'", [$fieldId]));
        $this->assertSame(3, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM extra_field_options WHERE field_id = ?', [$fieldId]));
    }

    // ------------------------------------------------- Justification

    private function document(string $code): int
    {
        $this->conn->executeStatement('INSERT INTO justification_document (code, title, validity_duration, comment, date_manual_on) VALUES (?, ?, 1, "", 0)', [$code, 'w6_'.$code]);

        return (int) $this->conn->lastInsertId();
    }

    public function testDocumentCodeExistsIgnoresTheDocumentBeingEdited(): void
    {
        $plugin = Justification::create();
        $first = $this->document('w6-code');
        $second = $this->document('w6-other');

        $this->assertTrue($plugin->documentCodeExists('w6-code'));
        $this->assertFalse($plugin->documentCodeExists('w6-missing'));
        $this->assertFalse($plugin->documentCodeExists('w6-code', $first), 'editing a document keeps its own code');
        $this->assertTrue($plugin->documentCodeExists('w6-code', $second), 'but another document may not take it');
        $this->assertFalse($plugin->documentCodeExists("w6-code' OR '1'='1"), 'quotes are part of the code');
    }

    public function testDeleteDocumentRemovesOnlyThatDocument(): void
    {
        $plugin = Justification::create();
        $gone = $this->document('w6-gone');
        $kept = $this->document('w6-kept');

        $plugin->deleteDocument($gone);

        $this->assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM justification_document WHERE id = ?', [$gone]));
        $this->assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM justification_document WHERE id = ?', [$kept]));
    }

    // ------------------------------------------------- SearchCourse

    private function course(int $id, string $title, int $visibility, int $subscribe, ?string $deletedAt = null, string $tutor = ''): void
    {
        $this->conn->update('course', [
            'title' => $title, 'visibility' => $visibility, 'subscribe' => $subscribe, 'deleted_at' => $deletedAt, 'tutor_name' => $tutor,
        ], ['id' => $id]);
    }

    public function testSearchCourseShowsAnonymousVisitorsOnlyTheOpenWorldCourses(): void
    {
        $this->course(1, 'w6 Alpha', 3, 0);
        $this->course(2, 'w6 Beta', 2, 1);

        $found = (new SearchCourseWidget())->retrieveCourses('w6');

        $this->assertSame(['w6 Alpha'], array_column($found, 'title'));
        $this->assertSame(['id', 'code', 'visual_code', 'title', 'tutor', 'subscribe', 'unsubscribe', 'registration_code', 'visibility'], array_keys(reset($found)));
    }

    public function testSearchCourseShowsLoggedInUsersOpenAndSubscribableCoursesInTitleOrder(): void
    {
        $this->loginAs(1);
        $this->course(2, 'w6 Alpha', 2, 0);
        $this->course(1, 'w6 Beta', 1, 1);
        $widget = new SearchCourseWidget();

        $this->assertSame(['w6 Alpha', 'w6 Beta'], array_column($widget->retrieveCourses('w6'), 'title'), 'open to the platform, or registered with subscription allowed');

        $this->course(1, 'w6 Beta', 1, 0);
        $this->assertSame(['w6 Alpha'], array_column($widget->retrieveCourses('w6'), 'title'), 'registered without subscription is hidden');

        $this->course(1, 'w6 Beta', 3, 0);
        $this->course(2, 'w6 Alpha', 0, 1);
        $this->assertSame(['w6 Beta'], array_column($widget->retrieveCourses('w6'), 'title'), 'a closed course is hidden');
    }

    public function testSearchCourseLooksTheTermUpInCodeTutorAndTitleAndLeavesDeletedCoursesOut(): void
    {
        $this->loginAs(1);
        $this->course(1, 'w6 Title', 3, 1, null, 'Tutor Q');
        $this->course(2, 'w6 Other', 3, 1);
        $widget = new SearchCourseWidget();
        $codeOfFirst = (string) $this->conn->fetchOne('SELECT code FROM course WHERE id = 1');

        $this->assertSame(['w6 Title'], array_column($widget->retrieveCourses('Tutor Q'), 'title'));
        $this->assertSame(['w6 Title'], array_column($widget->retrieveCourses(substr($codeOfFirst, 1, 3)), 'title'));
        $this->assertSame([], $widget->retrieveCourses(''), 'an empty term finds nothing');
        $this->assertSame([], $widget->retrieveCourses("w6' OR '1'='1"), 'the quote is part of the term');

        $this->course(2, 'w6 Other', 3, 1, '2025-01-01 00:00:00');
        $this->assertSame(['w6 Title'], array_column($widget->retrieveCourses('w6'), 'title'), 'a deleted course is not listed');
    }

    public function testSearchCourseOnlyOffersAndSubscribesCoursesOfTheAccessUrlThatItLists(): void
    {
        $student = $this->rawUser('w6_search');
        $this->loginAs($student);
        $this->course(1, 'w6 Listed', 2, 1);
        $this->course(2, 'w6 Closed', 0, 1);
        $widget = new SearchCourseWidget();
        $register = new RegisterCourseWidget();
        $codes = $this->conn->fetchFirstColumn('SELECT code FROM course ORDER BY id');

        $this->assertTrue($widget->isCourseOffered(1));
        $this->assertFalse($widget->isCourseOffered(2));
        $this->assertFalse($register->subscribeUser((string) $codes[1], '', $student)['success'], 'a closed course cannot be joined');

        $this->conn->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = 1');
        $this->assertSame([], $widget->retrieveCourses('w6'), 'a course of another access URL is not listed');
        $this->assertFalse($register->subscribeUser((string) $codes[0], '', $student)['success']);
        $this->assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE user_id = ?', [$student]));
    }

    public function testSearchCourseListsTheCoursesOfAUserInTheirSortOrder(): void
    {
        $this->conn->executeStatement('DELETE FROM course_rel_user WHERE user_id = 1');
        foreach ([[1, 5], [2, 2]] as [$courseId, $sort]) {
            $this->conn->insert('course_rel_user', ['c_id' => $courseId, 'user_id' => 1, 'status' => 1, 'relation_type' => 0, 'progress' => 0, 'sort' => $sort]);
        }
        $this->conn->executeStatement('DELETE FROM course_rel_user WHERE user_id = 2');
        $this->conn->insert('course_rel_user', ['c_id' => 1, 'user_id' => 2, 'status' => 5, 'relation_type' => 0, 'progress' => 0, 'sort' => 0]);
        $codes = $this->conn->fetchFirstColumn('SELECT code FROM course ORDER BY id');
        $widget = new SearchCourseWidget();

        $this->assertSame([$codes[1], $codes[0]], array_keys($widget->retrieveUserCourses(1)), 'ordered by the sort of the subscription');
        $this->assertSame([$codes[0]], array_keys($widget->retrieveUserCourses(2)), 'only the courses of that user');
        $this->assertSame(5, $widget->retrieveUserCourses(2)[$codes[0]]['status'], 'the status of the subscription is the user one');
        $this->assertSame([], $widget->retrieveUserCourses(987654));
    }

    // ------------------------------------------------- SurveyExportCsv / SurveyExportTxt

    private function survey(): int
    {
        $this->conn->insert('c_survey', [
            'title' => 'w6 survey', 'creation_date' => '2030-01-01 00:00:00', 'invited' => 0, 'answered' => 0, 'invite_mail' => '',
            'reminder_mail' => '', 'mail_subject' => '', 'anonymous' => '0', 'shuffle' => 0, 'one_question_per_page' => 0,
            'survey_version' => '', 'survey_type' => 0, 'show_form_profile' => 0, 'form_fields' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function question(int $surveyId): int
    {
        $this->conn->insert('c_survey_question', [
            'survey_id' => $surveyId, 'survey_question' => 'w6 question', 'survey_question_comment' => '', 'type' => 'open', 'display' => 'vertical', 'sort' => 1,
            'survey_group_pri' => 0, 'survey_group_sec1' => 0, 'survey_group_sec2' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function answer(int $surveyId, int $questionId, string $user, string $optionId, ?int $sessionId = 0): int
    {
        $this->conn->insert('c_survey_answer', [
            'survey_id' => $surveyId, 'question_id' => $questionId, 'option_id' => $optionId, 'value' => 0, 'user' => $user,
            'session_id' => $sessionId, 'c_lp_item_id' => 0, 'created_at' => '2030-01-01 00:00:00', 'updated_at' => '2030-01-01 00:00:00',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function option(int $surveyId, int $questionId, string $text, int $sort): int
    {
        $this->conn->insert('c_survey_question_option', [
            'survey_id' => $surveyId, 'question_id' => $questionId, 'option_text' => $text, 'sort' => $sort, 'value' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    #[DataProvider('surveyExportPlugins')]
    public function testSurveyRespondentsAreGroupedByUserInOrderOfTheirFirstAnswer(string $class): void
    {
        $plugin = $class::create();
        [$survey, $otherSurvey] = [$this->survey(), $this->survey()];
        [$q1, $q2, $otherQuestion] = [$this->question($survey), $this->question($survey), $this->question($otherSurvey)];
        $b = $this->answer($survey, $q1, 'w6-b', 'x');
        $this->answer($survey, $q2, 'w6-b', 'y');
        $a = $this->answer($survey, $q1, 'w6-a', 'x');
        $this->answer($otherSurvey, $otherQuestion, 'w6-other-survey', 'x');

        $rows = $plugin->getSurveyRespondents($survey, null);

        $this->assertSame([['user' => 'w6-b', 'id' => (string) $b], ['user' => 'w6-a', 'id' => (string) $a]], array_map(static fn (array $row): array => ['user' => $row['user'], 'id' => (string) $row['id']], $rows));
    }

    #[DataProvider('surveyExportPlugins')]
    public function testSurveyRespondentsFollowTheSessionFilter(string $class): void
    {
        $plugin = $class::create();
        $survey = $this->survey();
        $q = $this->question($survey);
        $this->answer($survey, $q, 'w6-none', 'x', 0);
        $this->answer($survey, $q, 'w6-null', 'x', null);
        $this->answer($survey, $q, 'w6-s7', 'x', 7);

        $users = static function (array $rows): array {
            $users = array_column($rows, 'user');
            sort($users);

            return $users;
        };

        $this->assertSame(['w6-none', 'w6-null', 'w6-s7'], $users($plugin->getSurveyRespondents($survey, null)), 'null: every session');
        $this->assertSame(['w6-none', 'w6-null'], $users($plugin->getSurveyRespondents($survey, 0)), '0: out of any session');
        $this->assertSame(['w6-s7'], $users($plugin->getSurveyRespondents($survey, 7)), 'a session: only that one');
    }

    #[DataProvider('surveyExportPlugins')]
    public function testSurveyAnswerRowsCarryTheChosenOptionAndKeepTheAnswerOrder(string $class): void
    {
        $plugin = $class::create();
        $survey = $this->survey();
        [$q5, $q6] = [$this->question($survey), $this->question($survey)];
        $first = $this->option($survey, $q5, 'Option first', 10);
        $second = $this->option($survey, $q5, 'Option second', 20);
        $otherQuestionOption = $this->option($survey, $q6, 'Other question option', 30);
        $this->answer($survey, $q5, 'w6-u', (string) $second);
        $this->answer($survey, $q5, 'w6-u', (string) $first);
        $this->answer($survey, $q5, 'w6-u', 'free text');
        $this->answer($survey, $q5, 'w6-u', (string) $otherQuestionOption);
        $this->answer($survey, $q5, 'w6-v', (string) $first);
        $this->answer($survey, $q6, 'w6-u', (string) $first);

        $rows = $plugin->getQuestionAnswerRows($survey, $q5, 'w6-u', null);

        $this->assertSame([[$second, 'Option second', 20], [$first, 'Option first', 10], ['free text', null, null], [$otherQuestionOption, null, null]], array_map(
            static fn (array $row): array => [is_numeric($row['option_id']) ? (int) $row['option_id'] : $row['option_id'], $row['option_text'], null === $row['sort'] ? null : (int) $row['sort']],
            $rows
        ), 'answers of that user to that question only, in the order they were given; a text answer, or an option of another question, has no option text');
    }

    #[DataProvider('surveyExportPlugins')]
    public function testSurveyFirstAnswerIsTheEarliestOneOfThatUserAndQuestion(string $class): void
    {
        $plugin = $class::create();
        $survey = $this->survey();
        [$q3, $q4] = [$this->question($survey), $this->question($survey)];
        $this->answer($survey, $q3, 'w6-u', 'first text');
        $this->answer($survey, $q3, 'w6-u', 'second text');
        $this->answer($survey, $q3, 'w6-v', 'someone else');
        $this->answer($survey, $q3, 'w6-s', 'in a session', 4);

        $this->assertSame('first text', $plugin->getFirstAnswer($survey, $q3, 'w6-u', null));
        $this->assertNull($plugin->getFirstAnswer($survey, $q4, 'w6-u', null), 'another question');
        $this->assertNull($plugin->getFirstAnswer($survey, $q3, "w6-u' OR '1'='1", null), 'the user is bound, not interpolated');
        $this->assertNull($plugin->getFirstAnswer($survey, $q3, 'w6-s', 0), 'out of the session');
        $this->assertSame('in a session', $plugin->getFirstAnswer($survey, $q3, 'w6-s', 4));
    }

    /**
     * @return array<string, array{0: SurveyExportCsvPlugin|SurveyExportTxtPlugin}>
     */
    public static function surveyExportPlugins(): array
    {
        return ['csv' => ['SurveyExportCsvPlugin'], 'txt' => ['SurveyExportTxtPlugin']];
    }

    // ------------------------------------------------- CourseLegal

    public function testLegalIsActivatedOnlyForTheCoursesThatTurnedItOn(): void
    {
        $plugin = CourseLegalPlugin::create();
        $this->conn->update('course', ['activate_legal' => 1], ['id' => 1]);
        $this->conn->update('course', ['activate_legal' => 0], ['id' => 2]);

        $this->assertTrue($plugin->isLegalActivated(1));
        $this->assertFalse($plugin->isLegalActivated(2));
        $this->assertFalse($plugin->isLegalActivated(987654), 'an unknown course has no legal agreement');
    }

    // ------------------------------------------------- CustomCertificate

    /**
     * Inserts a row giving a neutral value ('' or 0) to every NOT NULL column without default that is not given.
     *
     * @param array<string, mixed> $values
     */
    private function neutralRow(string $table, array $values): int
    {
        $columns = $this->conn->fetchAllAssociative(
            "SELECT column_name AS name, data_type AS type FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND is_nullable = 'NO' AND column_default IS NULL AND extra NOT LIKE '%auto_increment%'",
            [$table]
        );
        foreach ($columns as $column) {
            if (!\array_key_exists($column['name'], $values)) {
                $values[$column['name']] = match (true) {
                    \in_array($column['type'], ['int', 'tinyint', 'smallint', 'bigint', 'double', 'decimal'], true) => 0,
                    \in_array($column['type'], ['datetime', 'timestamp', 'date'], true) => '2030-01-01 00:00:00',
                    default => '',
                };
            }
        }
        $this->conn->insert($table, $values);

        return (int) $this->conn->lastInsertId();
    }

    private function certificate(string $logo): int
    {
        $this->conn->executeStatement('DELETE FROM plugin_customcertificate');

        return $this->neutralRow('plugin_customcertificate', ['access_url_id' => 1, 'c_id' => 1, 'session_id' => 0, 'certificate_default' => 0, 'logo_left' => $logo, 'logo_center' => $logo]);
    }

    private function storeImage(string $name): string
    {
        $path = CustomCertificatePlugin::getCertificateImageStoragePath($name);
        Container::getPluginsFileSystem()->write($path, 'w6');

        return $path;
    }

    public function testReleasingACertificateImageDeletesItsFileAndEmptiesOnlyThatColumn(): void
    {
        $path = $this->storeImage('w6-unique.png');
        $id = $this->certificate('w6-unique.png');

        CustomCertificatePlugin::releaseCertificateImage($id, 'w6-unique.png', 'logo_left');

        $row = $this->conn->fetchAssociative('SELECT logo_left, logo_center FROM plugin_customcertificate WHERE id = ?', [$id]);
        $this->assertSame(['', 'w6-unique.png'], [$row['logo_left'], $row['logo_center']]);
        $this->assertFalse(Container::getPluginsFileSystem()->fileExists($path), 'nobody else used the file');
    }

    public function testACertificateImageUsedByAnotherCertificateKeepsItsFile(): void
    {
        $path = $this->storeImage('w6-shared.png');
        $id = $this->certificate('w6-shared.png');
        $this->neutralRow('plugin_customcertificate', ['access_url_id' => 1, 'c_id' => 2, 'session_id' => 0, 'certificate_default' => 0, 'logo_left' => 'w6-shared.png', 'logo_center' => '']);

        CustomCertificatePlugin::releaseCertificateImage($id, 'w6-shared.png', 'logo_left');

        $this->assertSame(1, (int) $this->conn->fetchOne("SELECT COUNT(*) FROM plugin_customcertificate WHERE logo_left = 'w6-shared.png'"), 'the other certificate still points to it');
        $this->assertTrue(Container::getPluginsFileSystem()->fileExists($path), 'the file is still used');
        Container::getPluginsFileSystem()->delete($path);
    }

    public function testTheColumnOfACertificateImageIsTheOneThatDecidesWhetherItIsShared(): void
    {
        $path = $this->storeImage('w6-column.png');
        $id = $this->certificate('w6-column.png');
        $this->conn->update('plugin_customcertificate', ['logo_center' => ''], ['id' => $id]);

        CustomCertificatePlugin::releaseCertificateImage($id, 'w6-column.png', 'logo_center');

        $this->assertTrue(Container::getPluginsFileSystem()->fileExists($path), 'no row has it in logo_center: nothing to compare, the file stays');
        Container::getPluginsFileSystem()->delete($path);
    }

    public function testReleasingAnImageWithAQuotedNameDoesNotTouchOtherRows(): void
    {
        $id = $this->certificate('w6-keep.png');

        CustomCertificatePlugin::releaseCertificateImage($id, "w6' OR '1'='1", 'logo_center');

        $this->assertSame('', $this->conn->fetchOne('SELECT logo_center FROM plugin_customcertificate WHERE id = ?', [$id]));
        $this->assertSame('w6-keep.png', $this->conn->fetchOne('SELECT logo_left FROM plugin_customcertificate WHERE id = ?', [$id]));
    }

    // ------------------------------------------------- ExerciseMonitoring

    private function attempt(int $userId): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => $userId, 'c_id' => 1, 'exe_date' => '2030-01-01 00:00:00', 'score' => 0, 'max_score' => 0, 'user_ip' => '1.1.1.1',
            'status' => '', 'data_tracking' => '', 'start_date' => '2030-01-01 00:00:00', 'steps_counter' => 0, 'orig_lp_id' => 0,
            'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0, 'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function snapshot(int $exeId, string $createdAt, string $file, bool $removed = false): int
    {
        $this->conn->insert('plugin_exercisemonitoring_log', [
            'exe_id' => $exeId, 'level' => 1, 'image_filename' => $file, 'removed' => (int) $removed, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    public function testSnapshotsToCleanFollowTheTimeLimitAndTheRemovedFlag(): void
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseMonitoring/src/ExerciseMonitoringPlugin.php';
        $plugin = ExerciseMonitoringPlugin::create();
        $exeId = $this->attempt(1);
        $old = $this->snapshot($exeId, '2030-01-01 10:00:00', 'w6-old.png');
        $onTheLimit = $this->snapshot($exeId, '2030-01-05 10:00:00', 'w6-limit.png');
        $otherExeId = $this->attempt(2);
        $ofOtherAttempt = $this->snapshot($otherExeId, '2030-01-02 10:00:00', 'w6-of-other.png');
        $this->snapshot($exeId, '2030-01-05 10:00:01', 'w6-recent.png');
        $this->snapshot($exeId, '2030-01-01 10:00:00', 'w6-removed.png', true);

        $rows = $plugin->findLogsBeforeThan(new DateTime('2030-01-05 10:00:00'));

        $this->assertSame([$old, $onTheLimit, $ofOtherAttempt], array_map('intval', array_column($rows, 'log_id')), 'oldest snapshot first');
        $attemptOfLog = array_column($rows, 'exe_id', 'log_id');
        $this->assertSame([$exeId, $exeId, $otherExeId], [(int) $attemptOfLog[$old], (int) $attemptOfLog[$onTheLimit], (int) $attemptOfLog[$ofOtherAttempt]], 'each snapshot is joined to its own attempt');
        $this->assertSame(['exe_id', 'log_id', 'image_filename', 'created_at', 'exe_user_id'], array_keys($rows[0]));
        $this->assertSame([$exeId, 1, 'w6-old.png', '2030-01-01 10:00:00'], [(int) $rows[0]['exe_id'], (int) $rows[0]['exe_user_id'], $rows[0]['image_filename'], $rows[0]['created_at']]);
    }

    // ------------------------------------------------- Pens

    public function testPensPackagesAreListedNewestFirstWithTheAdminColumns(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_pens');
        foreach (['w6-a', 'w6-b'] as $packageId) {
            PENSPlugin::savePackage([
                'pens_version' => '1.0.0', 'package_type' => 'scorm', 'package_type_version' => '1.2', 'package_format' => 'zip',
                'package_id' => $packageId, 'client' => 'c', 'vendor_data' => '', 'package_name' => $packageId.'.zip',
            ]);
        }

        $packages = PENSPlugin::listPackages();

        $this->assertSame(['w6-b', 'w6-a'], array_column($packages, 'package_id'));
        $this->assertSame(['id', 'pens_version', 'package_type', 'package_type_version', 'package_format', 'package_id', 'client', 'vendor_data', 'package_name', 'created_at', 'updated_at'], array_keys($packages[0]));
    }

    // ------------------------------------------------- PauseTraining

    public function testActiveUserIdsLeaveOutAnonymousAndInactiveUsers(): void
    {
        $active = $this->rawUser('w6_active');
        $inactive = $this->rawUser('w6_inactive');
        $anonymous = $this->rawUser('w6_anon', [], ANONYMOUS);
        $this->conn->update('user', ['active' => 0], ['id' => $inactive]);
        $plugin = (new ReflectionClass(PauseTraining::class))->newInstanceWithoutConstructor();

        $ids = $plugin->getActiveUserIds();

        $this->assertContains($active, $ids);
        $this->assertNotContains($inactive, $ids);
        $this->assertNotContains($anonymous, $ids);
    }

    public function testLastActivityIsTheLatestCourseAndPlatformLogoutOfThatUser(): void
    {
        $userId = $this->rawUser('w6_activity');
        $other = $this->rawUser('w6_activity_other');
        $plugin = (new ReflectionClass(PauseTraining::class))->newInstanceWithoutConstructor();
        $this->assertSame(['course' => '', 'login' => ''], $plugin->getLastActivityDates($userId), 'no activity at all');

        foreach (['2030-01-01 10:00:00', '2030-03-03 10:00:00', '2030-02-02 10:00:00'] as $date) {
            $this->conn->insert('track_e_course_access', ['c_id' => 1, 'user_ip' => '1.1.1.1', 'user_id' => $userId, 'login_course_date' => $date, 'logout_course_date' => $date, 'counter' => 1, 'session_id' => 0]);
        }
        $this->conn->insert('track_e_course_access', ['c_id' => 1, 'user_ip' => '1.1.1.1', 'user_id' => $other, 'login_course_date' => '2039-01-01 00:00:00', 'logout_course_date' => '2039-01-01 00:00:00', 'counter' => 1, 'session_id' => 0]);
        foreach (['2030-05-05 10:00:00', '2030-04-04 10:00:00'] as $date) {
            $this->conn->insert('track_e_login', ['login_user_id' => $userId, 'login_date' => $date, 'user_ip' => '1.1.1.1', 'logout_date' => $date, 'access_url_id' => 1]);
        }

        $this->assertSame(['course' => '2030-03-03 10:00:00', 'login' => '2030-05-05 10:00:00'], $plugin->getLastActivityDates($userId));
    }

    // ------------------------------------------------- Dashboard course block

    public function testDirectStudentsOfACourseAreTheOnesSubscribedAsStudents(): void
    {
        $student = $this->rawUser('w6_student');
        $teacher = $this->rawUser('w6_teacher');
        $this->conn->executeStatement('DELETE FROM course_rel_user WHERE c_id = 1');
        $this->conn->insert('course_rel_user', ['c_id' => 1, 'user_id' => $student, 'status' => STUDENT, 'relation_type' => 0, 'progress' => 0]);
        $this->conn->insert('course_rel_user', ['c_id' => 1, 'user_id' => $teacher, 'status' => COURSEMANAGER, 'relation_type' => 0, 'progress' => 0]);
        $this->conn->insert('course_rel_user', ['c_id' => 2, 'user_id' => $teacher, 'status' => STUDENT, 'relation_type' => 0, 'progress' => 0]);
        $block = (new ReflectionClass(BlockCourse::class))->newInstanceWithoutConstructor();

        $this->assertSame([$student], $block->getDirectStudentIds(1));
        $this->assertSame([$teacher], $block->getDirectStudentIds(2));
    }

    // ------------------------------------------------- ExerciseFocused

    private function focusedReader(): object
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseFocused/src/Traits/ReportingFilterTrait.php';

        return new class {
            use ReportingFilterTrait;

            public function attemptIds(int $exerciseId): array
            {
                return $this->getAttemptsIdForExercise($exerciseId);
            }
        };
    }

    private function exerciseAttempt(int $courseId, ?int $sessionId, int $exerciseId): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1, 'c_id' => $courseId, 'exe_date' => '2030-01-01 00:00:00', 'score' => 0, 'max_score' => 0, 'user_ip' => '1.1.1.1',
            'status' => '', 'data_tracking' => '', 'start_date' => '2030-01-01 00:00:00', 'steps_counter' => 0, 'orig_lp_id' => 0,
            'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0, 'questions_to_check' => '', 'session_id' => $sessionId,
            'exe_exo_id' => $exerciseId,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    public function testFocusedReportReadsTheAttemptsOfTheExerciseInTheCurrentCourseAndSession(): void
    {
        $quizIds = array_map('intval', $this->conn->fetchFirstColumn('SELECT iid FROM c_quiz ORDER BY iid LIMIT 2'));
        if (2 !== \count($quizIds)) {
            $this->markTestSkipped('The test database has no two exercises to attach attempts to.');
        }
        [$quizId, $otherQuizId] = $quizIds;
        $reader = $this->focusedReader();
        $sessionId = $this->neutralRow('session', ['title' => 'w6 session']);
        $withoutSession = $this->exerciseAttempt(1, null, $quizId);
        $this->exerciseAttempt(2, null, $quizId);
        $this->exerciseAttempt(1, null, $otherQuizId);

        ChamiloSession::write('_real_cid', 1);
        ChamiloSession::write('sid', 0);
        $this->assertSame([$withoutSession], array_map('intval', $reader->attemptIds($quizId)), 'out of any session: this course, this exercise');

        $inSession = $this->exerciseAttempt(1, $sessionId, $quizId);
        $this->exerciseAttempt(1, $this->neutralRow('session', ['title' => 'w6 other session']), $quizId);
        ChamiloSession::write('sid', $sessionId);
        $this->assertSame([$inSession], array_map('intval', $reader->attemptIds($quizId)), 'in a session: only the attempts of that session');
    }

    // ------------------------------------------------- GradingElectronic

    public function testGradingExtraFieldValueIsInsertedOnceThenUpdatedInPlace(): void
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'GradingElectronic/src/GradingElectronicPlugin.php';
        (new ExtraField('user'))->save([
            'variable' => 'w6_grading', 'display_text' => 'w6 grading', 'value_type' => ExtraField::FIELD_TYPE_TEXT,
            'default_value' => '', 'field_order' => 0, 'visible_to_self' => 1, 'visible_to_others' => 0, 'changeable' => 1, 'filter' => 0,
        ]);
        $fieldId = (int) $this->conn->fetchOne("SELECT id FROM extra_field WHERE variable = 'w6_grading'");
        $upsert = new ReflectionMethod(GradingElectronicPlugin::class, 'upsertExtraFieldValue');
        $upsert->setAccessible(true);
        $plugin = GradingElectronicPlugin::create();
        $count = fn (int $item): int => (int) $this->conn->fetchOne('SELECT COUNT(*) FROM extra_field_values WHERE field_id = ? AND item_id = ?', [$fieldId, $item]);
        $value = fn (int $item): string => (string) $this->conn->fetchOne('SELECT field_value FROM extra_field_values WHERE field_id = ? AND item_id = ?', [$fieldId, $item]);

        (new ExtraField('user'))->save([
            'variable' => 'w6_grading_b', 'display_text' => 'w6 grading b', 'value_type' => ExtraField::FIELD_TYPE_TEXT,
            'default_value' => '', 'field_order' => 0, 'visible_to_self' => 1, 'visible_to_others' => 0, 'changeable' => 1, 'filter' => 0,
        ]);
        $this->assertTrue($upsert->invoke($plugin, 'user', 1, 'w6_grading_b', 'other field'));
        $this->assertTrue($upsert->invoke($plugin, 'user', 1, 'w6_grading', 'first'));
        $this->conn->executeStatement("UPDATE extra_field_values SET created_at = '2000-01-01 00:00:00', updated_at = '2000-01-01 00:00:00' WHERE field_id = ? AND item_id = 1", [$fieldId]);
        $this->assertTrue($upsert->invoke($plugin, 'user', 1, 'w6_grading', 'second'));
        $stamps = $this->conn->fetchAssociative('SELECT created_at, updated_at FROM extra_field_values WHERE field_id = ? AND item_id = 1', [$fieldId]);
        $this->assertSame('2000-01-01 00:00:00', $stamps['created_at'], 'an update keeps the creation date');
        $this->assertNotSame('2000-01-01 00:00:00', $stamps['updated_at'], 'and stamps the update');
        $this->assertTrue($upsert->invoke($plugin, 'user', 2, 'w6_grading', "o'brien"));

        $this->assertSame([1, 'second'], [$count(1), $value(1)], 'the second call updated the row of that item');
        $this->assertSame([1, "o'brien"], [$count(2), $value(2)], 'another item has its own row');
        $this->assertFalse($upsert->invoke($plugin, 'user', 1, 'w6_unknown_variable', 'x'), 'an unknown variable stores nothing');
    }

    // ------------------------------------------------- H5pImport

    public function testH5pAddonsAreTheLatestVersionOfEachLibrary(): void
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'H5pImport/src/H5pImplementation.php';
        $this->conn->executeStatement('DELETE FROM plugin_h5p_import_library');
        foreach ([['H5P.A', 1, 2, 0], ['H5P.A', 1, 10, 0], ['H5P.A', 2, 0, 0], ['H5P.B', 1, 1, 3], ['H5P.B', 1, 1, 4], ['H5P.C', 1, 2, 0], ['H5P.C', 1, 10, 0]] as [$name, $major, $minor, $patch]) {
            $this->neutralRow('plugin_h5p_import_library', [
                'c_id' => 1, 'machine_name' => $name, 'major_version' => $major, 'minor_version' => $minor, 'patch_version' => $patch,
                'preloaded_js' => $name.' js', 'preloaded_css' => '',
            ]);
        }
        $implementation = (new ReflectionClass(H5pImplementation::class))->newInstanceWithoutConstructor();

        $addons = $implementation->loadAddons();

        $found = array_map(static fn (array $addon): string => $addon['machineName'].' '.$addon['majorVersion'].'.'.$addon['minorVersion'], $addons);
        sort($found);
        $this->assertSame(['H5P.A 2.0', 'H5P.B 1.1', 'H5P.B 1.1', 'H5P.C 1.10'], $found, 'the highest major.minor of each library (patch versions of the same minor are all kept)');
        $this->assertArrayHasKey('preloadedJs', $addons[0]);
    }
}
