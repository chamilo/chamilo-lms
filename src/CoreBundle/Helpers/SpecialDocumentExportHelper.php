<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;
use ZipStream\Option\Archive;
use ZipStream\ZipStream;

/**
 * Builds the zip of the "special exports" admin tool: the document files of courses, as
 * "<course directory>/<path>" for the base content and "<course directory>/<session title>/<path>"
 * for what was added in each session.
 */
final class SpecialDocumentExportHelper
{
    public function __construct(
        private readonly CDocumentRepository $documentRepository,
        private readonly ResourceNodeRepository $resourceNodeRepository,
        private readonly ResourceFileHelper $resourceFileHelper,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    /**
     * One zip entry name segment that cannot escape the archive: no control characters, no path
     * separators, never "." or "..", never empty.
     */
    public static function sanitizeSegment(string $segment): string
    {
        $segment = preg_replace('/[\x00-\x1F\x7F]/u', '', $segment) ?? '';
        $segment = trim(str_replace(['/', '\\'], '_', $segment));

        return '' === $segment || '.' === $segment || '..' === $segment ? '_' : $segment;
    }

    /**
     * Sanitises every segment of a "a/b/c" path; empty segments are dropped (no leading slash).
     */
    public static function sanitizePath(string $path): string
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ('' === trim($segment)) {
                continue;
            }
            $segments[] = self::sanitizeSegment($segment);
        }

        return implode('/', $segments);
    }

    /**
     * Makes $path unique among $used (which it updates): a second "a/b.txt" becomes "a/b (2).txt".
     *
     * @param array<string, true> $used
     */
    public static function uniquePath(string $path, array &$used): string
    {
        $candidate = $path;
        $directory = '';
        $name = $path;
        $slash = strrpos($path, '/');
        if (false !== $slash) {
            $directory = substr($path, 0, $slash + 1);
            $name = substr($path, $slash + 1);
        }
        $dot = strrpos($name, '.');
        $base = false === $dot || 0 === $dot ? $name : substr($name, 0, $dot);
        $extension = false === $dot || 0 === $dot ? '' : substr($name, $dot);

        $counter = 1;
        while (isset($used[$candidate])) {
            ++$counter;
            $candidate = $directory.$base.' ('.$counter.')'.$extension;
        }
        $used[$candidate] = true;

        return $candidate;
    }

    /**
     * @param array<int, array{id: int, title: string, code: string, directory: string, sessions: array<int, string>}> $courses   as returned by CourseRepository::getCoursesWithSessionsForExport()
     * @param array<int, list<int>>|null                                                                               $selection courseId => session ids to include; null exports every course and every session of $courses
     *
     * @return list<array{zipPath: string, nodeId: int}>
     */
    public function collectEntries(array $courses, ?array $selection = null): array
    {
        $entries = [];
        $used = [];

        foreach ($courses as $courseId => $courseInfo) {
            if (null !== $selection && !isset($selection[$courseId])) {
                continue;
            }

            $course = $this->entityManager->find(Course::class, $courseId);
            if (!$course instanceof Course) {
                continue;
            }

            $directory = self::sanitizeSegment('' !== $courseInfo['directory'] ? $courseInfo['directory'] : $courseInfo['code']);

            foreach ($this->documentRepository->findCourseFilesForExport($course) as $file) {
                $entries[] = [
                    'zipPath' => self::uniquePath($directory.'/'.self::sanitizePath($file['path']), $used),
                    'nodeId' => $file['nodeId'],
                ];
            }

            foreach ($courseInfo['sessions'] as $sessionId => $sessionTitle) {
                if (null !== $selection && !\in_array($sessionId, $selection[$courseId], true)) {
                    continue;
                }

                $session = $this->entityManager->find(Session::class, $sessionId);
                if (!$session instanceof Session) {
                    continue;
                }

                $sessionDirectory = $directory.'/'.self::sanitizeSegment($sessionTitle);
                foreach ($this->documentRepository->findCourseFilesForExport($course, $session) as $file) {
                    $entries[] = [
                        'zipPath' => self::uniquePath($sessionDirectory.'/'.self::sanitizePath($file['path']), $used),
                        'nodeId' => $file['nodeId'],
                    ];
                }
            }
        }

        return $entries;
    }

    /**
     * Writes the zip of the entries to $stream (a writable resource); returns how many files were
     * added. A file whose stored content cannot be read is skipped, not fatal.
     *
     * @param resource                                  $stream
     * @param list<array{zipPath: string, nodeId: int}> $entries
     */
    public function writeZip($stream, array $entries): int
    {
        $options = new Archive();
        $options->setSendHttpHeaders(false);
        $options->setOutputStream($stream);
        $zip = new ZipStream(null, $options);

        $added = 0;
        foreach ($entries as $entry) {
            $node = $this->entityManager->find(ResourceNode::class, $entry['nodeId']);
            if (!$node instanceof ResourceNode) {
                continue;
            }

            $resourceFile = $this->resourceFileHelper->resolveResourceFileByAccessUrl($node);
            if (null === $resourceFile) {
                continue;
            }

            try {
                $source = $this->resourceNodeRepository->getResourceNodeFileStream($node, $resourceFile);
            } catch (Throwable) {
                continue;
            }
            if (!\is_resource($source)) {
                continue;
            }

            try {
                $zip->addFileFromStream($entry['zipPath'], $source);
                ++$added;
            } finally {
                fclose($source);
            }
        }

        $zip->finish();

        return $added;
    }
}
