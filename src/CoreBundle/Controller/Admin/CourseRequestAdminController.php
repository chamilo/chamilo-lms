<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use CourseManager;
use CourseRequestManager;
use DateTimeInterface;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The existing manager owns course creation and notification side effects. */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/course-request-data', name: 'admin_course_request_')]
final class CourseRequestAdminController extends AbstractController
{
    private const array SORTS = [
        'code' => 'cr.code',
        'title' => 'cr.title',
        'category' => 'cc.code',
        'trainer' => 'cr.tutorName',
        'date' => 'cr.requestDate',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly CourseCategoryRepository $categories,
        private readonly SettingsManager $settings,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $url = $this->currentUrl();
        if (!$this->enabled()) {
            return $this->response(['enabled' => false]);
        }
        $status = $this->status($request->query->getInt('status', COURSE_REQUEST_PENDING));
        $keyword = mb_substr(trim($request->query->getString('keyword')), 0, 250);
        $sort = self::SORTS[$request->query->getString('sort')] ?? self::SORTS['date'];
        $direction = 'asc' === $request->query->getString('direction') ? 'ASC' : 'DESC';
        $limit = min(100, max(1, $request->query->getInt('limit', 20)));
        $page = max(1, $request->query->getInt('page', 1));
        $counts = [0, 0, 0];
        foreach ($this->scoped($url)->select('cr.status AS status, COUNT(DISTINCT cr.id) AS total')->groupBy('cr.status')->getQuery()->getArrayResult() as $row) {
            if (isset($counts[(int) $row['status']])) {
                $counts[(int) $row['status']] = (int) $row['total'];
            }
        }
        $query = $this->scoped($url)->andWhere('cr.status = :status')->setParameter('status', $status);
        if ('' !== $keyword) {
            $query->andWhere('(cr.title LIKE :keyword OR cr.code LIKE :keyword OR cr.visualCode LIKE :keyword OR cr.tutorName LIKE :keyword)')
                ->setParameter('keyword', '%'.$keyword.'%')
            ;
        }
        $total = (int) (clone $query)->select('COUNT(DISTINCT cr.id)')->getQuery()->getSingleScalarResult();
        $page = min($page, max(1, (int) ceil($total / $limit)));
        $items = $query->select('DISTINCT cr.id AS id, cr.code AS code, cr.title AS title, cc.code AS category, cr.tutorName AS trainer, IDENTITY(cr.user) AS userId, cr.requestDate AS date, cr.info AS info')
            ->orderBy($sort, $direction)->addOrderBy('cr.id', 'DESC')
            ->setFirstResult(($page - 1) * $limit)->setMaxResults($limit)->getQuery()->getArrayResult()
        ;
        foreach ($items as &$item) {
            $item['id'] = (int) $item['id'];
            $item['userId'] = (int) $item['userId'];
            $item['date'] = api_get_local_time($item['date'] instanceof DateTimeInterface ? $item['date']->format('Y-m-d H:i:s') : (string) $item['date']);
            $item['info'] = (int) $item['info'];
        }
        unset($item);

        return $this->response(['enabled' => true, 'items' => $items, 'total' => $total, 'page' => $page, 'counts' => $counts, 'canDelete' => $this->canDelete($status)]);
    }

    #[Route('/{id}', name: 'detail', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function detail(int $id): JsonResponse
    {
        $url = $this->currentUrl();
        if (!$this->enabled()) {
            return $this->response(['enabled' => false]);
        }
        $item = $this->findRequest($url, $id);
        $categoryOptions = [['value' => 0, 'label' => '–']];
        $categoryIds = $this->categoryIds($url);
        foreach ($this->categories->findBy(['id' => $categoryIds], ['title' => 'ASC']) as $category) {
            $categoryOptions[] = ['value' => (int) $category->getId(), 'label' => $category->getTitle().' ('.$category->getCode().')'];
        }
        $languages = [];
        foreach (api_get_languages_with_platform_default() as $value => $label) {
            $languages[] = ['value' => $value, 'label' => $label];
        }
        // Historic requests may contain a language which is no longer available.
        if (!\in_array($item->getCourseLanguage(), array_column($languages, 'value'), true)) {
            $languages[] = ['value' => $item->getCourseLanguage(), 'label' => $item->getCourseLanguage()];
        }
        $categoryId = (int) $item->getCategory()?->getId();

        return $this->response([
            'enabled' => true,
            'item' => [
                'id' => (int) $item->getId(), 'status' => $item->getStatus(), 'info' => $item->getInfo(),
                'code' => $item->getCode(), 'title' => $item->getTitle(), 'trainer' => (string) $item->getTutorName(),
                'categoryId' => \in_array($categoryId, $categoryIds, true) ? $categoryId : ($categoryId > 0 ? -1 : 0),
                'language' => $item->getCourseLanguage(), 'description' => (string) $item->getDescription(),
                'objectives' => (string) $item->getObjetives(), 'audience' => (string) $item->getTargetAudience(),
                'demo' => (bool) $item->getExemplaryContent(),
            ],
            'categoryUnavailable' => $categoryId > 0 && !\in_array($categoryId, $categoryIds, true),
            'categories' => $categoryOptions,
            'languages' => $languages,
        ]);
    }

