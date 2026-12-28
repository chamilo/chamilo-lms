<?php

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CoreBundle\Helpers\SpreadsheetFormulaEscaper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\CourseBundle\Entity\CAttendanceResult;
use Chamilo\CourseBundle\Entity\CAttendanceResultComment;
use Chamilo\CourseBundle\Entity\CAttendanceSheet;
use Chamilo\CourseBundle\Entity\CAttendanceSheetLog;
use Chamilo\CourseBundle\Repository\CAttendanceCalendarRepository;
use Chamilo\CourseBundle\Repository\CAttendanceRepository;
use Chamilo\CourseBundle\Repository\CAttendanceSheetRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\Builder\Builder;
use Exception;
use Mpdf\MpdfException;
use Mpdf\Output\Destination;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ARRAY_FILTER_USE_KEY;
use const ENT_QUOTES;

#[IsGranted('ROLE_USER')]
#[Route('/attendance')]
class AttendanceController extends AbstractController
{
    // Size of the signature column (TEXT): a longer value cannot be stored.
    private const int MAX_SIGNATURE_LENGTH = 65535;

    public function __construct(
        private readonly CAttendanceCalendarRepository $attendanceCalendarRepository,
        private readonly CAttendanceRepository $attendanceRepository,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly SettingsManager $settingsManager,
        private readonly CourseFromRequestHelper $courseFromRequest,
    ) {}

    #[Route('/full-data', name: 'chamilo_core_attendance_get_full_data', methods: ['GET'])]
    public function getFullAttendanceData(Request $request, UserRepository $userRepository): JsonResponse
    {
        $attendanceId = (int) $request->query->get('attendanceId', '0');

        if (!$attendanceId) {
            return $this->json(['error' => 'Attendance ID is required'], 400);
        }

        $attendance = $this->em->getRepository(CAttendance::class)->find($attendanceId);
        if (!$attendance) {
            return $this->json(['error' => 'Attendance not found'], 404);
        }
        // The full sheet includes other learners' signatures. Learners use student-dates.
        $this->denyUnlessMayReadRoster($attendance);

        $data = $this->attendanceCalendarRepository->findAttendanceWithData($attendanceId);

        // A session coach reading a base course attendance gets the sheets of their own session only.
        if (!$this->isGranted('EDIT', $attendance->getResourceNode())) {
            $courseId = (int) $this->courseFromRequest->getCourseId($request);
            $sessionId = $this->courseFromRequest->getSessionId($request);
            $groupId = $this->courseFromRequest->getGroupId($request) ?: null;
            $this->denyUnlessAttendanceInContext($attendance, $request, $courseId, $sessionId, $groupId);

            $userIds = array_map(
                static fn (User $user): int => (int) $user->getId(),
                $userRepository->findUsersByContext($courseId, $sessionId, $groupId),
            );
            foreach (['attendanceData', 'commentData', 'signatureData'] as $field) {
                $data[$field] = array_filter(
                    $data[$field],
                    static fn (string $key): bool => \in_array((int) strstr($key, '-', true), $userIds, true),
                    ARRAY_FILTER_USE_KEY,
                );
            }
        }

        return $this->json($data, 200);
    }

