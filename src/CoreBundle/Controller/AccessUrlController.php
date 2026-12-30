<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use ApiPlatform\Metadata\IriConverterInterface;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Generator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;

/**
 * CSV import/export of user<->URL and course<->URL relations, and per-URL auth-source assignment.
 *
 * importUsers()/removeUsers() (and the same pair for courses) genuinely move a user between portals, so they require
 * ROLE_GLOBAL_ADMIN (previously plain ROLE_ADMIN, a materially weaker bar than the rest of the
 * Multi URLs feature for the same kind of action) and every target access_url is checked against
 * AccessUrlScopeHelper — a subtree admin may only act on a URL they manage, an unrestricted admin
 * (registered in the topmost URL of a tree) may act on any of them, unchanged.
 *
 * The auth-sources/* actions stay plain ROLE_ADMIN (an auth source identifies an authentication
 * mechanism, not a URL/portal identity), but they do carry their own scope check: changing a
 * user's auth sources on a URL can lock that user out of password login entirely (or add an SSO
 * source an attacker's identity provider controls), so each call requires the caller to manage the
 * requested access_url and every target user to actually belong to it. A ROLE_GLOBAL_ADMIN goes
 * through AccessUrlScopeHelper::isUrlManaged() (unrestricted/subtree); a plain ROLE_ADMIN is
 * confined to the access URL currently serving the request — AccessUrlScopeHelper's unrestricted
 * check only looks at root-URL registration, not at the role, so it must never be used to expand a
 * plain admin's reach.
 */
