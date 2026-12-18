<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\Exercise\ExerciseExcelTemplateService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The downloadable template is the contract of the Excel quiz import: its first column holds the keywords the
 * importer looks for. Only a teacher of the current course may fetch it.
 */
final class ExerciseExcelTemplateServiceTest extends TestCase
{
    public function testStudentCannotDownloadTheTemplate(): void
    {
        $cidReq = $this->createMock(CidReqHelper::class);
        $cidReq->expects($this->never())->method('requireDoctrineCourseEntity');

        $this->expectException(AccessDeniedHttpException::class);

        (new ExerciseExcelTemplateService($cidReq, $this->userHelper([])))->downloadTemplate();
    }

    public function testCourseTeacherAndSessionCoachAreBothAllowed(): void
    {
        foreach (['ROLE_CURRENT_COURSE_TEACHER', 'ROLE_CURRENT_COURSE_SESSION_TEACHER'] as $role) {
            $response = $this->service([$role])->downloadTemplate();

            $this->assertFileExists($response->getFile()->getPathname());
            unlink($response->getFile()->getPathname());
        }
    }

    public function testTeacherWithoutAResolvableCourseIsRejected(): void
    {
        $cidReq = $this->createStub(CidReqHelper::class);
        $cidReq->method('requireDoctrineCourseEntity')->willThrowException(new BadRequestHttpException());

        $this->expectException(BadRequestHttpException::class);

        (new ExerciseExcelTemplateService($cidReq, $this->userHelper(['ROLE_CURRENT_COURSE_TEACHER'])))->downloadTemplate();
    }

    public function testResponseIsAnXlsxAttachmentRemovedAfterSending(): void
    {
        $response = $this->service(['ROLE_CURRENT_COURSE_TEACHER'])->downloadTemplate();
        $path = $response->getFile()->getPathname();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type')
        );
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('quiz_template.xlsx', (string) $response->headers->get('Content-Disposition'));

        // Each download writes a fresh temp file, which must not pile up in the temp directory.
        $this->assertTrue((new ReflectionProperty(BinaryFileResponse::class, 'deleteFileAfterSend'))->getValue($response));
        unlink($path);
    }

    public function testTemplateRowsFollowTheImporterKeywords(): void
    {
        $response = $this->service(['ROLE_CURRENT_COURSE_TEACHER'])->downloadTemplate();
        $path = $response->getFile()->getPathname();

        $reader = IOFactory::createReader('Xlsx');
        $sheet = $reader->load($path)->getActiveSheet();
        unlink($path);

        $this->assertSame('Quiz', $sheet->getTitle());

        $column = [];
        foreach ($sheet->getRowIterator() as $row) {
            $column[] = (string) $sheet->getCell('A'.$row->getRowIndex())->getValue();
        }
        $this->assertSame(
            ['Quiz', 'Question', 'Answer 1', 'Answer 2', 'Score', 'FeedbackTrue', 'FeedbackFalse', 'Category', 'QuestionType'],
            \array_slice($column, 0, 9)
        );

        // The correct answer is flagged with an "x" in column C, and the score sits in column C of the Score row.
        $this->assertSame('x', $sheet->getCell('C3')->getValue());
        $this->assertSame('', (string) $sheet->getCell('C4')->getValue());
        $this->assertSame('10', (string) $sheet->getCell('C5')->getValue());
        // Two questions, the second one multiple-answer (type 2) with two correct answers.
        $this->assertSame('Question', $sheet->getCell('A11')->getValue());
        $this->assertSame('x', $sheet->getCell('C12')->getValue());
        $this->assertSame('x', $sheet->getCell('C13')->getValue());
        $this->assertSame('2', (string) $sheet->getCell('C16')->getValue());
    }

    /**
     * @param list<string> $grantedRoles
     */
    private function service(array $grantedRoles): ExerciseExcelTemplateService
    {
        $cidReq = $this->createStub(CidReqHelper::class);
        $cidReq->method('requireDoctrineCourseEntity')->willReturn(new Course());

        return new ExerciseExcelTemplateService($cidReq, $this->userHelper($grantedRoles));
    }

    /**
     * @param list<string> $grantedRoles
     */
    private function userHelper(array $grantedRoles): UserHelper
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $role): bool => \in_array($role, $grantedRoles, true)
        );

        return new UserHelper($security);
    }
}
