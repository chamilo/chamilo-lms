<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AnnouncementRelGroup;
use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\SysAnnouncement;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SysAnnouncementRepository;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use SystemAnnouncementManager;
use Throwable;

use const COURSEMANAGER;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
#[Route('/admin/system-announcement-data')]
final class SystemAnnouncementAdministrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SysAnnouncementRepository $announcements,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly LanguageRepository $languageRepository,
        private readonly UserRoleOptions $userRoleOptions,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'admin_system_announcement_list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $roles = $this->roles();
        $languages = $this->languageRepository->getAllAvailableToArray(true, true);
        $items = [];
        foreach ($this->announcements->findBy(['url' => $portal], ['dateStart' => 'DESC', 'id' => 'DESC']) as $announcement) {
            $items[] = [
                'id' => $announcement->getId(),
                'title' => $announcement->getTitle(),
                'start' => DateTimeHelper::localTimeYmdHis($announcement->getDateStart()),
                'end' => DateTimeHelper::localTimeYmdHis($announcement->getDateEnd()),
                'active' => $announcement->isVisible(),
                'language' => $announcement->getLang() ? ($languages[$announcement->getLang()] ?? $announcement->getLang()) : $this->translator->trans('All'),
                'roles' => implode(', ', array_map(static fn (string $role): string => $roles[$role] ?? $role, $announcement->getRoles())),
            ];
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/{id}', name: 'admin_system_announcement_detail', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function detail(int $id, Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $announcement = $id ? $this->find($id, $portal) : null;
        $roles = $this->roles();
        $languages = ['' => $this->translator->trans('All')] + $this->languageRepository->getAllAvailableToArray(true, true);
        $language = $announcement?->getLang() ?? '';
        if (!isset($languages[$language])) {
            $languages[$language] = $language;
        }
        $groupIds = $announcement ? $this->announcements->groupIds($announcement) : [];
        $groups = $this->groups($portal);
        // Keep stale restrictions visible and removable instead of silently widening the audience.
        foreach ($groupIds as $groupId) {
            $groups[$groupId] ??= '#'.$groupId;
        }
        $allowCareers = $this->allowCareers();
        $careers = [];
        $promotions = [];
        if ($allowCareers) {
            foreach ($this->em->getRepository(Career::class)->findBy([], ['title' => 'ASC']) as $career) {
                $careers[] = ['value' => $career->getId(), 'label' => $career->getTitle()];
            }
            $promotions = $this->em->createQueryBuilder()
                ->select('p.id AS value, p.title AS label, c.id AS careerId')->from(Promotion::class, 'p')
                ->innerJoin('p.career', 'c')->orderBy('p.title', 'ASC')->getQuery()->getArrayResult()
            ;
            foreach ($promotions as &$option) {
                $option['value'] = (int) $option['value'];
                $option['careerId'] = (int) $option['careerId'];
            }
            unset($option);
        }
        $selectedRoles = array_values(array_unique(array_map(UserRoleOptions::normalizeRole(...), $announcement?->getRoles() ?? [])));
        foreach ($selectedRoles as $role) {
            $roles[$role] ??= $role;
        }

        return $this->reply([
            'title' => $announcement?->getTitle() ?? '',
            'content' => $announcement?->getContent() ?? '',
            'start' => DateTimeHelper::localTimeYmdHis($announcement?->getDateStart() ?? time()),
            'end' => DateTimeHelper::localTimeYmdHis($announcement?->getDateEnd() ?? time() + 7 * 86400),
            'language' => $language,
            'roles' => $selectedRoles,
            'groupIds' => $groupIds,
            'careerId' => $announcement?->getCareer()?->getId() ?? 0,
            'promotionId' => $announcement?->getPromotion()?->getId() ?? 0,
            'allowCareers' => $allowCareers,
            'roleOptions' => $this->options($roles),
            'languageOptions' => $this->options($languages),
            'groupOptions' => $this->options($groups),
            'careerOptions' => $careers,
            'promotionOptions' => $promotions,
        ]);
    }

    #[Route('/{id}', name: 'admin_system_announcement_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $announcement = $id ? $this->find($id, $portal) : (new SysAnnouncement())->setUrl($portal);

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }
        $title = $data['title'] ?? null;
        $content = $data['content'] ?? null;
        $language = $data['language'] ?? null;
        $roles = $data['roles'] ?? null;
        $groupIds = $data['groupIds'] ?? null;
        $careerId = $data['careerId'] ?? 0;
        $promotionId = $data['promotionId'] ?? 0;
        $sendMail = $data['sendMail'] ?? false;
        $sendTest = $data['sendTest'] ?? false;
        $start = $this->date($data['start'] ?? null);
        $end = $this->date($data['end'] ?? null);
        if (!\is_string($title) || '' === trim($title) || !\is_string($content) || '' === trim($content)
            || mb_strlen($title) > 10000 || \strlen($content) > 65535 || !\is_string($language)
            || !\is_array($roles) || !array_is_list($roles) || [] === $roles
            || !\is_array($groupIds) || !array_is_list($groupIds) || !\is_int($careerId) || $careerId < 0
            || !\is_int($promotionId) || $promotionId < 0 || !\is_bool($sendMail) || !\is_bool($sendTest)) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        if (!$start || !$end || $end <= $start) {
            return $this->reply(['error' => 'Invalid date range'], 422);
        }
        $languages = $this->languageRepository->getAllAvailableToArray(true, true);
        if ('' !== $language && !isset($languages[$language]) && (!$id || $language !== $announcement->getLang())) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $allowedRoles = $this->roles();
        $existingRoles = $id ? array_map(UserRoleOptions::normalizeRole(...), $announcement->getRoles()) : [];
        foreach ($roles as $role) {
            if (!\is_string($role) || (!isset($allowedRoles[$role]) && !\in_array($role, $existingRoles, true))) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
        }
        $allowedGroups = $this->groups($portal);
        $existingGroups = $id ? $this->announcements->groupIds($announcement) : [];
        foreach ($groupIds as $groupId) {
            if (!\is_int($groupId) || $groupId <= 0 || (!isset($allowedGroups[$groupId]) && !\in_array($groupId, $existingGroups, true))) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
        }
        $career = null;
        $promotion = null;
        if ($this->allowCareers()) {
            $career = $careerId ? $this->em->find(Career::class, $careerId) : null;
            $promotion = $promotionId && $career ? $this->em->getRepository(Promotion::class)->findOneBy(['id' => $promotionId, 'career' => $career]) : null;
            if (($careerId && !$career) || ($promotionId && !$promotion)) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
        } elseif ($id) {
            // A disabled setting must not erase existing targeting restrictions.
            $career = $announcement->getCareer();
            $promotion = $announcement->getPromotion();
        }
        $title = trim(strip_tags($title));
        $content = Security::remove_XSS($content, COURSEMANAGER);
        if ('' === $title || '' === trim($content) || \strlen($content) > 65535) {
            return $this->reply(['error' => 'Required field'], 422);
        }
        $announcement->setTitle($title)->setContent($content)->setLang($language)->setDateStart($start)->setDateEnd($end)
            ->setRoles(array_values(array_unique($roles)))->setCareer($career)->setPromotion($promotion)
        ;
        $this->em->wrapInTransaction(function () use ($announcement, $groupIds, $existingGroups): void {
            $this->em->persist($announcement);
            $this->em->flush();
            $removed = array_values(array_diff($existingGroups, $groupIds));
            if ([] !== $removed) {
                $this->em->createQueryBuilder()->delete(AnnouncementRelGroup::class, 'ag')
                    ->where('ag.announcementId = :id AND ag.groupId IN (:groups)')
                    ->setParameter('id', $announcement->getId())->setParameter('groups', $removed, ArrayParameterType::INTEGER)->getQuery()->execute()
                ;
            }
            foreach (array_unique(array_diff($groupIds, $existingGroups)) as $groupId) {
                $this->em->persist((new AnnouncementRelGroup())->setAnnouncementId((int) $announcement->getId())->setGroupId($groupId));
            }
        });
        // The explicit test option takes precedence over mass sending. Never send before targeting has been saved.
        $mailWarning = false;
        if ($sendTest || $sendMail) {
            try {
                $mailWarning = !SystemAnnouncementManager::send_system_announcement_by_email($announcement, $sendTest);
            } catch (Throwable $exception) {
                $this->logger->warning('System announcement notification did not complete.', ['announcement' => $announcement->getId(), 'exception' => $exception]);
                $mailWarning = true;
            }
        }

        return $this->reply(['id' => $announcement->getId(), 'saved' => true, 'mailWarning' => $mailWarning]);
    }

    #[Route('/delete', name: 'admin_system_announcement_delete', methods: ['POST'], priority: 10)]
    public function delete(Request $request): JsonResponse
    {
        $portal = $this->scope($request);

        try {
            $ids = $request->toArray()['ids'] ?? null;
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }
        if (!\is_array($ids) || !array_is_list($ids) || [] === $ids || \count($ids) > 500) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $items = [];
        foreach ($ids as $id) {
            if (!\is_int($id) || $id <= 0) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
            $items[$id] = $this->find($id, $portal);
        }
        $this->em->wrapInTransaction(function () use ($items): void {
            foreach ($items as $id => $announcement) {
                $this->removeGroups($id);
                $this->em->remove($announcement);
            }
        });

        return $this->reply(['deleted' => true]);
    }

    private function scope(Request $request): AccessUrl
    {
        $actor = $this->getUser();
        $multi = $this->accessUrls->isMultiple();
        $portal = $multi ? $this->urls->findOneBy(['url' => $request->getSchemeAndHttpHost().'/']) : $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$portal instanceof AccessUrl || !$portal->getId()
            || 1 !== $portal->getActive() || $portal->isLoginOnly() || !$this->urls->isUrlActiveForUser($portal, $actor)
            || !$this->accessUrls->isLegacyContextOf($actor, $portal)
            || !$this->userHelper->isPlatformAdmin(true) || $this->studentView->isActive()
            || $this->cidReqHelper->hasContext()) {
            throw $this->createAccessDeniedException();
        }

        return $portal;
    }

    private function find(int $id, AccessUrl $portal): SysAnnouncement
    {
        return $this->announcements->findOneBy(['id' => $id, 'url' => $portal]) ?? throw $this->createNotFoundException();
    }

    private function removeGroups(int $id): void
    {
        $this->em->createQueryBuilder()->delete(AnnouncementRelGroup::class, 'ag')
            ->where('ag.announcementId = :id')->setParameter('id', $id)->getQuery()->execute()
        ;
    }

    private function allowCareers(): bool
    {
        return 'true' === $this->settingsManager->getSetting('announcement.allow_careers_in_global_announcements', true);
    }

    /**
     * @return array<string, string>
     */
    private function roles(): array
    {
        $roles = ['ROLE_ANONYMOUS' => $this->translator->trans('Anonymous')];
        foreach ($this->userRoleOptions->getRoleNames() as $key => $label) {
            $roles[UserRoleOptions::normalizeRole((string) $key)] = $label;
        }

        return $roles;
    }

    /**
     * @return array<int, string>
     */
    private function groups(AccessUrl $portal): array
    {
        $qb = $this->em->createQueryBuilder()->select('DISTINCT g.id, g.title')->from(Usergroup::class, 'g')->orderBy('g.title', 'ASC');
        if ($this->accessUrls->isMultiple()) {
            $qb->innerJoin('g.urls', 'gu')->where('gu.url = :url')->setParameter('url', $portal->getId());
        }

        return array_column($qb->getQuery()->getArrayResult(), 'title', 'id');
    }

    /**
     * @return list<array{value: int|string, label: string}>
     */
    private function options(array $values): array
    {
        $options = [];
        foreach ($values as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    private function date(mixed $value): ?DateTime
    {
        if (!\is_string($value)) {
            return null;
        }
        $date = DateTime::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone(DateTimeHelper::resolveTimezone()));
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
