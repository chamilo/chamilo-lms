<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The course subscription statuses read by the course/user CSV import (admin/course_user_import.php) and the
 * course setting upsert of the course edition page (course_info/infocours.php).
 */
final class CourseManagerSubscriptionAndSettingTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/course_user_import.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function subscribe(int $courseId, int $userId, int $relationType, int $status): void
    {
        $this->conn->insert('course_rel_user', [
            'c_id' => $courseId,
            'user_id' => $userId,
            'relation_type' => $relationType,
            'status' => $status,
            'visibility' => 1,
            'progress' => 0,
        ]);
    }

    private function settingRows(int $courseId, string $variable): array
    {
        return $this->conn->fetchAllAssociative(
            'SELECT value, title, subkey FROM c_course_setting WHERE c_id = ? AND variable = ? ORDER BY iid',
            [$courseId, $variable]
        );
    }

    public function testUserCourseStatusesSkipHumanResourcesSubscriptionsAndOtherUsers(): void
    {
        $user = (int) $this->createUser('cm_stat_'.uniqid())->getId();
        $other = (int) $this->createUser('cm_stat_o_'.uniqid())->getId();
        $teacherCourse = (int) $this->createCourse('cm stat teacher')->getId();
        $studentCourse = (int) $this->createCourse('cm stat student')->getId();
        $hrmCourse = (int) $this->createCourse('cm stat hrm')->getId();
        $otherCourse = (int) $this->createCourse('cm stat other')->getId();
        $this->subscribe($teacherCourse, $user, 0, COURSEMANAGER);
        $this->subscribe($studentCourse, $user, 0, STUDENT);
        $this->subscribe($hrmCourse, $user, COURSE_RELATION_TYPE_RRHH, STUDENT);
        $this->subscribe($otherCourse, $other, 0, STUDENT);

        $statuses = CourseManager::getUserCourseStatuses($user);

        self::assertSame([$teacherCourse => COURSEMANAGER, $studentCourse => STUDENT], $statuses);
        self::assertSame([], CourseManager::getUserCourseStatuses((int) $this->createUser('cm_stat_n_'.uniqid())->getId()));
    }

    public function testSettingValueCreatesTheRowTitledWithTheVariableWhenAbsent(): void
    {
        $courseId = (int) $this->createCourse('cm set create')->getId();

        CourseManager::setCourseSettingValue($courseId, 'customcertificate_course_enable', '1');

        $rows = $this->settingRows($courseId, 'customcertificate_course_enable');
        self::assertCount(1, $rows);
        self::assertSame('1', $rows[0]['value']);
        self::assertSame('customcertificate_course_enable', $rows[0]['title']);
        self::assertNull($rows[0]['subkey']);
    }

    public function testSettingValueUpdatesEveryExistingRowOfThatCourseAndVariableOnly(): void
    {
        $courseId = (int) $this->createCourse('cm set update')->getId();
        $otherCourse = (int) $this->createCourse('cm set update other')->getId();
        foreach ([[$courseId, 'use_certificate_default', 'sub1'], [$courseId, 'use_certificate_default', 'sub2'], [$courseId, 'unrelated', null], [$otherCourse, 'use_certificate_default', null]] as [$cid, $var, $sub]) {
            $this->conn->insert('c_course_setting', ['c_id' => $cid, 'variable' => $var, 'subkey' => $sub, 'value' => '0', 'title' => 'keep me']);
        }

        CourseManager::setCourseSettingValue($courseId, 'use_certificate_default', '1');
        // Same value again: nothing may be created because the database reports zero changed rows.
        CourseManager::setCourseSettingValue($courseId, 'use_certificate_default', '1');

        $rows = $this->settingRows($courseId, 'use_certificate_default');
        self::assertSame(['1', '1'], array_column($rows, 'value'));
        self::assertSame(['keep me', 'keep me'], array_column($rows, 'title'));
        self::assertSame(['0'], array_column($this->settingRows($courseId, 'unrelated'), 'value'));
        self::assertSame(['0'], array_column($this->settingRows($otherCourse, 'use_certificate_default'), 'value'));
    }
}
