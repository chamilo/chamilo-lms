<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AdminPageQueryHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\GdprAdministrationVoter;
use Chamilo\CoreBundle\Service\User\UserDeleter;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Service\User\UserWriter;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted(GdprAdministrationVoter::VIEW)]
#[Route('/admin/gdpr/requests-data', name: 'admin_gdpr_requests_')]
final class GdprRequestController extends AbstractController
{
    private const string CONSENT = 'request_for_legal_agreement_consent_removal';
    private const string ACCOUNT = 'request_for_delete_account';
    private const array CONSENT_FIELDS = ['legal_accept', self::CONSENT, self::CONSENT.'_justification'];
    private const array SORT = ['id' => 0, 'code' => 2, 'firstname' => 3, 'lastname' => 4, 'username' => 5, 'email' => 6, 'profile' => 7, 'active' => 8, 'created' => 9, 'requestType' => 10, 'requested' => 11];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly UserRepository $users,
        private readonly UserAnonymizationHelper $anonymization,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
        private readonly UserDeleter $userDeleter,
        private readonly UserWriter $userWriter,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly UserRoleOptions $userRoleOptions,
        #[Autowire('%deny_delete_users%')]
        private readonly bool $denyDeleteUsers,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $criteria = ['access_url_id' => $this->portalId()];
        $restricted = $this->accessUrls->isMultiple() && !$this->isGranted(GdprAdministrationVoter::SHARED);
        $criteria['exclusive_portal'] = $restricted;
        $criteria['keyword'] = $this->filter($request, 'keyword');
        $criteria['advanced'] = false;
        foreach (['firstname', 'lastname', 'username', 'email', 'officialcode'] as $key) {
            $criteria[$key] = $this->filter($request, 'keyword_'.$key);
            $criteria['advanced'] = $criteria['advanced'] || '' !== $criteria[$key];
        }
        $profiles = [STUDENT, COURSEMANAGER, DRH, SESSIONADMIN, PLATFORM_ADMIN];
        $profile = $request->query->getString('keyword_status');
        if ('' !== $profile && '%' !== $profile && !\in_array($profile, array_map('strval', $profiles), true)) {
            throw new BadRequestHttpException('Invalid profile filter.');
        }
        $criteria['admin'] = (string) PLATFORM_ADMIN === $profile;
        $criteria['status'] = $criteria['admin'] ? '' : $profile;
        $criteria['active'] = '1' === $request->query->getString('keyword_active');
        $criteria['inactive'] = '1' === $request->query->getString('keyword_inactive');
        $criteria['advanced'] = $criteria['advanced'] || ('' !== $profile && '%' !== $profile) || $criteria['active'] || $criteria['inactive'];
        $fields = $this->requestFields();
        $type = $request->query->getString('requestType');
        if ('' !== $type) {
            if (!\in_array($type, ['consent', 'account'], true)) {
                throw new BadRequestHttpException('Invalid request type.');
            }
            $criteria['request_field_id'] = $fields['consent' === $type ? 0 : 1];
        }
        $page = min(1000000, max(1, $request->query->getInt('page', 1)));
        $size = min(100, max(1, $request->query->getInt('size', 20)));
        $westernNameOrder = $this->nameConventionHelper->isFirstNameFirst();
        $sort = self::SORT[$request->query->getString('sort', 'requested')] ?? 11;
        if (!$westernNameOrder && \in_array($sort, [3, 4], true)) {
            $sort = 7 - $sort;
        }
        $direction = 'asc' === $request->query->getString('direction') ? 'ASC' : 'DESC';
        $total = AdminPageQueryHelper::countDataPrivacyRequests($this->em, $criteria, $fields);
        $rows = AdminPageQueryHelper::getDataPrivacyRequests($this->em, $criteria, $fields, $westernNameOrder, $sort, $direction, ($page - 1) * $size, $size);
        $labels = $this->userRoleOptions->getStatusNames();
        $items = [];
        $users = [];
        foreach ($this->users->findBy(['id' => array_values(array_unique(array_map('intval', array_column($rows, 0))))]) as $user) {
            $users[(int) $user->getId()] = $user;
        }
        foreach ($rows as $row) {
            $id = (int) $row[0];
            $user = $users[$id] ?? null;
            if (null === $user) {
                continue;
            }
            $canManage = $this->isGranted(GdprAdministrationVoter::MANAGE_USER, $user);
            $active = (int) $row[7];
            if (User::ACTIVE === $active && $this->isExpired($user)) {
                $active = User::INACTIVE_AUTOMATIC;
            }
            $items[] = [
                'requestId' => (int) $row[11],
                'userId' => $id,
                'code' => (string) $row[1],
                'firstname' => (string) $row[$westernNameOrder ? 2 : 3],
                'lastname' => (string) $row[$westernNameOrder ? 3 : 2],
                'username' => (string) $row[4],
                'email' => (string) $row[5],
                'profile' => $user->isAdmin() || $user->isSuperAdmin() ? $this->translator->trans('Administrator') : ($labels[(int) $row[6]] ?? ''),
                'active' => $active,
                'created' => $row[9] ? DateTimeHelper::localTimeYmdHis($row[9]) : '',
                'requested' => $row[13] ? DateTimeHelper::localTimeYmdHis($row[13]) : '',
                'version' => (string) $row[13],
                'requestType' => (int) $row[12] === $fields[0] ? 'consent' : 'account',
                'avatarUrl' => $this->users->getUserPicture($id, UserRepository::USER_IMAGE_SIZE_SMALL),
                'canManage' => $canManage,
                'canDelete' => $canManage && !$this->denyDeleteUsers,
            ];
        }
        $profileOptions = [['value' => '', 'label' => $this->translator->trans('All')]];
        foreach ($profiles as $status) {
            $profileOptions[] = ['value' => (string) $status, 'label' => PLATFORM_ADMIN === $status ? $this->translator->trans('Administrator') : ($labels[$status] ?? '')];
        }

