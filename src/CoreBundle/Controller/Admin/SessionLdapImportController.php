<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\LdapAuthenticatorHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\Ldap\LdapAuthenticator;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Ldap\Security\LdapUser;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/session-ldap-import-data', name: 'admin_session_ldap_import_')]
final class SessionLdapImportController extends AbstractController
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
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'options', methods: ['GET'], priority: 10)]
    public function options(Request $request): JsonResponse
    {
        $portal = $this->scope($request);

        return $this->reply(['enabled' => (bool) $this->authentication->getLdapConfig($portal)['enabled'], 'available' => \extension_loaded('ldap')]);
    }

    #[Route('/sessions', name: 'sessions', methods: ['GET'], priority: 10)]
    public function sessions(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $this->requireLdap($portal);
        $query = trim($request->query->getString('q'));
        if (mb_strlen($query) < 2 || mb_strlen($query) > 150) {
            return $this->reply(['items' => []]);
        }
        $sessions = $this->em->createQueryBuilder()->select('DISTINCT s')->from(Session::class, 's')
            ->innerJoin('s.urls', 'portal')->where('portal.url = :portal AND LOWER(s.title) LIKE :query')
            ->setParameter('portal', $portal->getId())->setParameter('query', '%'.mb_strtolower($query).'%')
            ->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')->setMaxResults(50)->getQuery()->getResult()
        ;
        $items = [];
        foreach ($sessions as $session) {
            if ($this->manageable($session, $portal)) {
                $items[] = ['id' => (int) $session->getId(), 'label' => $session->getTitle()];
            }
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/preview', name: 'preview', methods: ['POST'], priority: 10)]
    public function preview(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $this->requireLdap($portal);
        $payload = $this->payload($request);
        $this->session($payload['sessionId'], $portal);

        try {
            $rows = $this->directory->getSessionLearnersByOu($payload['ou']);
            $items = [];
            foreach ($rows as $row) {
                // Explicit allowlist: no LDAP Entry, passwords, DN or connection parameters.
                $items[] = ['username' => $row['username'], 'firstname' => $row['firstname'], 'lastname' => $row['lastname'], 'email' => $row['email']];
            }

            return $this->reply(['items' => $items]);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        } catch (Throwable) {
            $this->logger->warning('LDAP session import directory search failed.');

            return $this->reply(['error' => 'Unable to query the LDAP directory.'], 503);
        }
    }

    #[Route('/execute', name: 'execute', methods: ['POST'], priority: 10)]
    public function execute(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $this->requireLdap($portal);
        $payload = $this->payload($request);
        $session = $this->session($payload['sessionId'], $portal);
        $selected = $payload['usernames'] ?? null;
        if (!\is_array($selected) || !array_is_list($selected) || [] === $selected || \count($selected) > 200 || true !== ($payload['confirmed'] ?? false)) {
            throw new BadRequestHttpException('Invalid LDAP learner selection.');
        }
        foreach ($selected as $username) {
            if (!\is_string($username) || !preg_match('/^[^\x00-\x1F\x7F]{1,255}$/uD', $username) || trim($username) !== $username) {
                throw new BadRequestHttpException('Invalid LDAP learner selection.');
            }
        }
        if (\count(array_unique(array_map('mb_strtolower', $selected))) !== \count($selected)) {
            throw new BadRequestHttpException('Invalid LDAP learner selection.');
        }

        // Do not trust the preview or submitted profile fields. Read the same OU again.
        try {
            $rows = array_column($this->directory->getSessionLearnersByOu($payload['ou']), null, 'username');
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        } catch (Throwable) {
            $this->logger->warning('LDAP session import directory refresh failed.');

            return $this->reply(['error' => 'Unable to query the LDAP directory.'], 503);
        }
        foreach ($selected as $username) {
            if (!isset($rows[$username]) || $rows[$username]['username'] !== $username) {
                return $this->reply(['error' => 'Invalid LDAP learner selection.'], 422);
            }
        }
        $db = $this->em->getConnection();
        $mysql = $db->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $database = $mysql ? (string) $db->fetchOne('SELECT DATABASE()') : serialize($db->getParams());
        $key = hash('sha256', 'chamilo:session-enrollment:'.$database.':'.$session->getId());
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $locked = false;
        $transaction = false;

        try {
            $locked = $mysql ? 1 === (int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
            if (!$locked) {
                return $this->reply(['error' => 'Another session operation is in progress. Please try again later.'], 409);
            }
            $this->em->refresh($session);
            if (!$this->manageable($session, $portal)) {
                return $this->reply(['error' => 'Invalid LDAP learner selection.'], 403);
            }
            $db->beginTransaction();
            $transaction = true;
            $accounts = [];
            foreach ($selected as $username) {
                $matches = $this->users->findBy(['usernameCanonical' => $this->users->canonicalize($username)], null, 2);
                if (\count($matches) > 1) {
                    throw new InvalidArgumentException('Invalid LDAP learner selection.');
                }
                $existing = $matches[0] ?? null;
                if ($existing && ($existing->getUsername() !== $username || !$existing->isActive() || $existing->getLocked() || $existing->getExpired() || !$existing->isStudent()
                    || [] !== array_diff($existing->getRoles(), ['ROLE_STUDENT', 'ROLE_USER'])
                    || !$this->urls->isUrlActiveForUser($portal, $existing)
                    || null === $existing->getAuthSourceByAuthentication(UserAuthSource::LDAP, $portal))) {
                    throw new InvalidArgumentException('Invalid LDAP learner selection.');
                }
                if ($existing) {
                    foreach ($session->getUsers() as $relation) {
                        if ($relation->getUser()->getId() === $existing->getId() && Session::STUDENT !== $relation->getRelationType()) {
                            throw new InvalidArgumentException('Invalid LDAP learner selection.');
                        }
                    }
                }
                $accounts[$username] = $existing;
            }
            $created = 0;
            $enrolled = 0;
            $already = 0;
            foreach ($selected as $username) {
                $user = $accounts[$username];
                if (!$user) {
                    $ldapUser = new LdapUser($rows[$username]['entry'], $username, null, ['ROLE_STUDENT'], []);
                    $user = $this->authenticator->createUser($ldapUser, true);
                    ++$created;
                }
                if ($session->hasUserInSession($user, Session::STUDENT)) {
                    ++$already;

                    continue;
                }
                // Keep the legacy LDAP tool's session-only enrollment semantics.
                $session->addUserInSession(Session::STUDENT, $user);
                ++$enrolled;
            }
            $this->em->flush();
            $db->commit();
            $transaction = false;

            return $this->reply(['created' => $created, 'enrolled' => $enrolled, 'already' => $already]);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => 'Invalid LDAP learner selection.'], 422);
        } catch (Throwable) {
            // Do not log exception arguments, which may contain directory attributes.
            $this->logger->error('LDAP session import failed.');

            return $this->reply(['error' => 'Unable to import LDAP learners.'], 500);
        } finally {
            if ($transaction) {
                $db->rollBack();
                $this->em->clear();
            }
            if ($locked) {
                if ($mysql) {
                    $db->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
                } else {
                    $lock->release();
                }
            }
        }
    }

    private function payload(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (Throwable $e) {
            throw new BadRequestHttpException('Invalid LDAP learner selection.', $e);
        }
        $ou = $payload['ou'] ?? null;
        $id = $payload['sessionId'] ?? null;
        if (!\is_string($ou) || !preg_match('/^[^\x00-\x1F\x7F]{1,100}$/uD', $ou) || trim($ou) !== $ou || !\is_int($id) || $id <= 0) {
            throw new BadRequestHttpException('Invalid LDAP learner selection.');
        }

        return $payload;
    }

    private function requireLdap(AccessUrl $portal): void
    {
        if (!$this->authentication->getLdapConfig($portal)['enabled'] || !\extension_loaded('ldap')) {
            throw $this->createAccessDeniedException();
        }
    }

    private function session(int $id, AccessUrl $portal): Session
    {
        $session = $this->em->find(Session::class, $id);
        if (!$session instanceof Session || !$this->manageable($session, $portal)) {
            throw $this->createAccessDeniedException();
        }

        return $session;
    }

    private function manageable(Session $session, AccessUrl $portal): bool
    {
        if (1 !== $session->getUrls()->count() || $session->getUrls()->first()->getUrl()?->getId() !== $portal->getId() || !$this->sessionAccessHelper->canManageId((int) $session->getId())) {
            return false;
        }
        foreach ($session->getCourses() as $relation) {
            $course = $relation->getCourse();
            $found = false;
            foreach ($course->getUrls() as $url) {
                $found = $found || $url->getUrl()?->getId() === $portal->getId();
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    private function scope(Request $request): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()
        ) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
