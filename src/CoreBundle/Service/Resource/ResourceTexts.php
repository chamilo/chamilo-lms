<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Resource;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Texts of the course resources that keep versions. They are written by the teachers:
 * the work, posts and answers of the learners are left out.
 *
 * To cover another resource, add its class here.
 */
final readonly class ResourceTexts
{
    /**
     * Class => [tool, resource type, fields].
     */
    private const array RESOURCES = [
        CAnnouncement::class => ['announcement', 'announcements', ['title', 'content']],
        CAssignment::class => ['assignment', 'assignments', ['title', 'description']],
        CCalendarEvent::class => ['agenda', 'events', ['title', 'content']],
        CCourseDescription::class => ['course_description', 'course_descriptions', ['title', 'content']],
        CForum::class => ['forum', 'forums', ['title', 'forumComment']],
        CForumCategory::class => ['forum', 'forum_categories', ['title', 'catComment']],
        CGlossary::class => ['glossary', 'glossaries', ['title', 'description']],
        CLink::class => ['link', 'links', ['title', 'url', 'description']],
        CLinkCategory::class => ['link', 'link_categories', ['title', 'description']],
        CLp::class => ['learnpath', 'lps', ['title', 'description']],
        CQuiz::class => ['quiz', 'exercises', ['title', 'description']],
    ];

    public function __construct(
        private EntityManagerInterface $em,
    ) {}

    /**
     * @return list<class-string<AbstractResource>>
     */
    public function classes(): array
    {
        return array_keys(self::RESOURCES);
    }

    /**
     * The tool registered with the type is not used: links may have the one of the course tools.
     *
     * @return array<string, string> resource type => tool
     */
    public function tools(): array
    {
        return array_column(self::RESOURCES, 0, 1);
    }

    /**
     * @return array<string, string|null> empty when the resource does not keep versions
     */
    public function get(object $resource): array
    {
        if (!$resource instanceof AbstractResource
            || ($resource instanceof CAssignment && null !== $resource->getPublicationParent())) {
            // An assignment inside another one is the work of a learner.
            return [];
        }
        $metadata = $this->em->getClassMetadata($resource::class);
        // Oracle (beta) stores '' as NULL: the object still in memory must read like the stored row, or the history
        // would see a change that never happened.
        $emptyIsNull = $this->em->getConnection()->getDatabasePlatform() instanceof OraclePlatform;
        $texts = [];
        foreach (self::RESOURCES[$metadata->getName()][2] ?? [] as $field) {
            $value = $metadata->getFieldValue($resource, $field);
            $texts[$field] = null === $value || ($emptyIsNull && '' === $value) ? null : (string) $value;
        }

        return $texts;
    }

    /**
     * @param array<string, string|null> $texts
     */
    public function set(AbstractResource $resource, array $texts): void
    {
        $metadata = $this->em->getClassMetadata($resource::class);
        foreach (array_intersect_key($texts, $this->get($resource)) as $field => $value) {
            $metadata->setFieldValue($resource, $field, $value ?? ($metadata->isNullable($field) ? null : ''));
        }
    }

    public function find(ResourceNode $node): ?AbstractResource
    {
        $type = $node->getResourceType()->getTitle();
        foreach (self::RESOURCES as $class => [, $title]) {
            if ($title === $type) {
                return $this->em->getRepository($class)->findOneBy(['resourceNode' => $node]);
            }
        }

        return null;
    }
}
