<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use AddCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The three queries of AddCourse (course creation internals): the uniqueness check of define_course_keys(), the default
 * rows of c_course_setting written by insertCourseSettings() and the "insert only if missing" rows of
 * applyPlatformDefaultsToCourseSettings().
 */
final class W25AddCourseQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function course(string $title, string $code): Course
    {
        $course = $this->createCourse($title);
        $this->getEntityManager()->getConnection()->update('course', ['code' => $code], ['id' => $course->getId()]);
        $this->getEntityManager()->getConnection()->delete('c_course_setting', ['c_id' => $course->getId()]);
        $this->getEntityManager()->refresh($course);

        return $course;
    }

    private function call(string $method, mixed ...$args): mixed
    {
        $m = new ReflectionMethod(AddCourse::class, $method);

        return $m->invoke(null, ...$args);
    }

    private function settingRows(Course $course): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT variable, value, category, title, subkey, type, comment, subkeytext FROM c_course_setting WHERE c_id = ? ORDER BY iid',
            [$course->getId()]
        );
        $map = [];
        foreach ($rows as $row) {
            $map[$row['variable']][] = $row;
        }

        return $map;
    }

    public function testKeysKeepTheWantedCodeWhenNoCourseUsesIt(): void
    {
        $keys = AddCourse::define_course_keys('w25 free code');
        self::assertSame('W25FREECODE', $keys['currentCourseCode']);
        self::assertSame('W25FREECODE', $keys['currentCourseId']);
        self::assertSame('W25FREECODE', $keys['currentCourseRepository']);
    }

    public function testKeysGetARandomSuffixWhenACourseAlreadyUsesTheCodeCaseInsensitively(): void
    {
        $this->course('w25ac-a', 'w25taken');
        $keys = AddCourse::define_course_keys('W25TAKEN');
        self::assertSame('W25TAKEN', $keys['currentCourseCode']);
        self::assertMatchesRegularExpression('/^W25TAKEN[0-9a-f]{4}$/', $keys['currentCourseId']);
        // Only the id receives the suffix; the directory name keeps the plain code.
        self::assertSame('W25TAKEN', $keys['currentCourseRepository']);
    }

    public function testKeysPrefixesAreCheckedAsAWholeAndTheCodeOnlyMatchesExactly(): void
    {
        $this->course('w25ac-b', 'PFXW25PART');
        // The prefix is part of the checked code; a shorter or longer code is not a clash.
        $keys = AddCourse::define_course_keys('W25PART', 'PFX');
        self::assertMatchesRegularExpression('/^PFXW25PART[0-9a-f]{4}$/', $keys['currentCourseId']);
        $longer = AddCourse::define_course_keys('W25PARTX', 'PFX');
        self::assertSame('PFXW25PARTX', $longer['currentCourseId']);
        $free = AddCourse::define_course_keys('W25PAR', 'PFX');
        self::assertSame('PFXW25PAR', $free['currentCourseId']);
        $withoutCodeKeys = AddCourse::define_course_keys('W25PART', 'PFXW25PART', '', '', false, false);
        self::assertMatchesRegularExpression('/^PFXW25PART[0-9a-f]{4}$/', $withoutCodeKeys['currentCourseId']);
    }

    public function testDefaultCourseSettingsAreInsertedOnceWithTheirCategoryAndTitle(): void
    {
        $course = $this->course('w25ac-c', 'W25ACC');
        $other = $this->course('w25ac-d', 'W25ACD');
        $this->call('insertCourseSettings', $course);
        $rows = $this->settingRows($course);

        self::assertCount(21, $rows);
        self::assertSame([], $this->settingRows($other));
        foreach ($rows as $variable => $list) {
            self::assertCount(1, $list, $variable);
            self::assertSame($this->rawEmpty(), $list[0]['title']);
            self::assertNull($list[0]['subkey']);
            self::assertNull($list[0]['type']);
            self::assertNull($list[0]['comment']);
            self::assertNull($list[0]['subkeytext']);
        }
        self::assertSame(['1', 'forum'], [$rows['allow_user_image_forum'][0]['value'], $rows['allow_user_image_forum'][0]['category']]);
        self::assertSame(['0', 'work'], [$rows['email_alert_manager_on_new_doc'][0]['value'], $rows['email_alert_manager_on_new_doc'][0]['category']]);
        self::assertSame([$this->rawEmpty(), 'theme'], [$rows['course_theme'][0]['value'], $rows['course_theme'][0]['category']]);
        // A NULL category is stored as the empty string.
        self::assertSame(['2', $this->rawEmpty()], [$rows['show_course_in_user_language'][0]['value'], $rows['show_course_in_user_language'][0]['category']]);
        self::assertSame(['above', 'course_homepage'], [$rows['introduction_position'][0]['value'], $rows['introduction_position'][0]['category']]);
        self::assertSame(['true' === api_get_setting('email_alert_manager_on_new_quiz') ? '1' : '0', 'quiz'], [$rows['email_alert_manager_on_new_quiz'][0]['value'], $rows['email_alert_manager_on_new_quiz'][0]['category']]);
        self::assertSame($this->rawEmpty(), $rows['pdf_export_watermark_text'][0]['value']);
        self::assertSame(['true' === api_get_setting('certificate.allow_public_certificates') ? '1' : $this->rawEmpty(), 'certificates'], [$rows['allow_public_certificates'][0]['value'], $rows['allow_public_certificates'][0]['category']]);
    }

    public function testPlatformDefaultsInsertOnlyTheMissingEnabledHelpersOfThatCourse(): void
    {
        $manager = self::getContainer()->get(SettingsManager::class);
        $manager->updateSetting('ai_helpers.enable_ai_helpers', 'true');
        $manager->updateSetting('ai_helpers.tutor_chatbot', 'true');
        $manager->updateSetting('ai_helpers.exercise_generator', 'true');
        $manager->updateSetting('ai_helpers.task_grader', 'false');

        $course = $this->course('w25ac-e', 'W25ACE');
        $other = $this->course('w25ac-f', 'W25ACF');
        $conn = $this->getEntityManager()->getConnection();
        // An existing row (any value, any category) of the same variable blocks the insertion for that course only.
        $conn->insert('c_course_setting', ['c_id' => $course->getId(), 'variable' => 'tutor_chatbot', 'value' => 'false', 'category' => 'custom', 'title' => 'kept']);

        $this->call('applyPlatformDefaultsToCourseSettings', $course);
        $this->call('applyPlatformDefaultsToCourseSettings', $course);
        $rows = $this->settingRows($course);

        self::assertSame(['tutor_chatbot', 'exercise_generator'], array_keys($rows));
        self::assertCount(1, $rows['tutor_chatbot']);
        self::assertSame(['false', 'custom', 'kept'], [$rows['tutor_chatbot'][0]['value'], $rows['tutor_chatbot'][0]['category'], $rows['tutor_chatbot'][0]['title']]);
        self::assertCount(1, $rows['exercise_generator']);
        self::assertSame(['true', 'ai_helpers', $this->rawEmpty()], [$rows['exercise_generator'][0]['value'], $rows['exercise_generator'][0]['category'], $rows['exercise_generator'][0]['title']]);
        self::assertSame([], $this->settingRows($other));

        $this->call('applyPlatformDefaultsToCourseSettings', $other);
        self::assertSame(['exercise_generator', 'tutor_chatbot'], array_keys($this->settingRows($other)));
    }

    public function testPlatformDefaultsDoNothingWhenTheMainSwitchIsOff(): void
    {
        $manager = self::getContainer()->get(SettingsManager::class);
        $manager->updateSetting('ai_helpers.enable_ai_helpers', 'false');
        $manager->updateSetting('ai_helpers.tutor_chatbot', 'true');
        $course = $this->course('w25ac-g', 'W25ACG');
        $this->call('applyPlatformDefaultsToCourseSettings', $course);
        self::assertSame([], $this->settingRows($course));
    }
}
