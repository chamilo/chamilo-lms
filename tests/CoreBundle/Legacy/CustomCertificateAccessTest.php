<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\Tests\ChamiloTestTrait;
use CustomCertificatePlugin;

/**
 * Who may print the certificates of the CustomCertificate plugin.
 *
 * Fixture tag: cu_.
 */
final class CustomCertificateAccessTest extends PluginCharacterizationTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'CustomCertificate/src/CustomCertificatePlugin.php';
    }

    private function course(): int
    {
        return (int) $this->createCourse('cu_course '.uniqid())->getId();
    }

    private function category(int $courseId, int $sessionId): int
    {
        $this->conn->executeStatement(
            'INSERT INTO gradebook_category (user_id, c_id, session_id, title, weight, visible, locked, generate_certificates, is_requirement)
             VALUES (1, ?, ?, ?, 100, 1, 0, 1, 0)',
            [$courseId, $sessionId ?: null, 'cu_category']
        );

        return (int) $this->conn->lastInsertId();
    }

    private function certificate(int $userId, int $categoryId): void
    {
        $this->conn->executeStatement(
            "INSERT INTO gradebook_certificate (cat_id, user_id, score_certificate, created_at, path_certificate, publish)
             VALUES (?, ?, 77.5, '2026-03-01 10:00:00', 'cu_hash.html', 0)",
            [$categoryId, $userId]
        );
    }

    public function testUserHasCertificateNeedsAGradebookCertificateOfTheCourseAndSession(): void
    {
        $courseId = $this->course();
        $otherCourseId = $this->course();
        $sessionId = (int) $this->createSession('cu_session '.uniqid())->getId();
        $student = $this->rawUser('cu_has');
        $other = $this->rawUser('cu_has_other');
        $base = $this->category($courseId, 0);
        $inSession = $this->category($courseId, $sessionId);
        $this->certificate($student, $base);

        $this->assertTrue(CustomCertificatePlugin::userHasCertificate($student, $courseId, 0));
        $this->assertTrue(CustomCertificatePlugin::userHasCertificate($student, $courseId, 0, $base));
        $this->assertFalse(CustomCertificatePlugin::userHasCertificate($student, $courseId, 0, $inSession));
        $this->assertFalse(CustomCertificatePlugin::userHasCertificate($student, $courseId, $sessionId));
        $this->assertFalse(CustomCertificatePlugin::userHasCertificate($student, $otherCourseId, 0));
        $this->assertFalse(CustomCertificatePlugin::userHasCertificate($other, $courseId, 0));
        $this->assertFalse(CustomCertificatePlugin::userHasCertificate(0, $courseId, 0));

        $this->certificate($other, $inSession);
        $this->assertTrue(CustomCertificatePlugin::userHasCertificate($other, $courseId, $sessionId));
        $this->assertFalse(CustomCertificatePlugin::userHasCertificate($other, $courseId, 0));
    }

    public function testCourseCertificatesAreManagedByTheCourseTeacherAndTheSessionCoachesOnly(): void
    {
        $courseId = $this->course();
        $otherCourseId = $this->course();
        $sessionId = (int) $this->createSession('cu_session '.uniqid())->getId();
        $teacher = $this->rawUser('cu_teacher', ['ROLE_TEACHER'], 1);
        $otherTeacher = $this->rawUser('cu_teacher2', ['ROLE_TEACHER'], 1);
        $student = $this->rawUser('cu_stud');
        $courseCoach = $this->rawUser('cu_ccoach');
        $generalCoach = $this->rawUser('cu_gcoach');
        $sql = 'INSERT INTO course_rel_user (c_id, user_id, relation_type, status, progress) VALUES (?, ?, 0, ?, 0)';
        $this->conn->executeStatement($sql, [$courseId, $teacher, 1]);
        $this->conn->executeStatement($sql, [$otherCourseId, $otherTeacher, 1]);
        $this->conn->executeStatement($sql, [$courseId, $student, 5]);
        $this->conn->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress) VALUES (?, ?, ?, 2, 1, 0, 0)',
            [$sessionId, $courseId, $courseCoach]
        );
        $this->conn->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, 3, 0, NOW())',
            [$sessionId, $generalCoach]
        );

        $this->assertTrue(CustomCertificatePlugin::canManageCourseCertificates($teacher, $courseId, 0));
        $this->assertTrue(CustomCertificatePlugin::canManageCourseCertificates($teacher, $courseId, $sessionId));
        $this->assertFalse(CustomCertificatePlugin::canManageCourseCertificates($otherTeacher, $courseId, 0));
        $this->assertFalse(CustomCertificatePlugin::canManageCourseCertificates($student, $courseId, 0));
        $this->assertTrue(CustomCertificatePlugin::canManageCourseCertificates($courseCoach, $courseId, $sessionId));
        $this->assertFalse(CustomCertificatePlugin::canManageCourseCertificates($courseCoach, $courseId, 0));
        $this->assertTrue(CustomCertificatePlugin::canManageCourseCertificates($generalCoach, $courseId, $sessionId));
        $this->assertFalse(CustomCertificatePlugin::canManageCourseCertificates(0, $courseId, 0));
    }

    public function testACategoryBelongsToCourseOnlyWhenItsCourseMatches(): void
    {
        $courseId = $this->course();
        $category = $this->category($courseId, 0);

        $sessionId = (int) $this->createSession('cu_session '.uniqid())->getId();
        $inSession = $this->category($courseId, $sessionId);

        $this->assertTrue(CustomCertificatePlugin::categoryBelongsToCourse($category, $courseId, 0));
        $this->assertFalse(CustomCertificatePlugin::categoryBelongsToCourse($category, $this->course(), 0));
        $this->assertFalse(CustomCertificatePlugin::categoryBelongsToCourse($category, $courseId, $sessionId));
        $this->assertTrue(CustomCertificatePlugin::categoryBelongsToCourse($inSession, $courseId, $sessionId));
        $this->assertFalse(CustomCertificatePlugin::categoryBelongsToCourse($inSession, $courseId, 0));
        $this->assertFalse(CustomCertificatePlugin::categoryBelongsToCourse(0, $courseId, 0));
    }
}