    #[Route('/{id}/users/context', name: 'chamilo_core_get_users_with_faults', methods: ['GET'])]
    public function getUsersWithFaults(
        int $id,
        Request $request,
        UserRepository $userRepository,
        CAttendanceCalendarRepository $calendarRepository,
        CAttendanceSheetRepository $sheetRepository
    ): JsonResponse {
        $courseId = (int) $request->query->get('courseId', '0');
        $sessionId = $request->query->get('sessionId') ? (int) $request->query->get('sessionId') : null;
        $groupId = $request->query->get('groupId') ? (int) $request->query->get('groupId') : null;

        $attendance = $this->em->getRepository(CAttendance::class)->find($id);
        if (!$attendance) {
            return $this->json(['error' => 'Attendance not found'], 404);
        }
        // Roster + PII: teachers of the attendance's course, or a coach for their own session.
        $this->denyUnlessMayReadRoster($attendance);
        $this->denyUnlessAttendanceInContext($attendance, $request, $courseId, $sessionId, $groupId);

        $calendars = $attendance->getCalendars();
        $totalCalendars = \count($calendars);

        $users = $userRepository->findUsersByContext($courseId, $sessionId, $groupId);
        $showOfficialCode = $this->showOfficialCodeInAttendance();

        $formattedUsers = array_map(function ($user) use ($userRepository, $sheetRepository, $calendars, $totalCalendars, $showOfficialCode) {
            $absences = 0;

            foreach ($calendars as $calendar) {
                $sheet = $sheetRepository->findOneBy([
                    'user' => $user,
                    'attendanceCalendar' => $calendar,
                ]);

                if (!$sheet || null === $sheet->getPresence()) {
                    continue;
                }

                // Only count full absences, same logic as in PDF/XLS export
                if (CAttendanceSheet::ABSENT === $sheet->getPresence()) {
                    $absences++;
                }
            }

            $percentage = $totalCalendars > 0 ? round(($absences * 100) / $totalCalendars) : 0;

            $formattedUser = [
                'id' => $user->getId(),
                'firstname' => $user->getFirstname(),
                'lastname' => $user->getLastname(),
                'email' => $user->getEmail(),
                'username' => $user->getUsername(),
                'photo' => $userRepository->getUserPicture($user->getId()),
                'notAttended' => $absences.'/'.$totalCalendars.' ('.$percentage.'%)',
            ];

            if ($showOfficialCode) {
                $formattedUser['officialCode'] = $user->getOfficialCode() ?? '';
            }

            return $formattedUser;
        }, $users);

        return $this->json($formattedUsers, 200);
    }

    #[Route('/{id}/export/pdf', name: 'attendance_export_pdf', methods: ['GET'])]
    public function exportToPdf(int $id, Request $request): Response
    {
        $courseId = (int) $request->query->get('cid');
        $sessionId = ((int) $request->query->get('sid')) ?: null;
        $groupId = ((int) $request->query->get('gid')) ?: null;

        $attendance = $this->em->getRepository(CAttendance::class)->find($id);
        if (!$attendance) {
            throw $this->createNotFoundException('Attendance not found');
        }
        $this->denyUnlessMayReadRoster($attendance);
        $this->denyUnlessAttendanceInContext($attendance, $request, $courseId, $sessionId, $groupId);

        $calendars = $attendance->getCalendars();
        $totalCalendars = \count($calendars);

        $students = $this->em->getRepository(User::class)->findUsersByContext($courseId, $sessionId, $groupId);
        $sheetRepo = $this->em->getRepository(CAttendanceSheet::class);

        $course = $this->em->getRepository(Course::class)->find($courseId);
        $teacher = null;

        if ($sessionId) {
            $session = $this->em->getRepository(Session::class)->find($sessionId);
            $rel = $session?->getCourseCoachesSubscriptions()
                ->filter(fn ($rel) => $rel->getCourse()?->getId() === $courseId)
                ->first()
            ;

            $teacher = $rel instanceof SessionRelCourseRelUser
                ? $rel->getUser()?->getFullName()
                : null;
        } else {
            $rel = $course?->getTeachersSubscriptions()?->first();

            $teacher = $rel instanceof CourseRelUser
                ? $rel->getUser()?->getFullName()
                : null;
        }

        $showOfficialCode = $this->showOfficialCodeInAttendance();

        // Header
        $dataTable = [];
        $header = ['#'];
        if ($showOfficialCode) {
            $header[] = 'Official code';
        }
        $header = array_merge($header, ['Last Name', 'First Name', 'Not Attended']);
        foreach ($calendars as $calendar) {
            $header[] = $calendar->getDateTime()->format('d/m H:i');
        }
        $dataTable[] = $header;

        // Rows
        $count = 1;
        $stateLabels = CAttendanceSheet::getPresenceLabels();

        foreach ($students as $student) {
            $row = [
                $count++,
            ];
            if ($showOfficialCode) {
                $row[] = $student->getOfficialCode() ?? '';
            }
            $row = array_merge($row, [
                $student->getLastname(),
                $student->getFirstname(),
                '',
            ]);

            $absences = 0;
            foreach ($calendars as $calendar) {
                $sheetEntity = $sheetRepo->findOneBy([
                    'user' => $student,
                    'attendanceCalendar' => $calendar,
                ]);

                if (!$sheetEntity || null === $sheetEntity->getPresence()) {
                    $row[] = '';

                    continue;
                }

                $presence = $sheetEntity->getPresence();
                $row[] = $stateLabels[$presence] ?? 'NP';

                if (CAttendanceSheet::ABSENT === $presence) {
                    $absences++;
                }
            }

            $percentage = $totalCalendars > 0 ? round(($absences * 100) / $totalCalendars) : 0;
            $notAttendedIndex = $showOfficialCode ? 4 : 3;
            $row[$notAttendedIndex] = $absences.'/'.$totalCalendars.' ('.$percentage.'%)';
            $dataTable[] = $row;
        }

        // Render HTML
        $html = '
            <style>
                body { font-family: sans-serif; font-size: 12px; }
                h2 { text-align: center; margin-bottom: 5px; }
                table.meta { margin: 0 auto 10px auto; width: 80%; }
                table.meta td { padding: 2px 5px; }
                table.attendance { border-collapse: collapse; width: 100%; }
                .attendance th, .attendance td { border: 1px solid #000; padding: 4px; text-align: center; }
                .np { color: red; font-weight: bold; }
            </style>

            <h2>'.htmlspecialchars($attendance->getTitle()).'</h2>

            <table class="meta">
                <tr><td><strong>Trainer:</strong></td><td>'.htmlspecialchars($teacher ?? '-').'</td></tr>
                <tr><td><strong>Course:</strong></td><td>'.htmlspecialchars($course?->getTitleAndCode() ?? '-').'</td></tr>
                <tr><td><strong>Date:</strong></td><td>'.date('F d, Y \a\t h:i A').'</td></tr>
            </table>

            <table class="attendance">
            <tr>';
        foreach ($dataTable[0] as $cell) {
            $html .= '<th>'.htmlspecialchars((string) $cell).'</th>';
        }
        $html .= '</tr>';

        foreach (\array_slice($dataTable, 1) as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $class = 'NP' === $cell ? ' class="np"' : '';
                $html .= "<td$class>".htmlspecialchars((string) $cell).'</td>';
            }
            $html .= '</tr>';
        }

        $html .= '</table>';

        try {
            $mpdf = new SafeMpdf([
                'orientation' => 'L',
                'tempDir' => api_get_path(SYS_ARCHIVE_PATH).'mpdf/',
            ], SafeMpdfHttpClient::container());
            $mpdf->WriteHTML($html);

            return new Response(
                $mpdf->Output('', Destination::INLINE),
                200,
                [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="attendance-'.$id.'.pdf"',
                ]
            );
        } catch (MpdfException $e) {
            throw new RuntimeException('Failed to generate PDF: '.$e->getMessage(), 500, $e);
        }
    }

