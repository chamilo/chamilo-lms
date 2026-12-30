<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class AdminGradebookAccess
{
    public function __construct(
        private EntityManagerInterface $em,
        private AccessUrlHelper $urls,
        private Security $security,
        private SettingsManager $settings,
    ) {}

    public function admin(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->isActive() || !$this->security->isGranted('ROLE_ADMIN')
            || !\in_array($this->settings->getSetting('gradebook.gradebook_dependency', true), [true, 'true'], true)) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    public function portal(): int
    {
        return $this->urls->getCurrent()?->getId() ?: throw new AccessDeniedHttpException();
    }

    public function categories(): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('g', 'c', 's')
            ->from(GradebookCategory::class, 'g')
            ->innerJoin('g.course', 'c')
            ->innerJoin('c.urls', 'cu', 'WITH', 'IDENTITY(cu.url) = :portal')
            ->leftJoin('g.session', 's')
            ->leftJoin('s.urls', 'su', 'WITH', 'IDENTITY(su.url) = :portal')
            ->where('c.deletedAt IS NULL')
            ->andWhere('g.session IS NULL OR su.id IS NOT NULL')
            ->setParameter('portal', $this->portal())
        ;
    }

    public function category(int $id, bool $lock = false): GradebookCategory
    {
        $query = $this->categories()->andWhere('g.id = :id')->setParameter('id', $id)->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query->getOneOrNullResult() ?? throw new NotFoundHttpException();
    }

    public function courses(): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('c')->from(Course::class, 'c')
            ->innerJoin('c.urls', 'cu', 'WITH', 'IDENTITY(cu.url) = :portal')
            ->where('c.deletedAt IS NULL')->setParameter('portal', $this->portal())
        ;
    }

    public function courseOptions(array $ids, bool $strict = true): array
    {
        if (!$ids) {
            return [];
        }

        $courses = $this->courses()->andWhere('c.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
        $options = [];
        foreach ($courses as $course) {
            $options[$course->getId()] = self::option($course);
        }
        if ($strict && \count($options) !== \count($ids)) {
            throw new ConflictHttpException('A dependency is unavailable.');
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($options[$id])) {
                $ordered[] = $options[$id];
            }
        }

        return $ordered;
    }

    public static function option(Course $course): array
    {
        return ['id' => $course->getId(), 'name' => $course->getTitleAndCode()];
    }

    public static function row(GradebookCategory $category): array
    {
        return [
            'id' => $category->getId(),
            'title' => $category->getTitle(),
            'course' => self::option($category->getCourse()),
            'session' => $category->getSession()?->getTitle() ?? '',
            'weight' => $category->getWeight(),
            'minimum' => $category->getMinimumToValidate() ?? 0,
            'required' => $category->getGradeBooksToValidateInDependence() ?? 0,
        ];
    }
}
