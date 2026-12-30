<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Reporting\ActivitiesAuditQuery;
use Chamilo\CoreBundle\Service\Reporting\ReportIpVisibility;
use ReportRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const PHP_SESSION_ACTIVE;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/activities-audit-data', name: 'admin_activities_audit_')]
final class ActivitiesAuditController extends AbstractController
{
    public function __construct(
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly AccessUrlScopeHelper $scope,
        private readonly ActivitiesAuditQuery $audit,
        private readonly ReportIpVisibility $ipVisibility,
        private readonly UserHelper $userHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        [$portalId, $restricted, $overviewPortalId] = $this->authorizeReport($request);
        $keyword = trim($request->query->getString('keyword'));
        $event = trim($request->query->getString('event'));
        if (mb_strlen($keyword) > 255 || mb_strlen($event) > 255) {
            throw new BadRequestHttpException('Invalid audit filter.');
        }
        $page = min(1000000, max(1, $request->query->getInt('page', 1)));
        $size = min(100, max(1, $request->query->getInt('size', 50)));
        $hideIp = $this->ipVisibility->isHidden();
        $timezone = DateTimeHelper::resolveTimezone();
        $sort = $request->query->getString('sort', 'date');
        $direction = $request->query->getString('direction', 'desc');
        $group = $request->query->getString('group', 'all');
        // Read-only report: release the session before the potentially expensive count and page queries.
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $data = $this->audit->page($portalId, $restricted, $hideIp, $timezone, $keyword, $event, $page, $size, $sort, $direction, $group, $overviewPortalId);

        return $this->json($data, 200, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/event-types', name: 'event_types', methods: ['GET'], priority: 10)]
    public function eventTypes(Request $request): JsonResponse
    {
        [$portalId, $restricted] = $this->authorizeReport($request);
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        return $this->json(
            ['items' => $this->audit->eventTypes($portalId, $restricted)],
            200,
            ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * @return array{0: ?int, 1: bool, 2: ?int}
     */
    private function authorizeReport(Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        $report = ReportRegistry::findReport('security_activities_audit');
        $multiple = $this->urls->count([]) > 1;
        if (!$actor instanceof User || !$actor->isActive() || $actor->getLocked() || $actor->getExpired()
            || !$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive() || $url->isLoginOnly()
            || ($multiple && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || null === $report || !ReportRegistry::currentUserCanAccessReport($report)) {
            throw $this->createAccessDeniedException();
        }
        $portalId = (int) $url->getId();
        $isPortalMember = $this->urls->isUrlActiveForUser($url, $actor);
        if (!$isPortalMember
            && !($actor->isSuperAdmin() && $this->scope->isUrlManaged($actor, $portalId))) {
            throw $this->createAccessDeniedException();
        }
        $restricted = $multiple && !($actor->isSuperAdmin() && $this->scope->isUnrestricted($actor));

        // SessionOverviewController also requires active membership and a matching legacy portal ID.
        $overviewPortalId = $isPortalMember && $this->accessUrls->getCurrentId() === $portalId ? $portalId : null;

        return [$multiple ? $portalId : null, $restricted, $overviewPortalId];
    }
}