    #[Route('/{id}/export/xls', name: 'attendance_export_xls', methods: ['GET'])]
    public function exportToXls(int $id, Request $request): Response
    {
        $courseId = (int) $request->query->get('cid');
        $sessionId = $request->query->get('sid') ? (int) $request->query->get('sid') : null;
        $groupId = $request->query->get('gid') ? (int) $request->query->get('gid') : null;

        $attendance = $this->em->getRepository(CAttendance::class)->find($id);
        if (!$attendance) {
            throw $this->createNotFoundException('Attendance not found');
        }
        $this->denyUnlessMayReadRoster($attendance);
        $this->denyUnlessAttendanceInContext($attendance, $request, $courseId, $sessionId, $groupId);

        $calendars = $attendance->getCalendars();
        $totalCalendars = \count($calendars);
        $students = $this->em->getRepository(User::class)->findUsersByContext($courseId, $sessionId, $groupId);
        $sheetRepo = $this->em->getRepository(CAttendanceSheet::class);

        $stateLabels = CAttendanceSheet::getPresenceLabels();
        $showOfficialCode = $this->showOfficialCodeInAttendance();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Attendance');

        // Header
        $headers = ['#'];
        if ($showOfficialCode) {
            $headers[] = 'Official code';
        }
        $headers = array_merge($headers, ['Last Name', 'First Name', 'Not Attended']);
        foreach ($calendars as $calendar) {
            $headers[] = $calendar->getDateTime()->format('d/m H:i');
        }
        $sheet->fromArray($headers, null, 'A1');

        // Rows
        $rowNumber = 2;
        $count = 1;
        foreach ($students as $student) {
            $row = [$count++];
            if ($showOfficialCode) {
                $row[] = $student->getOfficialCode() ?? '';
            }
            $row = array_merge($row, [$student->getLastname(), $student->getFirstname()]);
            $absences = 0;

            foreach ($calendars as $calendar) {
                $sheetEntity = $sheetRepo->findOneBy([
                    'user' => $student,
                    'attendanceCalendar' => $calendar,
                ]);

                if (!$sheetEntity || null === $sheetEntity->getPresence()) {
                    $row[] = '';

                    continue;
                }

                $presence = $sheetEntity->getPresence();
                $row[] = $stateLabels[$presence] ?? 'NP';

                if (CAttendanceSheet::ABSENT === $presence) {
                    $absences++;
                }
            }

            $percentage = $totalCalendars > 0 ? round(($absences * 100) / $totalCalendars) : 0;
            $notAttendedIndex = $showOfficialCode ? 4 : 3;
            array_splice($row, $notAttendedIndex, 0, $absences.'/'.$totalCalendars.' ('.$percentage.'%)');

            $sheet->fromArray(SpreadsheetFormulaEscaper::escapeRow($row), null, 'A'.$rowNumber++);
        }

        // Output
        $writer = new Xls($spreadsheet);
        $response = new StreamedResponse(fn () => $writer->save('php://output'));
        $disposition = $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            "attendance-$id.xls"
        );

