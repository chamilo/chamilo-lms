<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\CourseBundle\Entity\CAttendanceSheet;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class AttendanceExportPdfTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAMgAAABQCAYAAABcbTqwAAADVElEQVR4nO3c0ZKcIBCFYUjl/V+ZXFllTbQFBfo0/N9ddrMrOBy7cdzJpZQE4Nof7wEAyggIYCAggIGAAAYCAhgICGAgIICBgAAGAgIYCAhgkAhIzpnnXSDJPSBHOM4hITBQ8dd7AGcEA2pcK4gVCMICBe4tFqDMLSBUCEQgXUEIEby5BORq4ZdScikle4wHuDM9IFQFRCLRYlmVg0DB09SA3LVW1r+xF7ULokQFeaJ20tBfzrlcPVXhbVpAaqrH09exJqVA/JoSEOUTAD/nqnH1vdnjueL2LFZrlcg5FyrLGp4Wv9LrPLyCtLRWrf8H8UQKR0pBNumRKG40FVjtVEq6bxTnkZ/N+7Z69Pr52aKNd4ZoFeOXdAVRP3ln6ptND9HDkdLATfpOV9OnhbDbDYYVgnEYUkFGXjXVrsi1FwK1cY8QdZ9hmdZivT0xyifUCsduIVmpapx1D8gurdXb58pWC8mKVeNMepN+x3uR8djM+sE4dA3IqOqhdKLfzPH3+94B/2rVdupKt7tY0V/0Gj0vABHvbO0UjEO3Nwpn7D1+jzHzBekxv6j7sx2DcejSYkV94Wv1ml/ETfvO4Ugp6Cb9MGNx9Q5/lJDssgl/8rnFml09ZrZZI+emWnV3rxi/QleQkUYvYMVKQjj+96mCeFwFPW4GjDiGx7FaxnC2YzAOryuI19VuhQA+/e5Z55Z9xrOuLVbkk3m3WGbMySMkVI06r1os77ag9/G95zNzHASjTchNes8XUSUcd8ftVUlop95pDojSgvpKcS4jQkLVeK8pIN63IS2tY1MMx6Hney1UjW8+t1hK7Ugt5XAcvjwBTDD6qQ5IhEVVI/I8akJCO9VXyE36nZoPT/j9mvKCadmPUDXGqLrNq7ywap/NUp7DE2vsVIyxlqogKV0vmMjhSOm+khCO8R4Dor64nsaiPv5aLWOmnernMSCRT/Yq4TjU/O175PkpanrURPXvqGtvgSqO/Y3Vgq9s6IdXz7RjP656wVrJcpv0K6suolXnpWT5gLCI8MUyAbkKAuHAV8sE5GB9eDTQaplNOjDCchUE6ImAAAYCAhgICGAgIICBgAAGAgIYCAhgICCAgYAABgICGAgIYCAggIGAAAYCAhgICGAgIIDhH/olcKu9AwSxAAAAAElFTkSuQmCC';

    public function testTeacherCanExportSignaturesAndUnsignedRows(): void
    {
        $this->assertPdfExport(true, self::SIGNATURE, true);
    }

    public function testDisabledSignaturesDoNotAppearInPdf(): void
    {
        $this->assertPdfExport(false, self::SIGNATURE, false);
    }

    public function testInvalidStoredSignatureDoesNotBreakPdf(): void
    {
        $this->assertPdfExport(true, 'https://example.invalid/unsafe-signature.png', false);
    }

    private function assertPdfExport(bool $enabled, string $signature, bool $expectImage): void
    {
        $client = self::createClient();
        $em = $this->getEntityManager();
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('attendance.enable_sign_attendance_sheet', $enabled ? 'true' : 'false')
        ;
        $teacher = $this->createUser('pdf_attendance_teacher');
        $student = $this->createUser('pdf_attendance_student');
        $unsigned = $this->createUser('pdf_attendance_unsigned');
        $course = $this->createCourse('Attendance PDF export course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $course->addUserAsStudent($unsigned);
        $courseRepo->update($course);
        $otherCourse = $this->createCourse('Other attendance PDF course');
        $otherCourse->setVisibility(Course::REGISTERED);
        $otherCourse->addUserAsTeacher($teacher);
        $courseRepo->update($otherCourse);

        $attendance = (new CAttendance())
            ->setTitle('Attendance PDF export')
            ->setLocked(0)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em->persist($attendance);
        // Five dates also exercise the signed report's horizontal pagination.
        for ($day = 1; $day <= 5; $day++) {
            $calendar = (new CAttendanceCalendar())
                ->setAttendance($attendance)
                ->setDateTime(new DateTime('2030-01-0'.$day.' 08:00:00'))
                ->setDoneAttendance(true)
                ->setBlocked(false)
            ;
            $attendance->addCalendar($calendar);
            $em->persist($calendar);
            $em->persist(
                (new CAttendanceSheet())
                    ->setUser($student)
                    ->setAttendanceCalendar($calendar)
                    ->setPresence(CAttendanceSheet::PRESENT)
                    ->setSignature($signature)
            );
            $em->persist(
                (new CAttendanceSheet())
                    ->setUser($unsigned)
                    ->setAttendanceCalendar($calendar)
                    ->setPresence(CAttendanceSheet::ABSENT)
                    ->setSignature(null)
            );
        }
        $em->flush();
        $courseId = $course->getId();
        $otherCourseId = $otherCourse->getId();
        $attendanceId = $attendance->getIid();
        $teacherId = $teacher->getId();
        $unsignedId = $unsigned->getId();
        $url = '/attendance/'.$attendanceId.'/export/pdf';

        // Exercise a freshly loaded attendance, just as in an independent HTTP request.
        $em->clear();
        $storedAttendance = $em->find(CAttendance::class, $attendanceId);
        self::assertInstanceOf(CAttendance::class, $storedAttendance);
        self::assertCount(5, $storedAttendance->getCalendars());
        $teacher = $em->find(User::class, $teacherId);
        self::assertInstanceOf(User::class, $teacher);
        $client->loginUser($teacher);
        $client->request('GET', $url, ['cid' => $courseId]);
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $response = $client->getInternalResponse();
        self::assertStringContainsString('no-store', (string) $response->getHeader('Cache-Control'));
        $pdf = $response->getContent();
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertSame($expectImage, 1 === preg_match('~/Subtype\s*/Image\b~', $pdf));

        $client->request('GET', $url, ['cid' => $otherCourseId]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $unsigned = $this->getEntityManager()->find(User::class, $unsignedId);
        self::assertInstanceOf(User::class, $unsigned);
        $client->loginUser($unsigned);
        $client->request('GET', $url, ['cid' => $courseId]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $client->request('GET', '/attendance/full-data', ['cid' => $courseId, 'attendanceId' => $attendanceId]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $client->request('GET', '/attendance/'.$attendanceId.'/student-dates', ['cid' => $courseId]);
        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString($signature, $client->getInternalResponse()->getContent());
    }
}
