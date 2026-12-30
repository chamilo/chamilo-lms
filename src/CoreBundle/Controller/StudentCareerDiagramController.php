<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserCareer;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\CareerDiagramData;
use Chamilo\CoreBundle\Service\GlobalReporting\StudentCareerDiagramResults;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const FILTER_VALIDATE_INT;

/** Read-only projection of the legacy imported career and learner-specific results. */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class StudentCareerDiagramController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settings,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly AccessUrlScopeHelper $scope,
        private readonly StudentViewHelper $studentView,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('/global-reporting/career-diagram-data', name: 'global_reporting_career_diagram_data', methods: ['GET'], priority: 10)]
    public function diagram(Request $request): JsonResponse
    {
        $actor = $this->getUser();
        $portal = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$portal
            || !$this->urls->isUrlActiveForUser($portal, $actor)
            || ($this->accessUrls->isMultiple() && $portal->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || 'true' !== $this->settings->getSetting('session.allow_career_diagram', true)
        ) {
            throw $this->createAccessDeniedException();
        }

        $query = $request->query->all();
        $identifier = $query['career_id'] ?? '';
        $userId = filter_var($query['user_id'] ?? $actor->getId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!\is_string($identifier) || '' === trim($identifier) || false === $userId) {
            throw $this->createAccessDeniedException();
        }
        $actorId = (int) $actor->getId();
        $studentView = $this->studentView->isActive();
        $isAdmin = !$studentView && ($actor->isAdmin() || $actor->isSuperAdmin());
        $isHrm = !$studentView && $actor->isHRM();
        if ($userId !== $actorId && !$isAdmin && !$isHrm) {
            throw $this->createAccessDeniedException();
        }

        $target = $userId === $actorId ? $actor : $this->em->find(User::class, $userId);
        if (!$target instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $targetInScope = $this->urls->isUrlActiveForUser($portal, $target);
        if (!$targetInScope && $isAdmin) {
            foreach ($this->scope->getReportUrlIds($actor, (int) $portal->getId()) as $urlId) {
                $targetPortal = $this->urls->find($urlId);
                if ($targetPortal && $this->urls->isUrlActiveForUser($targetPortal, $target)) {
                    $targetInScope = true;

                    break;
                }
            }
        }
        if (!$targetInScope) {
            throw $this->createAccessDeniedException();
        }
        if ($userId !== $actorId && !$isAdmin) {
            $followed = $this->em->getRepository(UserRelUser::class)->count([
                'user' => $userId,
                'friend' => $actorId,
                'relationType' => UserRelUser::USER_RELATION_TYPE_RRHH,
            ]) > 0;
            $allStudents = \in_array(strtolower(trim((string) $this->settings->getSetting('workflows.hrm_allow_access_to_all_students', true))), ['true', '1'], true);
            if (!$followed && !($allStudents && CourseRelUser::STUDENT === $target->getStatus())) {
                throw $this->createAccessDeniedException();
            }
        }

        $careerId = $this->resolveCareerId(trim($identifier));
        $career = $careerId > 0 ? $this->em->find(Career::class, $careerId) : null;
        if (!$career instanceof Career) {
            throw $this->createAccessDeniedException();
        }
        $membership = $this->em->createQueryBuilder()->select('uc.id, uc.extraData')
            ->from(UserCareer::class, 'uc')->where('uc.user = :userId')->andWhere('uc.career = :careerId')
            ->setParameter('userId', $userId)->setParameter('careerId', $careerId)
            ->orderBy('uc.id', 'ASC')->setMaxResults(1)->getQuery()->getOneOrNullResult()
        ;
        if (null === $membership && !$isAdmin) {
            throw $this->createAccessDeniedException();
        }

        $rows = $this->em->createQueryBuilder()->select('f.variable, v.fieldValue')->from(ExtraFieldValues::class, 'v')
            ->join('v.field', 'f')->where('f.itemType = :type')->andWhere('v.itemId = :id')
            ->andWhere('f.variable IN (:variables)')->setParameter('type', ExtraField::CAREER_FIELD_TYPE)
            ->setParameter('id', $careerId)->setParameter('variables', ['career_diagram', 'career_urls'])
            ->orderBy('v.id', 'ASC')->getQuery()->getArrayResult()
        ;
        $values = [];
        foreach ($rows as $row) {
            // As in the legacy reader, use the oldest value for each field.
            if (!\array_key_exists($row['variable'], $values)) {
                $values[$row['variable']] = $row['fieldValue'];
            }
        }
        $diagram = CareerDiagramData::read($values['career_diagram'] ?? null, $values['career_urls'] ?? null);
        $diagram = StudentCareerDiagramResults::attach($diagram, $membership['extraData'] ?? null);

        return $this->json([
            'title' => $career->getTitle(),
            'footer' => [] === $diagram['nodes'] ? [] : $this->footer(),
            'compactLabel' => $this->translator->trans('Open compact view'),
        ] + $diagram, 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function resolveCareerId(string $identifier): int
    {
        if ('true' !== $this->settings->getSetting('platform.use_career_external_id_as_identifier_in_diagrams', true)) {
            return (int) filter_var($identifier, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        }
        $row = $this->em->createQueryBuilder()->select('v.itemId')->from(ExtraFieldValues::class, 'v')
            ->join('v.field', 'f')->where('f.itemType = :type')->andWhere('f.variable = :variable')
            ->andWhere('v.fieldValue = :identifier')->setParameter('type', ExtraField::CAREER_FIELD_TYPE)
            ->setParameter('variable', 'external_career_id')->setParameter('identifier', $identifier)
            ->orderBy('v.itemId', 'ASC')->setMaxResults(1)->getQuery()->getOneOrNullResult()
        ;

        return (int) ($row['itemId'] ?? 0);
    }

    private function footer(): array
    {
        $items = [];
        // These translations can contain a custom sub-language's formatted legend/disclaimer.
        foreach ([
            ['career_diagram_legend', 'Career diagram legend', 'CareerDiagramLegend', 'Legend', 'info'],
            ['career_diagram_disclaimer', 'Career diagram disclaimer', 'CareerDiagramDisclaimer', 'Disclaimer', 'warn'],
        ] as [$setting, $key, $legacyKey, $title, $severity]) {
            if (!\in_array(strtolower(trim((string) $this->settings->getSetting('session.'.$setting, true))), ['1', 'true', 'yes', 'on'], true)) {
                continue;
            }
            $content = trim($this->translator->trans($key));
            if ('' === $content || $key === $content) {
                $content = trim($this->translator->trans($legacyKey));
                if ($legacyKey === $content) {
                    $content = '';
                }
            }
            if ('' !== $content) {
                $items[] = ['title' => $this->translator->trans($title), 'html' => Security::remove_XSS($content), 'severity' => $severity];
            }
        }

        return $items;
    }
}
