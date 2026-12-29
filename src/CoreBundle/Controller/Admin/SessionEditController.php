<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CatalogueSessionRelAccessUrlRelUsergroup;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\SessionLabelHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Admin\SessionCreationExtraFields;
use Chamilo\CoreBundle\Service\Admin\SessionCreationInput;
use Chamilo\CoreBundle\Service\Session\SessionWriter;
use Chamilo\CoreBundle\Service\SessionSubscription\SessionSubscriptionForm;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use ExtraFieldValue;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const COURSEMANAGER;
use const SORT_NUMERIC;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class SessionEditController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly UserRepository $users,
        private readonly SessionCreationExtraFields $extraFields,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly SessionLabelHelper $sessionLabelHelper,
        private readonly AssetRepository $assetRepository,
        private readonly SessionWriter $sessionWriter,
        private readonly SessionSubscriptionForm $subscriptionForm,
        private readonly CidReqHelper $cidReqHelper,
    ) {}

    #[Route('/admin/session-edit-data/{id}', name: 'admin_session_edit_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function data(int $id, Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $session = $this->managedSession($id, $url);
        if (!$this->editable($session, $url)) {
            return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
        }

        return $this->response($this->formData($session, $actor, $url));
    }

    #[Route('/admin/session-extra-file-data/{id}/{fieldId}', name: 'admin_session_extra_file_data', requirements: ['id' => '\d+', 'fieldId' => '\d+'], methods: ['GET'], priority: 10)]
    public function extraFile(int $id, int $fieldId, Request $request): Response
    {
        [, $url] = $this->scope($request);
        $this->managedSession($id, $url);
        $configuration = $this->extraFields->configuration($this->userHelper->isPlatformAdmin(), $id);
        foreach ($configuration['fields'] as $field) {
            if ($fieldId !== $field['id'] || !\in_array($field['valueType'], [16, 18], true) || '' === $field['initialValue']) {
                continue;
            }

            try {
                $file = $this->extraFields->readFile($id, $fieldId, $field['valueType']);
            } catch (InvalidArgumentException) {
                throw $this->createNotFoundException();
            }
            $response = new Response($file['content'], 200, [
                'Content-Type' => $file['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
            $response->headers->set('Content-Disposition', $response->headers->makeDisposition(16 === $field['valueType'] ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file['name']));

            return $response;
        }

        throw $this->createNotFoundException();
    }

    #[Route('/admin/session-edit-search-data/{id}', name: 'admin_session_edit_search_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function search(int $id, Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $session = $this->managedSession($id, $url);
        if (!$this->editable($session, $url)) {
            throw $this->createAccessDeniedException();
        }
        $query = trim($request->query->getString('q'));
        if (mb_strlen($query) > 150) {
            return $this->response([], 400);
        }
        $type = $request->query->getString('type');
        if ('coaches' === $type) {
            if ($this->selfCoachOnly()) {
                return $this->response([$this->userOption($actor)]);
            }
            $options = [];
            foreach ($this->users->findByRoleList(['ROLE_TEACHER'], $query, (int) $url->getId(), false, 50) as $coach) {
                if ($this->eligibleCoach($coach, $actor, $url)) {
                    $options[] = $this->userOption($coach);
                }
            }

            return $this->response($options);
        }
        if (!\in_array($type, ['parents', 'induction'], true)) {
            return $this->response([], 400);
        }
        $qb = $this->em->createQueryBuilder()->select('DISTINCT s.id, s.title')->from(Session::class, 's')
            ->innerJoin('s.urls', 'rel')->where('rel.url = :url AND s.id <> :id AND LOWER(s.title) LIKE :query')
            ->setParameter('url', $url->getId())->setParameter('id', $id)->setParameter('query', '%'.mb_strtolower($query).'%')
            ->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')->setMaxResults(50)
        ;
        if ('induction' === $type) {
            $qb->andWhere('s.accessEndDate IS NULL OR s.accessEndDate > :now')->setParameter('now', new DateTime(), Types::DATETIME_MUTABLE);
        }
        if (!$this->userHelper->isPlatformAdmin() && !$this->enabled('session.allow_session_admins_to_manage_all_sessions')) {
            $qb->innerJoin('s.users', 'membership')->andWhere('membership.user = :actor AND membership.relationType = :relation')
                ->setParameter('actor', $actor->getId())->setParameter('relation', Session::SESSION_ADMIN)
            ;
        }
        $options = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if ($this->sessionAccessHelper->canManageId((int) $row['id'])) {
                $options[] = ['id' => (int) $row['id'], 'label' => UserExtraFieldFormService::sanitizePlainText($row['title'])];
            }
        }

        return $this->response($options);
    }

    #[Route('/admin/session-edit-data/{id}', name: 'admin_session_edit_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        if (0 !== (int) $this->cidReqHelper->getSessionId()) {
            return $this->response(['error' => 'Invalid selection.'], 409);
        }

        return $this->locked($id, function () use ($id, $request, $actor, $url): JsonResponse {
            $session = $this->managedSession($id, $url);
            if (!$this->editable($session, $url)) {
                return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
            }
            $state = $this->formData($session, $actor, $url);
            if ($state['extraFields']['legacyRequired']) {
                return $this->response(['error' => 'Use the legacy form for this configuration.'], 409);
            }
            if ($request->request->getString('revision') !== $state['revision']) {
                return $this->response(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            $payload = $request->request->all();
            $title = UserExtraFieldFormService::sanitizePlainText($request->request->getString('title'));
            if ('' === $title || '0' === $title || mb_strlen($title) > 150) {
                throw new InvalidArgumentException('Invalid format');
            }
            $duplicate = $this->em->getRepository(Session::class)->findOneBy(['title' => $title]);
            if ($duplicate && $duplicate->getId() !== $id) {
                throw new InvalidArgumentException('Session title already exists');
            }
            $input = SessionCreationInput::parse($payload, $state['reinscription'], $state['replication'], $state['fields']);
            $category = $input['category'] ? $this->em->find(SessionCategory::class, $input['category']) : null;
            if ($input['category'] && (!$category instanceof SessionCategory || $category->getUrl()->getId() !== $url->getId())) {
                throw $this->createAccessDeniedException();
            }
            if ($state['parentReadOnly']) {
                if ($input['parent'] !== ($session->getParentId() ?: null)) {
                    throw $this->createAccessDeniedException();
                }
            } elseif ($input['parent'] !== ($session->getParentId() ?: null) && null !== $input['parent']) {
                $this->validateParent($id, $input['parent'], $url);
            }
            $existing = [];
            foreach ($session->getGeneralCoaches() as $coach) {
                $existing[(int) $coach->getId()] = $coach;
            }
            $coaches = [];
            foreach ($input['coach_ids'] as $coachId) {
                $coach = $existing[$coachId] ?? $this->users->find($coachId);
                if (!$coach instanceof User || (!isset($existing[$coachId]) && !$this->eligibleCoach($coach, $actor, $url))) {
                    throw $this->createAccessDeniedException();
                }
                $coaches[$coachId] = $coach;
            }
            if ($this->selfCoachOnly() && (array_diff_key($existing, $coaches) || array_diff_key($coaches, $existing))) {
                throw $this->createAccessDeniedException();
            }
            $subscription = $this->subscriptionForm->parse($payload, $url, $session);
            $description = $request->request->getString('description');
            if (mb_strlen($description) > 1000000) {
                throw new InvalidArgumentException('Invalid format');
            }
            $description = $description === $state['fields']['description'] ? ($session->getDescription() ?? '') : Security::remove_XSS($description, COURSEMANAGER);
            $picture = $this->picture($request);
            $deletePicture = $request->request->getString('delete_picture', '0');
            if (!\in_array($deletePicture, ['0', '1'], true) || ('1' === $deletePicture && null !== $picture)) {
                throw new InvalidArgumentException('Invalid format');
            }
            $requestedFields = $payload['changed_extra_fields'] ?? [];
            if (!\is_array($requestedFields) || !array_is_list($requestedFields)) {
                throw new InvalidArgumentException('Invalid format');
            }
            $definitions = array_values(array_filter($state['extraFields']['fields'], static fn (array $field): bool => !$field['readOnly'] && 9 !== $field['valueType'] && \in_array($field['variable'], $requestedFields, true)));
            $variables = array_column($definitions, 'variable');
            if (\count($variables) !== \count($requestedFields)) {
                throw new InvalidArgumentException('Invalid format');
            }
            $collected = $this->extraFields->collect($request, $definitions, null, true);
            if ([] !== $collected['errors']) {
                return $this->response(['error' => 'Invalid format', 'fieldErrors' => $collected['errors']], 400);
            }

            $variables = array_column(array_filter($definitions, static fn (array $field): bool => !\in_array($field['valueType'], [16, 18], true)), 'variable');

            // Preserve individual access dates unless the administrator changes the corresponding fixed dates.
            $this->em->getConnection()->transactional(function () use ($session, $input, $title, $description, $category, $existing, $coaches, $state, $deletePicture, $id, $collected, $variables, $subscription): void {
                $this->updateDates($session, $input);
                $session->setTitle($title)->setDescription($description)->setShowDescription($input['show_description'])
                    ->setCategory($category)->setStatus($input['status'])->setVisibility($input['visibility'])
                    ->setSendSubscriptionNotification($input['send_subscription_notification'])->setNotifyBoss($input['notify_boss'])
                    ->setParentId($input['parent'])
                ;
                $this->subscriptionForm->apply($session, $subscription);
                if ($state['reinscription']) {
                    $session->setDaysToReinscription($input['days_to_reinscription']);
                }
                if ($state['replication']) {
                    $session->setDaysToNewRepetition($input['days_to_new_repetition']);
                }
                if ($state['reinscription'] || $state['replication']) {
                    $session->setLastRepetition($input['last_repetition'])->setValidityInDays($input['validity_in_days']);
                }
                foreach (array_diff_key($existing, $coaches) as $coach) {
                    $session->removeGeneralCoach($coach);
                }
                foreach (array_diff_key($coaches, $existing) as $coach) {
                    $session->addGeneralCoach($coach);
                }
                if ('1' === $deletePicture) {
                    // Detach rather than delete an asset that may be referenced by another resource.
                    $session->setImage(null);
                }
                $this->em->flush();
                if ([] !== $variables) {
                    (new ExtraFieldValue('session'))->saveFieldValues($collected['values'] + ['item_id' => $id], false, false, $variables);
                    $this->em->flush();
                }
                if ([] !== $collected['files']) {
                    $this->extraFields->persistFiles($id, $collected['files']);
                }
            });
            if (null !== $picture) {
                try {
                    $this->sessionWriter->setPicture($session, $picture);
                } catch (Throwable $exception) {
                    $this->logger->error('Session picture could not be saved.', ['sessionId' => $id, 'exception' => $exception]);

                    return $this->response(['id' => $id, 'warning' => 'The session was updated, but the image could not be saved.']);
                }
            }

            return $this->response(['id' => $id]);
        });
    }

    #[Route('/admin/session-catalogue-access-data/{id}', name: 'admin_session_catalogue_access_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function catalogueData(int $id, Request $request): JsonResponse
    {
        [, $url] = $this->scope($request);
        $session = $this->managedSession($id, $url);
        if (1 !== $this->portalCount($session)) {
            return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
        }

        return $this->response($this->catalogueState($session, $url));
    }

    #[Route('/admin/session-catalogue-access-data/{id}', name: 'admin_session_catalogue_access_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function catalogueSave(int $id, Request $request): JsonResponse
    {
        [, $url] = $this->scope($request);
        if (0 !== (int) $this->cidReqHelper->getSessionId()) {
            return $this->response(['error' => 'Invalid selection.'], 409);
        }

        return $this->locked($id, function () use ($id, $request, $url): JsonResponse {
            $session = $this->managedSession($id, $url);
            if (1 !== $this->portalCount($session)) {
                return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
            }
            $state = $this->catalogueState($session, $url);

            try {
                $payload = $request->toArray();
            } catch (Throwable $exception) {
                throw new InvalidArgumentException('Invalid format', 0, $exception);
            }
            if (($payload['revision'] ?? null) !== $state['revision']) {
                return $this->response(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            if ($state['unrestricted'] && true !== ($payload['replaceUnrestricted'] ?? false)) {
                throw new InvalidArgumentException('Replace the unrestricted catalogue rule');
            }
            $ids = $payload['ids'] ?? null;
            if (!\is_array($ids) || !array_is_list($ids) || \count($ids) > \count($state['groups'])) {
                throw new InvalidArgumentException('Invalid format');
            }
            $ids = array_values(array_unique(array_map(static fn (mixed $value): int => SessionCreationInput::integer($value, 1, 2147483647), $ids)));
            $allowed = array_column($state['groups'], 'id');
            if (array_diff($ids, $allowed)) {
                throw $this->createAccessDeniedException();
            }
            $this->em->getConnection()->transactional(function () use ($session, $url, $ids, $allowed): void {
                $existing = [];
                foreach ($this->catalogueRecords($session, $url) as $record) {
                    $groupId = $record->getUsergroup()?->getId();
                    // Preserve stale/foreign rows; this form owns only the current portal's selectable classes.
                    if (null === $groupId) {
                        $this->em->remove($record);

                        continue;
                    }
                    if (!\in_array($groupId, $allowed, true)) {
                        continue;
                    }
                    if (!\in_array($groupId, $ids, true) || isset($existing[$groupId])) {
                        $this->em->remove($record);
                    } else {
                        $existing[$groupId] = true;
                    }
                }
                foreach (array_diff($ids, array_keys($existing)) as $groupId) {
                    $group = $this->em->find(Usergroup::class, $groupId);
                    if (!$group instanceof Usergroup || !$group->getUrls()->exists(static fn (int $key, $rel): bool => $rel->getUrl()?->getId() === $url->getId())) {
                        throw $this->createAccessDeniedException();
                    }
                    $this->em->persist((new CatalogueSessionRelAccessUrlRelUsergroup())->setSession($session)->setAccessUrl($url)->setUsergroup($group));
                }
                $this->em->flush();
            });

            return $this->response($this->catalogueState($session, $url));
        });
    }

    private function scope(Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
        ) {
            throw $this->createAccessDeniedException();
        }

        return [$actor, $url];
    }

    private function managedSession(int $id, AccessUrl $url): Session
    {
        $session = $this->em->find(Session::class, $id);
        if ($session instanceof Session && $this->sessionAccessHelper->canManageId($id)
            && $this->em->getConnection()->fetchOne('SELECT 1 FROM access_url_rel_session WHERE session_id = ? AND access_url_id = ?', [$id, $url->getId()])) {
            return $session;
        }

        throw $this->createAccessDeniedException();
    }

    private function portalCount(Session $session): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM access_url_rel_session WHERE session_id = ?', [$session->getId()]);
    }

    private function editable(Session $session, AccessUrl $url): bool
    {
        if (1 !== $this->portalCount($session)) {
            return false;
        }
        foreach ($session->getCourses() as $rel) {
            if (!$rel->getCourse()->getUrls()->exists(static fn (int $key, $portal): bool => $portal->getUrl()?->getId() === $url->getId())) {
                return false;
            }
        }
        // Date changes also affect session user relations; reject inconsistent portal membership.
        $db = $this->em->getConnection();
        $foreign = $db->createQueryBuilder()->select('1')->from('session_rel_user', 'r')
            ->where('r.session_id = :session')->andWhere('NOT EXISTS (SELECT 1 FROM access_url_rel_user p WHERE p.user_id = r.user_id AND p.access_url_id = :url)')
            ->setParameter('session', $session->getId())->setParameter('url', $url->getId())->setMaxResults(1)->executeQuery()->fetchOne()
        ;

        return false === $foreign && (null === $session->getCategory() || $session->getCategory()->getUrl()->getId() === $url->getId());
    }

    private function formData(Session $session, User $actor, AccessUrl $url): array
    {
        $categories = [['value' => 0, 'label' => $this->translator->trans('None')]];
        foreach ($this->em->getRepository(SessionCategory::class)->findBy(['url' => $url], ['title' => 'ASC']) as $category) {
            $categories[] = ['value' => $category->getId(), 'label' => $category->getTitle()];
        }
        $statuses = [];
        foreach ($this->sessionLabelHelper->getStatuses() as $value => $label) {
            $statuses[] = ['value' => $value, 'label' => $label];
        }
        $coaches = [];
        foreach ($session->getGeneralCoaches() as $coach) {
            $coaches[(int) $coach->getId()] = $this->userOption($coach);
        }
        ksort($coaches, SORT_NUMERIC);
        $parent = null;
        $parentReadOnly = false;
        if ($session->getParentId()) {
            $parent = $this->em->find(Session::class, $session->getParentId());
            $parentReadOnly = !$parent instanceof Session || !$this->sessionAccessHelper->canManageId($session->getParentId())
                || !$this->em->getConnection()->fetchOne('SELECT 1 FROM access_url_rel_session WHERE session_id = ? AND access_url_id = ?', [$session->getParentId(), $url->getId()]);
        }
        $extra = $this->extraFields->configuration($this->userHelper->isPlatformAdmin(), $session->getId());
        $fields = [
            'title' => $session->getTitle(),
            'session_category' => $session->getCategory()?->getId() ?? 0,
            'description' => Security::remove_XSS($session->getDescription() ?? '', COURSEMANAGER),
            'show_description' => $session->getShowDescription(),
            'access_mode' => $session->getDuration() > 0 ? 'duration' : 'dates',
            'duration' => $session->getDuration() > 0 ? (string) $session->getDuration() : '',
            'session_visibility' => $session->getVisibility(),
            'status' => $session->getStatus(),
            'access_start_date' => $this->localDate($session->getAccessStartDate()),
            'access_end_date' => $this->localDate($session->getAccessEndDate()),
            'display_start_date' => $this->localDate($session->getDisplayStartDate()),
            'display_end_date' => $this->localDate($session->getDisplayEndDate()),
            'coach_access_start_date' => $this->localDate($session->getCoachAccessStartDate()),
            'coach_access_end_date' => $this->localDate($session->getCoachAccessEndDate()),
            'send_subscription_notification' => $session->getSendSubscriptionNotification(),
            'notify_boss' => $session->getNotifyBoss(),
            'coach_ids' => array_values($coaches),
            'parent' => $session->getParentId() ? ['id' => $session->getParentId(), 'label' => $parentReadOnly ? $this->translator->trans('Not allowed') : UserExtraFieldFormService::sanitizePlainText($parent->getTitle())] : '',
            'days_to_reinscription' => (string) ($session->getDaysToReinscription() ?? ''),
            'days_to_new_repetition' => (string) ($session->getDaysToNewRepetition() ?? ''),
            'validity_in_days' => (string) ($session->getValidityInDays() ?? ''),
            'last_repetition' => $session->getLastRepetition(),
        ] + $this->subscriptionForm->fields($session);
        $reinscription = $this->enabled('session.enable_auto_reinscription');
        $replication = $this->enabled('session.enable_session_replication');
        $rawDates = [];
        foreach ($this->dateGetters() as $key => $getter) {
            $rawDates[$key] = $session->{$getter}()?->format('Y-m-d H:i:s');
        }
        $revision = hash('sha256', serialize([$fields, $rawDates, $session->getDescription() ?? '', $extra, $reinscription, $replication, $parentReadOnly, $session->getImage()?->getId()->toRfc4122()]));

        return [
            'id' => $session->getId(), 'fields' => $fields, 'categories' => $categories, 'statuses' => $statuses,
            'selfCoachOnly' => $this->selfCoachOnly(), 'parentReadOnly' => $parentReadOnly,
            'reinscription' => $reinscription, 'replication' => $replication, 'extraFields' => $extra,
            'pictureUrl' => $session->hasImage() ? $this->assetRepository->getAssetUrl($session->getImage()) : '',
            'revision' => $revision,
            'subscriptionRequests' => $this->subscriptionForm->configuration(),
        ];
    }

    private function catalogueRecords(Session $session, AccessUrl $url): array
    {
        return $this->em->getRepository(CatalogueSessionRelAccessUrlRelUsergroup::class)->findBy(['session' => $session, 'accessUrl' => $url], ['id' => 'ASC']);
    }

    private function catalogueState(Session $session, AccessUrl $url): array
    {
        $rows = $this->em->createQueryBuilder()->select('DISTINCT ug.id, ug.title')->from(Usergroup::class, 'ug')
            ->innerJoin('ug.urls', 'rel')->where('rel.url = :url')->setParameter('url', $url->getId())
            ->orderBy('ug.title', 'ASC')->addOrderBy('ug.id', 'ASC')->getQuery()->getArrayResult()
        ;
        $groups = array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'label' => $row['title']], $rows);
        $allowed = array_column($groups, 'id');
        $assigned = [];
        $records = [];
        $unrestricted = false;
        foreach ($this->catalogueRecords($session, $url) as $record) {
            $groupId = $record->getUsergroup()?->getId();
            $records[] = [$record->getId(), $groupId];
            $unrestricted = $unrestricted || null === $groupId;
            if (\in_array($groupId, $allowed, true)) {
                $assigned[] = $groupId;
            }
        }
        $assigned = array_values(array_unique($assigned));
        sort($assigned, SORT_NUMERIC);

        return ['title' => $session->getTitle(), 'groups' => $groups, 'assigned' => $assigned, 'unrestricted' => $unrestricted, 'revision' => hash('sha256', serialize([$allowed, $records]))];
    }

    private function dateGetters(): array
    {
        return [
            'access_start_date' => 'getAccessStartDate', 'access_end_date' => 'getAccessEndDate',
            'display_start_date' => 'getDisplayStartDate', 'display_end_date' => 'getDisplayEndDate',
            'coach_access_start_date' => 'getCoachAccessStartDate', 'coach_access_end_date' => 'getCoachAccessEndDate',
        ];
    }

    private function updateDates(Session $session, array $input): void
    {
        $wasDuration = $session->getDuration() > 0;
        $duration = (int) $input['duration'];
        $dates = [];
        $changed = [];
        foreach ($this->dateGetters() as $key => $getter) {
            $original = $session->{$getter}();
            $submitted = $input[$key];
            $dates[$key] = null === $submitted ? null : ($this->localDate($original) === str_replace(' ', 'T', $submitted) ? $original : DateTimeHelper::localToUtc($submitted));
            $changed[$key] = $original != $dates[$key];
        }
        $session->setDuration($duration);
        $fixed = 0 === $duration;
        $session->setAccessStartDate($dates['access_start_date'], $fixed && ($wasDuration || $changed['access_start_date']))
            ->setAccessEndDate($dates['access_end_date'], $fixed && ($wasDuration || $changed['access_end_date']))
            ->setDisplayStartDate($dates['display_start_date'])->setDisplayEndDate($dates['display_end_date'])
            ->setCoachAccessStartDate($dates['coach_access_start_date'], $fixed && ($wasDuration || $changed['coach_access_start_date'] || (null === $dates['coach_access_start_date'] && $changed['access_start_date'])), true)
            ->setCoachAccessEndDate($dates['coach_access_end_date'], $fixed && ($wasDuration || $changed['coach_access_end_date'] || (null === $dates['coach_access_end_date'] && $changed['access_end_date'])), true)
        ;
    }

    private function validateParent(int $id, int $parentId, AccessUrl $url): void
    {
        $this->managedSession($parentId, $url);
        $seen = [$id => true];
        while ($parentId > 0) {
            if (isset($seen[$parentId]) || \count($seen) > 1000) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $seen[$parentId] = true;
            $parent = $this->em->find(Session::class, $parentId);
            if (!$parent instanceof Session) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $parentId = (int) $parent->getParentId();
        }
    }

    private function locked(int $id, callable $action): JsonResponse
    {
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $key = hash('sha256', 'chamilo:session-enrollment:'.($mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams())).':'.$id);
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
        }

        try {
            return $action();
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        } catch (AccessDeniedException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->logger->error('Administrative session edit failed.', ['sessionId' => $id, 'exception' => $exception]);

            return $this->response(['error' => 'The session operation did not complete.', 'uncertain' => true], 500);
        } finally {
            if ($mysql) {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    private function eligibleCoach(User $coach, User $actor, AccessUrl $url): bool
    {
        return $coach->isActive() && $this->urls->isUrlActiveForUser($url, $coach)
            && ($coach->getId() === $actor->getId() || (!$this->selfCoachOnly() && $coach->isTeacher()));
    }

    private function selfCoachOnly(): bool
    {
        return !$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_TEACHER');
    }

    private function userOption(User $user): array
    {
        return ['id' => $user->getId(), 'label' => $user->getFullNameWithUsername()];
    }

    private function enabled(string $setting): bool
    {
        return 'true' === $this->settingsManager->getSetting($setting, true);
    }

    private function localDate(?DateTime $date): string
    {
        return null === $date ? '' : str_replace(' ', 'T', substr(DateTimeHelper::localTimeYmdHis($date), 0, 16));
    }

    private function picture(Request $request): ?array
    {
        $file = $request->files->get('picture');
        if (null === $file) {
            return null;
        }
        if (!$file instanceof UploadedFile || !$file->isValid() || (int) $file->getSize() > 5 * 1024 * 1024) {
            throw new InvalidArgumentException('The file is too large.');
        }
        $mime = $file->getMimeType();
        $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'][$mime] ?? null;
        $image = @getimagesize($file->getPathname());
        if (null === $extension || false === $image || $mime !== $image['mime'] || $image[0] * $image[1] > 40000000) {
            throw new InvalidArgumentException('Only PNG, JPG or GIF images allowed');
        }

        return ['name' => 'session-picture-'.bin2hex(random_bytes(16)).'.'.$extension, 'type' => $mime, 'tmp_name' => $file->getPathname(), 'error' => $file->getError(), 'size' => $file->getSize()];
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
