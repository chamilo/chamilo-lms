<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The entry pages of these 1.11 tools no longer exist, but contents migrated from 1.11 still link to
 * them. Send those links to the tool of the same course, which the course tool redirect resolves.
 */
class LegacyToolRedirectController extends AbstractController
{
    /**
     * Old page => name of the tool in the course.
     */
    public const array TOOLS = [
        '/main/document/document.php' => 'document',
        '/main/glossary/index.php' => 'glossary',
        '/main/survey/survey_list.php' => 'survey',
        '/main/user/user.php' => 'member',
        '/main/blog/blog_admin.php' => 'blog',
        '/main/course_info/maintenance.php' => 'course_maintenance',
    ];

    public function __construct(
        private readonly CourseRepository $courseRepository,
    ) {}

    #[Route(path: '/main/document/document.php', name: 'chamilo_core_legacy_tool_document', methods: ['GET'], priority: 10)]
    #[Route(path: '/main/glossary/index.php', name: 'chamilo_core_legacy_tool_glossary', methods: ['GET'], priority: 10)]
    #[Route(path: '/main/survey/survey_list.php', name: 'chamilo_core_legacy_tool_survey', methods: ['GET'], priority: 10)]
    #[Route(path: '/main/user/user.php', name: 'chamilo_core_legacy_tool_member', methods: ['GET'], priority: 10)]
    #[Route(path: '/main/blog/blog_admin.php', name: 'chamilo_core_legacy_tool_blog', methods: ['GET'], priority: 10)]
    #[Route(path: '/main/course_info/maintenance.php', name: 'chamilo_core_legacy_tool_maintenance', methods: ['GET'], priority: 10)]
    public function redirectToTool(Request $request): RedirectResponse
    {
        $toolName = self::TOOLS[$request->getPathInfo()] ?? null;
        $course = $this->findCourse($request);
        if (null === $toolName || null === $course) {
            throw $this->createNotFoundException();
        }

        // A link that was never converted still has the 1.11 names of the session and the group.
        $sessionId = (int) $request->query->get('sid', $request->query->get('id_session', 0));
        $groupId = (int) $request->query->get('gid', $request->query->get('gidReq', 0));

        return $this->redirectToRoute('chamilo_core_course_redirect_tool', [
            'cid' => $course->getId(),
            'toolName' => $toolName,
            'sid' => max(0, $sessionId),
            'gid' => max(0, $groupId),
        ]);
    }

    private function findCourse(Request $request): ?Course
    {
        $courseId = (int) $request->query->get('cid', 0);
        if ($courseId > 0) {
            return $this->courseRepository->find($courseId);
        }

        $code = trim((string) $request->query->get('cidReq', ''));

        return '' !== $code ? $this->courseRepository->findOneBy(['code' => $code]) : null;
    }
}