#[Route('/access-url')]
class AccessUrlController extends AbstractController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlScopeHelper $accessUrlScope,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlRepository $accessUrlRepository,
    ) {}

    private function currentUser(): User
    {
        $user = $this->userHelper->getCurrent();
        if (null === $user) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * A ROLE_GLOBAL_ADMIN may manage the access URL's auth sources anywhere in the URL(s) they
     * manage (AccessUrlScopeHelper, unrestricted or subtree). A plain ROLE_ADMIN never reaches
     * that helper's unrestricted/subtree logic here -- it is confined to the access URL currently
     * serving the request, AND must actually be registered and active on it: the "current" URL
     * is resolved from the client-controlled Host header, so matching the target against it
     * alone does not prove the actor belongs there at all.
     */
    private function assertAccessUrlInAuthSourcesScope(User $actor, AccessUrl $accessUrl): void
    {
        $targetUrlId = (int) $accessUrl->getId();

        if ($this->isGranted('ROLE_GLOBAL_ADMIN')) {
            if (!$this->accessUrlScope->isUrlManaged($actor, $targetUrlId)) {
                throw $this->createAccessDeniedException();
            }

            return;
        }

        if ($targetUrlId !== $this->accessUrlHelper->getCurrentId()
            || !$this->accessUrlRepository->isUrlActiveForUser($accessUrl, $actor)
        ) {
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * The target user must actually belong to the requested access URL, and the actor must be
     * allowed to edit that user at all (same object check as UserVoter::EDIT).
     */
    private function assertUserInAuthSourcesScope(User $actor, User $target, AccessUrl $accessUrl): void
    {
        if (!$accessUrl->hasUser($target) || !$this->accessUrlScope->canEditUser($actor, $target)) {
            throw $this->createAccessDeniedException();
        }
    }

    #[IsGranted('ROLE_GLOBAL_ADMIN')]
    #[Route('/users/import', name: 'chamilo_core_access_url_users_import', methods: ['GET', 'POST'])]
    public function importUsers(Request $request): Response
    {
        $report = [];
        $currentUser = $this->currentUser();

        if ($request->isMethod('POST') && $request->files->has('csv_file')) {
            $file = $request->files->get('csv_file')->getPathname();
            $handle = fopen($file, 'r');
            $lineNumber = 0;

            while (($data = fgetcsv($handle, 1000, ',')) !== false) {
                $lineNumber++;

                if (1 === $lineNumber && 'username' === strtolower(trim($data[0]))) {
                    continue; // Skip header
                }

                if (\count($data) < 2) {
                    $report[] = $this->formatReport('alert-circle', 'Line %s: invalid format. Two columns expected.', [$lineNumber]);

                    continue;
                }

                [$username, $url] = array_map('trim', $data);

                if (!$username || !$url) {
                    $report[] = $this->formatReport('alert-circle', 'Line %s: missing username or URL.', [$lineNumber]);

                    continue;
                }

                // Normalize URL
                if (!str_starts_with($url, 'http')) {
                    $url = 'https://'.$url;
                }
                if (!str_ends_with($url, '/')) {
                    $url .= '/';
                }

                $user = $this->em->getRepository(User::class)->findOneBy(['username' => $username]);
                if (!$user) {
                    $report[] = $this->formatReport('close-circle', "Line %s: user '%s' not found.", [$lineNumber, $username]);

                    continue;
                }

                $accessUrl = $this->em->getRepository(AccessUrl::class)->findOneBy(['url' => $url]);
                // Same message whether the URL doesn't exist or simply isn't managed by the
                // caller -- a subtree admin should not learn that a foreign URL exists.
                if (!$accessUrl || !$this->accessUrlScope->isUrlManaged($currentUser, (int) $accessUrl->getId())) {
                    $report[] = $this->formatReport('close-circle', "Line %s: URL '%s' not found.", [$lineNumber, $url]);

                    continue;
                }

                if ($accessUrl->hasUser($user)) {
                    $report[] = $this->formatReport('information-outline', "Line %s: user '%s' is already assigned to '%s'.", [$lineNumber, $username, $url]);
                } else {
                    $accessUrl->addUser($user);
                    $this->em->persist($accessUrl);

                    $firstAuthSource = $user->getAuthSources()->first();
                    if ($firstAuthSource && 0 === $user->getAuthSourcesByUrl($accessUrl)->count()) {
                        $user->addAuthSourceByAuthentication($firstAuthSource->getAuthentication(), $accessUrl);
                    }

                    $report[] = $this->formatReport('check-circle', "Line %s: user '%s' successfully assigned to '%s'.", [$lineNumber, $username, $url]);
                }
            }

            fclose($handle);
            $this->em->flush();
        }

        return $this->render('@ChamiloCore/AccessUrl/import_users.html.twig', [
            'report' => $report,
            'title' => $this->translator->trans('Assign users to URLs from CSV'),
        ]);
    }

    #[IsGranted('ROLE_GLOBAL_ADMIN')]
    #[Route('/users/remove', name: 'chamilo_core_access_url_users_remove', methods: ['GET', 'POST'])]
    public function removeUsers(Request $request): Response
    {
        $report = [];
        $currentUser = $this->currentUser();

        if ($request->isMethod('POST') && $request->files->has('csv_file')) {
            $file = $request->files->get('csv_file')->getPathname();
            $handle = fopen($file, 'r');
            $lineNumber = 0;

            while (($data = fgetcsv($handle, 1000, ',')) !== false) {
                $lineNumber++;

                if (1 === $lineNumber && 'username' === strtolower(trim($data[0]))) {
                    continue; // Skip header
                }

                [$username, $url] = array_map('trim', $data);

                if (!$username || !$url) {
                    $report[] = $this->formatReport('alert-circle', 'Line %s: empty fields.', [$lineNumber]);

                    continue;
                }

                if (!str_starts_with($url, 'http')) {
                    $url = 'https://'.$url;
                }
                if (!str_ends_with($url, '/')) {
                    $url .= '/';
                }

                $user = $this->em->getRepository(User::class)->findOneBy(['username' => $username]);
                if (!$user) {
                    $report[] = $this->formatReport('close-circle', "Line %s: user '%s' not found.", [$lineNumber, $username]);

                    continue;
                }

                $accessUrl = $this->em->getRepository(AccessUrl::class)->findOneBy(['url' => $url]);
                if (!$accessUrl || !$this->accessUrlScope->isUrlManaged($currentUser, (int) $accessUrl->getId())) {
                    $report[] = $this->formatReport('close-circle', "Line %s: URL '%s' not found.", [$lineNumber, $url]);

                    continue;
                }

                foreach ($accessUrl->getUsers() as $rel) {
                    if ($rel->getUser()->getId() === $user->getId()) {
                        $this->em->remove($rel);
                        $report[] = $this->formatReport('account-remove-outline', "Line %s: user '%s' removed from '%s'.", [$lineNumber, $username, $url]);

                        continue 2;
                    }
                }

                $report[] = $this->formatReport('alert-circle', 'Line %s: no relation found between user and URL.', [$lineNumber]);
            }

            fclose($handle);
            $this->em->flush();
        }

        return $this->render('@ChamiloCore/AccessUrl/remove_users.html.twig', [
            'report' => $report,
            'title' => $this->translator->trans('Remove users from URLs with a CSV file'),
        ]);
    }

    #[IsGranted('ROLE_GLOBAL_ADMIN')]
    #[Route('/courses/import', name: 'chamilo_core_access_url_courses_import', methods: ['GET', 'POST'])]
    public function importCourses(Request $request): Response
    {
        $report = [];

        if ($request->isMethod('POST') && $request->files->has('csv_file')) {
            $currentUser = $this->currentUser();

            foreach ($this->readCourseUrlCsv($request, $report) as [$lineNumber, $code, $url]) {
                [$course, $accessUrl] = $this->findManagedCourseAndUrl($currentUser, $lineNumber, $code, $url, $report);
                if (null === $course || null === $accessUrl) {
                    continue;
                }

                if ($accessUrl->hasCourse($course)) {
                    $report[] = $this->formatReport('information-outline', "Line %s: course '%s' is already assigned to '%s'.", [$lineNumber, $code, $url]);

                    continue;
                }

                $accessUrl->addCourse($course);
                $this->em->persist($accessUrl);
                $report[] = $this->formatReport('check-circle', "Line %s: course '%s' successfully assigned to '%s'.", [$lineNumber, $code, $url]);
            }

            $this->em->flush();
        }

        return $this->render('@ChamiloCore/AccessUrl/import_courses.html.twig', [
            'report' => $report,
            'title' => $this->translator->trans('Assign courses to URLs from CSV'),
        ]);
    }

    #[IsGranted('ROLE_GLOBAL_ADMIN')]
    #[Route('/courses/remove', name: 'chamilo_core_access_url_courses_remove', methods: ['GET', 'POST'])]
    public function removeCourses(Request $request): Response
    {
        $report = [];

        if ($request->isMethod('POST') && $request->files->has('csv_file')) {
            $currentUser = $this->currentUser();

            foreach ($this->readCourseUrlCsv($request, $report) as [$lineNumber, $code, $url]) {
                [$course, $accessUrl] = $this->findManagedCourseAndUrl($currentUser, $lineNumber, $code, $url, $report);
                if (null === $course || null === $accessUrl) {
                    continue;
                }

                foreach ($accessUrl->getCourses() as $rel) {
                    if ($rel->getCourse()->getId() === $course->getId()) {
                        // Out of the collection too, so a repeated line of the file reports no relation
                        $accessUrl->getCourses()->removeElement($rel);
                        $this->em->remove($rel);
                        $report[] = $this->formatReport('book-remove-outline', "Line %s: course '%s' removed from '%s'.", [$lineNumber, $code, $url]);

                        continue 2;
                    }
                }

                $report[] = $this->formatReport('alert-circle', 'Line %s: no relation found between course and URL.', [$lineNumber]);
            }

            $this->em->flush();
        }

        return $this->render('@ChamiloCore/AccessUrl/remove_courses.html.twig', [
            'report' => $report,
            'title' => $this->translator->trans('Remove courses from URLs with a CSV file'),
        ]);
    }

    /**
     * Reads the uploaded "code,url" CSV line by line, reporting the malformed lines, so the report follows the file.
     *
     * @return Generator<int, array{int, string, string}> line number, course code and normalized URL of each valid line
     */
    private function readCourseUrlCsv(Request $request, array &$report): Generator
    {
        $handle = fopen($request->files->get('csv_file')->getPathname(), 'r');
        $lineNumber = 0;

        while (($data = fgetcsv($handle, 1000, ',')) !== false) {
            $lineNumber++;

            if (1 === $lineNumber && 'code' === strtolower(trim((string) $data[0]))) {
                continue; // Skip header
            }

            if (\count($data) < 2) {
                $report[] = $this->formatReport('alert-circle', 'Line %s: invalid format. Two columns expected.', [$lineNumber]);

                continue;
            }

            [$code, $url] = array_map('trim', [(string) $data[0], (string) $data[1]]);

            if ('' === $code || '' === $url) {
                $report[] = $this->formatReport('alert-circle', 'Line %s: missing course code or URL.', [$lineNumber]);

                continue;
            }

            if (!str_starts_with($url, 'http')) {
                $url = 'https://'.$url;
            }
            if (!str_ends_with($url, '/')) {
                $url .= '/';
            }

            yield [$lineNumber, $code, $url];
        }

        fclose($handle);
    }

    /**
     * Same message whether the course or the URL does not exist or is simply not managed by the
     * caller: a subtree admin should not learn that a foreign course or URL exists.
     *
     * @return array{?Course, ?AccessUrl}
     */
    private function findManagedCourseAndUrl(User $currentUser, int $lineNumber, string $code, string $url, array &$report): array
    {
        $course = $this->em->getRepository(Course::class)->findOneBy(['code' => $code]);
        if (null === $course || [] === $this->accessUrlScope->filterManagedCourseIds($currentUser, [(int) $course->getId()])) {
            $report[] = $this->formatReport('close-circle', "Line %s: course '%s' not found.", [$lineNumber, $code]);

            return [null, null];
        }

        $accessUrl = $this->em->getRepository(AccessUrl::class)->findOneBy(['url' => $url]);
        if (null === $accessUrl || !$this->accessUrlScope->isUrlManaged($currentUser, (int) $accessUrl->getId())) {
            $report[] = $this->formatReport('close-circle', "Line %s: URL '%s' not found.", [$lineNumber, $url]);

            return [null, null];
        }

        return [$course, $accessUrl];
    }

    private function formatReport(string $icon, string $message, array $params): string
    {
        // The report is rendered raw for its icon: escape the values, which come from the uploaded file
        $text = vsprintf(
            $this->translator->trans($message),
            array_map(static fn (mixed $param): string => htmlspecialchars((string) $param, ENT_QUOTES), $params)
        );

        return \sprintf('<i class="mdi mdi-%s text-base me-1"></i> %s', $icon, $text);
    }

    #[Route('/auth-sources/list', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function authSourcesList(
        Request $request,
        AuthenticationConfigHelper $authConfigHelper,
        IriConverterInterface $iriConverter,
    ): JsonResponse {
        $accessUrlIri = $request->query->get('access_url', '');

        if (!$accessUrlIri) {
            throw $this->createNotFoundException('Access URL not found');
        }

        try {
            /** @var AccessUrl $accessUrl */
            $accessUrl = $iriConverter->getResourceFromIri($accessUrlIri);
        } catch (Exception) {
            throw $this->createNotFoundException('Access URL not found');
        }

        $this->assertAccessUrlInAuthSourcesScope($this->currentUser(), $accessUrl);

        $authSources = $authConfigHelper->getAuthSourceAuthentications($accessUrl);

        return new JsonResponse($authSources);
    }

    /**
     * Returns the current auth_source(s) (if any) for a list of users on a given access URL.
     * A user may have more than one authentication method configured for the same URL.
     *
     * Query parameters:
     *   access_url  – IRI of the AccessUrl entity
     *   users[]     – one or more IRIs of User entities
     *
     * Response: { "/api/users/42": ["platform", "extldap"], "/api/users/99": [], ... }
     */
    #[Route('/auth-sources/users-current', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function authSourcesUsersCurrent(
        Request $request,
        IriConverterInterface $iriConverter,
    ): JsonResponse {
        $accessUrlIri = $request->query->get('access_url', '');
        $userIris = $request->query->all('users');

        if (!$accessUrlIri || empty($userIris)) {
            return new JsonResponse([]);
        }

        try {
            /** @var AccessUrl $accessUrl */
            $accessUrl = $iriConverter->getResourceFromIri($accessUrlIri);
        } catch (Exception) {
            throw $this->createNotFoundException('Access URL not found');
        }

        $currentUser = $this->currentUser();
        $this->assertAccessUrlInAuthSourcesScope($currentUser, $accessUrl);

        $result = [];
        foreach ($userIris as $userIri) {
            try {
                /** @var User $user */
                $user = $iriConverter->getResourceFromIri($userIri);
            } catch (Exception) {
                continue;
            }

            try {
                $this->assertUserInAuthSourcesScope($currentUser, $user, $accessUrl);
            } catch (Exception) {
                continue;
            }

            $result[$userIri] = $user->getAuthSourcesAuthentications($accessUrl);
        }

        return new JsonResponse($result);
    }

    /**
     * Sets each user's authentication methods for the given access URL to exactly the
     * provided list — adding newly selected methods and removing any existing one that is
     * no longer selected (an empty list removes every method for that user on this URL).
     *
     * @throws Exception
     */
    #[Route('/auth-sources/assign', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function authSourcesAssign(
        Request $request,
        AuthenticationConfigHelper $authConfigHelper,
        IriConverterInterface $iriConverter,
        EntityManagerInterface $entityManager,
    ): Response {
        $data = json_decode($request->getContent(), true);

        if (empty($data['users']) || empty($data['access_url']) || !isset($data['auth_sources']) || !\is_array($data['auth_sources'])) {
            throw new Exception('Missing required parameters');
        }

        try {
            /** @var AccessUrl $accessUrl */
            $accessUrl = $iriConverter->getResourceFromIri($data['access_url']);
        } catch (Exception) {
            throw $this->createNotFoundException('Access URL not found');
        }

        $currentUser = $this->currentUser();
        $this->assertAccessUrlInAuthSourcesScope($currentUser, $accessUrl);

        $allowedAuthSources = $authConfigHelper->getAuthSourceAuthentications($accessUrl);

        foreach ($data['auth_sources'] as $authentication) {
            if (!\in_array($authentication, $allowedAuthSources, true)) {
                throw new Exception('User authentication method not allowed');
            }
        }

        // Resolve and authorize every target user before writing anything, so a single
        // out-of-scope user aborts the whole request instead of partially applying it.
        $users = [];
        foreach ($data['users'] as $userIri) {
            try {
                /** @var User $user */
                $user = $iriConverter->getResourceFromIri($userIri);
            } catch (Exception) {
                continue;
            }

            $this->assertUserInAuthSourcesScope($currentUser, $user, $accessUrl);
            $users[] = $user;
        }

        foreach ($users as $user) {
            foreach ($user->getAuthSourcesByUrl($accessUrl) as $existingAuthSource) {
                if (!\in_array($existingAuthSource->getAuthentication(), $data['auth_sources'], true)) {
                    $user->removeAuthSource($existingAuthSource);
                }
            }

            foreach ($data['auth_sources'] as $authentication) {
                $user->addAuthSourceByAuthentication($authentication, $accessUrl);
            }
        }

        $entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