    #[Route('/action', name: 'action', methods: ['POST'], priority: 10)]
    public function action(Request $request): JsonResponse
    {
        $url = $this->currentUrl();
        if (!$this->enabled()) {
            throw $this->createAccessDeniedException();
        }
        $payload = $request->getPayload();
        $operation = $payload->getString('action');
        $status = $this->status($payload->getInt('status', -1));
        $ids = $payload->all('ids');
        if ([] === $ids || \count($ids) > 100 || ('delete' !== $operation && 1 !== \count($ids))) {
            throw new BadRequestHttpException('Invalid course request selection.');
        }
        foreach ($ids as &$id) {
            if ((!\is_int($id) && !\is_string($id)) || !ctype_digit((string) $id) || (int) $id <= 0) {
                throw new BadRequestHttpException('Invalid course request ID.');
            }
            $id = (int) $id;
        }
        unset($id);
        $ids = array_values(array_unique($ids));

        // Serialize the administrative workflow before re-reading state. On MySQL/MariaDB,
        // a database advisory lock also covers concurrent workers on different web servers.
        // Do not wrap course creation and external notifications in an ORM transaction.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $key = hash('sha256', 'chamilo:course-requests:'.($mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams())));
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->error('Another course request operation is in progress. Please refresh and try again.', 409);
        }

