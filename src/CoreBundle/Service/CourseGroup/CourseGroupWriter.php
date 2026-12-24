<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\CourseGroup;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Helpers\CourseGroupMembershipHelper;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Forum\ForumNotificationHelperTrait;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CGroupRelUsergroup;
use Chamilo\CourseBundle\Repository\CForumCategoryRepository;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Chamilo\CourseBundle\Repository\CGroupCategoryRepository;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use CourseManager;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ARRAY_FILTER_USE_KEY;
use const PHP_INT_MAX;

/**
 * Creates, changes and deletes the groups of a course and their categories.
 *
 * It does not check who asks for it: that is up to the caller.
 */
final class CourseGroupWriter
{
    use ForumNotificationHelperTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CGroupRepository $groupRepository,
        private readonly CGroupCategoryRepository $categoryRepository,
        private readonly CForumRepository $forumRepository,
        private readonly CForumCategoryRepository $forumCategoryRepository,
        private readonly UsergroupRepository $usergroupRepository,
        private readonly CourseGroupMembershipHelper $membership,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        // Read by ForumNotificationHelperTrait.
        private readonly CourseSettingPolicyManager $courseSettingPolicyManager,
    ) {}

    /**
     * Creates a group with the settings of its category, and its forum.
     *
     * @param int $places 0 for the capacity of the category, which also is the highest one it can have
     */
    public function createGroup(string $title, int $categoryId, int $places, Course $course, ?Session $session): CGroup
    {
        $category = $categoryId > 0 ? $this->categoryRepository->find($categoryId) : null;
        $group = (new CGroup())
            ->setTitle($title)
            ->setMaxStudent($places)
            ->setDocumentAccess(0)
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;
        if ($category instanceof CGroupCategory) {
            $categoryPlaces = (int) $category->getMaxStudent();
            $group
                ->setCategory($category)
                ->setMaxStudent(0 === $places || (0 !== $categoryPlaces && $places > $categoryPlaces) ? $categoryPlaces : $places)
                ->setDocState((int) $category->getDocState())
                ->setCalendarState((int) $category->getCalendarState())
                ->setWorkState((int) $category->getWorkState())
                ->setAnnouncementsState((int) $category->getAnnouncementsState())
                ->setForumState((int) $category->getForumState())
                ->setWikiState((int) $category->getWikiState())
                ->setChatState((int) $category->getChatState())
                ->setSelfRegistrationAllowed((bool) $category->getSelfRegAllowed())
                ->setSelfUnregistrationAllowed((bool) $category->getSelfUnregAllowed())
                ->setDocumentAccess($category->getDocumentAccess())
            ;
        }
        $this->groupRepository->create($group);
        $this->createForum($group, $course, $session);

        return $group;
    }

    /**
     * @param int $categoryId 0 to leave the group in its category
     */
    public function updateGroup(int $groupId, string $title, string $description, CourseGroupSettings $settings, int $categoryId = 0): void
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->update(CGroup::class, 'g')
            ->set('g.title', ':title')
            ->set('g.description', ':description')
            ->set('g.maxStudent', ':maxStudent')
            ->set('g.docState', ':docState')
            ->set('g.workState', ':workState')
            ->set('g.calendarState', ':calendarState')
            ->set('g.announcementsState', ':announcementsState')
            ->set('g.forumState', ':forumState')
            ->set('g.wikiState', ':wikiState')
            ->set('g.chatState', ':chatState')
            ->set('g.selfRegistrationAllowed', ':selfRegistrationAllowed')
            ->set('g.selfUnregistrationAllowed', ':selfUnregistrationAllowed')
            ->set('g.documentAccess', ':documentAccess')
            ->where('g.iid = :group')
            ->setParameter('title', $title)
            ->setParameter('description', $description)
            ->setParameter('maxStudent', $settings->maxStudent)
            ->setParameter('docState', $settings->docState)
            ->setParameter('workState', $settings->workState)
            ->setParameter('calendarState', $settings->calendarState)
            ->setParameter('announcementsState', $settings->announcementsState)
            ->setParameter('forumState', $settings->forumState)
            ->setParameter('wikiState', $settings->wikiState)
            ->setParameter('chatState', $settings->chatState)
            ->setParameter('selfRegistrationAllowed', $settings->selfRegistrationAllowed)
            ->setParameter('selfUnregistrationAllowed', $settings->selfUnregistrationAllowed)
            ->setParameter('documentAccess', $settings->documentAccess)
            ->setParameter('group', $groupId)
        ;
        if (!$this->areCategoriesAllowed()) {
            $qb->set('g.category', 'NULL');
        } elseif ($categoryId > 0 && null !== $this->categoryRepository->find($categoryId)) {
            $qb->set('g.category', ':category')->setParameter('category', $categoryId);
        }
        $qb->getQuery()->execute();

        $forumVisibility = $this->getForumVisibility($settings->forumState);
        if (null !== $forumVisibility) {
            $this->entityManager->createQueryBuilder()
                ->update(CForum::class, 'f')
                ->set('f.forumGroupPublicPrivate', ':visibility')
                ->where('f.forumOfGroup = :group')
                ->setParameter('visibility', $forumVisibility)
                ->setParameter('group', (string) $groupId)
                ->getQuery()
                ->execute()
            ;
        }
    }

    public function setVisible(CGroup $group, bool $visible): void
    {
        $group->setStatus($visible);
        $this->entityManager->persist($group);
        $this->entityManager->flush();
    }

    /**
     * Deletes the group and its forums.
     */
    public function deleteGroup(CGroup $group): void
    {
        $groupId = (int) $group->getIid();
        $this->membership->removeAllMembers($groupId);
        $this->membership->removeAllTutors($groupId);
        $this->entityManager->createQueryBuilder()
            ->delete(CForum::class, 'f')
            ->where('f.forumOfGroup = :group')
            ->setParameter('group', (string) $groupId)
            ->getQuery()
            ->execute()
        ;
        $this->entityManager->remove($group);
        $this->entityManager->flush();
    }

    /**
     * Adds the users of the course that are under the number of groups per user of the category or, for a group
     * without category, that are in no group yet.
     *
     * At most as many as the capacity of the group or, when it is lower, of its category.
     */
    public function fillGroup(CGroup $group, Course $course, ?Session $session): void
    {
        $courseId = (int) $course->getId();
        $category = $group->getCategory();
        $groupsPerUser = null === $category ? 1 : (int) $category->getGroupsPerUser();
        $capacities = array_filter([$group->getMaxStudent(), (int) $category?->getMaxStudent()]);
        $places = [] === $capacities ? PHP_INT_MAX : min($capacities);

        $userIds = [];
        foreach (CourseManager::get_user_list_from_course_code($course->getCode(), $session?->getId() ?? 0) as $user) {
            if (\count($userIds) >= $places) {
                break;
            }
            $userId = (int) $user['user_id'];
            if ($this->membership->canJoin($userId, $group, $courseId, false)
                && (CourseGroupMembershipHelper::NO_LIMIT === $groupsPerUser
                    || $this->membership->countGroupsOfUser($userId, (int) $category?->getIid()) < $groupsPerUser)
            ) {
                $userIds[] = $userId;
            }
        }
        $this->membership->addMembers($userIds, $group, $courseId);
    }

    /**
     * Shares out the active members of the group among new groups, in a category of their own.
     */
    public function createSubgroups(int $groupId, int $numberOfGroups, Course $course, ?Session $session): void
    {
        if ($numberOfGroups < 1) {
            return;
        }

        $category = $this->createCategory(
            $this->translator->trans('Subgroups'),
            '',
            new CourseGroupSettings(
                docState: CGroup::TOOL_PRIVATE,
                workState: CGroup::TOOL_PRIVATE,
                calendarState: CGroup::TOOL_NOT_AVAILABLE,
                announcementsState: CGroup::TOOL_NOT_AVAILABLE,
            ),
            1,
            $course,
            $session
        );
        $userIds = $this->entityManager->createQueryBuilder()
            ->select('u.id')
            ->from(CGroupRelUser::class, 'r')
            ->innerJoin('r.user', 'u')
            ->where('r.group = :group')
            ->andWhere('u.active <> :deleted')
            ->setParameter('group', $groupId)
            ->setParameter('deleted', User::SOFT_DELETED)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        $subgroups = [];
        for ($number = 1; $number <= $numberOfGroups; ++$number) {
            $subgroups[] = $this->createGroup(
                $this->translator->trans('Subgroup').' '.$number,
                (int) $category->getIid(),
                0,
                $course,
                $session
            );
        }
        foreach ($subgroups as $index => $subgroup) {
            $members = array_values(array_filter(
                $userIds,
                static fn (int $position): bool => $position % $numberOfGroups === $index,
                ARRAY_FILTER_USE_KEY
            ));
            if ([] === $members) {
                continue;
            }
            $this->membership->addMembers($members, $subgroup, (int) $course->getId());
            $this->entityManager->createQueryBuilder()
                ->update(CGroup::class, 'g')
                ->set('g.maxStudent', ':places')
                ->where('g.iid = :group')
                ->setParameter('places', \count($members))
                ->setParameter('group', $subgroup->getIid())
                ->getQuery()
                ->execute()
            ;
        }
    }

    /**
     * Creates a group with the users of each of these classes of the course. The groups do not follow the classes.
     *
     * @param array<int> $classIds
     *
     * @return list<int> ids of the groups
     */
    public function createGroupsFromClasses(int $categoryId, array $classIds, Course $course, ?Session $session): array
    {
        $groupIds = [];
        foreach ($this->usergroupRepository->findByCourse($course) as $class) {
            $classId = (int) $class->getId();
            if (\in_array($classId, $classIds, true)) {
                $group = $this->createGroup($class->getTitle(), $categoryId, 0, $course, $session);
                $this->membership->addMembers($this->getUserIdsOfClass($classId), $group, (int) $course->getId());
                $groupIds[] = (int) $group->getIid();
            }
        }

        return $groupIds;
    }

    /**
     * Same as createGroupsFromClasses(), with each group linked to its class. A class already linked to a group of
     * the category is skipped.
     *
     * @param array<int> $classIds
     *
     * @return list<int> ids of the links
     */
    public function createGroupsLinkedToClasses(int $categoryId, array $classIds, Course $course, ?Session $session): array
    {
        $classIds = array_filter($classIds, fn (int $classId): bool => !$this->isClassLinkedInCategory($classId, $categoryId));

        if ($this->areCategoriesAllowed() && null === $this->categoryRepository->find($categoryId)) {
            $categoryId = (int) $this->createCategory(
                $this->translator->trans('DefaultGroupCategory'),
                '',
                new CourseGroupSettings(),
                1,
                $course,
                $session
            )->getIid();
        }

        $linkIds = [];
        foreach ($classIds as $classId) {
            $class = $this->usergroupRepository->find($classId);
            if (null === $class) {
                continue;
            }
            $group = $this->createGroup($class->getTitle(), $categoryId, 0, $course, $session);
            $this->membership->addMembers($this->getUserIdsOfClass($classId), $group, (int) $course->getId());

            $link = (new CGroupRelUsergroup())
                ->setGroup($group)
                ->setUsergroup($class)
                ->setSession($session)
                ->setCourse($course)
                ->setReadyAutogroup(false)
            ;
            $this->entityManager->persist($link);
            $this->entityManager->flush();
            $linkIds[] = (int) $link->getId();
        }

        return $linkIds;
    }

    public function createCategory(
        string $title,
        string $description,
        CourseGroupSettings $settings,
        int $groupsPerUser,
        Course $course,
        ?Session $session
    ): CGroupCategory {
        $category = (new CGroupCategory())
            ->setTitle($title)
            ->setDescription($description)
            ->setMaxStudent($settings->maxStudent)
            ->setDocState((bool) $settings->docState)
            ->setCalendarState((bool) $settings->calendarState)
            ->setWorkState((bool) $settings->workState)
            ->setForumState((bool) $settings->forumState)
            ->setWikiState((bool) $settings->wikiState)
            ->setAnnouncementsState((bool) $settings->announcementsState)
            ->setChatState((bool) $settings->chatState)
            ->setSelfRegAllowed($settings->selfRegistrationAllowed)
            ->setSelfUnregAllowed($settings->selfUnregistrationAllowed)
            ->setDocumentAccess($settings->documentAccess)
            ->setGroupsPerUser($groupsPerUser)
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;
        $this->categoryRepository->create($category);

        return $category;
    }

    /**
     * Changes the category and gives its settings to all of its groups.
     */
    public function updateCategory(
        int $categoryId,
        string $title,
        string $description,
        CourseGroupSettings $settings,
        int $groupsPerUser,
        Course $course,
        ?Session $session
    ): void {
        $qb = $this->entityManager->createQueryBuilder()
            ->update(CGroupCategory::class, 'c')
            ->set('c.title', ':title')
            ->set('c.description', ':description')
            ->set('c.docState', ':docState')
            ->set('c.workState', ':workState')
            ->set('c.calendarState', ':calendarState')
            ->set('c.announcementsState', ':announcementsState')
            ->set('c.forumState', ':forumState')
            ->set('c.wikiState', ':wikiState')
            ->set('c.chatState', ':chatState')
            ->set('c.groupsPerUser', ':groupsPerUser')
            ->set('c.selfRegAllowed', ':selfRegAllowed')
            ->set('c.selfUnregAllowed', ':selfUnregAllowed')
            ->set('c.maxStudent', ':maxStudent')
            ->where('c.iid = :category')
            ->setParameter('title', $title)
            ->setParameter('description', $description)
            ->setParameter('docState', $settings->docState)
            ->setParameter('workState', $settings->workState)
            ->setParameter('calendarState', $settings->calendarState)
            ->setParameter('announcementsState', $settings->announcementsState)
            ->setParameter('forumState', $settings->forumState)
            ->setParameter('wikiState', $settings->wikiState)
            ->setParameter('chatState', $settings->chatState)
            ->setParameter('groupsPerUser', $groupsPerUser)
            ->setParameter('selfRegAllowed', $settings->selfRegistrationAllowed)
            ->setParameter('selfUnregAllowed', $settings->selfUnregistrationAllowed)
            ->setParameter('maxStudent', $settings->maxStudent)
            ->setParameter('category', $categoryId)
        ;
        if ('true' === $this->settingsManager->getSetting('document.group_category_document_access', true)) {
            $qb->set('c.documentAccess', ':documentAccess')->setParameter('documentAccess', $settings->documentAccess);
        }
        $qb->getQuery()->execute();

        // The query does not touch the entity, and a group created after this copies it.
        $category = $this->categoryRepository->find($categoryId);
        if (null !== $category) {
            $this->entityManager->refresh($category);
        }

        $groups = $this->groupRepository->findAllByCourse($course, $session, null, null, $categoryId)->getQuery()->getArrayResult();
        foreach ($groups as $group) {
            $this->updateGroup((int) $group['iid'], (string) $group['title'], (string) $group['description'], $settings, $categoryId);
        }
    }

    /**
     * Deletes the category and keeps its groups, without category.
     */
    public function deleteCategory(CGroupCategory $category): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(CGroup::class, 'g')
            ->set('g.category', 'NULL')
            ->where('g.category = :category')
            ->setParameter('category', $category->getIid())
            ->getQuery()
            ->execute()
        ;
        // The query does not touch the groups already loaded: with the deleted category in them, the next flush would
        // try to create it again.
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[CGroup::class] ?? [] as $group) {
            if ($group instanceof CGroup && $group->getCategory()?->getIid() === $category->getIid()) {
                $this->entityManager->refresh($group);
            }
        }
        $this->entityManager->remove($category);
        $this->entityManager->flush();
    }

    /**
     * Swaps the positions of the two categories in the course.
     */
    public function swapCategories(CGroupCategory $first, CGroupCategory $second, Course $course, ?Session $session): void
    {
        $firstLink = $first->getResourceNode()?->getResourceLinkByContext($course, $session);
        $secondLink = $second->getResourceNode()?->getResourceLinkByContext($course, $session);
        if (null === $firstLink || null === $secondLink) {
            return;
        }

        $position = $firstLink->getDisplayOrder();
        $firstLink->setDisplayOrder($secondLink->getDisplayOrder());
        $secondLink->setDisplayOrder($position);
        $this->entityManager->flush();
    }

    private function createForum(CGroup $group, Course $course, ?Session $session): void
    {
        $categoryTitle = $this->translator->trans('Group forums');
        $category = $this->forumCategoryRepository->findCourseResourceByTitle($categoryTitle, $course->getResourceNode(), $course);
        if (!$category instanceof CForumCategory) {
            $category = (new CForumCategory())
                ->setTitle($categoryTitle)
                ->setCatComment('')
                ->setParent($course)
                ->addCourseLink($course, $session)
            ;
            $this->forumCategoryRepository->create($category);
            Event::registerLog([
                'tool' => 'forum',
                'action' => 'new-forumcategory',
                'action_details' => 'forumcategory',
                'info' => $categoryTitle,
            ]);
        }

        $forum = (new CForum())
            ->setTitle($group->getTitle())
            ->setForumComment('')
            ->setForumCategory($category)
            ->setAllowAnonymous(0)
            ->setAllowEdit(0)
            ->setApprovalDirectPost('0')
            ->setAllowAttachments(1)
            ->setAllowNewThreads(1)
            ->setDefaultView((string) $this->settingsManager->getSetting('forum.default_forum_view', true))
            ->setForumOfGroup((string) $group->getIid())
            ->setForumGroupPublicPrivate($this->getForumVisibility($group->getForumState()) ?? 'public')
            ->setModerated(false)
            ->setParent($category)
            ->addCourseLink($course, $session)
        ;
        $this->forumRepository->create($forum);
        if ($this->subscribeUsersToForumNotifications($this->entityManager, $course, $session, $forum) > 0) {
            $this->entityManager->flush();
        }
        Event::registerLog([
            'tool' => 'forum',
            'tool_id' => $forum->getIid(),
            'action' => 'new-forum',
            'action_details' => 'forum',
            'info' => $group->getTitle(),
        ]);
    }

    private function getForumVisibility(int $state): ?string
    {
        return match ($state) {
            CGroup::TOOL_NOT_AVAILABLE => 'unavailable',
            CGroup::TOOL_PUBLIC => 'public',
            CGroup::TOOL_PRIVATE => 'private',
            default => null,
        };
    }

    private function areCategoriesAllowed(): bool
    {
        return 'true' === $this->settingsManager->getSetting('group.allow_group_categories', true);
    }

    private function isClassLinkedInCategory(int $classId, int $categoryId): bool
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(CGroupRelUsergroup::class, 'r')
            ->innerJoin('r.group', 'g')
            ->where('g.category = :category')
            ->andWhere('r.usergroup = :class')
            ->setParameter('category', $categoryId)
            ->setParameter('class', $classId)
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }

    /**
     * @return list<int>
     */
    private function getUserIdsOfClass(int $classId): array
    {
        return array_map('intval', $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(r.user)')
            ->from(UsergroupRelUser::class, 'r')
            ->where('r.usergroup = :class')
            ->setParameter('class', $classId)
            ->getQuery()
            ->getSingleColumnResult());
    }
}
