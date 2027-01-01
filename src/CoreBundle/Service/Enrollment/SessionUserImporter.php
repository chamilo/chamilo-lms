<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Admin\UserImportService;
use SensitiveParameter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates the learners of a file and subscribes them to a session and to all of its courses. An account that already
 * exists is only subscribed, when nobody else created it.
 *
 * It does not check who asks for it: that is up to the caller.
 */
final readonly class SessionUserImporter
{
    // The rest of the columns (role, courses, classes...) is only for the import of the administrators.
    private const array COLUMNS = ['LastName', 'FirstName', 'Email', 'UserName', 'Password', 'OfficialCode', 'PhoneNumber'];

    public function __construct(
        private UserImportService $userImport,
        private UserRepository $userRepository,
        private AccessUrlRepository $accessUrlRepository,
        private SessionSubscriptionWriter $sessionSubscriptions,
        private CourseUserLimitHelper $courseUserLimitHelper,
        private UserHelper $userHelper,
        private TranslatorInterface $translator,
    ) {}

    /**
     * With an error in any of the rows nothing is imported.
     *
     * @param list<array<string, string>> $rows
     *
     * @return array{errors: list<array{name: string, message: string}>, users: list<array{name: string, username: string, added: bool, messages: list<string>}>}
     */
    public function import(#[SensitiveParameter] array $rows, Session $session, AccessUrl $url, User $actor, bool $sendMail): array
    {
        $columns = array_flip(self::COLUMNS);
        $rows = array_map(static fn (array $row): array => array_intersect_key($row, $columns), $rows);
        $errors = $this->validate($rows);
        if ([] !== $errors) {
            return ['errors' => $errors, 'users' => []];
        }

        $rows = $this->userImport->prepare($this->renameRepeatedUsers($rows));
        $existing = [];
        foreach ($rows as $index => $row) {
            $user = $this->userRepository->findByUsernameCaseInsensitive($row['UserName']);
            if (null === $user) {
                continue;
            }
            if (!\in_array($user->getCreatorId(), [null, $actor->getId()], true)
                || !$this->accessUrlRepository->isUrlActiveForUser($url, $user)
            ) {
                $errors[] = $this->error($row, 'User is already registered by another tutor.');
            }
            $existing[$index] = $user;
        }
        $errors = $errors ?: $this->checkLimits($session, $existing, \count($rows) - \count($existing));
        if ([] !== $errors) {
            return ['errors' => $errors, 'users' => []];
        }

        $users = [];
        $ids = [];
        foreach ($rows as $index => $row) {
            if (isset($existing[$index])) {
                $ids[] = (int) $existing[$index]->getId();
                $users[] = [
                    'name' => $existing[$index]->getFullName(),
                    'username' => $existing[$index]->getUsername(),
                    'added' => true,
                    'messages' => [$this->translator->trans('User added into the session')],
                ];

                continue;
            }

            $result = $this->userImport->importRow($row, $url, $actor, false, $sendMail, false, []);
            $isCreated = null !== $result['userId'];
            if ($isCreated) {
                $ids[] = $result['userId'];
            }
            $users[] = [
                'name' => $result['name'],
                'username' => $result['username'],
                'added' => $isCreated,
                'messages' => [
                    ...array_map(
                        fn (string $message): string => $this->translator->trans($message),
                        $isCreated ? ['User created in portal', 'User added into the session'] : ['User not added.']
                    ),
                    ...('success' === $result['status'] ? [] : $result['messages']),
                ],
            ];
        }
        $this->subscribe($ids, $session);

        return ['errors' => [], 'users' => $users];
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return list<array{name: string, message: string}>
     */
    private function validate(array $rows): array
    {
        $required = ['LastName', 'FirstName'];
        if ($this->userImport->emailRequired()) {
            $required[] = 'Email';
        }

        $errors = [];
        foreach ($rows as $row) {
            foreach ($required as $column) {
                if ('' === trim($row[$column] ?? '')) {
                    $errors[] = $this->error($row, 'Required field', $column);
                }
            }
            if (\strlen(trim($row['UserName'] ?? '')) > User::USERNAME_MAX_LENGTH) {
                $errors[] = $this->error($row, 'This login is too long');
            }
        }

        return $errors;
    }

    /**
     * Two new users with the same username in the file: the second one gets a number at its end.
     *
     * @param list<array<string, string>> $rows
     *
     * @return list<array<string, string>>
     */
    private function renameRepeatedUsers(array $rows): array
    {
        $used = [];
        foreach ($rows as $index => $row) {
            $username = trim($row['UserName'] ?? '');
            if ('' === $username || null !== $this->userRepository->findByUsernameCaseInsensitive($username)) {
                continue;
            }
            $candidate = $username;
            for ($i = 1; isset($used[strtolower($candidate)]) || null !== $this->userRepository->findByUsernameCaseInsensitive($candidate); $i++) {
                $candidate = substr($username, 0, User::USERNAME_MAX_LENGTH - \strlen((string) $i)).$i;
            }
            $used[strtolower($candidate)] = true;
            $rows[$index]['UserName'] = $candidate;
        }

        return $rows;
    }

    /**
     * @param array<int, User> $existing
     *
     * @return list<array{name: string, message: string}>
     */
    private function checkLimits(Session $session, array $existing, int $newUsers): array
    {
        if ($this->userHelper->isPlatformAdmin()) {
            return [];
        }

        $ids = array_map(static fn (User $user): int => (int) $user->getId(), $existing);
        $errors = [];
        foreach ($session->getCourses() as $relation) {
            $course = $relation->getCourse();
            if ($this->courseUserLimitHelper->wouldExceed((int) $course->getId(), $ids, $newUsers)) {
                $errors[] = [
                    'name' => $course->getTitle(),
                    'message' => $this->courseUserLimitHelper->getExceededMessage((int) $course->getId()),
                ];
            }
        }

        return $errors;
    }

    /**
     * @param list<int> $userIds
     */
    private function subscribe(array $userIds, Session $session): void
    {
        $sessionId = (int) $session->getId();
        $courseIds = [];
        foreach ($session->getCourses() as $relation) {
            $courseIds[] = (int) $relation->getCourse()->getId();
        }
        $learners = [];
        foreach ($session->getStudentSubscriptions() as $subscription) {
            $learners[] = (int) $subscription->getUser()->getId();
        }

        $newLearners = array_diff(array_unique($userIds), $learners);
        if ([] !== $newLearners) {
            $this->sessionSubscriptions->subscribeStudents($sessionId, $newLearners);
        }
        // Those who already are in the session only get the courses that they miss, without another e-mail.
        foreach ($courseIds as $courseId) {
            $this->sessionSubscriptions->addStudentsToCourse(
                array_intersect($userIds, $learners),
                $courseId,
                $sessionId,
                $session->getVisibility() ?: Session::READ_ONLY
            );
        }
    }

    /**
     * @param array<string, string> $row
     *
     * @return array{name: string, message: string}
     */
    private function error(array $row, string $message, string $detail = ''): array
    {
        return [
            'name' => mb_substr(trim(($row['FirstName'] ?? '').' '.($row['LastName'] ?? '')), 0, 511),
            'message' => $this->translator->trans($message).('' === $detail ? '' : ': '.$detail),
        ];
    }
}
