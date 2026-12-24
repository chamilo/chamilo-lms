<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\CourseGroup;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CourseGroupMembershipHelper;
use Chamilo\CoreBundle\Helpers\CourseMembershipHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Repository\CGroupCategoryRepository;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Exports the groups of a course and their categories to rows, and imports them.
 *
 * A row without group is a category. It does not check who asks for it: that is up to the caller.
 */
final class CourseGroupExchange
{
    private const array COLUMNS = [
        'category',
        'group',
        'description',
        'announcements_state',
        'calendar_state',
        'chat_state',
        'doc_state',
        'forum_state',
        'work_state',
        'wiki_state',
        'max_student',
        'self_reg_allowed',
        'self_unreg_allowed',
        'groups_per_user',
    ];
    private const array USER_COLUMNS = ['students', 'tutors'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CGroupRepository $groupRepository,
        private readonly CGroupCategoryRepository $categoryRepository,
        private readonly UserRepository $userRepository,
        private readonly CourseGroupWriter $writer,
        private readonly CourseGroupMembershipHelper $membership,
        private readonly CourseMembershipHelper $courseMembership,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @param CGroup|null $group     null for all the groups of the course
     * @param bool        $withUsers true to add the users of the groups, and to leave out the categories
     *
     * @return list<list<mixed>> the first row has the names of the columns
     */
    public function export(Course $course, ?Session $session, ?CGroup $group = null, bool $withUsers = false): array
    {
        $rows = [$withUsers ? [...self::COLUMNS, ...self::USER_COLUMNS] : self::COLUMNS];
        if (null === $group && !$withUsers) {
            foreach ($this->getCategories($course, $session) as $category) {
                $rows[] = [
                    $category->getTitle(),
                    null,
                    $category->getDescription(),
                    ...$this->toCells($this->getCategorySettings($category)),
                    $category->getGroupsPerUser(),
                ];
            }
        }

        $groups = null === $group ? $this->getGroups($course, $session) : [$group];
        foreach ($groups as $item) {
            $row = [
                $item->getCategory()?->getTitle(),
                $item->getTitle(),
                $item->getDescription(),
                ...$this->toCells($this->getGroupSettings($item)),
                null,
            ];
            if ($withUsers) {
                $row[] = $this->getUsernames($item, CGroupRelUser::class);
                $row[] = $this->getUsernames($item, CGroupRelTutor::class);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Creates the categories and the groups, or changes those with the same title.
     *
     * A column that the rows do not have keeps its value, or takes the one of the category in a new group.
     *
     * @param array<array<string, string|null>> $rows          values by the name of their column
     * @param bool                              $deleteMissing true to delete what the rows do not mention
     *
     * @return array<string, mixed> titles by "added", "updated" or "deleted" and by "category" or "group", and the
     *                              messages under "error"
     *
     * @throws InvalidArgumentException when no row has a category nor a group: nothing changes
     */
    public function import(array $rows, bool $deleteMissing, Course $course, ?Session $session): array
    {
        $rows = array_filter($rows, fn (array $row): bool => '' !== $this->read($row, 'category').$this->read($row, 'group'));
        if ([] === $rows) {
            throw new InvalidArgumentException('The CSV file is empty or invalid.');
        }
        $categories = [];
        foreach ($this->getCategories($course, $session) as $category) {
            $categories[$category->getTitle()] ??= $category;
        }
        if ([] === $categories) {
            return ['error' => [$this->translator->trans('Create a category')]];
        }
        $defaultCategory = reset($categories);
        $groups = [];
        foreach ($this->getGroups($course, $session) as $group) {
            $groups[$group->getTitle()] ??= $group;
        }

        $result = [];
        $found = [];
        // The categories go first: they give their settings to their groups, that can have others in their own row.
        foreach ($rows as $row) {
            $title = $this->read($row, 'category');
            if ('' !== $this->read($row, 'group')) {
                continue;
            }
            $isNew = !isset($categories[$title]);
            $categories[$title] = $this->saveCategory($categories[$title] ?? null, $title, $row, $course, $session);
            $found[] = $categories[$title];
            $result[$isNew ? 'added' : 'updated']['category'][] = $title;
        }
        foreach ($rows as $row) {
            $title = $this->read($row, 'group');
            if ('' === $title) {
                continue;
            }
            $category = $categories[$this->read($row, 'category')] ?? ($groups[$title] ?? null)?->getCategory() ?? $defaultCategory;
            $isNew = !isset($groups[$title]);
            $groups[$title] = $this->saveGroup($groups[$title] ?? null, $title, $category, $row, $course, $session);
            array_push($found, $category, $groups[$title]);
            $result[$isNew ? 'added' : 'updated']['group'][] = $title;

            foreach ($this->addUsers($groups[$title], $row, $course, $session) as $message) {
                $result['error'][] = $message;
            }
        }

        return $deleteMissing ? array_merge($result, $this->deleteMissing($found, $course, $session)) : $result;
    }

    /**
     * @param array<string, string|null> $row
     */
    private function read(array $row, string $column): string
    {
        return trim((string) ($row[$column] ?? ''));
    }

    /**
     * @param array<string, string|null> $row
     */
    private function saveCategory(
        ?CGroupCategory $category,
        string $title,
        array $row,
        Course $course,
        ?Session $session
    ): CGroupCategory {
        $current = null === $category ? new CourseGroupSettings() : $this->getCategorySettings($category);
        $settings = $this->readSettings($row, $current);
        $groupsPerUser = $this->read($row, 'groups_per_user');
        $groupsPerUser = '' === $groupsPerUser ? $category?->getGroupsPerUser() ?? 1 : max(0, (int) $groupsPerUser);
        if (null === $category) {
            return $this->writer->createCategory($title, (string) ($row['description'] ?? ''), $settings, $groupsPerUser, $course, $session);
        }

        $this->writer->updateCategory(
            (int) $category->getIid(),
            $title,
            (string) ($row['description'] ?? $category->getDescription()),
            $settings,
            $groupsPerUser,
            $course,
            $session
        );

        return $category;
    }

    /**
     * @param array<string, string|null> $row
     */
    private function saveGroup(
        ?CGroup $group,
        string $title,
        CGroupCategory $category,
        array $row,
        Course $course,
        ?Session $session
    ): CGroup {
        $group ??= $this->writer->createGroup($title, (int) $category->getIid(), 0, $course, $session);
        // The writer changes the groups with queries.
        $this->entityManager->refresh($group);
        $this->writer->updateGroup(
            (int) $group->getIid(),
            $title,
            (string) ($row['description'] ?? $group->getDescription()),
            $this->readSettings($row, $this->getGroupSettings($group)),
            (int) $category->getIid()
        );
        $this->entityManager->refresh($group);

        return $group;
    }

    /**
     * @param array<string, string|null> $row
     *
     * @return list<string> messages about the users who are not in the course
     */
    private function addUsers(CGroup $group, array $row, Course $course, ?Session $session): array
    {
        $messages = [];
        $userIds = [];
        $labels = [
            'students' => 'Student %s is no subscribed to this course',
            'tutors' => 'Tutor %s is no subscribed to this course',
        ];
        foreach ($labels as $column => $label) {
            $userIds[$column] = [];
            foreach (array_filter(array_map('trim', explode(',', $this->read($row, $column)))) as $username) {
                $user = $this->userRepository->findOneBy(['username' => $username]);
                if (!$user instanceof User) {
                    continue;
                }
                if ($this->courseMembership->isSubscribed((int) $user->getId(), $course, (int) $session?->getId())) {
                    $userIds[$column][] = (int) $user->getId();
                } else {
                    $messages[] = \sprintf($this->translator->trans($label), $this->nameConventionHelper->getCompleteName($user));
                }
            }
        }
        $this->membership->addMembers($userIds['students'], $group, (int) $course->getId());
        $this->membership->addTutors($userIds['tutors'], $group, (int) $course->getId());

        return $messages;
    }

    /**
     * @param list<CGroup|CGroupCategory> $found what the rows mention
     *
     * @return array<string, array<string, list<string>>>
     */
    private function deleteMissing(array $found, Course $course, ?Session $session): array
    {
        $deleted = [];
        foreach ($this->getGroups($course, $session) as $group) {
            if (!\in_array($group, $found, true)) {
                $deleted['group'][] = $group->getTitle();
                $this->writer->deleteGroup($group);
            }
        }
        foreach ($this->getCategories($course, $session) as $category) {
            if (!\in_array($category, $found, true)) {
                $deleted['category'][] = $category->getTitle();
                $this->writer->deleteCategory($category);
            }
        }

        return [] === $deleted ? [] : ['deleted' => $deleted];
    }

    /**
     * @param array<string, string|null> $row
     */
    private function readSettings(array $row, CourseGroupSettings $current): CourseGroupSettings
    {
        $number = fn (string $column, int $value): int => '' === $this->read($row, $column)
            ? $value
            : max(0, (int) $this->read($row, $column));
        $state = static fn (string $column, int $value): int => min(CGroup::TOOL_PRIVATE, $number($column, $value));

        return new CourseGroupSettings(
            docState: $state('doc_state', $current->docState),
            workState: $state('work_state', $current->workState),
            calendarState: $state('calendar_state', $current->calendarState),
            announcementsState: min(
                CGroup::TOOL_PRIVATE_BETWEEN_USERS,
                $number('announcements_state', $current->announcementsState)
            ),
            forumState: $state('forum_state', $current->forumState),
            wikiState: $state('wiki_state', $current->wikiState),
            chatState: $state('chat_state', $current->chatState),
            selfRegistrationAllowed: $number('self_reg_allowed', (int) $current->selfRegistrationAllowed) > 0,
            selfUnregistrationAllowed: $number('self_unreg_allowed', (int) $current->selfUnregistrationAllowed) > 0,
            maxStudent: $number('max_student', $current->maxStudent),
            documentAccess: $current->documentAccess,
        );
    }

    /**
     * @return list<int> values of the columns between the description and the groups per user
     */
    private function toCells(CourseGroupSettings $settings): array
    {
        return [
            $settings->announcementsState,
            $settings->calendarState,
            $settings->chatState,
            $settings->docState,
            $settings->forumState,
            $settings->workState,
            $settings->wikiState,
            $settings->maxStudent,
            (int) $settings->selfRegistrationAllowed,
            (int) $settings->selfUnregistrationAllowed,
        ];
    }

    private function getCategorySettings(CGroupCategory $category): CourseGroupSettings
    {
        return new CourseGroupSettings(
            docState: $category->getDocState(),
            workState: $category->getWorkState(),
            calendarState: $category->getCalendarState(),
            announcementsState: $category->getAnnouncementsState(),
            forumState: $category->getForumState(),
            wikiState: $category->getWikiState(),
            chatState: $category->getChatState(),
            selfRegistrationAllowed: $category->getSelfRegAllowed(),
            selfUnregistrationAllowed: $category->getSelfUnregAllowed(),
            maxStudent: $category->getMaxStudent(),
            documentAccess: $category->getDocumentAccess(),
        );
    }

    private function getGroupSettings(CGroup $group): CourseGroupSettings
    {
        return new CourseGroupSettings(
            docState: $group->getDocState(),
            workState: $group->getWorkState(),
            calendarState: $group->getCalendarState(),
            announcementsState: $group->getAnnouncementsState(),
            forumState: $group->getForumState(),
            wikiState: $group->getWikiState(),
            chatState: $group->getChatState(),
            selfRegistrationAllowed: $group->getSelfRegistrationAllowed(),
            selfUnregistrationAllowed: $group->getSelfUnregistrationAllowed(),
            maxStudent: $group->getMaxStudent(),
            documentAccess: $group->getDocumentAccess(),
        );
    }

    /**
     * @param class-string<CGroupRelTutor|CGroupRelUser> $relation
     */
    private function getUsernames(CGroup $group, string $relation): string
    {
        return implode(',', $this->entityManager->createQueryBuilder()
            ->select('u.username')
            ->from($relation, 'r')
            ->innerJoin('r.user', 'u')
            ->where('r.group = :group')
            ->setParameter('group', (int) $group->getIid())
            ->orderBy('u.username')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * @return list<CGroupCategory> those of the session, or of the course itself, in the order set by the teacher
     */
    private function getCategories(Course $course, ?Session $session): array
    {
        return $this->categoryRepository->getResourcesByCourse($course, $session, null, null, true, true)->getQuery()->getResult();
    }

    /**
     * @return list<CGroup> those of the session, or of the course itself
     */
    private function getGroups(Course $course, ?Session $session): array
    {
        return $this->groupRepository->getResourcesByCourse($course, $session)->getQuery()->getResult();
    }
}