        return $this->json(['items' => $items, 'total' => $total, 'profiles' => $profileOptions, 'restricted' => $restricted], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/{requestId}/action', name: 'action', requirements: ['requestId' => '\d+'], methods: ['POST'], priority: 10)]
    public function action(int $requestId, Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $action = $payload['action'] ?? null;
        $version = $payload['version'] ?? null;
        if (!\is_string($action) || !\in_array($action, ['consent', 'anonymize', 'delete', 'enable', 'disable'], true) || !\is_string($version)) {
            throw new BadRequestHttpException('Invalid action.');
        }
        $value = $this->em->find(ExtraFieldValues::class, $requestId);
        if (!$value instanceof ExtraFieldValues || ExtraField::USER_FIELD_TYPE !== $value->getField()->getItemType()
            || !\in_array($value->getField()->getVariable(), [self::CONSENT, self::ACCOUNT], true)) {
            throw $this->createNotFoundException();
        }
        $user = $this->users->find($value->getItemId());
        if (!$user instanceof User) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(GdprAdministrationVoter::MANAGE_USER, $user);
        // A destructive action must correspond to a still-pending request.
        if ('1' !== $value->getFieldValue() || $version !== (string) $value->getUpdatedAt()?->format('Y-m-d H:i:s')) {
            throw new ConflictHttpException('The request has changed. Please reload the page.');
        }
        if (\in_array($action, ['anonymize', 'delete'], true) && self::ACCOUNT !== $value->getField()->getVariable()) {
            throw new BadRequestHttpException('Invalid action.');
        }
        $userId = (int) $user->getId();
        $actor = $this->getUser();
        $portal = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || null === $portal || !$this->accessUrls->isLegacyContextOf($actor, $portal)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || !Container::getAccessUrlScopeHelper()->canManageAccount($actor, $user)) {
            throw $this->createAccessDeniedException();
        }

        switch ($action) {
            case 'consent':
                if (self::CONSENT !== $value->getField()->getVariable()) {
                    throw new BadRequestHttpException('Invalid action.');
                }
                // Do not erase a separate account-removal request while withdrawing consent.
                $this->em->wrapInTransaction(function () use ($value, $version, $userId): void {
                    $this->em->refresh($value, LockMode::PESSIMISTIC_WRITE);
                    if ('1' !== $value->getFieldValue() || $version !== (string) $value->getUpdatedAt()?->format('Y-m-d H:i:s')) {
                        throw new ConflictHttpException('The request has changed. Please reload the page.');
                    }
                    $values = $this->em->createQueryBuilder()
                        ->select('v')->from(ExtraFieldValues::class, 'v')->join('v.field', 'f')
                        ->where('v.itemId = :user AND f.itemType = :type AND f.variable IN (:fields)')
                        ->setParameter('user', $userId)->setParameter('type', ExtraField::USER_FIELD_TYPE)
                        ->setParameter('fields', self::CONSENT_FIELDS)->getQuery()->getResult()
                    ;
                    foreach ($values as $entry) {
                        $this->em->remove($entry);
                    }
                });

                break;

            case 'anonymize':
                if (!$this->anonymization->anonymize($user, actorId: (int) $actor->getId())) {
                    throw new ConflictHttpException('An error occurred. Please try again.');
                }

                break;

            case 'delete':
                if (!$this->userDeleter->delete($userId)) {
                    throw new ConflictHttpException('You cannot delete this user');
                }

                break;

            case 'enable':
            case 'disable':
                if (!\in_array($user->getActive(), [User::ACTIVE, User::INACTIVE], true) || $this->isExpired($user)) {
                    throw new ConflictHttpException('Invalid action.');
                }
                $this->userWriter->setActive($userId, 'enable' === $action ? User::ACTIVE : User::INACTIVE);

                break;
        }

        return $this->json(['success' => true], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function isExpired(User $user): bool
    {
        return $user->getExpired() || (null !== $user->getExpirationDate() && $user->getExpirationDate() < new DateTimeImmutable());
    }

    private function portalId(): int
    {
        $id = $this->accessUrls->getCurrent()?->getId();
        if (null === $id) {
            throw $this->createAccessDeniedException();
        }

        return $id;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function requestFields(): array
    {
        $repo = $this->em->getRepository(ExtraField::class);

        // Listing must not create missing extra fields. The existing request flow creates them.
        return [
            (int) $repo->findOneBy(['itemType' => ExtraField::USER_FIELD_TYPE, 'variable' => self::CONSENT])?->getId(),
            (int) $repo->findOneBy(['itemType' => ExtraField::USER_FIELD_TYPE, 'variable' => self::ACCOUNT])?->getId(),
        ];
    }

    private function filter(Request $request, string $name): string
    {
        $value = trim($request->query->getString($name));
        if (mb_strlen($value) > 255) {
            throw new BadRequestHttpException('Invalid search filter.');
        }

        return $value;
    }
}