        $response->headers->set('Content-Type', 'application/vnd.ms-excel');
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    #[Route('/{id}/qrcode', name: 'attendance_qrcode', methods: ['GET'])]
    public function generateQrCode(int $id, Request $request): Response
    {
        $attendance = $this->em->getRepository(CAttendance::class)->find($id);
        if (!$attendance) {
            throw $this->createNotFoundException('Attendance not found');
        }
        $this->denyUnlessMayReadRoster($attendance);

        $resourceNodeId = $attendance->getResourceNode()?->getParent()?->getId();
        if (!$resourceNodeId) {
            throw new RuntimeException('Missing resourceNode for course');
        }

        $sid = $request->query->get('sid');
        $gid = $request->query->get('gid');

        $query = 'readonly=1';
        if ($sid) {
            $query .= "&sid=$sid";
        }
        if ($gid) {
            $query .= "&gid=$gid";
        }

        $url = "/resources/attendance/$resourceNodeId/$id/sheet-list?$query";
        $fullUrl = $request->getSchemeAndHttpHost().$url;

        $result = Builder::create()
            ->data($fullUrl)
            ->size(300)
            ->margin(10)
            ->build()
        ;

        return new Response($result->getString(), 200, ['Content-Type' => $result->getMimeType()]);
    }

    #[Route('/sheet/save', name: 'chamilo_core_attendance_sheet_save', methods: ['POST'])]
    public function saveAttendanceSheet(
        Request $request,
        UserRepository $userRepository,
        CAttendanceSheetRepository $sheetRepository
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);

        if (empty($data['attendanceData']) || empty($data['courseId']) || empty($data['attendanceId'])) {
            return $this->json(['error' => 'Missing required parameters'], 400);
        }

        $attendanceData = $data['attendanceData'];
        $attendanceId = (int) $data['attendanceId'];
        $courseId = (int) $data['courseId'];
        $sessionId = isset($data['sessionId']) && (int) $data['sessionId'] > 0 ? (int) $data['sessionId'] : null;
        $groupId = isset($data['groupId']) && (int) $data['groupId'] > 0 ? (int) $data['groupId'] : null;

        // Resolve the exact modern course/session context before accepting any calendar IDs.
        $course = $this->em->getRepository(Course::class)->find($courseId);
        if (!$course instanceof Course) {
            return $this->json(['error' => 'Course not found'], 404);
        }

        $session = null;
        if (null !== $sessionId) {
            $session = $this->em->getRepository(Session::class)->find($sessionId);
            if (!$session instanceof Session || !$session->hasCourse($course)) {
                return $this->json(['error' => 'Session not found in course'], 404);
            }
        }

        $attendance = $this->attendanceRepository->find($attendanceId);
        if (!$attendance instanceof CAttendance) {
            return $this->json(['error' => 'Attendance not found'], 404);
        }

        $availableAttendanceIds = array_map(
            static fn (CAttendance $item): int => (int) $item->getIid(),
            $this->attendanceRepository->getAttendanceListForCourse($course, $session),
        );
        if (!\in_array($attendanceId, $availableAttendanceIds, true)) {
            return $this->json(['error' => 'Attendance is not available in the requested course and session'], 403);
        }

