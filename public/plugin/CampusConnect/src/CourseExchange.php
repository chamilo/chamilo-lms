<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use InvalidArgumentException;
use RuntimeException;

use const ENT_HTML5;
use const ENT_QUOTES;

/** Local publication policy; ECS remains the source of truth for sent resources. */
final class CourseExchange
{
    private const MAX_SENT_SCAN = 20;

    public function __construct(
        private readonly EcsClient $client
    ) {}

    public static function courseKey(string $portalUrl, int $courseId): string
    {
        if ($courseId <= 0) {
            throw new InvalidArgumentException('Invalid local course ID.');
        }

        return 'chamilo-'.hash('sha256', rtrim($portalUrl, '/')).'-'.$courseId;
    }

    /**
     * Convert untrusted rich metadata to plain text for escaped presentation only.
     */
    public static function descriptionText(string $description): string
    {
        // Some providers encode markup before exporting it. Decode before removing tags.
        for ($i = 0; $i < 2; ++$i) {
            $decoded = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $description) {
                break;
            }
            $description = $decoded;
        }
        $description = preg_replace('~</?(?:br|p|div|li|tr|h[1-6])\b[^>]*>~i', ' ', $description) ?? $description;

        // Callers must still escape the resulting plain text for the output context.
        return trim(strip_tags($description));
    }

    public function publish(array $course, int $mid): string
    {
        // Never automatically retry an uncertain POST. Check the sent list first.
        $started = microtime(true);
        $ids = $this->client->sentCourseLinks();
        if (\count($ids) > self::MAX_SENT_SCAN) {
            throw new RuntimeException('Too many sent courses for the pilot publication check.');
        }
        foreach ($ids as $id) {
            if (microtime(true) - $started > 15) {
                throw new RuntimeException('ECS publication check timed out.');
            }
            $sent = $this->client->courseLink($id);
            if ($sent['courseID'] === $course['courseID']) {
                throw new RuntimeException('This course is already published. Use its ECS resource ID to update or withdraw it.');
            }
        }

        return $this->client->publishCourse($course, $mid);
    }
}
