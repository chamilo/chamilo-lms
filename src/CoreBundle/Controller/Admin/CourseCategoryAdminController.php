<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseCodeHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const COURSEMANAGER;

/** The administrative tree uses the same categories as the catalogue API. */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/course-category-data', name: 'admin_course_category_')]
final class CourseCategoryAdminController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CourseCategoryRepository $categories,
        private readonly AssetRepository $assets,
        private readonly AccessUrlHelper $accessUrls,
        private readonly SettingsManager $settings,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $url = $this->currentUrl();
        $parentId = $request->query->getInt('parent');
        $managed = $this->managedIds($url);
        $visible = $this->visibleIds($url);
        $parent = $parentId ? $this->category($parentId, $visible) : null;
        $rows = [];
        $items = $this->categories->findAllInAccessUrl((int) $url->getId(), $this->allowBase(), $parentId);
        usort($items, static fn (CourseCategory $a, CourseCategory $b): int => [$a->getTreePos(), $a->getId()] <=> [$b->getTreePos(), $b->getId()]);
        foreach ($items as $category) {
            $row = $this->row($category);
            $row['canEdit'] = \in_array($row['id'], $managed, true);
            $rows[] = $row;
        }
        $editable = array_values(array_filter($rows, static fn (array $row): bool => $row['canEdit']));
        $first = $editable[0]['id'] ?? null;
        $last = [] === $editable ? null : $editable[\count($editable) - 1]['id'];
        foreach ($rows as &$row) {
            $row['canMoveUp'] = $row['canEdit'] && $row['id'] !== $first;
            $row['canMoveDown'] = $row['canEdit'] && $row['id'] !== $last;
            $row['canDelete'] = $row['canEdit'] && $this->canDelete($url);
        }
        unset($row);

        return $this->response([
            'items' => $rows,
            'parent' => $parent ? $this->row($parent) : null,
            'canCreate' => !$parent || (\in_array($parentId, $managed, true) && 'TRUE' === $parent->getAuthCatChild()),
        ]);
    }

    #[Route('/form/{id}', name: 'form', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function form(int $id, Request $request): JsonResponse
    {
        $url = $this->currentUrl();
        $managed = $this->managedIds($url);
        $category = $id ? $this->category($id, $managed) : null;
        $parentId = $category ? (int) $category->getParent()?->getId() : $request->query->getInt('parent');
        if (!$category && $parentId) {
            $this->checkParent($parentId, $managed, null);
        }
        $excluded = $category ? $this->categories->findWithDescendantIds([$id]) : [];
        $parents = [];
        if ([] !== $managed) {
            foreach ($this->categories->findBy(['id' => $managed], ['title' => 'ASC']) as $parent) {
                if (\in_array((int) $parent->getId(), $excluded, true) || 'TRUE' !== $parent->getAuthCatChild()) {
                    continue;
                }
                $parents[] = ['value' => (int) $parent->getId(), 'label' => strip_tags($parent->getTitle()).' ('.$parent->getCode().')'];
            }
        }
        // Preserve a historical parent even if it is not currently selectable.
        if ($category && $category->getParent() && !\in_array($parentId, array_column($parents, 'value'), true)) {
            $parents[] = ['value' => $parentId, 'label' => \in_array($parentId, $this->visibleIds($url), true) ? strip_tags($category->getParent()->getTitle()).' ('.$category->getParent()->getCode().')' : '#'.$parentId];
        }

        return $this->response([
            'category' => $category ? $this->formState($category) : ['code' => '', 'title' => '', 'description' => '', 'parentId' => $parentId, 'authCourseChild' => 'TRUE'],
            'parents' => $parents,
            'htmlTitle' => 'true' === $this->settings->getSetting('editor.save_titles_as_html'),
            'pictureUrl' => $category?->getAsset() ? $this->assets->getAssetUrl($category->getAsset()) : null,
        ]);
    }

    #[Route('/save/{id}', name: 'save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        $url = $this->currentUrl();
        $managed = $this->managedIds($url);
        $category = $id ? $this->category($id, $managed) : new CourseCategory();
        $payload = $request->request->all();
        if ([] !== array_diff(array_keys($payload), ['code', 'title', 'description', 'parentId', 'authCourseChild', 'deletePicture']) || [] !== array_diff(array_keys($request->files->all()), ['picture'])) {
            throw new BadRequestHttpException('Invalid format');
        }
        foreach (['code', 'title', 'description', 'parentId', 'authCourseChild'] as $key) {
            if (!isset($payload[$key]) || !\is_string($payload[$key])) {
                throw new BadRequestHttpException('Invalid format');
            }
        }
        $parentValue = $payload['parentId'];
        if (!ctype_digit($parentValue) || !\in_array($payload['authCourseChild'], ['TRUE', 'FALSE'], true)) {
            throw new BadRequestHttpException('Invalid format');
        }
        $parentId = (int) $parentValue;
        $code = $id && $payload['code'] === $category->getCode() ? $category->getCode() : CourseCodeHelper::normalize(trim($payload['code']));
        $title = trim($payload['title']);
        $description = $payload['description'];
        $htmlTitle = 'true' === $this->settings->getSetting('editor.save_titles_as_html');
        if (!$id || $title !== $category->getTitle()) {
            $title = $htmlTitle ? Security::remove_XSS($title, COURSEMANAGER) : strip_tags($title);
        }
        if (!$id || $description !== (string) $category->getDescription()) {
            $description = Security::remove_XSS($description, COURSEMANAGER);
        }
        if ('' === $code || '' === trim(strip_tags($title))) {
            return $this->response(['error' => $this->translator->trans('Please enter a code and a name for the category')], 400);
        }
        $existing = $this->categories->findOneBy(['code' => $code]);
        if ($existing && (int) $existing->getId() !== $id) {
            return $this->response(['error' => $this->translator->trans('This code already exists')], 400);
        }
        $oldParent = $category->getParent();
        $parentChanged = $parentId !== (int) $oldParent?->getId();
        $parent = $parentChanged || !$id ? $this->checkParent($parentId, $managed, $id ?: null) : $oldParent;
        $file = $request->files->get('picture');
        if (isset($payload['deletePicture']) && !\in_array($payload['deletePicture'], ['0', '1'], true)) {
            throw new BadRequestHttpException('Invalid format');
        }
        $deletePicture = '1' === ($payload['deletePicture'] ?? '0');
        if (null !== $file) {
            if (!$file instanceof UploadedFile || $deletePicture || !$file->isValid() || $file->getSize() > 10 * 1024 * 1024
                || !\in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
                || !\in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                throw new BadRequestHttpException('Invalid format');
            }
            $dimensions = @getimagesize($file->getPathname());
            if (false === $dimensions || $dimensions[0] * $dimensions[1] > 40000000) {
                throw new BadRequestHttpException('Invalid format');
            }
        }
        $oldAsset = $category->getAsset();

        try {
            $this->em->wrapInTransaction(function () use ($id, $category, $url, $parent, $oldParent, $parentChanged, $code, $title, $description, $payload, $file, $deletePicture): void {
                if ($id) {
                    $this->em->lock($category, LockMode::PESSIMISTIC_WRITE);
                    $this->checkParentCycle((int) $category->getId(), $parent);
                } else {
                    $category->addUrl($url);
                    $category->setTreePos($this->nextPosition());
                }
                $category->setCode($code)->setTitle($title)->setDescription($description)->setParent($parent)->setAuthCourseChild($payload['authCourseChild']);
                if ($file instanceof UploadedFile) {
                    $asset = (new Asset())->setCategory(Asset::COURSE_CATEGORY)->setTitle($file->getClientOriginalName());
                    $asset->setFile($file);
                    $this->em->persist($asset);
                    $category->setAsset($asset);
                } elseif ($deletePicture) {
                    $category->setAsset(null);
                }
                $this->em->persist($category);
                $this->em->flush();
                if (!$id || $parentChanged) {
                    $this->refreshCounts($oldParent, $parent);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return $this->response(['error' => $this->translator->trans('This code already exists')], 400);
        }
        // The previous asset remains intact if the replacement fails to persist.
        if ($oldAsset && ($file || $deletePicture) && 0 === $this->categories->count(['asset' => $oldAsset])) {
            $this->assets->delete($oldAsset);
        }

        return $this->response(['id' => (int) $category->getId(), 'parentId' => (int) $category->getParent()?->getId()], $id ? 200 : 201);
    }

    #[Route('/move/{id}', name: 'move', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function move(int $id, Request $request): JsonResponse
    {
        $url = $this->currentUrl();
        $managed = $this->managedIds($url);
        $category = $this->category($id, $managed);
        $direction = $request->toArray()['direction'] ?? null;
        if (!\in_array($direction, ['up', 'down'], true)) {
            throw new BadRequestHttpException('Invalid format');
        }
        $this->em->wrapInTransaction(function () use ($category, $managed, $direction): void {
            $siblings = $this->categories->findBy(['parent' => $category->getParent()], ['treePos' => 'ASC', 'id' => 'ASC']);
            $allCount = \count($siblings);
            $siblings = array_values(array_filter($siblings, static fn (CourseCategory $item): bool => \in_array((int) $item->getId(), $managed, true)));
            $index = array_search($category, $siblings, true);
            $otherIndex = false === $index ? -1 : $index + ('up' === $direction ? -1 : 1);
            if (!isset($siblings[$otherIndex])) {
                throw new ConflictHttpException('up' === $direction ? 'Cannot move category up' : 'Cannot move category down');
            }
            foreach ($siblings as $sibling) {
                $this->em->lock($sibling, LockMode::PESSIMISTIC_WRITE);
            }
            // Keep the positions of siblings belonging to other portals intact.
            if ($allCount !== \count($siblings)) {
                $other = $siblings[$otherIndex];
                $position = (int) $category->getTreePos();
                $otherPosition = (int) $other->getTreePos();
                if ($position === $otherPosition) {
                    throw new ConflictHttpException('Invalid format');
                }
                $category->setTreePos($otherPosition);
                $other->setTreePos($position);

                return;
            }
            [$siblings[$index], $siblings[$otherIndex]] = [$siblings[$otherIndex], $siblings[$index]];
            foreach ($siblings as $position => $sibling) {
                $sibling->setTreePos($position + 1);
            }
        });

        return $this->response(['success' => true]);
    }

    #[Route('/delete/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function delete(int $id): JsonResponse
    {
        $url = $this->currentUrl();
        if (!$this->canDelete($url)) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        $managed = $this->managedIds($url);
        $category = $this->category($id, $managed);
        $parent = $category->getParent();
        $this->em->wrapInTransaction(function () use ($category, $parent, $managed): void {
            $this->em->lock($category, LockMode::PESSIMISTIC_WRITE);
            $this->em->remove($category);
            $this->em->flush();
            $this->refreshCounts($parent);
            $siblings = $this->categories->findBy(['parent' => $parent], ['treePos' => 'ASC', 'id' => 'ASC']);
            foreach ($siblings as $sibling) {
                if (!\in_array((int) $sibling->getId(), $managed, true)) {
                    return;
                }
            }
            foreach ($siblings as $position => $sibling) {
                $sibling->setTreePos($position + 1);
            }
        });

        return $this->response(['success' => true]);
    }

    #[Route('/export/{id}', name: 'export', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function export(int $id): JsonResponse|StreamedResponse
    {
        $url = $this->currentUrl();
        $category = $this->category($id, $this->managedIds($url));
        $titles = [];
        foreach ($category->getCourses() as $course) {
            if ($this->accessUrls->isMultiple()) {
                $belongs = false;
                foreach ($course->getUrls() as $relation) {
                    $belongs = $belongs || $url->getId() === $relation->getUrl()?->getId();
                }
                if (!$belongs) {
                    continue;
                }
            }
            // Prevent spreadsheet formula execution when opening the export.
            $title = $course->getTitle();
            $titles[] = preg_match('/^[\s]*[=+\-@]|^[\t\r\n]/', $title) ? "'".$title : $title;
        }
        if ([] === $titles) {
            return $this->response(['error' => $this->translator->trans('No course found in this category')], 404);
        }
        $filename = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $category->getCode());
        $header = $this->translator->trans('Course title');

        return new StreamedResponse(static function () use ($titles, $header): void {
            $stream = fopen('php://output', 'wb');
            if (false === $stream) {
                return;
            }
            fputcsv($stream, [$header], ',', '"', '');
            foreach ($titles as $title) {
                fputcsv($stream, [$title], ',', '"', '');
            }
            fclose($stream);
        }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.date('Ymd_His').'_'.$filename.'.csv"', 'Cache-Control' => 'private, no-store']);
    }

    private function currentUrl(): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if ($actor instanceof User && 1 === $actor->getActive() && $url instanceof AccessUrl && 1 === $url->getActive()) {
            foreach ($actor->getPortals() as $portal) {
                if ($url->getId() === $portal->getUrl()?->getId()) {
                    return $url;
                }
            }
        }

        throw new AccessDeniedHttpException('Not allowed');
    }

    private function allowBase(): bool
    {
        return 'true' === $this->settings->getSetting('course.allow_base_course_category');
    }

    /**
     * @return int[]
     */
    private function managedIds(AccessUrl $url): array
    {
        return $this->categories->findIdsInAccessUrlTree([(int) $url->getId()]);
    }

    /**
     * @return int[]
     */
    private function visibleIds(AccessUrl $url): array
    {
        return $this->categories->findIdsInAccessUrlTree($this->allowBase() ? [(int) $url->getId(), 1] : [(int) $url->getId()]);
    }

    private function canDelete(AccessUrl $url): bool
    {
        return !$this->accessUrls->isMultiple() || 1 === $url->getId();
    }

    /**
     * @param int[] $ids
     */
    private function category(int $id, array $ids): CourseCategory
    {
        if (!\in_array($id, $ids, true)) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        $category = $this->categories->find($id);
        if (!$category instanceof CourseCategory) {
            throw $this->createNotFoundException();
        }

        return $category;
    }

    /**
     * @param int[] $managed
     */
    private function checkParent(int $id, array $managed, ?int $categoryId): ?CourseCategory
    {
        if (!$id) {
            return null;
        }
        $parent = $this->category($id, $managed);
        if ('TRUE' !== $parent->getAuthCatChild()) {
            throw new AccessDeniedHttpException('Not allowed');
        }
        if ($categoryId) {
            $this->checkParentCycle($categoryId, $parent);
        }

        return $parent;
    }

    private function checkParentCycle(int $id, ?CourseCategory $parent): void
    {
        $seen = [$id];
        while ($parent) {
            $parentId = (int) $parent->getId();
            if (\in_array($parentId, $seen, true)) {
                throw new BadRequestHttpException('Invalid format');
            }
            $seen[] = $parentId;
            $parent = $parent->getParent();
        }
    }

    private function nextPosition(): int
    {
        return 1 + (int) $this->categories->createQueryBuilder('c')->select('MAX(c.treePos)')->getQuery()->getSingleScalarResult();
    }

    private function refreshCounts(?CourseCategory ...$parents): void
    {
        $seen = [];
        foreach ($parents as $parent) {
            while ($parent && !\in_array((int) $parent->getId(), $seen, true)) {
                $id = (int) $parent->getId();
                $seen[] = $id;
                $parent->setChildrenCount(\count($this->categories->findWithDescendantIds([$id])) - 1);
                $parent = $parent->getParent();
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formState(CourseCategory $category): array
    {
        return ['code' => $category->getCode(), 'title' => $category->getTitle(), 'description' => (string) $category->getDescription(), 'parentId' => (int) $category->getParent()?->getId(), 'authCourseChild' => 'FALSE' === $category->getAuthCourseChild() ? 'FALSE' : 'TRUE'];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(CourseCategory $category): array
    {
        return ['id' => (int) $category->getId(), 'title' => strip_tags($category->getTitle()), 'code' => $category->getCode(), 'parentId' => (int) $category->getParent()?->getId(), 'childrenCount' => (int) $category->getChildrenCount(), 'coursesCount' => $category->getCourses()->count()];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
