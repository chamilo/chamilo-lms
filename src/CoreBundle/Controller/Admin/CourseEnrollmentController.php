<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AdminPageQueryHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use UserManager;

#[IsGranted('ROLE_ADMIN')]
final class CourseEnrollmentController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly CourseUserLimitHelper $courseUserLimitHelper,
        private readonly CourseSubscriptionWriter $courseSubscriptions,
        private readonly UserRepository $userRepository,
        private readonly CourseRepository $courseRepository,
    ) {}

    #[Route('/admin/course-enrollment-data', name: 'admin_course_enrollment_data', methods: ['GET'], priority: 10)]
    public function options(Request $request): JsonResponse
    {
        $portalId = $this->scope($request);
        $userLetter = $request->query->has('userLetter') ? $request->query->getString('userLetter') : (AdminPageQueryHelper::countUsers($this->em) > 1000 ? 'A' : '');
        $courseLetter = $request->query->getString('courseLetter');
        if (!preg_match('/^[A-Z]?$/D', $userLetter) || !preg_match('/^[A-Z]?$/D', $courseLetter)) {
            throw new BadRequestHttpException('Invalid letter filter.');
        }
        $fields = [];
        $filters = [];
        foreach (UserManager::get_extra_fields() as $field) {
            if (1 !== (int) $field[8] || !\in_array((int) $field[2], [ExtraField::FIELD_TYPE_SELECT, ExtraField::FIELD_TYPE_TAG], true)) {
                continue;
            }
            $key = 'field_'.$field[1];
            $options = [];
            if (ExtraField::FIELD_TYPE_TAG === (int) $field[2]) {
                // Unlike the legacy tag option list, do not expose tags used only by another portal.
                $tags = $this->em->getConnection()->createQueryBuilder()
                    ->select('DISTINCT t.tag')->from('tag', 't')
                    ->innerJoin('t', 'extra_field_rel_tag', 'ut', 'ut.tag_id = t.id AND ut.field_id = t.field_id')
                    ->innerJoin('ut', 'user', 'u', 'u.id = ut.item_id')
                    ->innerJoin('u', 'access_url_rel_user', 'up', 'up.user_id = u.id')
                    ->where('t.field_id = :field AND up.access_url_id = :portal AND u.active <> :deleted AND u.status NOT IN (:systemStatuses)')
                    ->setParameter('field', (int) $field[0])->setParameter('portal', $portalId)
                    ->setParameter('deleted', User::SOFT_DELETED)->setParameter('systemStatuses', [User::ANONYMOUS, User::ROLE_FALLBACK], ArrayParameterType::INTEGER)
                    ->orderBy('t.tag')->executeQuery()->fetchAllAssociative()
                ;
                foreach ($tags as $tag) {
                    $options[] = ['value' => (string) $tag['tag'], 'label' => (string) $tag['tag']];
                }
            } else {
                foreach ($field[9] as $option) {
                    $options[] = ['value' => (string) $option[1], 'label' => (string) $option[2]];
                }
            }
            $value = $request->query->getString($key, '0');
            if ('0' !== $value && !\in_array($value, array_column($options, 'value'), true)) {
                throw new BadRequestHttpException('Invalid profile filter.');
            }
            $filters[$key] = $value;
            $fields[] = ['key' => $key, 'label' => (string) $field[3], 'options' => $options];
        }
        $official = 'true' === $this->settingsManager->getSetting('display.order_user_list_by_official_code', true);
        $users = $this->userRepository->getPickerRows($userLetter, UserManager::getPickerExtraFieldUserIds($filters), $official, $portalId);
        $systemIds = $this->em->createQueryBuilder()->select('u.id')->from(User::class, 'u')
            ->where('u.status IN (:statuses)')->setParameter('statuses', [User::ANONYMOUS, User::ROLE_FALLBACK])
            ->getQuery()->getSingleColumnResult()
        ;
        $systemIds = array_fill_keys(array_map('intval', $systemIds), true);
        $users = array_values(array_filter($users, static fn (array $row): bool => !isset($systemIds[(int) $row['user_id']])));
        $courses = $this->courseRepository->getPickerRows($courseLetter, $portalId);

        return $this->response([
            'userLetter' => $userLetter,
            'courseLetter' => $courseLetter,
            'fields' => $fields,
            'users' => array_map(static fn (array $row): array => [
                'id' => (int) $row['user_id'],
                'label' => ($official ? (($row['official_code'] ?: '?').' - ') : '').$row['lastname'].' '.$row['firstname'].' ('.$row['username'].')',
            ], $users),
            'courses' => array_map(static fn (array $row): array => [
                'code' => $row['code'],
                'label' => '('.$row['visual_code'].') '.$row['title'],
            ], $courses),
        ]);
    }

    #[Route('/admin/course-enrollment-data', name: 'admin_course_enrollment_save', methods: ['POST'], priority: 10)]
    public function enroll(Request $request): JsonResponse
    {
        $portalId = $this->scope($request);
        if (0 !== api_get_session_id()) {
            return $this->response(['error' => 'Leave the course session before enrolling users.'], 409);
        }
        $ids = json_decode($request->request->getString('userIds', '[]'));
        $codes = json_decode($request->request->getString('courseCodes', '[]'));
        if (!\is_array($ids) || !array_is_list($ids) || [] === $ids || !\is_array($codes) || !array_is_list($codes) || [] === $codes) {
            return $this->response(['error' => $this->translator->trans('You must select at least one user and one course')], 400);
        }
        foreach ($ids as $id) {
            if (!\is_int($id) || $id <= 0) {
                throw new BadRequestHttpException('Invalid user selection.');
            }
        }
        foreach ($codes as $code) {
            if (!\is_string($code) || '' === $code || \strlen($code) > 40) {
                throw new BadRequestHttpException('Invalid course selection.');
            }
        }
        $ids = array_values(array_unique($ids));
        $codes = array_values(array_unique($codes));
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        // Serialize bulk enrollment requests across portals. Other enrollment entrypoints do not use this lock.
        $key = hash('sha256', 'chamilo:admin-course-enrollment:'.($mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams())));
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->response(['error' => 'Another course enrollment is in progress. Please try again later.'], 409);
        }

        try {
            // Validate the entire selection again on the server, regardless of the picker filters.
            $users = $this->em->createQueryBuilder()->select('DISTINCT u.id, u.username, u.status')
                ->from(User::class, 'u')->innerJoin(AccessUrlRelUser::class, 'up', 'WITH', 'up.user = u AND up.url = :portal')
                ->where('u.id IN (:ids) AND u.id <> 2 AND u.status NOT IN (:systemStatuses) AND u.active <> :deleted')
                ->setParameter('ids', $ids)->setParameter('portal', $portalId)
                ->setParameter('systemStatuses', [User::ANONYMOUS, User::ROLE_FALLBACK])->setParameter('deleted', User::SOFT_DELETED)
                ->getQuery()->getArrayResult()
            ;
            $courses = $this->em->createQueryBuilder()->select('DISTINCT c.id, c.code')
                ->from(Course::class, 'c')->innerJoin(AccessUrlRelCourse::class, 'cp', 'WITH', 'cp.course = c AND cp.url = :portal')
                ->where('c.code IN (:codes) AND c.deletedAt IS NULL')
                ->setParameter('codes', $codes)->setParameter('portal', $portalId)
                ->getQuery()->getArrayResult()
            ;
            if (\count($users) !== \count($ids) || \count($courses) !== \count($codes) || array_diff($codes, array_column($courses, 'code'))) {
                return $this->response(['error' => 'Invalid user or course selection.'], 404);
            }
            $eligible = array_values(array_filter($users, static fn (array $user): bool => DRH !== (int) $user['status']));
            $eligibleIds = array_map('intval', array_column($eligible, 'id'));
            foreach ($courses as $course) {
                if ([] !== $eligibleIds && $this->courseUserLimitHelper->wouldExceed((int) $course['id'], $eligibleIds)) {
                    return $this->response(['error' => $this->courseUserLimitHelper->getExceededMessage((int) $course['id'])], 409);
                }
            }
            // Keep the authenticated session: the legacy subscription lifecycle may write to it.
            $results = [];
            $stopped = false;
            foreach ($courses as $course) {
                foreach ($users as $user) {
                    $userId = (int) $user['id'];
                    $courseId = (int) $course['id'];
                    $row = ['user' => $user['username'], 'course' => $course['code']];
                    if (DRH === (int) $user['status']) {
                        $results[] = $row + ['status' => 'skipped', 'message' => $this->translator->trans('Human resources managers should not be registered to courses. The corresponding users you selected have not been subscribed.')];

                        continue;
                    }
                    if ($stopped) {
                        $results[] = $row + ['status' => 'skipped', 'message' => $this->translator->trans('Not processed. Check the course list before retrying.')];

                        continue;
                    }

                    try {
                        $already = (int) $this->em->createQueryBuilder()->select('COUNT(r.id)')->from(CourseRelUser::class, 'r')
                            ->where('IDENTITY(r.course) = :course AND IDENTITY(r.user) = :user AND r.relationType <> :rrhh')
                            ->setParameter('course', $courseId)->setParameter('user', $userId)->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
                            ->getQuery()->getSingleScalarResult()
                        ;
                        if ($already > 0) {
                            $results[] = $row + ['status' => 'existing', 'message' => $this->translator->trans('Already registered in course')];

                            continue;
                        }
                        $result = $this->courseSubscriptions->subscribe($userId, $courseId);
                        $results[] = $row + ['status' => $result->done ? 'enrolled' : 'error', 'message' => $result->message];
                    } catch (Throwable $exception) {
                        $this->logger->error('Bulk course enrollment failed.', ['exception' => $exception, 'courseId' => $courseId, 'userId' => $userId]);
                        $results[] = $row + ['status' => 'error', 'message' => $this->translator->trans('Enrollment failed. Check the course list before retrying.')];
                        // The subscription may have been persisted before an event or notification failed.
                        $stopped = true;
                    }
                }
            }

            return $this->response(['results' => $results]);
        } finally {
            if ($mysql) {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    private function scope(Request $request): int
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || null === $url || 1 !== $url->getActive() || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()) {
            throw $this->createAccessDeniedException();
        }

        return $url->getId();
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
