<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\User;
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
use Chamilo\CoreBundle\Service\Session\NewSession;
use Chamilo\CoreBundle\Service\Session\SessionRefusedException;
use Chamilo\CoreBundle\Service\Session\SessionWriter;
use Chamilo\CoreBundle\Service\SessionSubscription\SessionSubscriptionForm;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const COURSEMANAGER;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class SessionAddController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly UserRepository $users,
        private readonly AssetRepository $assets,
        private readonly SessionCreationExtraFields $extraFields,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly SessionLabelHelper $sessionLabelHelper,
        private readonly SessionWriter $sessionWriter,
        private readonly SessionSubscriptionForm $subscriptionForm,
        private readonly CidReqHelper $cidReqHelper,
    ) {}

    #[Route('/admin/session-add-data', name: 'admin_session_add_data', methods: ['GET'], priority: 10)]
    public function data(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $categories = [['value' => 0, 'label' => $this->translator->trans('None')]];
        foreach ($this->em->getRepository(SessionCategory::class)->findBy(['url' => $url], ['title' => 'ASC']) as $category) {
            $categories[] = ['value' => $category->getId(), 'label' => $category->getTitle()];
        }
        $statuses = [];
        foreach ($this->sessionLabelHelper->getStatuses() as $value => $label) {
            $statuses[] = ['value' => $value, 'label' => $label];
        }
        $localNow = str_replace(' ', 'T', substr(DateTimeHelper::localTimeYmdHis(), 0, 16));

        return $this->response([
            'categories' => $categories,
            'statuses' => $statuses,
            'defaultCoach' => $this->userOption($actor),
            'selfCoachOnly' => $this->selfCoachOnly(),
            'localNow' => $localNow,
            'reinscription' => $this->enabled('session.enable_auto_reinscription'),
            'replication' => $this->enabled('session.enable_session_replication'),
            'extraFields' => $this->extraFields->configuration($this->userHelper->isPlatformAdmin()),
            'subscriptionRequests' => $this->subscriptionForm->configuration(),
        ]);
    }

    #[Route('/admin/session-add-search-data', name: 'admin_session_add_search_data', methods: ['GET'], priority: 10)]
    public function search(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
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
        if (!\in_array($type, ['templates', 'parents', 'induction'], true)) {
            return $this->response([], 400);
        }
        $qb = $this->em->createQueryBuilder()
            ->select('DISTINCT s.id, s.title')
            ->from(Session::class, 's')
            ->innerJoin('s.urls', 'rel')
            ->where('rel.url = :url')
            ->andWhere('LOWER(s.title) LIKE :query')
            ->setParameter('url', $url)
            ->setParameter('query', '%'.mb_strtolower($query).'%')
        ;
        if (!$this->userHelper->isPlatformAdmin() && !$this->enabled('session.allow_session_admins_to_manage_all_sessions')) {
            $qb->innerJoin('s.users', 'membership')
                ->andWhere('membership.user = :actor AND membership.relationType = :relation')
                ->setParameter('actor', $actor)
                ->setParameter('relation', Session::SESSION_ADMIN)
            ;
        }
        if ('induction' === $type) {
            $qb->andWhere('s.accessEndDate IS NULL OR s.accessEndDate > :now')->setParameter('now', new DateTime(), Types::DATETIME_MUTABLE);
        }
        $qb->orderBy('templates' === $type && $this->enabled('session.session_model_list_field_ordered_by_id') ? 's.id' : 's.title', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->setMaxResults(50)
        ;
        $options = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if ($this->sessionAccessHelper->canManageId((int) $row['id'])) {
                $options[] = ['id' => (int) $row['id'], 'label' => UserExtraFieldFormService::sanitizePlainText($row['title'])];
            }
        }

        return $this->response($options);
    }

    #[Route('/admin/session-add-template-data/{id}', name: 'admin_session_add_template_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function template(Request $request, int $id): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $session = $this->managedSession($id, $url);
        $extra = $this->extraFields->configuration($this->userHelper->isPlatformAdmin(), $id);
        if ($extra['legacyRequired']) {
            return $this->response(['legacyRequired' => true]);
        }
        $coaches = [];
        foreach ($session->getGeneralCoaches() as $coach) {
            if ($this->eligibleCoach($coach, $actor, $url)) {
                $coaches[] = $this->userOption($coach);
            } else {
                // Do not silently remove a template tutor when loading a template.
                return $this->response(['error' => 'Not allowed'], 403);
            }
        }
        $category = $session->getCategory();
        $parent = $session->getParentId() ? $this->managedSession($session->getParentId(), $url) : null;
        if (null !== $category && $category->getUrl()->getId() !== $url->getId()) {
            throw $this->createAccessDeniedException();
        }
        $duration = (int) $session->getDuration();

        return $this->response([
            'legacyRequired' => false,
            'pictureUrl' => $session->hasImage() ? $this->assets->getAssetUrl($session->getImage()) : '',
            'fields' => [
                'session_category' => $category?->getId() ?? 0,
                'description' => Security::remove_XSS($session->getDescription() ?? '', COURSEMANAGER),
                'show_description' => $session->getShowDescription(),
                'access_mode' => $duration > 0 ? 'duration' : 'dates',
                'duration' => $duration > 0 ? (string) $duration : '',
                'session_visibility' => \in_array($session->getVisibility(), [1, 2, 3], true) ? $session->getVisibility() : 1,
                'status' => Session::STATUS_PLANNED,
                'access_start_date' => $this->localDate($session->getAccessStartDate()),
                'access_end_date' => $this->localDate($session->getAccessEndDate()),
                'display_start_date' => $this->localDate($session->getDisplayStartDate()),
                'display_end_date' => $this->localDate($session->getDisplayEndDate()),
                'coach_access_start_date' => $this->localDate($session->getCoachAccessStartDate()),
                'coach_access_end_date' => $this->localDate($session->getCoachAccessEndDate()),
                'send_subscription_notification' => $session->getSendSubscriptionNotification(),
                'notify_boss' => $session->getNotifyBoss(),
                'coach_ids' => $coaches ?: [$this->userOption($actor)],
                'parent' => $parent ? ['id' => $parent->getId(), 'label' => UserExtraFieldFormService::sanitizePlainText($parent->getTitle())] : '',
                'days_to_reinscription' => (string) ($session->getDaysToReinscription() ?? ''),
                'days_to_new_repetition' => (string) ($session->getDaysToNewRepetition() ?? ''),
                'last_repetition' => $session->getLastRepetition(),
                'validity_in_days' => (string) ($session->getValidityInDays() ?? ''),
            ] + $this->subscriptionForm->fields($session),
            'extraFields' => $extra,
        ]);
    }

    #[Route('/admin/session-add-action', name: 'admin_session_add_action', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        if (0 !== (int) $this->cidReqHelper->getSessionId()) {
            return $this->response(['error' => 'Leave the course session before creating a session.'], 409);
        }

        try {
            $payload = $request->request->all();
            $title = UserExtraFieldFormService::sanitizePlainText($request->request->getString('title'));
            if ('' === $title || '0' === $title || mb_strlen($title) > 150) {
                throw new InvalidArgumentException('Invalid format');
            }
            $input = SessionCreationInput::parse($payload, $this->enabled('session.enable_auto_reinscription'), $this->enabled('session.enable_session_replication'));
            if ($input['category'] > 0) {
                $category = $this->em->find(SessionCategory::class, $input['category']);
                if (!$category instanceof SessionCategory || $category->getUrl()->getId() !== $url->getId()) {
                    throw $this->createAccessDeniedException();
                }
            }
            if (null !== $input['parent']) {
                $this->managedSession($input['parent'], $url);
            }
            $coachIds = $input['coach_ids'];
            if ([] === $coachIds) {
                $coachIds = [$actor->getId()];
            }
            foreach ($coachIds as $id) {
                $coach = $this->users->find($id);
                if (!$coach instanceof User || !$this->eligibleCoach($coach, $actor, $url)) {
                    throw $this->createAccessDeniedException();
                }
            }
            $subscription = $this->subscriptionForm->parse($payload, $url);
            // Re-read configuration at submission; a new field must not be silently ignored.
            $templateId = $request->request->getString('template_id');
            $template = '' === $templateId ? null : $this->managedSession(SessionCreationInput::integer($templateId, 1, 2147483647), $url);
            $extra = $this->extraFields->configuration($this->userHelper->isPlatformAdmin(), $template?->getId());
            if ($extra['legacyRequired']) {
                return $this->response(['error' => 'Use the legacy form for this configuration.'], 409);
            }
            $collected = $this->extraFields->collect($request, $extra['fields'], $template?->getId());
            if ([] !== $collected['errors']) {
                return $this->response(['error' => 'Invalid format', 'fieldErrors' => $collected['errors']], 400);
            }
            $description = $request->request->getString('description');
            if (mb_strlen($description) > 1000000) {
                throw new InvalidArgumentException('Invalid format');
            }
            $description = Security::remove_XSS($description, COURSEMANAGER);
            $picture = $this->picture($request);
            $deletePicture = $request->request->getString('delete_picture', '0');
            if (!\in_array($deletePicture, ['0', '1'], true) || ('1' === $deletePicture && null !== $picture)) {
                throw new InvalidArgumentException('Invalid format');
            }
            // Resolve the source through the authorized template, never a URL or path from the client.
            $templatePicture = null;
            if (null === $picture && '0' === $deletePicture && null !== $template?->getImage()) {
                $templatePicture = $this->readTemplatePicture($template->getImage());
            }
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        }

        try {
            $create = function () use ($title, $input, $coachIds, $description, $collected, $actor, $subscription): Session {
                $session = $this->sessionWriter->create(new NewSession(
                    $title,
                    $input['access_start_date'],
                    $input['access_end_date'],
                    $input['display_start_date'],
                    $input['display_end_date'],
                    $input['coach_access_start_date'],
                    $input['coach_access_end_date'],
                    duration: $input['duration'],
                    coachIds: $coachIds,
                    adminId: (int) $actor->getId(),
                    categoryId: (int) $input['category'],
                    visibility: $input['visibility'],
                    status: $input['status'],
                    description: $description,
                    showDescription: (bool) $input['show_description'],
                    sendSubscriptionNotification: $input['send_subscription_notification'],
                    notifyBoss: $input['notify_boss'],
                    parentId: $input['parent'],
                    daysToReinscription: (int) $input['days_to_reinscription'],
                    lastRepetition: $input['last_repetition'],
                    daysToNewRepetition: (int) $input['days_to_new_repetition'],
                    validityInDays: (int) $input['validity_in_days'],
                    extraFields: $collected['values']
                ));
                if ([] !== $subscription) {
                    $this->subscriptionForm->apply($session, $subscription);
                    $this->em->flush();
                }
                if ([] !== $collected['files']) {
                    $this->extraFields->persistFiles((int) $session->getId(), $collected['files']);
                }

                return $session;
            };
            $session = [] === $collected['files'] ? $create() : $this->em->getConnection()->transactional($create);
            $id = (int) $session->getId();
        } catch (SessionRefusedException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        } catch (Throwable $exception) {
            $this->logger->error('Administrative session creation failed.', ['exception' => $exception]);

            return $this->response(['error' => 'Session creation may have completed. Check the session list before retrying.', 'creationUncertain' => true], 500);
        }
        if (null !== $picture || null !== $templatePicture) {
            try {
                if (null !== $picture) {
                    $this->sessionWriter->setPicture($session, $picture);
                } else {
                    $asset = (new Asset())
                        ->setCategory(Asset::SESSION)
                        ->setTitle('session-picture-'.bin2hex(random_bytes(16)).'.'.$templatePicture['extension'])
                        ->setCrop($templatePicture['crop'])
                    ;
                    $this->assets->createFromString($asset, $templatePicture['mime'], $templatePicture['content']);
                    $session->setImage($asset);
                    $this->em->flush();
                }
            } catch (Throwable $exception) {
                $this->logger->error('Session picture could not be saved.', ['sessionId' => $id, 'exception' => $exception]);

                return $this->response(['id' => $id, 'warning' => 'Session created, but the image could not be saved.'], 201);
            }
        }

        return $this->response(['id' => $id], 201);
    }

    private function scope(Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->sessionAccessHelper->canManageSessions()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && $this->enabled('limit_session_admin_role'))
        ) {
            throw $this->createAccessDeniedException();
        }

        return [$actor, $url];
    }

    private function managedSession(int $id, AccessUrl $url): Session
    {
        $session = $this->em->find(Session::class, $id);
        if ($session instanceof Session && $this->sessionAccessHelper->canManageId($id)) {
            foreach ($session->getUrls() as $relation) {
                if ($relation->getUrl()?->getId() === $url->getId()) {
                    return $session;
                }
            }
        }

        throw $this->createAccessDeniedException();
    }

    private function eligibleCoach(User $coach, User $actor, AccessUrl $url): bool
    {
        if ($coach->getId() === $actor->getId()) {
            return true;
        }

        return !$this->selfCoachOnly() && $coach->isActive() && \in_array('ROLE_TEACHER', $coach->getRoles(), true) && $this->urls->isUrlActiveForUser($url, $coach);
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

    private function localDate(?DateTimeInterface $date): string
    {
        return null === $date ? '' : str_replace(' ', 'T', substr(DateTimeHelper::localTimeYmdHis($date), 0, 16));
    }

    /**
     * Read a bounded, validated copy before creating the destination session.
     */
    private function readTemplatePicture(Asset $asset): array
    {
        if (Asset::SESSION !== $asset->getCategory()) {
            throw new InvalidArgumentException('Invalid format');
        }
        $limit = 5 * 1024 * 1024;

        try {
            $path = $this->assets->getStorage()->resolveUri($asset);
            if (null === $path || '' === $path) {
                throw new RuntimeException('Missing template picture.');
            }
            $stream = $this->assets->getFileSystem()->readStream($path);

            try {
                $content = stream_get_contents($stream, $limit + 1);
            } finally {
                fclose($stream);
            }
        } catch (Throwable $exception) {
            $this->logger->warning('Session template picture could not be read.', ['exception' => $exception]);

            throw new InvalidArgumentException('Invalid format', 0, $exception);
        }
        if (false === $content || '' === $content || \strlen($content) > $limit) {
            throw new InvalidArgumentException('The file is too large.');
        }
        $image = @getimagesizefromstring($content);
        $extension = false !== $image ? (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'][$image['mime']] ?? null) : null;
        if (null === $extension || $image[0] * $image[1] > 40000000) {
            throw new InvalidArgumentException('Only PNG, JPG or GIF images allowed');
        }

        return ['content' => $content, 'mime' => $image['mime'], 'extension' => $extension, 'crop' => $asset->getCrop() ?? ''];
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
