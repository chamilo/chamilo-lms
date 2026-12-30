<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\LdapAuthenticatorHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\Ldap\LdapAuthenticator;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Security\LdapUser;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const COURSE_RELATION_TYPE_RRHH;
use const PHP_SESSION_ACTIVE;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/ldap-import-data', name: 'admin_ldap_import_')]
final class LdapImportController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly AuthenticationConfigHelper $authentication,
        private readonly LdapAuthenticatorHelper $directory,
        private readonly LdapAuthenticator $authenticator,
        private readonly UserRepository $users,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly CourseUserLimitHelper $courseUserLimitHelper,
        private readonly CourseSubscriptionWriter $courseSubscriptions,
        private readonly CidReqHelper $cidReqHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'options', methods: ['GET'], priority: 10)]
    public function options(Request $request): JsonResponse
    {
        $portal = $this->scope($request);

        return $this->reply([
            'enabled' => (bool) $this->authentication->getLdapConfig($portal)['enabled'],
            'available' => \extension_loaded('ldap'),
            'westernNameOrder' => $this->nameConventionHelper->isFirstNameFirst(),
        ]);
    }

    #[Route('/courses', name: 'courses', methods: ['GET'], priority: 10)]
    public function courses(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $this->requireLdap($portal);
        $query = trim($request->query->getString('q'));
        if (mb_strlen($query) < 2 || mb_strlen($query) > 150) {
            return $this->reply(['items' => []]);
        }
        $rows = $this->em->createQueryBuilder()
            ->select('DISTINCT c.id, c.title, c.code, c.visualCode')
            ->from(Course::class, 'c')
            ->innerJoin(AccessUrlRelCourse::class, 'cp', 'WITH', 'cp.course = c AND cp.url = :portal')
            ->where('c.deletedAt IS NULL AND (LOWER(c.title) LIKE :query OR LOWER(c.code) LIKE :query OR LOWER(c.visualCode) LIKE :query)')
            ->setParameter('portal', (int) $portal->getId())
            ->setParameter('query', '%'.mb_strtolower($query).'%')
            ->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')
            ->setMaxResults(50)->getQuery()->getArrayResult()
        ;

        return $this->reply(['items' => array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'label' => '('.($row['visualCode'] ?: $row['code']).') '.$row['title'],
        ], $rows)]);
    }

    #[Route('/{mode}/preview', name: 'preview', requirements: ['mode' => 'platform|course'], methods: ['POST'], priority: 10)]
    public function preview(Request $request, string $mode): JsonResponse
    {
        $portal = $this->scope($request);
        $this->requireLdap($portal);
        $payload = $this->payload($request, $mode);
        if ('course' === $mode) {
            $this->course($payload['courseId'], $portal);
        }
        // This read-only operation no longer needs the session before the LDAP query.
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        try {
            $rows = $this->directoryRows($mode, $payload);
            $items = [];
            foreach ($rows as $row) {
                $account = $this->account($row['username'], $portal, $mode);
                if ('platform' === $mode && false !== $account && !$this->authenticator->canImportAdministrativeEntry($row['entry'], $account)) {
                    $account = false;
                }
                // Never serialize the LDAP Entry, credentials, DN or local account details.
                $items[] = [
                    'username' => $row['username'],
                    'firstname' => $row['firstname'],
                    'lastname' => $row['lastname'],
                    'email' => $row['email'],
                    'status' => false === $account ? 'blocked' : (null === $account ? 'new' : ('platform' === $mode ? 'update' : 'existing')),
                ];
            }

            return $this->reply(['items' => $items]);
        } catch (Throwable $e) {
            return $this->directoryFailure($e);
        }
    }

    #[Route('/{mode}/execute', name: 'execute', requirements: ['mode' => 'platform|course'], methods: ['POST'], priority: 10)]
    public function execute(Request $request, string $mode): JsonResponse
    {
        $portal = $this->scope($request);
        $this->requireLdap($portal);
        $payload = $this->payload($request, $mode);
        $course = 'course' === $mode ? $this->course($payload['courseId'], $portal) : null;
        $selected = $payload['usernames'];
        if ([] === $selected || !$payload['confirmed']) {
            throw new BadRequestHttpException('Invalid LDAP user selection.');
        }

        try {
            // Re-query the same search or OU: submitted identifiers are not trusted profile data.
            $rows = array_column($this->directoryRows($mode, $payload), null, 'username');
        } catch (Throwable $e) {
            return $this->directoryFailure($e);
        }
        foreach ($selected as $username) {
            if (!isset($rows[$username]) || $rows[$username]['username'] !== $username) {
                return $this->reply(['error' => 'Invalid LDAP user selection.'], 422);
            }
        }

        $db = $this->em->getConnection();
        $mysql = $db->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        // Use the existing administrative course enrollment lock for both imports.
        $key = hash('sha256', 'chamilo:admin-course-enrollment:'.($mysql ? (string) $db->fetchOne('SELECT DATABASE()') : serialize($db->getParams())));
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->reply(['error' => 'Another course enrollment is in progress. Please try again later.'], 409);
        }

        try {
            // Validate the complete selection before the first write.
            if ($course) {
                $this->em->refresh($course);
                if (!$this->courseInPortal($course, $portal)) {
                    throw $this->createAccessDeniedException();
                }
            }
            $accounts = [];
            foreach ($selected as $username) {
                $account = $this->account($username, $portal, $mode);
                if (false === $account || ('platform' === $mode && !$this->authenticator->canImportAdministrativeEntry($rows[$username]['entry'], $account))) {
                    return $this->reply(['error' => 'Invalid LDAP user selection.'], 422);
                }
                $accounts[$username] = $account;
            }
            $results = [];
            $stopped = false;
            foreach ($selected as $username) {
                $row = ['username' => $username, 'account' => 'unchanged', 'enrollment' => 'unchanged', 'message' => ''];
                if ($stopped) {
                    $results[] = array_replace($row, ['account' => 'skipped', 'message' => 'Not processed']);

                    continue;
                }
                $user = $accounts[$username];
                $transaction = false;

                try {
                    if ($course && $user && $this->alreadyEnrolled($course, $user)) {
                        $results[] = array_replace($row, ['enrollment' => 'existing']);

                        continue;
                    }
                    if ($course) {
                        $courseId = (int) $course->getId();
                        $limit = $this->courseUserLimitHelper->getLimit($courseId);
                        if (($user && $this->courseUserLimitHelper->wouldExceed($courseId, [(int) $user->getId()]))
                            || (!$user && $limit > 0 && $this->courseUserLimitHelper->countStudents($courseId) >= $limit)) {
                            $results[] = array_replace($row, ['enrollment' => 'error', 'message' => $this->courseUserLimitHelper->getExceededMessage($courseId)]);

                            continue;
                        }
                    }
                    if (!$user || 'platform' === $mode) {
                        $isNew = null === $user;
                        $db->beginTransaction();
                        $transaction = true;
                        $ldapUser = new LdapUser($rows[$username]['entry'], $username, null, ['ROLE_STUDENT'], []);
                        $user = 'platform' === $mode
                            ? $this->authenticator->createUser($ldapUser, false, (int) $user?->getId())
                            : $this->authenticator->createUser($ldapUser, true);
                        $db->commit();
                        $transaction = false;
                        $row['account'] = $isNew ? 'created' : 'updated';
                    }
                    if ($course) {
                        // Keep the existing enrollment lifecycle, limits, events and configured notifications.
                        $result = $this->courseSubscriptions->subscribe((int) $user->getId(), (int) $course->getId());
                        $row['enrollment'] = $result->done ? 'enrolled' : 'error';
                        $row['message'] = $result->message;
                    }
                } catch (Throwable) {
                    if ($transaction) {
                        $db->rollBack();
                        $this->em->clear();
                        $row['account'] = 'error';
                    } elseif ($course) {
                        $row['enrollment'] = 'error';
                    } else {
                        $row['account'] = 'error';
                    }
                    // No exception payload: directory data or credentials can occur in exception arguments.
                    $this->logger->error('Administrative LDAP import failed.');
                    $row['message'] = 'LDAP import failed. Check the user or course list before retrying.';
                    $stopped = true;
                }
                $results[] = $row;
            }

            return $this->reply(['results' => $results]);
        } finally {
            if ($mysql) {
                $db->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    /**
     * @return array{username: string, firstname: string, lastname: string, type: string, ou: string, courseId: int, usernames: list<string>, confirmed: bool}
     */
    private function payload(Request $request, string $mode): array
    {
        try {
            $data = $request->toArray();
        } catch (Throwable) {
            throw new BadRequestHttpException('Invalid LDAP user selection.');
        }
        $filters = [];
        foreach (['username', 'firstname', 'lastname', 'ou'] as $field) {
            $value = $data[$field] ?? '';
            if (!\is_string($value) || !preg_match('/^[^\x00-\x1F\x7F]{0,100}$/uD', $value)) {
                throw new BadRequestHttpException('Invalid LDAP user selection.');
            }
            $filters[$field] = trim($value);
        }
        $type = $data['type'] ?? 'all';
        $courseId = $data['courseId'] ?? 0;
        $selected = $data['usernames'] ?? [];
        if (!\is_string($type) || !\in_array($type, ['all', 'employee', 'student'], true) || !\is_int($courseId)
            || ('course' === $mode && ($courseId <= 0 || '' === $filters['ou']))
            || !\is_array($selected) || !array_is_list($selected) || \count($selected) > 200) {
            throw new BadRequestHttpException('Invalid LDAP user selection.');
        }
        foreach ($selected as $username) {
            if (!\is_string($username) || !preg_match('/^[^\x00-\x1F\x7F]{1,100}$/uD', $username) || trim($username) !== $username) {
                throw new BadRequestHttpException('Invalid LDAP user selection.');
            }
        }
        if (\count(array_unique(array_map('mb_strtolower', $selected))) !== \count($selected)) {
            throw new BadRequestHttpException('Invalid LDAP user selection.');
        }

        return [
            'username' => $filters['username'], 'firstname' => $filters['firstname'], 'lastname' => $filters['lastname'],
            'type' => $type, 'ou' => $filters['ou'], 'courseId' => $courseId, 'usernames' => $selected,
            'confirmed' => true === ($data['confirmed'] ?? false),
        ];
    }

    /**
     * @return list<array{username: string, firstname: string, lastname: string, email: string, entry: Entry}>
     */
    private function directoryRows(string $mode, array $payload): array
    {
        return 'platform' === $mode
            ? $this->directory->searchAdministrativeUsers([
                'username' => $payload['username'], 'firstname' => $payload['firstname'], 'lastname' => $payload['lastname'], 'type' => $payload['type'],
            ])
            : $this->directory->getAdministrativeLearnersByOu($payload['ou']);
    }

    private function account(string $username, AccessUrl $portal, string $mode): false|User|null
    {
        if (mb_strlen($username) > User::USERNAME_MAX_LENGTH) {
            return false;
        }
        $matches = $this->users->findBy(['usernameCanonical' => $this->users->canonicalize($username)], null, 2);
        if ([] === $matches) {
            return $this->users->isUsernameAvailable($username) ? null : false;
        }
        $user = $matches[0];
        if (1 !== \count($matches) || $user->getUsername() !== $username
            || \in_array($user->getStatus(), [User::ANONYMOUS, User::ROLE_FALLBACK], true) || !$this->urls->isUrlActiveForUser($portal, $user)
            || null === $user->getAuthSourceByAuthentication(UserAuthSource::LDAP, $portal)) {
            return false;
        }
        if ('platform' === $mode) {
            return $this->authenticator->canRefreshAdministrativeUser($user, $portal) ? $user : false;
        }

        return $user->isActive() && !$user->getLocked() && !$user->getExpired() && $user->isStudent()
            && [] === array_diff($user->getRoles(), ['ROLE_STUDENT', 'ROLE_USER']) ? $user : false;
    }

    private function alreadyEnrolled(Course $course, User $user): bool
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(r.id)')->from(CourseRelUser::class, 'r')
            ->where('IDENTITY(r.course) = :course AND IDENTITY(r.user) = :user AND r.relationType <> :rrhh')
            ->setParameter('course', (int) $course->getId())->setParameter('user', (int) $user->getId())
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)->getQuery()->getSingleScalarResult() > 0
        ;
    }

    private function course(int $id, AccessUrl $portal): Course
    {
        $course = $this->em->find(Course::class, $id);
        if (!$course instanceof Course || !$this->courseInPortal($course, $portal)) {
            throw $this->createAccessDeniedException();
        }

        return $course;
    }

    private function courseInPortal(Course $course, AccessUrl $portal): bool
    {
        if (null !== $course->getDeletedAt()) {
            return false;
        }
        foreach ($course->getUrls() as $relation) {
            if ($relation->getUrl()?->getId() === $portal->getId()) {
                return true;
            }
        }

        return false;
    }

    private function requireLdap(AccessUrl $portal): void
    {
        if (!$this->authentication->getLdapConfig($portal)['enabled'] || !\extension_loaded('ldap')) {
            throw $this->createAccessDeniedException();
        }
    }

    private function scope(Request $request): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || $actor->getLocked() || $actor->getExpired()
            || !$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function directoryFailure(Throwable $e): JsonResponse
    {
        if ($e instanceof InvalidArgumentException && \in_array($e->getMessage(), [
            'Too many LDAP users. Refine your search.', 'Too many LDAP users. Select a smaller organizational unit.',
            'Invalid LDAP attribute mapping.', 'Invalid LDAP user identifier.', 'Duplicate LDAP user identifier.',
        ], true)) {
            return $this->reply(['error' => $e->getMessage()], 422);
        }
        $this->logger->warning('Administrative LDAP directory search failed.');

        return $this->reply(['error' => 'Unable to query the LDAP directory.'], 503);
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
