<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\SessionManagerApiScope;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_SESSION_MANAGER')]
final class CareerDashboardController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urlRepository,
        private readonly SessionManagerApiScope $sessionScope,
        private readonly StudentViewHelper $studentView,
        private readonly SettingsManager $settings,
    ) {}

    #[Route('/admin/career-dashboard-data', name: 'admin_career_dashboard_data', methods: ['GET'], priority: 10)]
    public function __invoke(Request $request): JsonResponse
    {
        $actor = $this->getUser();
        $portal = $this->accessUrls->getCurrent();
        $isAdmin = $this->isGranted('ROLE_ADMIN');
        if (!$actor instanceof User || !$actor->isActive() || !$portal instanceof AccessUrl
            || !$this->urlRepository->isUrlActiveForUser($portal, $actor)
            || ($this->accessUrls->isMultiple() && $portal->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || $this->studentView->isActive()
            || (!$isAdmin && 'true' !== $this->settings->getSetting('session.allow_session_admin_read_careers', true))
        ) {
            throw $this->createAccessDeniedException();
        }

        // Career and promotion metadata are global; session and course data are portal-scoped.
        $careers = [];
        foreach ($this->em->getRepository(Career::class)->findBy(['status' => Career::CAREER_STATUS_ACTIVE], ['title' => 'ASC', 'id' => 'ASC']) as $career) {
            $id = (int) $career->getId();
            $careers[$id] = [
                'id' => $id,
                'title' => $career->getTitle(),
                'description' => $career->getDescription() ?? '',
                'promotions' => [],
            ];
        }
        $promotionRows = $this->em->createQueryBuilder()
            ->select('p.id, p.title, IDENTITY(p.career) AS careerId')
            ->from(Promotion::class, 'p')
            ->innerJoin('p.career', 'c')
            ->where('p.status = :active')->andWhere('c.status = :careerActive')
            ->setParameter('active', Promotion::PROMOTION_STATUS_ACTIVE)
            ->setParameter('careerActive', Career::CAREER_STATUS_ACTIVE)
            ->orderBy('p.title', 'ASC')->addOrderBy('p.id', 'ASC')
            ->getQuery()->getArrayResult()
        ;
        $promotions = [];
        foreach ($promotionRows as $row) {
            $id = (int) $row['id'];
            $promotions[$id] = ['id' => $id, 'title' => $row['title'], 'careerId' => (int) $row['careerId'], 'sessions' => []];
        }

        $allowed = $isAdmin ? null : $this->sessionScope->getSessionIds($actor);
        $sessions = [];
        if ([] !== $allowed && [] !== $promotions) {
            $qb = $this->em->createQueryBuilder()
                ->select('DISTINCT s.id, s.title, IDENTITY(s.promotion) AS promotionId')
                ->from(Session::class, 's')
                ->innerJoin('s.urls', 'su')
                ->where('su.url = :portal')->andWhere('s.promotion IN (:promotions)')
                ->setParameter('portal', (int) $portal->getId())
                ->setParameter('promotions', array_keys($promotions))
                ->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')
            ;
            if (null !== $allowed) {
                $qb->andWhere('s.id IN (:allowed)')->setParameter('allowed', $allowed);
            }
            foreach ($qb->getQuery()->getArrayResult() as $row) {
                $id = (int) $row['id'];
                $sessions[$id] = ['id' => $id, 'title' => $row['title'], 'promotionId' => (int) $row['promotionId'], 'courses' => []];
            }
        }

        if ([] !== $sessions) {
            $courseRows = $this->em->createQueryBuilder()
                ->select('DISTINCT s.id AS sessionId, c.id, c.title')
                ->from(Session::class, 's')
                ->innerJoin('s.courses', 'sc')->innerJoin('sc.course', 'c')->innerJoin('c.urls', 'cu')
                ->where('s.id IN (:sessions)')->andWhere('cu.url = :portal')->andWhere('c.deletedAt IS NULL')
                ->setParameter('sessions', array_keys($sessions))->setParameter('portal', (int) $portal->getId())
                ->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')
                ->getQuery()->getArrayResult()
            ;
            foreach ($courseRows as $row) {
                $sessions[(int) $row['sessionId']]['courses'][] = ['id' => (int) $row['id'], 'title' => $row['title'] ?? ''];
            }
        }
        foreach ($sessions as $session) {
            $promotions[$session['promotionId']]['sessions'][] = $session;
        }
        foreach ($promotions as $promotion) {
            if ($isAdmin || [] !== $promotion['sessions']) {
                $careers[$promotion['careerId']]['promotions'][] = $promotion;
            }
        }
        if (!$isAdmin) {
            // Do not expose unrelated careers to a scoped session manager.
            $careers = array_filter($careers, static fn (array $career): bool => [] !== $career['promotions']);
        }

        return $this->json(['items' => array_values($careers), 'canManage' => $isAdmin], 200, ['Cache-Control' => 'private, no-store']);
    }
}
