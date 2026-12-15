<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Controller\BaseController;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\SearchEngineField;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Entity\SettingsValueTemplate;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\PermissionHelper;
use Chamilo\CoreBundle\Search\Xapian\SearchIndexPathResolver;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorAudit;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorForceConfig;
use Chamilo\CoreBundle\Service\ConfigurationDumpExporter;
use Chamilo\CoreBundle\Service\Security\UserAtRestEncryptionPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Traits\ControllerTrait;
use Collator;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Json;
use Symfony\Component\Validator\Exception\ValidatorException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const DIRECTORY_SEPARATOR;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_REGULAR;

#[Route('/admin')]
class SettingsController extends BaseController
{
    use ControllerTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly SearchIndexPathResolver $searchIndexPathResolver,
        #[Autowire(service: 'chamilo.admin_index_blocks')]
        private readonly CacheItemPoolInterface $adminIndexBlocksCache,
    ) {}

    #[Route('/settings', name: 'admin_settings')]
    public function index(): Response
    {
        return $this->redirectToRoute('chamilo_platform_settings', ['namespace' => 'platform']);
    }

    /**
     * Export a sanitized configuration report for the current access URL.
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/settings/export', name: 'admin_configuration_dump', methods: ['GET'])]
    public function exportConfigurationDump(
        Request $request,
        AccessUrlHelper $accessUrlHelper,
        ConfigurationDumpExporter $exporter,
    ): Response {
        $url = $accessUrlHelper->getCurrent();
        if (!$url instanceof AccessUrl) {
            return new Response('Access URL could not be resolved.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        // The helper falls back to the main URL on an unknown host. For an
        // administrative export, such a fallback must never reveal main-URL data.
        if ($accessUrlHelper->isMultiple()
            && rtrim((string) $url->getUrl(), '/').'/' !== rtrim($request->getSchemeAndHttpHost(), '/').'/'
        ) {
            return new Response('Access URL does not match the request host.', Response::HTTP_FORBIDDEN);
        }

        $json = json_encode(
            $exporter->export($url),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $response = new Response($json);
        $response->headers->set('Content-Type', 'application/json; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'chamilo-configuration-dump.json',
        ));
        $response->headers->set('Cache-Control', 'private, no-store, no-cache, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * Toggle access_url_changeable for a given setting variable.
     * Only platform admins on the main URL (ID = 1) are allowed to change it.
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/settings/toggle_changeable', name: 'settings_toggle_changeable', methods: ['POST'])]
    public function toggleChangeable(Request $request, AccessUrlHelper $accessUrlHelper): JsonResponse
    {
        // Security: only admins (defense-in-depth; attribute already protects this route).
        if (!$this->isGranted('ROLE_ADMIN')) {
            return $this->json([
                'error' => 'Only platform admins can modify this flag.',
            ], 403);
        }

        $currentUrl = $accessUrlHelper->getCurrent();
        if (!$currentUrl) {
            return $this->json([
                'error' => 'Access URL not resolved.',
            ], 500);
        }

        $currentUrlId = (int) $currentUrl->getId();
        if (1 !== $currentUrlId) {
            return $this->json([
                'error' => 'Only the main URL (ID 1) can toggle this setting.',
            ], 403);
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!\is_array($payload)) {
            return $this->json([
                'error' => 'Invalid JSON payload.',
            ], 400);
        }

        $variable = isset($payload['variable']) ? trim((string) $payload['variable']) : '';
        $statusRaw = $payload['status'] ?? null;

        // Optional: category/namespace helps avoid collisions when the same variable exists in multiple schemas.
        $category = null;
        if (isset($payload['category'])) {
            $category = trim((string) $payload['category']);
        } elseif (isset($payload['namespace'])) {
            $category = trim((string) $payload['namespace']);
        }

        if ('' === $variable) {
            return $this->json([
                'error' => 'Missing "variable".',
            ], 400);
        }

        // Basic hardening: setting variable names are typically snake_case.
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $variable)) {
            return $this->json([
                'error' => 'Invalid variable name.',
            ], 400);
        }

        $status = ((int) $statusRaw) === 1 ? 1 : 0;

        $repo = $this->entityManager->getRepository(SettingsCurrent::class);

        // Ensure we always update canonical rows on main URL (ID=1).
        $mainUrl = $this->entityManager->getRepository(AccessUrl::class)->find(1);
        if (!$mainUrl instanceof AccessUrl) {
            return $this->json([
                'error' => 'Main URL (ID 1) not found.',
            ], 500);
        }

        // Find rows: either a specific category, or all rows matching the variable on main URL.
        $rows = [];
        if (null !== $category && '' !== $category) {
            $rows = array_merge(
                $repo->findBy(['variable' => $variable, 'url' => $mainUrl, 'category' => $category]),
                $repo->findBy(['variable' => $variable, 'url' => $mainUrl, 'category' => ucfirst($category)])
            );
            // Remove duplicates
            $rows = array_values(array_unique($rows, SORT_REGULAR));
        } else {
            $rows = $repo->findBy(['variable' => $variable, 'url' => $mainUrl]);
        }

        if (empty($rows)) {
            return $this->json([
                'error' => 'Setting not found on main URL.',
            ], 404);
        }

        try {
            $updated = 0;

            foreach ($rows as $setting) {
                if (!$setting instanceof SettingsCurrent) {
                    continue;
                }

                // Locked settings must not be toggled (even on main URL).
                if (method_exists($setting, 'getAccessUrlLocked') && 1 === (int) $setting->getAccessUrlLocked()) {
                    return $this->json([
                        'error' => 'This setting is locked and cannot be toggled.',
                    ], 403);
                }

                $setting->setAccessUrlChangeable($status);
                $this->entityManager->persist($setting);
                $updated++;
            }

            $this->entityManager->flush();

            // Clear session schema caches so admin UI reflects the change immediately.
            if ($request->hasSession()) {
                $session = $request->getSession();
                foreach (array_keys((array) $session->all()) as $key) {
                    if ('schemas' === $key || str_starts_with((string) $key, 'schemas_url_')) {
                        $session->remove($key);
                    }
                }
            }

            return $this->json([
                'result' => 1,
                'variable' => $variable,
                'status' => $status,
                'updated_rows' => $updated,
            ]);
        } catch (Throwable $e) {
            return $this->json([
                'error' => 'Unable to update setting.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Edit configuration with given namespace (search page).
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/settings/search_settings', name: 'chamilo_platform_settings_search')]
    public function searchSetting(Request $request, AccessUrlHelper $accessUrlHelper): Response
    {
        $manager = $this->getSettingsManager();

        $url = $accessUrlHelper->getCurrent();
        $manager->setUrl($url);

        $platform = [
            'server_type' => (string) $manager->getSetting('platform.server_type', true),
        ];

        $formList = [];
        $templateMap = [];
        $templateMapByCategory = [];
        $jsonFieldsByCategory = [];
        $settings = [];

        $keyword = trim((string) $request->query->get('keyword', ''));

        $searchForm = $this->getSearchForm();
        $searchForm->handleRequest($request);
        if ($searchForm->isSubmitted() && $searchForm->isValid()) {
            $values = $searchForm->getData();
            $keyword = trim((string) ($values['keyword'] ?? ''));
        }

        $schemas = $manager->getSchemas();
        [$ordered, $labelMap] = $this->computeOrderedNamespacesByTranslatedLabel($schemas, $request);

        $settingsRepo = $this->entityManager->getRepository(SettingsCurrent::class);

        $multiUrlContext = $this->getMultiUrlSettingVisibilityContext($url);
        $currentUrlId = $multiUrlContext['current_url_id'];
        $changeableMap = $multiUrlContext['changeable_map'];
        $lockedMap = $multiUrlContext['locked_map'];
        $hideDisabledOnSubUrl = $multiUrlContext['hide_disabled_on_sub_url'];
        $canToggleMultiUrlSetting = $multiUrlContext['can_toggle_multiurl_setting'];

        $mainUrl = $this->entityManager->getRepository(AccessUrl::class)->find(1);

        // Build template map: current URL overrides main URL when missing.
        if ($mainUrl instanceof AccessUrl && 1 !== $currentUrlId) {
            $mainRows = $settingsRepo->findBy(['url' => $mainUrl]);
            foreach ($mainRows as $s) {
                if ($s instanceof SettingsCurrent && $s->getValueTemplate()) {
                    $templateMap[$s->getVariable()] = $s->getValueTemplate()->getId();
                }
            }
        }

        $currentRows = $settingsRepo->findBy(['url' => $url]);
        foreach ($currentRows as $s) {
            if ($s instanceof SettingsCurrent && $s->getValueTemplate()) {
                $templateMap[$s->getVariable()] = $s->getValueTemplate()->getId();
            }
        }

        if ('' === $keyword) {
            return $this->render('@ChamiloCore/Admin/Settings/search.html.twig', [
                'keyword' => $keyword,
                'schemas' => $schemas,
                'settings' => $settings,
                'platform' => $platform,
                'form_list' => $formList,
                'search_form' => $searchForm->createView(),
                'template_map' => $templateMap,
                'template_map_by_category' => $templateMapByCategory,
                'json_fields_by_category' => $jsonFieldsByCategory,
                'ordered_namespaces' => $ordered,
                'namespace_labels' => $labelMap,
                'changeable_map' => $changeableMap,
                'locked_map' => $lockedMap,
                'current_url_id' => $currentUrlId,
                'can_toggle_multiurl_setting' => $canToggleMultiUrlSetting,
                'unsupported_settings' => $this->getUnsupportedSettings(),
            ]);
        }

        $settingsFromKeyword = $manager->getParametersFromKeywordOrderedByCategory($keyword);
        if (!empty($settingsFromKeyword)) {
            foreach ($settingsFromKeyword as $category => $parameterList) {
                if (empty($category)) {
                    continue;
                }

                $schemaAlias = $manager->convertNameSpaceToService($category);

                // Skip unknown/legacy categories.
                if (!isset($schemas[$schemaAlias])) {
                    continue;
                }

                $variablesInCategory = [];

                foreach ($parameterList as $parameter) {
                    $var = $parameter->getVariable();

                    if ($this->isSettingHiddenInChildUrl(
                        $var,
                        $currentUrlId,
                        $changeableMap,
                        $lockedMap,
                        $hideDisabledOnSubUrl
                    )) {
                        continue;
                    }

                    $variablesInCategory[] = $var;

                    if (isset($templateMap[$var])) {
                        $templateMapByCategory[$category][$var] = $templateMap[$var];
                    }
                }

                if (empty($variablesInCategory)) {
                    continue;
                }

                $settings = $manager->load($category);
                $form = $this->getSettingsFormFactory()->create($schemaAlias);

                $this->removeHiddenSettingsFromForm(
                    $form,
                    $settings,
                    $currentUrlId,
                    $changeableMap,
                    $lockedMap,
                    $hideDisabledOnSubUrl,
                    $variablesInCategory
                );

                $form->setData($settings);
                $jsonFieldsByCategory[$category] = $this->getJsonTextareaFields(
                    $form,
                    $templateMapByCategory[$category] ?? []
                );
                $formList[$category] = $form->createView();
            }
        }

        return $this->render('@ChamiloCore/Admin/Settings/search.html.twig', [
            'keyword' => $keyword,
            'schemas' => $schemas,
            'settings' => $settings,
            'platform' => $platform,
            'form_list' => $formList,
            'search_form' => $searchForm->createView(),
            'template_map' => $templateMap,
            'template_map_by_category' => $templateMapByCategory,
            'json_fields_by_category' => $jsonFieldsByCategory,
            'ordered_namespaces' => $ordered,
            'namespace_labels' => $labelMap,
            'changeable_map' => $changeableMap,
            'locked_map' => $lockedMap,
            'current_url_id' => $currentUrlId,
            'can_toggle_multiurl_setting' => $canToggleMultiUrlSetting,
            'unsupported_settings' => $this->getUnsupportedSettings(),
        ]);
    }

    /**
     * Edit configuration with given namespace.
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/settings/{namespace}', name: 'chamilo_platform_settings')]
    public function updateSetting(Request $request, AccessUrlHelper $accessUrlHelper, string $namespace, UserAtRestEncryptionPolicy $encryptionPolicy, PermissionHelper $permissionHelper, TwoFactorAudit $twoFactorAudit): Response
    {
        $manager = $this->getSettingsManager();
        $url = $accessUrlHelper->getCurrent();
        $manager->setUrl($url);

        $schemaAlias = $manager->convertNameSpaceToService($namespace);

        $keyword = (string) $request->query->get('keyword', '');
        $searchDiagnostics = null;

        // Validate schema BEFORE load/create to avoid NonExistingServiceException
        $schemas = $manager->getSchemas();
        if (!isset($schemas[$schemaAlias])) {
            $this->addFlash('warning', \sprintf('Unknown settings category "%s". Showing Platform settings.', $namespace));

            return $this->redirectToRoute('chamilo_platform_settings', [
                'namespace' => 'platform',
            ]);
        }

        $settingsRepo = $this->entityManager->getRepository(SettingsCurrent::class);

        $multiUrlContext = $this->getMultiUrlSettingVisibilityContext($url);
        $currentUrlId = $multiUrlContext['current_url_id'];
        $changeableMap = $multiUrlContext['changeable_map'];
        $lockedMap = $multiUrlContext['locked_map'];
        $hideDisabledOnSubUrl = $multiUrlContext['hide_disabled_on_sub_url'];
        $canToggleMultiUrlSetting = $multiUrlContext['can_toggle_multiurl_setting'];

        $settings = $manager->load($namespace);

        $form = $this->getSettingsFormFactory()->create(
            $schemaAlias,
            null,
            ['allow_extra_fields' => true]
        );

        $this->removeHiddenSettingsFromForm(
            $form,
            $settings,
            $currentUrlId,
            $changeableMap,
            $lockedMap,
            $hideDisabledOnSubUrl
        );

        $form->setData($settings);

        if ('search' === $namespace) {
            $searchDiagnostics = $this->buildSearchDiagnostics($manager);
        }

        $isPartial =
            $request->isMethod('PATCH')
            || 'PATCH' === strtoupper((string) $request->request->get('_method'))
            || $request->request->getBoolean('_partial', false);

        if ($isPartial) {
            $payload = $request->request->all($form->getName());
            $payload = $this->completeMissingExpandedMultipleChoicesForPartialSubmit(
                $form,
                $manager,
                $namespace,
                $keyword,
                $payload
            );
            $form->submit($payload, false);
        } else {
            $form->handleRequest($request);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $messageType = 'success';

            try {
                $oldTwoFactorRoles = null;
                if ('security' === $namespace) {
                    $oldTwoFactorRoles = (string) $manager->getSetting('security.2fa_force_roles', true);
                    $raw = $form->has('2fa_force_roles') ? (string) $form->get('2fa_force_roles')->getData() : (string) $manager->getSetting('security.2fa_force_roles', true);
                    $enabled = $form->has('2fa_enable') ? $form->get('2fa_enable')->getData() : $manager->getSetting('security.2fa_enable', true);

                    try {
                        $config = TwoFactorForceConfig::parse($raw, $permissionHelper->getUserRoles());
                    } catch (InvalidArgumentException $exception) {
                        throw new ValidatorException($exception->getMessage());
                    }
                    if ([] !== $config['roles'] && !\in_array($enabled, ['true', true, 1, '1'], true)) {
                        throw new ValidatorException('Enable 2FA must be turned on to require it for roles.');
                    }
                }
                if ('security' === $namespace && 1 === $currentUrlId) {
                    $selected = $form->getData()->get('encrypted_user_fields');
                    $previous = $manager->getSetting('security.encrypted_user_fields', true);
                    $previousFields = \is_array($previous) ? $previous : (
                        \is_string($previous) ? UserAtRestEncryptionPolicy::parseFields($previous) : []
                    );
                    $added = array_diff(\is_array($selected) ? $selected : [], $previousFields);
                    if ([] !== $added) {
                        try {
                            $encryptionPolicy->assertFieldsReady($added);
                        } catch (Throwable) {
                            throw new ValidatorException('Encryption configuration is not ready. Check the private key and required database migration.');
                        }
                    }
                }

                $manager->save($form->getData());
                if (null !== $oldTwoFactorRoles && $oldTwoFactorRoles !== $raw && $this->getUser() instanceof User) {
                    $actor = (int) $this->getUser()->getId();
                    $twoFactorAudit->record('setting_2fa_force_roles_changed', $actor, $actor, ['old' => $oldTwoFactorRoles, 'new' => $config]);
                    if (!$this->getUser()->getMfaEnabled() && [] !== $config['roles']) {
                        $this->addFlash('warning', $this->trans('Users matching the new role policy will be asked to set up two-factor authentication.'));
                    }
                }
                // Many /admin blocks depend on settings; don't serve them stale for up to 120 s.
                $this->adminIndexBlocksCache->clear();
                $message = $this->trans('The settings have been stored');
            } catch (ValidatorException $validatorException) {
                $message = $this->trans($validatorException->getMessage());
                $messageType = 'error';
            }

            $this->addFlash($messageType, $message);

            if ('' !== $keyword) {
                return $this->redirectToRoute('chamilo_platform_settings_search', [
                    'keyword' => $keyword,
                ]);
            }

            return $this->redirectToRoute('chamilo_platform_settings', [
                'namespace' => $namespace,
            ]);
        }

        [$ordered, $labelMap] = $this->computeOrderedNamespacesByTranslatedLabel($schemas, $request);

        $templateMap = [];
        $mainUrl = $this->entityManager->getRepository(AccessUrl::class)->find(1);

        if ($mainUrl instanceof AccessUrl && 1 !== $currentUrlId) {
            $mainRows = $settingsRepo->findBy(['url' => $mainUrl]);
            foreach ($mainRows as $s) {
                if ($s instanceof SettingsCurrent && $s->getValueTemplate()) {
                    $templateMap[$s->getVariable()] = $s->getValueTemplate()->getId();
                }
            }
        }

        $settingsWithTemplate = $settingsRepo->findBy(['url' => $url]);
        foreach ($settingsWithTemplate as $s) {
            if ($s instanceof SettingsCurrent && $s->getValueTemplate()) {
                $templateMap[$s->getVariable()] = $s->getValueTemplate()->getId();
            }
        }

        $jsonFields = $this->getJsonTextareaFields($form, $templateMap);

        $platform = [
            'server_type' => (string) $manager->getSetting('platform.server_type', true),
        ];

        return $this->render('@ChamiloCore/Admin/Settings/default.html.twig', [
            'schemas' => $schemas,
            'settings' => $settings,
            'form' => $form->createView(),
            'keyword' => $keyword,
            'search_form' => $this->getSearchForm()->createView(),
            'template_map' => $templateMap,
            'json_fields' => $jsonFields,
            'ordered_namespaces' => $ordered,
            'namespace_labels' => $labelMap,
            'platform' => $platform,
            'changeable_map' => $changeableMap,
            'locked_map' => $lockedMap,
            'current_url_id' => $currentUrlId,
            'can_toggle_multiurl_setting' => $canToggleMultiUrlSetting,
            'search_diagnostics' => $searchDiagnostics,
            'unsupported_settings' => $this->getUnsupportedSettings(),
        ]);
    }

    /**
     * Sync settings from classes with the database.
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/settings_sync', name: 'sync_settings')]
    public function syncSettings(AccessUrlHelper $accessUrlHelper): Response
    {
        $manager = $this->getSettingsManager();
        $url = $accessUrlHelper->getCurrent();
        $manager->setUrl($url);
        $manager->installSchemas($url);

        return new Response('Updated');
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/settings/template/{id}', name: 'chamilo_platform_settings_template')]
    public function getTemplateExample(int $id): JsonResponse
    {
        $repo = $this->entityManager->getRepository(SettingsValueTemplate::class);
        $template = $repo->find($id);

        if (!$template) {
            return $this->json([
                'error' => $this->translator->trans('Template not found.'),
            ], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'variable' => $template->getVariable(),
            'json_example' => $template->getJsonExample(),
            'description' => $template->getDescription(),
        ]);
    }

    private function getMultiUrlSettingVisibilityContext(AccessUrl $currentUrl): array
    {
        $settingsRepo = $this->entityManager->getRepository(SettingsCurrent::class);
        $currentUrlId = (int) $currentUrl->getId();

        $changeableMap = [];
        $lockedMap = [];
        $hideDisabledOnSubUrl = false;

        $mainUrlRows = $settingsRepo
            ->createQueryBuilder('sc')
            ->join('sc.url', 'u')
            ->andWhere('u.id = :mainId')
            ->setParameter('mainId', 1)
            ->getQuery()
            ->getResult()
        ;

        foreach ($mainUrlRows as $row) {
            if (!$row instanceof SettingsCurrent) {
                continue;
            }

            $changeableMap[$row->getVariable()] = (int) $row->getAccessUrlChangeable();
            $lockedMap[$row->getVariable()] = method_exists($row, 'getAccessUrlLocked')
                ? (int) $row->getAccessUrlLocked()
                : 0;

            if (
                1 !== $currentUrlId
                && 'multiple_url_hide_disabled_settings' === $row->getVariable()
            ) {
                $hideDisabledOnSubUrl = 'true' === $row->getSelectedValue();
            }
        }

        return [
            'current_url_id' => $currentUrlId,
            'changeable_map' => $changeableMap,
            'locked_map' => $lockedMap,
            'hide_disabled_on_sub_url' => $hideDisabledOnSubUrl,
            'can_toggle_multiurl_setting' => $this->isGranted('ROLE_ADMIN') && 1 === $currentUrlId,
        ];
    }

    private function isSettingHiddenInChildUrl(
        string $variable,
        int $currentUrlId,
        array $changeableMap,
        array $lockedMap,
        bool $hideDisabledOnSubUrl
    ): bool {
        if (1 === $currentUrlId) {
            return false;
        }

        $isLocked = 1 === (int) ($lockedMap[$variable] ?? 0);
        $isNonChangeableHidden = $hideDisabledOnSubUrl && 0 === (int) ($changeableMap[$variable] ?? 1);

        return $isLocked || $isNonChangeableHidden;
    }

    private function removeHiddenSettingsFromForm(
        FormInterface $form,
        mixed $settings,
        int $currentUrlId,
        array $changeableMap,
        array $lockedMap,
        bool $hideDisabledOnSubUrl,
        ?array $allowedVariables = null
    ): void {
        foreach (array_keys($settings->getParameters()) as $name) {
            $hiddenInChildUrl = $this->isSettingHiddenInChildUrl(
                $name,
                $currentUrlId,
                $changeableMap,
                $lockedMap,
                $hideDisabledOnSubUrl
            );

            $notInSearchResult = null !== $allowedVariables && !\in_array($name, $allowedVariables, true);

            if ($hiddenInChildUrl || $notInSearchResult) {
                if ($form->has($name)) {
                    $form->remove($name);
                }

                $settings->remove($name);
            }
        }
    }

    private function completeMissingExpandedMultipleChoicesForPartialSubmit(
        FormInterface $form,
        SettingsManager $manager,
        string $namespace,
        string $keyword,
        array $payload
    ): array {
        $keyword = trim($keyword);
        if ('' === $keyword) {
            return $payload;
        }

        $settingsFromKeyword = $manager->getParametersFromKeywordOrderedByCategory($keyword);
        $parameterList = $settingsFromKeyword[$namespace] ?? [];

        if (!\is_array($parameterList)) {
            return $payload;
        }

        foreach ($parameterList as $parameter) {
            if (!$parameter instanceof SettingsCurrent) {
                continue;
            }

            $variable = $parameter->getVariable();

            if (\array_key_exists($variable, $payload) || !$form->has($variable)) {
                continue;
            }

            $fieldConfig = $form->get($variable)->getConfig();
            $isExpanded = true === $fieldConfig->getOption('expanded', false);
            $isMultiple = true === $fieldConfig->getOption('multiple', false);

            if (!$isExpanded || !$isMultiple) {
                continue;
            }

            $payload[$variable] = [];
        }

        return $payload;
    }

    /**
     * @return FormInterface
     */
    private function getSearchForm()
    {
        $builder = $this->container->get('form.factory')->createNamedBuilder('search');
        $builder->add('keyword', TextType::class);
        $builder->add('search', SubmitType::class, ['attr' => ['class' => 'btn btn--primary']]);

        return $builder->getForm();
    }

    private function computeOrderedNamespacesByTranslatedLabel(array $schemas, Request $request): array
    {
        // Extract raw namespaces from schema service ids
        $namespaces = array_map(
            static fn ($k) => str_replace('chamilo_core.settings.', '', $k),
            array_keys($schemas)
        );

        $transform = [
            'announcement' => 'Announcements',
            'attendance' => 'Attendances',
            'cas' => 'CAS',
            'certificate' => 'Certificates',
            'course' => 'Courses',
            'document' => 'Documents',
            'exercise' => 'Tests',
            'forum' => 'Forums',
            'group' => 'Groups',
            'language' => 'Internationalization',
            'lp' => 'Learning paths',
            'mail' => 'E-mail',
            'message' => 'Messages',
            'profile' => 'User profiles',
            'session' => 'Sessions',
            'skill' => 'Skills',
            'social' => 'Social network',
            'survey' => 'Surveys',
            'work' => 'Assignments',
            'ticket' => 'Support tickets',
            'tracking' => 'Reporting',
            'webservice' => 'Webservices',
            'catalog' => 'Catalogue',
            'catalogue' => 'Catalogue',
            'ai_helpers' => 'AI helpers',
        ];

        // Build label map (translated). For keys not in $transform, use Title Case of ns.
        $labelMap = [];
        foreach ($namespaces as $ns) {
            if (isset($transform[$ns])) {
                $labelMap[$ns] = $this->translator->trans($transform[$ns]);
            } else {
                $key = ucfirst(str_replace('_', ' ', $ns));
                $labelMap[$ns] = $this->translator->trans($key);
            }
        }

        // Sort by translated label (locale-aware)
        $collator = class_exists(Collator::class) ? new Collator($request->getLocale()) : null;
        usort($namespaces, function ($a, $b) use ($labelMap, $collator): int {
            return $collator
                ? (int) $collator->compare($labelMap[$a], $labelMap[$b])
                : strcasecmp($labelMap[$a], $labelMap[$b]);
        });

        // Optional: keep AI helpers near the top (second position)
        $idx = array_search('ai_helpers', $namespaces, true);
        if (false !== $idx) {
            array_splice($namespaces, $idx, 1);
            array_splice($namespaces, 1, 0, ['ai_helpers']);
        }

        return [$namespaces, $labelMap];
    }

    /**
     * Build environment diagnostics for the "search" settings page.
     */
    private function buildSearchDiagnostics(SettingsManager $manager): array
    {
        $searchEnabled = (string) $manager->getSetting('search.search_enabled');

        // Base status rows (Xapian extension + directory checks + custom fields)
        $indexDir = $this->searchIndexPathResolver->getIndexDir();

        $xapianLoaded = \extension_loaded('xapian');
        $dirExists = is_dir($indexDir);
        $dirWritable = is_writable($indexDir);
        $fieldsCount = $this->entityManager
            ->getRepository(SearchEngineField::class)
            ->count([])
        ;

        $statusRows = [
            [
                'label' => $this->translator->trans('Xapian module installed'),
                'ok' => $xapianLoaded,
            ],
            [
                'label' => $this->translator->trans('The directory exists').' - '.$indexDir,
                'ok' => $dirExists,
            ],
            [
                'label' => $this->translator->trans('Is writable').' - '.$indexDir,
                'ok' => $dirWritable,
            ],
            [
                'label' => $this->translator->trans('Available custom search fields'),
                'ok' => $fieldsCount > 0,
            ],
        ];

        // External converters (ps2pdf, pdftotext, ...)
        $tools = [];
        $toolsWarning = null;

        $isWindows = DIRECTORY_SEPARATOR === '\\';

        if ($isWindows) {
            $toolsWarning = $this->translator->trans(
                'You are using Chamilo on a Windows platform. Document conversion helpers are not available for full-text indexing.'
            );
        } else {
            $programs = ['ps2pdf', 'pdftotext', 'catdoc', 'html2text', 'unrtf', 'catppt', 'xls2csv'];

            foreach ($programs as $program) {
                $output = [];
                $returnVar = null;

                // Same behaviour as "which $program" in Chamilo 1
                @exec('which '.escapeshellarg($program), $output, $returnVar);
                $path = $output[0] ?? '';
                $installed = '' !== $path;

                $tools[] = [
                    'name' => $program,
                    'path' => $path,
                    'ok' => $installed,
                ];
            }
        }

        return [
            // Whether full-text search is enabled at all
            'enabled' => ('true' === $searchEnabled),
            // Xapian + directory + custom fields
            'status_rows' => $statusRows,
            // External converters
            'tools' => $tools,
            'tools_warning' => $toolsWarning,
        ];
    }

    /**
     * Settings that exist in the database but are not yet implemented in Chamilo 2.x.
     * Rendered as disabled with a "not yet supported" notice in the settings UI.
     * Format: 'category.variable'.
     *
     * @return string[]
     */
    private function getUnsupportedSettings(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    private function getJsonTextareaFields(FormInterface $form, array $templateMap): array
    {
        $fields = [];

        foreach ($form->all() as $name => $field) {
            if (!$field->getConfig()->getType()->getInnerType() instanceof TextareaType) {
                continue;
            }

            $constraints = $field->getConfig()->getOption('constraints', []);
            foreach ($constraints as $constraint) {
                if ($constraint instanceof Json) {
                    $fields[] = $name;

                    continue 2;
                }
            }

            if (isset($templateMap[$name])) {
                $fields[] = $name;
            }
        }

        return $fields;
    }
}