        try {
            $items = [];
            foreach ($ids as $id) {
                $item = $this->findRequest($url, $id);
                if ($status !== $item->getStatus() || !$this->allowed($item, $operation)) {
                    return $this->error('The course request you wanted to access has not been found or it does not exist.', 409);
                }
                $items[] = $item;
            }
            if ('delete' === $operation) {
                // Validate the full selection first; a failed validation never deletes a subset.
                foreach ($items as $item) {
                    $this->em->remove($item);
                }
                $this->em->flush();

                return $this->response(['message' => $this->translator->trans('The selected course requests have been deleted.')]);
            }
            $item = $items[0];
            $id = (int) $item->getId();
            if ($payload->getBoolean('edit')) {
                $categoryId = $payload->getInt('categoryId', -1);
                if ($categoryId < 0 || ($categoryId > 0 && !\in_array($categoryId, $this->categoryIds($url), true))) {
                    return $this->error('Invalid course category.', 400);
                }
                $category = $categoryId > 0 ? $this->em->find(CourseCategory::class, $categoryId) : null;
                if ($categoryId > 0 && !$category instanceof CourseCategory) {
                    return $this->error('Invalid course category.', 400);
                }
                $code = trim($payload->getString('code'));
                $title = trim(strip_tags($payload->getString('title')));
                $description = trim($payload->getString('description'));
                $objectives = trim($payload->getString('objectives'));
                $audience = trim($payload->getString('audience'));
                $language = trim($payload->getString('language'));
                if ('' === $code || mb_strlen($code) > 40 || '' === $title || mb_strlen($title) > 250
                    || '' === $description || '' === $objectives || '' === $audience
                    || max(mb_strlen($description), mb_strlen($objectives), mb_strlen($audience)) > 10000
                    || '' === $language || \strlen($language) > 20
                    || ($language !== $item->getCourseLanguage() && !isset(api_get_languages_with_platform_default()[$language]))
                ) {
                    return $this->error('Required field', 400);
                }
                if ($code !== $item->getCode()) {
                    $normalized = CourseManager::generate_course_code($code);
                    if ('' === $normalized || CourseRequestManager::course_code_exists($normalized)
                        || null !== $this->em->getRepository(CourseRequest::class)->findOneBy(['code' => $normalized])) {
                        return $this->error('This course code already exists, please choose another code.', 409);
                    }
                }
                // The manager accepts category codes and IDs, rejecting ambiguous numeric references.
                $requesterId = (int) $this->scoped($url)->select('IDENTITY(cr.user)')->andWhere('cr.id = :id')->setParameter('id', $id)->getQuery()->getSingleScalarResult();
                if (!CourseRequestManager::update_course_request($id, $code, $title, $description, $category?->getCode() ?? '', $language, $objectives, $audience, $requesterId, (int) $payload->getBoolean('demo'))) {
                    return $this->error('An error occurred', 400);
                }
            } elseif ('save' === $operation) {
                throw new BadRequestHttpException('Missing edit fields.');
            }
            if ('save' === $operation) {
                return $this->response(['message' => $this->translator->trans('Saved.')]);
            }
            $code = $item->getCode();
            if ('accept' === $operation) {
                $categoryId = (int) $item->getCategory()?->getId();
                if ($categoryId > 0 && !\in_array($categoryId, $this->categoryIds($url), true)) {
                    return $this->error('Invalid course category.', 400);
                }
                if (CourseManager::course_code_exists($code) || CourseManager::course_code_exists(CourseManager::generate_course_code($code))) {
                    return $this->error('This course code already exists, please choose another code.', 409);
                }
                $created = CourseRequestManager::accept_course_request($id);
                if (!$created) {
                    return $this->error('The course has not been created due to an internal error.', 409);
                }

                return $this->response(['message' => \sprintf($this->translator->trans('The course request %s has been accepted. A new course %s has been created.'), $code, $created), 'createdCode' => $created]);
            }
            $ok = 'reject' === $operation ? CourseRequestManager::reject_course_request($id) : CourseRequestManager::ask_for_additional_info($id);
            $message = 'reject' === $operation ? 'The course request %s has been rejected.' : 'Additional information about the course request %s has been asked.';

            return $ok ? $this->response(['message' => \sprintf($this->translator->trans($message), $code)]) : $this->error('An error occurred', 409);
        } finally {
            if ($mysql) {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    private function currentUrl(): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || 1 !== $actor->getActive() || !$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive()
            || !$actor->getPortals()->exists(static fn ($key, $portal): bool => $url->getId() === $portal->getUrl()?->getId())) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function enabled(): bool
    {
        return 'true' === $this->settings->getSetting('course.course_validation', true);
    }

    private function status(int $status): int
    {
        if (!\in_array($status, [COURSE_REQUEST_PENDING, COURSE_REQUEST_ACCEPTED, COURSE_REQUEST_REJECTED], true)) {
            throw new BadRequestHttpException('Invalid course request status.');
        }

        return $status;
    }

    private function scoped(AccessUrl $url): QueryBuilder
    {
        // CourseRequest has no origin portal; membership of the requester is the available scope.
        return $this->em->createQueryBuilder()->from(CourseRequest::class, 'cr')
            ->innerJoin('cr.user', 'u')->innerJoin('u.portals', 'portal')
            ->leftJoin('cr.category', 'cc')->where('IDENTITY(portal.url) = :urlId')
            ->setParameter('urlId', $url->getId())
        ;
    }

    private function findRequest(AccessUrl $url, int $id): CourseRequest
    {
        $item = $this->scoped($url)->select('cr')->andWhere('cr.id = :id')->setParameter('id', $id)->getQuery()->getOneOrNullResult();
        if (!$item instanceof CourseRequest) {
            throw $this->createNotFoundException();
        }

        return $item;
    }

    /**
     * @return list<int>
     */
    private function categoryIds(AccessUrl $url): array
    {
        // Match the teacher request form, which allows categories from the current and base URL.
        return $this->categories->findIdsInAccessUrlTree(array_values(array_unique([(int) $url->getId(), 1])));
    }

    private function canDelete(int $status): bool
    {
        return COURSE_REQUEST_PENDING !== $status || DELETE_ACTION_ENABLED;
    }

    private function allowed(CourseRequest $item, string $action): bool
    {
        $status = $item->getStatus();

        return match ($action) {
            'save' => true,
            'accept' => COURSE_REQUEST_ACCEPTED !== $status,
            'reject' => COURSE_REQUEST_PENDING === $status,
            'info' => COURSE_REQUEST_ACCEPTED !== $status && 0 === $item->getInfo(),
            'delete' => $this->canDelete($status),
            default => false,
        };
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return $this->response(['message' => $this->translator->trans($message)], $status);
    }
}