        $this->denyAccessUnlessGranted(CourseVoter::EDIT, $course);
        $this->denyAccessUnlessGranted('EDIT', $attendance->getResourceNode());

        $usersInCourse = $userRepository->findUsersByContext($courseId, $sessionId, $groupId);
        $userIdsInCourse = array_map(fn (User $user) => $user->getId(), $usersInCourse);

        $affectedRows = 0;

        try {
            foreach ($attendanceData as $entry) {
                $userId = (int) $entry['userId'];
                $calendarId = (int) $entry['calendarId'];

                // Never write attendance for a user who is not in the target course.
                if (!\in_array($userId, $userIdsInCourse, true)) {
                    continue;
                }
                $presence = \array_key_exists('presence', $entry) ? $entry['presence'] : null;
                $signature = $entry['signature'] ?? null;
                $comment = $entry['comment'] ?? null;

                $calendar = $this->attendanceCalendarRepository->find($calendarId);
                if (!$calendar || (int) $calendar->getAttendance()->getIid() !== $attendanceId) {
                    return $this->json(['error' => "Attendance calendar with ID $calendarId not found"], 404);
                }

                $user = $this->em->getRepository(User::class)->find($userId);
                if (!$user) {
                    continue;
                }

                $sheet = $sheetRepository->findOneBy([
                    'user' => $user,
                    'attendanceCalendar' => $calendar,
                ]);

                if ($sheet && null === $presence) {
                    $this->em->remove($sheet);

                    continue;
                }

                if (!$sheet && null === $presence) {
                    continue;
                }

                if (!$sheet) {
                    $sheet = new CAttendanceSheet();
                }

                $sheet->setUser($user)
                    ->setAttendanceCalendar($calendar)
                    ->setPresence($presence)
                    ->setSignature($signature)
                ;

                $this->em->persist($sheet);

                $this->em->flush();

                if (null !== $comment) {
                    $existingComment = $this->em->getRepository(CAttendanceResultComment::class)->findOneBy([
                        'attendanceSheetId' => $sheet->getIid(),
                        'userId' => $user->getId(),
                    ]);

                    if (!$existingComment) {
                        $existingComment = new CAttendanceResultComment();
                        $existingComment->setAttendanceSheetId($sheet->getIid());
                        $existingComment->setUserId($user->getId());
                        $existingComment->setAuthorUserId($this->getUser()->getId());
                    }

                    $existingComment->setComment($comment);
                    $existingComment->setUpdatedAt(new DateTime());

                    $this->em->persist($existingComment);
                }
            }

            $calendarIds = array_unique(array_column($attendanceData, 'calendarId'));
            foreach ($calendarIds as $calendarId) {
                $calendar = $this->attendanceCalendarRepository->find($calendarId);
                if ($calendar && !$calendar->getDoneAttendance()) {
                    $calendar->setDoneAttendance(true);
                    $this->em->persist($calendar);
                }
            }

            $calendars = $this->attendanceCalendarRepository->findBy(['iid' => $calendarIds]);

            // Legacy parity: Gradebook attendance maximum equals the number of
            // attendance dates that have actually been marked as done. Count the
            // managed collection so dates marked above are included before flush.
            $doneCalendarCount = 0;
            foreach ($attendance->getCalendars() as $attendanceCalendar) {
                if ($attendanceCalendar->getDoneAttendance()) {
                    ++$doneCalendarCount;
                }
            }
            $attendance->setAttendanceQualifyMax($doneCalendarCount);
            $this->em->persist($attendance);
            $this->updateAttendanceResults($attendance);

            $lasteditType = $calendars[0]->getDoneAttendance()
                ? 'UPDATED_ATTENDANCE_LOG_TYPE'
                : 'DONE_ATTENDANCE_LOG_TYPE';

            foreach ($calendars as $calendar) {
                $this->saveAttendanceLog($attendance, $lasteditType, $calendar);
            }

            $this->em->flush();

            return $this->json([
                'message' => $this->translator->trans('Attendance data and comments saved successfully'),
                'affectedRows' => $affectedRows,
            ]);
        } catch (Exception $e) {
            return $this->json(['error' => 'An error occurred: '.$e->getMessage()], 500);
        }
    }

    #[Route('/sign-self', name: 'chamilo_core_attendance_sign_self', methods: ['POST'])]
    public function signSelf(
        Request $request,
        CAttendanceSheetRepository $sheetRepository
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Unauthorized'], 401);
        }

        $data = json_decode($request->getContent(), true);
        $calendarId = isset($data['calendarId']) ? (int) $data['calendarId'] : null;
        $signature = $data['signature'] ?? null;

        if (!$calendarId || !$signature) {
            return $this->json(['error' => 'Missing required parameters'], 400);
        }

        if ('true' !== $this->settingsManager->getSetting('attendance.enable_sign_attendance_sheet', true)) {
            return $this->json(['error' => 'Attendance signatures are not enabled'], 403);
        }

        // The teacher's view draws the signature as an image: only accept what the signature pad produces.
        if (!\is_string($signature)
            || \strlen($signature) > self::MAX_SIGNATURE_LENGTH
            || !preg_match('#^data:image/png;base64,[A-Za-z0-9+/]+=*$#', $signature)
        ) {
            return $this->json(['error' => 'Invalid signature'], 400);
        }

        $calendar = $this->attendanceCalendarRepository->find($calendarId);
        if (!$calendar) {
            return $this->json(['error' => 'Attendance calendar not found'], 404);
        }

        if ($calendar->getBlocked()) {
            return $this->json(['error' => 'This attendance date is blocked'], 403);
        }

        $sheet = $sheetRepository->findOneBy([
            'user' => $user,
            'attendanceCalendar' => $calendar,
        ]);

        if (!$sheet) {
            return $this->json(['error' => 'No attendance sheet found for this user and date'], 404);
        }

        $sheet->setSignature($signature);
        $this->em->flush();

        return $this->json(['message' => $this->translator->trans('Signature saved successfully')]);
    }

    #[Route('/validate-self', name: 'chamilo_core_attendance_validate_self', methods: ['POST'])]
    public function validateSelf(
        Request $request,
        CAttendanceSheetRepository $sheetRepository
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Unauthorized'], 401);
        }

        $data = json_decode($request->getContent(), true);
        $courseId = isset($data['courseId']) ? (int) $data['courseId'] : null;
        $entries = $data['entries'] ?? [];

        if (!$courseId || empty($entries)) {
            return $this->json(['error' => 'Missing required parameters'], 400);
        }

        $course = $this->em->getRepository(Course::class)->find($courseId);
        if (!$course) {
            return $this->json(['error' => 'Course not found'], 404);
        }

        $setting = api_get_course_setting('student_validate_own_attendance', $course);
        if ('1' !== (string) $setting) {
            return $this->json(['error' => 'This feature is not enabled for this course'], 403);
        }

        $presenceByCalendar = [];
        foreach ($entries as $entry) {
            $calendarId = isset($entry['calendarId']) ? (int) $entry['calendarId'] : null;
            $presence = isset($entry['presence']) ? (int) $entry['presence'] : null;

            if (!$calendarId || null === $presence) {
                continue;
            }

            // The attendance score adds up the presence values, so a student only marks present or absent.
            if (!\in_array($presence, [0, 1], true)) {
                return $this->json(['error' => 'Invalid presence value'], 400);
            }

            $calendar = $this->attendanceCalendarRepository->find($calendarId);
            if (!$calendar) {
                continue;
            }

            // The course setting checked above only applies to the dates of that course.
            $attendanceNode = $calendar->getAttendance()?->getResourceNode();
            if (null === $attendanceNode
                || null === $attendanceNode->getResourceLinkByContext($course)
                || !$this->isGranted('VIEW', $attendanceNode)
            ) {
                return $this->json(['error' => 'Attendance date not available in this course'], 403);
            }

            // Same rule as signSelf(): a blocked date is not up to the student to fill in.
            if ($calendar->getBlocked()) {
                throw $this->createAccessDeniedException('This attendance date is blocked');
            }

            // Once the teacher has recorded attendance for this date, self-validation must not
            // overwrite it -- a student could otherwise rewrite an absence the teacher logged.
            if ($calendar->getDoneAttendance()) {
                throw $this->createAccessDeniedException('This attendance date was already recorded by the teacher');
            }

            // A student cannot attest presence for a class that has not happened yet.
            if ($calendar->getDateTime() > new DateTime()) {
                throw $this->createAccessDeniedException('This attendance date is in the future');
            }

            $presenceByCalendar[] = [$calendar, $presence];
        }

        foreach ($presenceByCalendar as [$calendar, $presence]) {
            $sheet = $sheetRepository->findOneBy([
                'user' => $user,
                'attendanceCalendar' => $calendar,
            ]);

            if (!$sheet) {
                $sheet = new CAttendanceSheet();
                $sheet->setUser($user)->setAttendanceCalendar($calendar);
            }

            $sheet->setPresence($presence);
            $this->em->persist($sheet);
        }

        $this->em->flush();

        return $this->json(['message' => $this->translator->trans('Attendance saved successfully')]);
    }

    #[Route('/{id}/student-dates', name: 'attendance_student_dates', methods: ['GET'])]
    public function getStudentDates(int $id): JsonResponse
    {
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Unauthorized'], 401);
        }

        $attendance = $this->em->getRepository(CAttendance::class)->find($id);
        if (!$attendance) {
            return $this->json(['error' => 'Attendance not found'], 404);
        }
        // Self-view of the caller's own attendance; require course membership.
        $this->denyAccessUnlessGranted('VIEW', $attendance->getResourceNode());

        $dates = $attendance->getCalendars()->map(function (CAttendanceCalendar $calendar) use ($user) {
            $sheet = $calendar->getSheets()->filter(
                fn ($s) => $s->getUser()->getId() === $user->getId()
            )->first() ?: null;

            return [
                'id' => $calendar->getIid(),
                'dateTime' => $calendar->getDateTime()->format('Y-m-d\TH:i:s\Z'),
                'done' => $calendar->getDoneAttendance(),
                'presence' => $sheet ? $sheet->getPresence() : null,
                'sheetId' => $sheet?->getIid(),
                'signature' => $sheet?->getSignature(),
                'duration' => $calendar->getDuration(),
                'effectiveRoom' => CAttendance::formatRoomData($calendar->getEffectiveRoom()),
            ];
        })->toArray();

        $attendanceData = [];
        $commentData = [];
        $signatureData = [];

        foreach ($dates as $item) {
            $key = $user->getId().'-'.$item['id'];
            $attendanceData[$key] = $item['presence'];
            $signatureData[$key] = $item['signature'];

            if (!empty($item['sheetId'])) {
                $comment = $this->em->getRepository(CAttendanceResultComment::class)->findOneBy([
                    'attendanceSheetId' => $item['sheetId'],
                    'userId' => $user->getId(),
                ]);
                $commentData[$key] = $comment?->getComment();
            }
        }

        return $this->json([
            'attendanceDates' => array_map(
                static fn ($d) => [
                    'id' => $d['id'],
                    'dateTime' => $d['dateTime'],
                    'done' => $d['done'],
                    'duration' => $d['duration'],
                    'effectiveRoom' => $d['effectiveRoom'],
                ],
                $dates
            ),
            'attendanceData' => $attendanceData,
            'commentData' => $commentData,
            'signatureData' => $signatureData,
        ]);
    }

    #[Route('/{attendanceId}/date/{calendarId}/sheet', name: 'attendance_date_sheet', methods: ['GET'])]
    public function getDateSheet(
        int $attendanceId,
        int $calendarId,
        Request $request,
        UserRepository $userRepository,
        CAttendanceCalendarRepository $calendarRepo,
        CAttendanceSheetRepository $sheetRepo
    ): JsonResponse {
        $cid = (int) $request->query->get('cid', '0');
        $sid = $request->query->get('sid') ? (int) $request->query->get('sid') : null;
        $gid = $request->query->get('gid') ? (int) $request->query->get('gid') : null;

        $calendar = $calendarRepo->find($calendarId);
        if (!$calendar || $calendar->getAttendance()?->getIid() !== $attendanceId) {
            return $this->json(['error' => 'Calendar not found'], 404);
        }
        // Teacher-only: exposes every student's presence + signature for the date.
        $this->denyUnlessMayReadRoster($calendar->getAttendance());
        $this->denyUnlessAttendanceInContext($calendar->getAttendance(), $request, $cid, $sid, $gid);

        $users = $userRepository->findUsersByContext($cid, $sid, $gid);
        $presence = [];
        $comments = [];
        $signatures = [];

        foreach ($users as $u) {
            $sheet = $sheetRepo->findOneBy(['user' => $u, 'attendanceCalendar' => $calendar]);
            $k = $u->getId().'-'.$calendarId;
            if ($sheet) {
                $presence[$k] = $sheet->getPresence();
                $signatures[$k] = $sheet->getSignature();
            }
        }

        $formatted = array_map(static fn ($u) => [
            'id' => $u->getId(),
            'firstName' => $u->getFirstname(),
            'lastName' => $u->getLastname(),
            'photo' => $userRepository->getUserPicture($u->getId()),
        ], $users);

        return $this->json([
            'dateTime' => $calendar->getDateTime()->format('Y-m-d\TH:i:s\Z'),
            'isLocked' => true === (bool) $calendar->getDoneAttendance(),
            'users' => $formatted,
            'presence' => $presence,
            'comments' => $comments,
            'signatures' => $signatures,
            'effectiveRoom' => CAttendance::formatRoomData($calendar->getEffectiveRoom()),
        ]);
    }

    private function updateAttendanceResults(CAttendance $attendance): void
    {
        $sheets = $attendance->getCalendars()->map(fn ($calendar) => $calendar->getSheets())->toArray();
        $results = [];

        foreach ($sheets as $calendarSheets) {
            foreach ($calendarSheets as $sheet) {
                $userId = $sheet->getUser()->getId();
                $results[$userId] = ($results[$userId] ?? 0) + $sheet->getPresence();
            }
        }

        foreach ($results as $userId => $score) {
            $user = $this->em->getRepository(User::class)->find($userId);
            if (!$user) {
                continue;
            }

            $result = $this->em->getRepository(CAttendanceResult::class)->findOneBy([
                'user' => $user,
                'attendance' => $attendance,
            ]);

            if (!$result) {
                $result = new CAttendanceResult();
                $result->setUser($user);
                $result->setAttendance($attendance);
            }

            $result->setScore((int) $score);
            $this->em->persist($result);
        }
    }

    private function saveAttendanceLog(CAttendance $attendance, string $lasteditType, CAttendanceCalendar $calendar): void
    {
        $log = new CAttendanceSheetLog();
        $log->setAttendance($attendance)
            ->setLasteditDate(new DateTime())
            ->setLasteditType($lasteditType)
            ->setCalendarDateValue($calendar->getDateTime())
            ->setUser($this->getUser())
        ;

        $this->em->persist($log);
    }

    /**
     * A teacher of the attendance may read its roster. A session coach has no EDIT right on a base course attendance,
     * which is shared content, but still reads it for the learners of their own session: every caller then has to
     * restrict the data to the current context.
     */
    private function denyUnlessMayReadRoster(CAttendance $attendance): void
    {
        $node = $attendance->getResourceNode();
        if ($this->isGranted('EDIT', $node)) {
            return;
        }

        if (!$this->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER') || !$this->isGranted('VIEW', $node)) {
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * The roster is read from the course, session and group named in the request, so they must be
     * those of the attendance and those the EDIT right was granted in (cid/sid/gid): a right on the
     * attendance gives none on another course, session or group.
     */
    private function denyUnlessAttendanceInContext(CAttendance $attendance, Request $request, int $courseId, ?int $sessionId, ?int $groupId): void
    {
        if ($courseId !== ($this->courseFromRequest->getCourseId($request) ?? 0)
            || ($sessionId ?? 0) !== ($this->courseFromRequest->getSessionId($request) ?? 0)
            || ($groupId ?? 0) !== ($this->courseFromRequest->getGroupId($request) ?? 0)
        ) {
            throw $this->createAccessDeniedException('The requested roster is not the one of the current course context');
        }

        foreach ($attendance->getResourceNode()->getResourceLinks() as $link) {
            if ($link->getCourse()?->getId() !== $courseId) {
                continue;
            }

            // A base course attendance is also shown in the sessions of its course.
            $linkSessionId = $link->getSession()?->getId();
            if (null !== $linkSessionId && $linkSessionId !== $sessionId) {
                continue;
            }

            $linkGroupId = $link->getGroup()?->getIid();
            if (null === $linkGroupId || $linkGroupId === $groupId) {
                return;
            }
        }

        throw $this->createAccessDeniedException('Attendance is not available in the requested course and session');
    }

    private function showOfficialCodeInAttendance(): bool
    {
        return 'true' === $this->settingsManager->getSetting('attendance.attendance_add_official_code', true);
    }
}
