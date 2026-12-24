<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Helpers\UserHelper;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Event;

/**
 * Creates, edits and deletes the categories of the sessions.
 *
 * It does not check who asks for it, nor the dates: that is up to the caller.
 */
final class SessionCategoryWriter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserHelper $userHelper,
    ) {}

    public function create(AccessUrl $url, string $title, DateTime $startDate, ?DateTime $endDate = null): SessionCategory
    {
        $category = (new SessionCategory())
            ->setUrl($url)
            ->setTitle($title)
            ->setDateStart($startDate)
            ->setDateEnd($endDate)
        ;
        $this->entityManager->persist($category);
        $this->entityManager->flush();
        $this->log(LOG_SESSION_CATEGORY_CREATE, (string) $category->getId());

        return $category;
    }

    public function update(SessionCategory $category, string $title, DateTime $startDate, ?DateTime $endDate = null): void
    {
        $category->setTitle($title)->setDateStart($startDate)->setDateEnd($endDate);
        $this->entityManager->flush();
    }

    /**
     * Deletes the categories. Their sessions stay, without a category.
     *
     * @param array<int, int> $categoryIds
     */
    public function delete(array $categoryIds): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(Session::class, 's')
            ->set('s.category', 'NULL')
            ->where('s.category IN (:categories)')
            ->setParameter('categories', $categoryIds)
            ->getQuery()
            ->execute()
        ;
        $this->entityManager->createQueryBuilder()
            ->delete(SessionCategory::class, 'c')
            ->where('c.id IN (:categories)')
            ->setParameter('categories', $categoryIds)
            ->getQuery()
            ->execute()
        ;
        $this->log(LOG_SESSION_CATEGORY_DELETE, implode(', ', $categoryIds));
    }

    private function log(string $event, string $value): void
    {
        Event::addEvent($event, LOG_SESSION_CATEGORY_ID, $value, null, $this->userHelper->getCurrentId());
    }
}
