<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\SessionManagerApiScope;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

/** Authorize and bind the exact accounts reviewed before performing irreversible changes. */
final readonly class UserAnonymizeImportService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private AccessUrlRepository $urls,
        private AccessUrlScopeHelper $scope,
        private SessionManagerApiScope $sessionScope,
        private UserAnonymizationHelper $anonymization,
    ) {}

    /**
     * @param list<array{line: int, username: string, duplicate: bool}> $rows
     *
     * @return list<array{line: int, username: string, status: string, message: string, targetId: ?int, sessionIds: list<int>, sessionsSkipped: int}>
     */
    public function prepare(array $rows, User $actor, AccessUrl $url, bool $admin): array
    {
        $entries = [];
        $seen = [];
        foreach ($rows as $row) {
            $entry = [
                'line' => $row['line'],
                'username' => $row['username'],
                'status' => 'excluded',
                'message' => 'User not found or access denied.',
                'targetId' => null,
                'sessionIds' => [],
                'sessionsSkipped' => 0,
            ];
            if ($row['duplicate']) {
                $entry['message'] = 'Duplicate';
                $entries[] = $entry;

                continue;
            }
            $target = $this->users->findOneBy(['username' => $row['username']]);
            if ($target instanceof User && $target->getUsername() === $row['username'] && $this->canTarget($target, $actor, $url, $admin)) {
                $id = (int) $target->getId();
                if (isset($seen[$id])) {
                    $entry['message'] = 'Duplicate';
                } elseif (self::isProtected($target, $actor)) {
                    $entry['message'] = 'Protected account.';
                } else {
                    $entry['status'] = 'eligible';
                    $entry['message'] = '';
                    $entry['targetId'] = $id;
                    foreach ($target->getSessionsAsStudent() as $session) {
                        if (!$session instanceof Session || null === $session->getId() || !$this->inCurrentPortal($session, $url)) {
                            continue;
                        }
                        if ($this->canRename($session, $target, $url)) {
                            $entry['sessionIds'][] = $session->getId();
                        } else {
                            ++$entry['sessionsSkipped'];
                        }
                    }
                    $entry['sessionIds'] = array_values(array_unique($entry['sessionIds']));
                }
                $seen[$id] = true;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    public static function isProtected(User $target, User $actor): bool
    {
        return $target->getId() === $actor->getId()
            || $target->isAdmin()
            || $target->isSuperAdmin()
            || $target->isSessionAdmin()
            || $target->isHRM()
            || $target->hasRole('ROLE_ANONYMOUS')
            || \in_array($target->getStatus(), [User::ANONYMOUS, User::ROLE_FALLBACK], true)
            || User::SOFT_DELETED === $target->getActive()
            || (1 === preg_match('/^anon[0-9a-f]{13}[0-9]\.[0-9]{8}$/D', $target->getUsername()) && $target->getEmail() === $target->getUsername().'@example.com');
    }

    private function canTarget(User $target, User $actor, AccessUrl $url, bool $admin): bool
    {
        if (null === $target->getId() || !$this->urls->isUrlActiveForUser($url, $target) || !$this->scope->canEditUser($actor, $target)) {
            return false;
        }
        // Account fields are global, not per-portal. A portal admin may not erase
        // a user registered on a different portal. Global admins need full scope.
        foreach ($target->getPortals() as $portal) {
            $id = $portal->getUrl()?->getId();
            if (null === $id || ($id !== $url->getId() && (!$actor->isSuperAdmin() || !$this->scope->isUrlManaged($actor, $id)))) {
                return false;
            }
        }
        if ($admin) {
            return true;
        }
        // A delegated session manager may only act on learners of managed sessions,
        // never on an unrelated account or a learner shared with unmanaged sessions.
        if (!$target->isStudent() || CourseRelUser::STUDENT !== $target->getStatus() || $target->getSessionsRelUser()->isEmpty()) {
            return false;
        }
        $managed = $this->sessionScope->getSessionIds($actor);
        foreach ($target->getSessionsRelUser() as $relation) {
            if (Session::STUDENT !== $relation->getRelationType() || !\in_array($relation->getSession()?->getId(), $managed, true)) {
                return false;
            }
        }

        return true;
    }

    private function inCurrentPortal(Session $session, AccessUrl $url): bool
    {
        foreach ($session->getUrls() as $relation) {
            if ($relation->getUrl()?->getId() === $url->getId()) {
                return true;
            }
        }

        return false;
    }

    private function canRename(Session $session, User $target, AccessUrl $url): bool
    {
        // Count all relations, including coaches and users of other portals. Do
        // not rename shared sessions just because a filtered learner count is one.
        if (1 !== $session->getUrls()->count() || !$this->inCurrentPortal($session, $url) || 1 !== $session->getUsers()->count()) {
            return false;
        }
        $relation = $session->getUsers()->first();

        return false !== $relation && $relation->getUser()->getId() === $target->getId() && Session::STUDENT === $relation->getRelationType();
    }

    /**
     * @param array{line: int, username: string, status: string, message: string, targetId: ?int, sessionIds: list<int>, sessionsSkipped: int} $entry
     *
     * @return array{line: int, username: string, status: string, message: string, sessionsRenamed: int, sessionsSkipped: int}
     */
    public function execute(array $entry, User $actor, AccessUrl $url, bool $admin, bool $renameSessions): array
    {
        $result = [
            'line' => $entry['line'],
            'username' => $entry['username'],
            'status' => 'error',
            'message' => 'The user has changed since the import started.',
            'sessionsRenamed' => 0,
            'sessionsSkipped' => 0,
        ];
        $id = $entry['targetId'];
        if (null === $id) {
            return $result;
        }

        // The database changes are grouped per user, not per upload. A failure
        // may still have affected illustration storage: the caller stops on uncertainty.
        return $this->entityManager->wrapInTransaction(function () use ($entry, $actor, $url, $admin, $renameSessions, $id, $result): array {
            $target = $this->entityManager->find(User::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (!$target instanceof User || $target->getUsername() !== $entry['username'] || self::isProtected($target, $actor) || !$this->canTarget($target, $actor, $url, $admin)) {
                return $result;
            }
            if (!$this->anonymization->anonymize($target, actorId: (int) $actor->getId())) {
                throw new RuntimeException('User anonymization did not complete.');
            }
            $result['status'] = 'success';
            $result['message'] = 'Done';
            if ($renameSessions) {
                $result['sessionsSkipped'] = $entry['sessionsSkipped'];
                foreach ($entry['sessionIds'] as $sessionId) {
                    // Recheck eligibility in the UPDATE itself. No user-supplied
                    // IDs or titles enter this statement; all values are bound.
                    $affected = $this->entityManager->getConnection()->executeStatement(
                        'UPDATE session SET title = :title WHERE id = :id
                         AND (SELECT COUNT(*) FROM session_rel_user WHERE session_id = :id) = 1
                         AND EXISTS (SELECT 1 FROM session_rel_user WHERE session_id = :id AND user_id = :userId AND relation_type = :student)
                         AND (SELECT COUNT(*) FROM access_url_rel_session WHERE session_id = :id) = 1
                         AND EXISTS (SELECT 1 FROM access_url_rel_session WHERE session_id = :id AND access_url_id = :urlId)',
                        ['title' => uniqid('anon_session', true), 'id' => $sessionId, 'userId' => $id, 'student' => Session::STUDENT, 'urlId' => $url->getId()],
                    );
                    if (1 === (int) $affected) {
                        ++$result['sessionsRenamed'];
                    } else {
                        ++$result['sessionsSkipped'];
                    }
                }
            }

            return $result;
        });
    }
}
