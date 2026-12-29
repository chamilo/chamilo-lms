<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\SettingsManagerHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Translation\SubLanguageCatalogue;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const LOG_PLATFORM_LANGUAGE;
use const LOG_PLATFORM_LANGUAGE_CHANGE;
use const PHP_SESSION_ACTIVE;
use const USER_SOFT_DELETED;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/language-data', name: 'admin_language_')]
final class LanguageAdministrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LanguageRepository $languages,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly SettingsManager $settings,
        private readonly SettingsManagerHelper $settingOverrides,
        private readonly SubLanguageCatalogue $catalogues,
        private readonly LoggerInterface $logger,
        private readonly UserHelper $userHelper,
        private readonly UserWriter $userWriter,
        private readonly CidReqHelper $cidReqHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $default = $this->defaultLanguage()?->getIsocode() ?? $this->languages->getPlatformDefaultIso();
        $protected = $this->protectedCodes();
        $used = $this->usedCodes();
        $items = [];
        foreach ($this->languages->findBy([], ['id' => 'ASC']) as $language) {
            $items[] = $this->row($language, $protected, $used);
        }

        return $this->reply([
            'items' => $items,
            'default' => $default,
            'canManage' => $this->canManageGlobal(),
            'canSetDefault' => $this->canSetDefault($portal),
            'subLanguages' => $this->subLanguagesEnabled(),
        ]);
    }

    #[Route('/availability', name: 'availability', methods: ['POST'], priority: 10)]
    public function availability(Request $request): JsonResponse
    {
        $this->scope($request);
        $this->requireGlobal();
        $data = $request->toArray();
        $available = $this->boolean($data, 'available');
        $all = $this->boolean($data, 'all', false);
        $force = $this->boolean($data, 'force', false);
        if ($all && ($available || $force)) {
            throw new BadRequestHttpException('Invalid language selection.');
        }
        $ids = $all ? [] : $this->ids($data);
        if ($force && (1 !== \count($ids) || $available)) {
            throw new BadRequestHttpException('Invalid language selection.');
        }

        return $this->locked(function () use ($ids, $all, $force, $available): JsonResponse {
            $protected = $this->protectedCodes();
            $used = $this->usedCodes();
            $selection = $all ? $this->languages->findBy(['available' => true]) : array_map($this->language(...), $ids);
            $skipped = [];
            $change = [];
            $fallback = null;
            foreach ($selection as $language) {
                $iso = $language->getIsocode();
                if ($language->getAvailable() === $available) {
                    continue;
                }
                if (!$available && (\in_array($iso, $protected, true) || (!$force && \in_array($iso, $used, true)))) {
                    $skipped[] = $this->row($language, $protected, $used);

                    continue;
                }
                if ($force && \in_array($iso, $used, true)) {
                    $fallback = $this->defaultLanguage();
                    if (!$fallback || !$fallback->getAvailable() || $fallback->getIsocode() === $iso) {
                        throw new ConflictHttpException('The default language must be available.');
                    }
                }
                $change[] = $language;
            }
            $this->em->wrapInTransaction(function () use ($change, $available, $fallback): void {
                foreach ($change as $language) {
                    $language->setAvailable($available);
                    if ($fallback) {
                        // User and course languages are global. This is only allowed after explicit confirmation.
                        $this->userWriter->replaceLocale($language->getIsocode(), $fallback->getIsocode());
                        $this->em->createQueryBuilder()->update(Course::class, 'c')
                            ->set('c.courseLanguageEntity', ':fallback')
                            ->where('IDENTITY(c.courseLanguageEntity) = :language')
                            ->setParameter('fallback', (int) $fallback->getId())
                            ->setParameter('language', (int) $language->getId())
                            ->getQuery()->execute()
                        ;
                    }
                }
            });

            return $this->reply(['updated' => \count($change), 'skipped' => $skipped]);
        });
    }

    #[Route('/{id}/name', name: 'name', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function rename(int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $this->requireGlobal();
        $name = $this->text($request->toArray(), 'originalName', 255);

        return $this->locked(function () use ($id, $name): JsonResponse {
            $language = $this->language($id);
            $language->setOriginalName($name);
            $this->em->flush();

            return $this->reply(['success' => true]);
        });
    }

    #[Route('/{id}/default', name: 'default', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function setDefault(int $id, Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        if (!$this->canSetDefault($portal)) {
            throw $this->createAccessDeniedException();
        }

        return $this->locked(function () use ($id, $portal): JsonResponse {
            if (!$this->canSetDefault($portal)) {
                throw $this->createAccessDeniedException();
            }
            $language = $this->language($id);
            if (!$language->getAvailable()) {
                throw new ConflictHttpException('The default language must be available.');
            }
            // Keep the canonical setting, MultiURL locks and settings cache invalidation.
            $this->settings->setUrl($portal);
            $this->settings->updateSetting('language.platform_language', $language->getIsocode());
            if ($this->languages->getPlatformDefaultIso() !== $language->getIsocode()) {
                throw new ConflictHttpException('The default language could not be changed.');
            }
            Event::addEvent(LOG_PLATFORM_LANGUAGE_CHANGE, LOG_PLATFORM_LANGUAGE, $language->getEnglishName());

            return $this->reply(['success' => true]);
        });
    }

    #[Route('/{id}/children', name: 'create_child', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function createChild(int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $this->requireSubLanguages();
        $data = $request->toArray();
        $originalName = $this->text($data, 'originalName', 255);
        $englishName = mb_strtolower(str_replace(' ', '_', $this->text($data, 'englishName', 255)));
        $available = $this->boolean($data, 'available');

        return $this->locked(function () use ($id, $originalName, $englishName, $available): JsonResponse {
            $parent = $this->language($id);
            if ($parent->getParent()) {
                throw new BadRequestHttpException('Invalid parent language.');
            }
            if ($this->languages->count(['originalName' => $originalName]) || $this->languages->count(['englishName' => $englishName])) {
                throw new ConflictHttpException('Already exists');
            }
            $child = (new Language())->setOriginalName($originalName)->setEnglishName($englishName)
                ->setAvailable($available)->setIsocode($parent->getIsocode())->setParent($parent)
            ;
            $createdFile = null;

            try {
                $this->em->wrapInTransaction(function () use ($child, &$createdFile): void {
                    $this->em->persist($child);
                    // LanguageListener generates the actual child ISO code after persist.
                    $this->em->flush();
                    if (\strlen($child->getIsocode()) > Language::ISO_MAX_LENGTH
                        || $this->languages->count(['isocode' => $child->getIsocode()]) > 1) {
                        throw new RuntimeException('Invalid sub-language.');
                    }
                    $this->catalogues->create($child);
                    $createdFile = $this->catalogues->path($child);
                });
            } catch (Throwable) {
                if (null !== $createdFile) {
                    @unlink($createdFile);
                }
                $this->logger->error('Administrative sub-language creation failed.');

                return $this->reply(['error' => 'The sub-language could not be created. Check the translation directory.'], 422);
            }

            return $this->reply(['id' => $child->getId()], 201);
        });
    }

    #[Route('/{id}/delete', name: 'delete_child', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function deleteChild(int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $this->requireSubLanguages();

        return $this->locked(function () use ($id): JsonResponse {
            $language = $this->child($id);
            if (\in_array($language->getIsocode(), $this->protectedCodes(), true)
                || $this->em->getRepository(User::class)->count(['locale' => $language->getIsocode()])
                || $this->languages->count(['parent' => $id])
                || $this->em->getRepository(Course::class)->count(['courseLanguageEntity' => $id])
                || $this->em->getRepository(ResourceNode::class)->count(['language' => $id])
                || $this->em->getRepository(ResourceFile::class)->count(['language' => $id])) {
                throw new ConflictHttpException('The language is still in use.');
            }
            $backup = null;
            $path = null;

            try {
                $path = $this->catalogues->path($language);
                if (is_file($path)) {
                    $backup = $path.'.deleted-'.bin2hex(random_bytes(8));
                    if (!rename($path, $backup)) {
                        throw new RuntimeException('Failed to remove language file.');
                    }
                }
                $this->em->wrapInTransaction(function () use ($language): void {
                    $this->em->remove($language);
                });
            } catch (Throwable) {
                if (null !== $backup && null !== $path && is_file($backup) && !rename($backup, $path)) {
                    $this->logger->error('Could not restore the sub-language catalogue after database failure.');
                }
                $this->logger->error('Administrative sub-language deletion failed.');

                return $this->reply(['error' => 'The sub-language could not be deleted.'], 422);
            }
            if (null !== $backup && !@unlink($backup)) {
                $this->logger->warning('A deleted sub-language catalogue backup requires cleanup.');
            }

            return $this->reply(['success' => true]);
        });
    }

    #[Route('/{id}/terms', name: 'terms', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function terms(int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $this->requireSubLanguages();
        $language = $this->child($id);
        $term = trim($request->query->getString('q'));
        $offset = $request->query->getInt('offset', 0);
        $limit = $request->query->getInt('limit', 20);
        if (mb_strlen($term) < 3 || mb_strlen($term) > 500 || $offset < 0 || $offset > 100000 || $limit < 1 || $limit > 1000) {
            throw new BadRequestHttpException('Enter at least 3 characters to search.');
        }
        // The catalogue is read-only; do not hold the session lock while parsing it.
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        try {
            return $this->reply($this->catalogues->search($language, $term, $offset, $limit));
        } catch (Throwable) {
            $this->logger->error('Administrative sub-language search failed.');

            return $this->reply(['error' => 'The language file could not be read.'], 422);
        }
    }

    #[Route('/{id}/terms', name: 'save_term', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function saveTerm(int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $this->requireSubLanguages();
        $data = $request->toArray();
        $key = $this->text($data, 'key', 65535, false, false);
        $value = $this->text($data, 'translation', 65535, true, false);
        $previous = $this->text($data, 'previous', 65535, true, false);
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        return $this->locked(function () use ($id, $key, $value, $previous): JsonResponse {
            $language = $this->child($id);

            try {
                if (!$this->catalogues->save($language, $key, $value, $previous)) {
                    return $this->reply(['error' => 'The translation has changed. Search again before saving.'], 409);
                }
            } catch (Throwable) {
                $this->logger->error('Administrative sub-language term update failed.');

                return $this->reply(['error' => 'The language file could not be updated safely.'], 422);
            }

            return $this->reply(['success' => true]);
        });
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
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settings->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function canManageGlobal(): bool
    {
        return $this->urls->count([]) <= 1 || $this->isGranted('ROLE_GLOBAL_ADMIN');
    }

    private function requireGlobal(): void
    {
        if (!$this->canManageGlobal()) {
            throw $this->createAccessDeniedException();
        }
    }

    private function subLanguagesEnabled(): bool
    {
        return 'true' === $this->settings->getSetting('language.allow_use_sub_language', true);
    }

    private function requireSubLanguages(): void
    {
        $this->requireGlobal();
        if (!$this->subLanguagesEnabled()) {
            throw $this->createAccessDeniedException();
        }
    }

    private function canSetDefault(AccessUrl $portal): bool
    {
        if ($this->settingOverrides->isOverridden('language.platform_language', $portal)) {
            return false;
        }
        if (1 === $portal->getId()) {
            return $this->canManageGlobal();
        }
        $main = $this->em->getRepository(SettingsCurrent::class)->findOneBy(['url' => 1, 'category' => 'language', 'variable' => 'platform_language']);

        return null !== $main && 1 === $main->getAccessUrlChangeable() && 0 === $main->getAccessUrlLocked();
    }

    /**
     * @return list<string>
     */
    private function protectedCodes(): array
    {
        $codes = [$this->languages->getPlatformDefaultIso() ?? 'en_US'];
        $current = $this->defaultLanguage();
        if ($current) {
            $codes[] = $current->getIsocode();
        }
        // Include even inactive portals and locked settings, to avoid invalidating a saved default.
        foreach ($this->em->getRepository(SettingsCurrent::class)->findBy(['category' => 'language', 'variable' => 'platform_language']) as $row) {
            $codes[] = (string) $row->getSelectedValue();
        }
        foreach ($this->urls->findAll() as $url) {
            $override = $this->settingOverrides->getOverride('language.platform_language', $url);
            if (\is_string($override) && '' !== $override) {
                $codes[] = $override;
            }
        }

        foreach (array_unique($codes) as $code) {
            $resolved = $this->languages->findOneAvailableByTitleOrCode($code);
            if ($resolved) {
                $codes[] = $resolved->getIsocode();
            }
        }

        return array_values(array_unique($codes));
    }

    private function defaultLanguage(): ?Language
    {
        $iso = $this->languages->getPlatformDefaultIso() ?? 'en_US';

        return $this->languages->findByIsoCode($iso)
            ?? $this->languages->findOneAvailableByTitleOrCode($iso)
            ?? $this->languages->findByIsoCode('en_US');
    }

    /**
     * @return list<string>
     */
    private function usedCodes(): array
    {
        $rows = $this->em->createQueryBuilder()->select('DISTINCT u.locale AS locale')->from(User::class, 'u')
            ->where('u.active <> :deleted')->setParameter('deleted', USER_SOFT_DELETED)->getQuery()->getArrayResult()
        ;

        $courses = $this->em->createQueryBuilder()->select('DISTINCT l.isocode AS locale')->from(Course::class, 'c')
            ->innerJoin('c.courseLanguageEntity', 'l')->getQuery()->getArrayResult()
        ;

        return array_values(array_unique(array_map(static fn (array $row): string => (string) $row['locale'], array_merge($rows, $courses))));
    }

    /**
     * @param list<string> $protected
     * @param list<string> $used
     */
    private function row(Language $language, array $protected, array $used): array
    {
        $iso = $language->getIsocode();

        return [
            'id' => $language->getId(),
            'originalName' => $language->getOriginalName() ?? '',
            'englishName' => $language->getEnglishName(),
            'iso' => $iso,
            'available' => $language->getAvailable(),
            'parentId' => $language->getParent()?->getId(),
            'protected' => \in_array($iso, $protected, true),
            'used' => \in_array($iso, $used, true),
        ];
    }

    private function language(int $id): Language
    {
        $language = $this->languages->find($id);
        if (!$language instanceof Language) {
            throw $this->createNotFoundException();
        }

        return $language;
    }

    private function child(int $id): Language
    {
        $language = $this->language($id);
        if (!$language->getParent()) {
            throw $this->createNotFoundException();
        }

        return $language;
    }

    /**
     * @return list<int>
     */
    private function ids(array $data): array
    {
        $ids = $data['ids'] ?? null;
        if (!\is_array($ids) || [] === $ids || \count($ids) > 500) {
            throw new BadRequestHttpException('Invalid language selection.');
        }
        foreach ($ids as $id) {
            if (!\is_int($id) || $id <= 0) {
                throw new BadRequestHttpException('Invalid language selection.');
            }
        }

        return array_values(array_unique($ids));
    }

    private function boolean(array $data, string $key, ?bool $default = null): bool
    {
        $value = $data[$key] ?? $default;
        if (!\is_bool($value)) {
            throw new BadRequestHttpException('Invalid language selection.');
        }

        return $value;
    }

    private function text(array $data, string $key, int $limit, bool $empty = false, bool $trim = true): string
    {
        $value = $data[$key] ?? null;
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new BadRequestHttpException('Invalid language data.');
        }
        $value = $trim ? trim($value) : $value;
        if ((!$empty && '' === $value) || mb_strlen($value) > $limit
            || ($trim && preg_match('/[\x00-\x1F\x7F<>]/u', $value))) {
            throw new BadRequestHttpException('Invalid language data.');
        }

        return $value;
    }

    /**
     * @param callable(): JsonResponse $operation
     */
    private function locked(callable $operation): JsonResponse
    {
        $db = $this->em->getConnection();
        $mysql = $db->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $key = hash('sha256', 'chamilo:admin-languages:'.($mysql ? (string) $db->fetchOne('SELECT DATABASE()') : serialize($db->getParams())));
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->reply(['error' => 'Another language update is in progress. Please try again later.'], 409);
        }

        try {
            return $operation();
        } finally {
            if ($mysql) {
                $db->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
