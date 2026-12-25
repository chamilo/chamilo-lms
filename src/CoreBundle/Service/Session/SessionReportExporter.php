<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\CourseUserListHelper;
use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Repository\SessionRepository;
use ChamiloSession;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;
use TrackingCourseLog;
use ZipArchive;

/**
 * Exports what the students did in the courses of the sessions.
 */
final readonly class SessionReportExporter
{
    /**
     * Column of the report of the course and its title.
     */
    private const array COLUMNS = [
        'session_name' => ['Session name'],
        'session_startdate' => ['Session access dates'],
        'session_enddate' => ['Session display dates'],
        'course_name' => ['Course name'],
        'official_code' => ['Official code'],
        'firstname' => ['First name'],
        'lastname' => ['Last name'],
        'username' => ['Login'],
        'time' => ['Time'],
        'average_progress' => ['Progress'],
        'exercise_progress' => ['Exercise progress'],
        'exercise_average_best_attempt' => ['Exercise average'],
        'student_score' => ['Score'],
        'student_score_best' => ['Score', 'Best attempt'],
        'count_assignments' => ['Assignments'],
        'count_messages' => ['Messages'],
        'classes' => ['Classes'],
        'registered_at' => ['Registration date'],
        'first_connection' => ['First access to course'],
        'last_connection' => ['Latest access in course'],
    ];

    public function __construct(
        private SessionRepository $sessionRepository,
        private CourseUserListHelper $courseUserList,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param array<int> $sessionIds
     *
     * @return string|null a CSV with all the courses, null when none of them has students
     */
    public function getCsv(array $sessionIds): ?string
    {
        $rows = [];
        foreach ($this->getCourses($sessionIds) as [$session, $course]) {
            array_push($rows, ...$this->getRows($session, $course));
        }

        return [] === $rows ? null : $this->toCsv($rows);
    }

    /**
     * @param array<int> $sessionIds
     *
     * @return string path of a temporary ZIP with one CSV for each course of each session. The caller deletes it.
     *
     * @throws RuntimeException when there is no course or the file cannot be written
     */
    public function createZip(array $sessionIds): string
    {
        $files = [];
        foreach ($this->getCourses($sessionIds) as [$session, $course]) {
            $name = (string) preg_replace('/[\/\\\:*?"<>|]/', '_', $session->getTitle().'_'.$course->getTitle());
            // Two courses can have the same title.
            if (isset($files[$name.'.csv'])) {
                $name .= '_'.$course->getCode();
            }
            $files[$name.'.csv'] = $this->toCsv($this->getRows($session, $course));
        }
        if ([] === $files) {
            throw new RuntimeException('ZIP file was not created. The selected sessions may have no courses.');
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'sessions');
        $zip = new ZipArchive();
        if (true !== $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            throw new RuntimeException('Unable to open ZIP for writing: '.$path);
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if (!$zip->close()) {
            throw new RuntimeException('Could not close the ZIP archive.');
        }

        return $path;
    }

    /**
     * @param array<int> $sessionIds
     *
     * @return iterable<array{Session, Course}>
     */
    private function getCourses(array $sessionIds): iterable
    {
        foreach ($sessionIds as $sessionId) {
            $session = $this->sessionRepository->find($sessionId);
            $courses = [];
            foreach ($session?->getCourses() ?? [] as $relation) {
                $courses[] = $relation->getCourse();
            }
            usort($courses, static fn (Course $a, Course $b): int => strnatcasecmp($a->getTitle(), $b->getTitle()));
            foreach ($courses as $course) {
                yield [$session, $course];
            }
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function getRows(Session $session, Course $course): array
    {
        $studentIds = array_keys($this->courseUserList->getRows($course, $session, Session::STUDENT));
        if ([] === $studentIds) {
            return [];
        }

        // It leaves the rows of the CSV in the session of the user.
        TrackingCourseLog::getUserData(
            0,
            \count($studentIds),
            0,
            'ASC',
            [],
            true,
            true,
            $course->getCode(),
            $session->getId(),
            true,
            $studentIds
        );

        $rows = [];
        foreach (ChamiloSession::read('csv_content') ?: [] as $row) {
            $rows[] = array_map(static fn (string $column): mixed => $row[$column] ?? '', array_keys(self::COLUMNS));
        }

        return $rows;
    }

    /**
     * @param list<list<mixed>> $rows
     */
    private function toCsv(array $rows): string
    {
        $titles = array_map(
            fn (array $texts): string => implode(' - ', array_map($this->translator->trans(...), $texts)),
            array_values(self::COLUMNS)
        );

        $handle = fopen('php://temp', 'r+');
        foreach ([$titles, ...$rows] as $row) {
            fputcsv($handle, CsvFormulaEscaper::escapeRow($row), ',');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
