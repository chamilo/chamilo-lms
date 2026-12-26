<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Mcp;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceRight;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Service\Mcp\McpTeacherCourseContext;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;

/**
 * Generic counterpart of the "eye" icon shown next to any course resource (document, link,
 * test, learning path, forum, announcement...). Works on the resource node, whatever the type,
 * and applies the same rule as ResourceRepository::setVisibilityPublished()/setVisibilityDraft().
 */
final readonly class SetResourceVisibilityTool
{
    public function __construct(
        private McpTeacherCourseContext $courseContext,
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private Security $security,
    ) {}

    /**
     * @return array{updated: bool, visible: bool, course_id: int, session_id: int|null, resource_node_id: int, title: string, links_changed: int}
     */
    #[McpTool(
        name: 'set_resource_visibility',
        description: 'Change the visibility of ANY resource of a course managed by the authenticated teacher (a document, folder, link, test, learning path, forum, announcement, assignment, etc.): visible = true makes it visible to the students (published), visible = false makes it invisible to the students (draft, only teachers still see it). Identify the resource with its resourceNodeId (the resource node ID returned by the tools that list or create resources) and its courseId. Changing a folder does not change the visibility of its content. Use sessionId only to change the visibility inside a specific course session (the resource must already be linked to that session). To show or hide a whole course-homepage tool instead, use set_course_tool_visibility.',
    )]
    public function setResourceVisibility(
        int $courseId,
        int $resourceNodeId,
        bool $visible,
        int $sessionId = 0,
    ): array {
        try {
            $context = $this->courseContext->resolve($courseId);
            $course = $context['course'];
            $session = $this->resolveSession($course, $sessionId);

            if ($resourceNodeId <= 0) {
                throw new InvalidArgumentException('The resource node ID must be a positive integer.');
            }

            $node = $this->entityManager->getRepository(ResourceNode::class)->find($resourceNodeId);
            if (!$node instanceof ResourceNode || [] === $this->findContextLinks($node, $course, $session)) {
                // Same message whether the node is missing or belongs to another course: no existence leak.
                throw new InvalidArgumentException('No resource with this resourceNodeId was found in this course (or session context).');
            }

            $this->assertMayChangeVisibility($node);

            $target = $visible ? ResourceLink::VISIBILITY_PUBLISHED : ResourceLink::VISIBILITY_DRAFT;
            $changed = $this->apply($node, $target, $course, $session);

            if ($changed > 0) {
                $this->entityManager->flush();
            }

            return [
                'updated' => $changed > 0,
                'visible' => $visible,
                'course_id' => $courseId,
                'session_id' => $session?->getId(),
                'resource_node_id' => $resourceNodeId,
                'title' => $node->getTitle(),
                'links_changed' => $changed,
            ];
        } catch (ToolCallException $exception) {
            throw $exception;
        } catch (AccessDeniedException|InvalidArgumentException|RuntimeException $exception) {
            throw new ToolCallException($exception->getMessage());
        } catch (Throwable $throwable) {
            throw new ToolCallException('The resource visibility could not be updated because of an unexpected server error. Check the Chamilo log for technical details.', 0, $throwable);
        }
    }

    /**
     * Tests keep the restriction of the exercise list.
     */
    private function assertMayChangeVisibility(ResourceNode $node): void
    {
        if ('true' !== $this->settingsManager->getSetting('exercise.limit_exercise_teacher_access', true)
            || $this->security->isGranted('ROLE_ADMIN')
        ) {
            return;
        }

        $quiz = $this->entityManager->getRepository(CQuiz::class)->findOneBy(['resourceNode' => (int) $node->getId()]);
        if ($quiz instanceof CQuiz) {
            throw new AccessDeniedException('You are not allowed to change this exercise visibility.');
        }
    }

    /**
     * Applies the visibility to the node only (never to its children), touching only the
     * links of this course/session context. Returns the number of links actually modified.
     */
    private function apply(ResourceNode $node, int $visibility, Course $course, ?Session $session): int
    {
        $changed = 0;

        foreach ($this->findContextLinks($node, $course, $session) as $link) {
            if ($visibility === $link->getVisibility()) {
                continue;
            }

            $link->setVisibility($visibility);
            if (ResourceLink::VISIBILITY_DRAFT === $visibility) {
                $link->addResourceRight(
                    (new ResourceRight())
                        ->setMask(ResourceNodeVoter::getEditorMask())
                        ->setRole(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER)
                        ->setResourceLink($link)
                );
            } else {
                $link->setResourceRights(new ArrayCollection());
            }
            $this->entityManager->persist($link);
            ++$changed;
        }

        return $changed;
    }

    /**
     * Course-wide links of the exact context (course + session, no group/user scoping).
     *
     * @return list<ResourceLink>
     */
    private function findContextLinks(ResourceNode $node, Course $course, ?Session $session): array
    {
        $links = [];
        foreach ($node->getResourceLinks() as $link) {
            if ($link->getCourse()?->getId() !== $course->getId()) {
                continue;
            }
            if ($link->getSession()?->getId() !== $session?->getId()) {
                continue;
            }
            if (null !== $link->getGroup() || null !== $link->getUserGroup() || null !== $link->getUser()) {
                continue;
            }
            $links[] = $link;
        }

        return $links;
    }

    private function resolveSession(Course $course, int $sessionId): ?Session
    {
        if ($sessionId < 0) {
            throw new InvalidArgumentException('The session ID cannot be negative.');
        }

        if (0 === $sessionId) {
            return null;
        }

        $session = $this->entityManager->getRepository(Session::class)->find($sessionId);
        if (!$session instanceof Session || !$session->getCourseSubscription($course) instanceof SessionRelCourse) {
            throw new InvalidArgumentException('Invalid course-session context: the session was not found or is not linked to this course.');
        }

        return $session;
    }
}
