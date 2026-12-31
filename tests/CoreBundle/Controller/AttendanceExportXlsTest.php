<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Learners choose their own names, and the teacher opens the attendance export in a
 * spreadsheet application. A name must reach the workbook as text: stored as a formula,
 * it would run on the teacher's computer.
 */
class AttendanceExportXlsTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testLearnerNamesAreExportedAsText(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $teacher = $this->createUser('xls_export_teacher');
        $student = $this->createUser('xls_export_student');
        $student->setLastname('Formula')->setFirstname('=1+1');
        $em->flush();

        $course = $this->createCourse('Attendance XLS export course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $courseRepo->update($course);

        $attendance = (new CAttendance())
            ->setTitle('Attendance XLS export')
            ->setLocked(0)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em->persist($attendance);
        $em->persist(
            (new CAttendanceCalendar())
                ->setAttendance($attendance)
                ->setDateTime(new DateTime())
                ->setDoneAttendance(false)
                ->setBlocked(false)
        );
        $em->flush();

        $client->loginUser($teacher);
        $client->request('GET', '/attendance/'.$attendance->getIid().'/export/xls', ['cid' => $course->getId()]);
        $this->assertResponseIsSuccessful();

        $file = tempnam(sys_get_temp_dir(), 'attendance').'.xls';
        file_put_contents($file, $client->getInternalResponse()->getContent());
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        $firstNameCell = $sheet->getCell($this->findColumn($sheet, 'First Name').$this->findRow($sheet, 'Formula'));

        $this->assertNotSame(DataType::TYPE_FORMULA, $firstNameCell->getDataType());
        $this->assertStringContainsString('=1+1', (string) $firstNameCell->getValue());
    }

    private function findColumn(Worksheet $sheet, string $header): string
    {
        foreach ($sheet->getRowIterator(1, 1)->current()->getCellIterator() as $cell) {
            if ($header === $cell->getValue()) {
                return $cell->getColumn();
            }
        }

        $this->fail('Missing column '.$header);
    }

    private function findRow(Worksheet $sheet, string $lastName): int
    {
        foreach ($sheet->getRowIterator(2) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if ($lastName === $cell->getValue()) {
                    return $row->getRowIndex();
                }
            }
        }

        $this->fail('Missing learner '.$lastName);
    }
}
