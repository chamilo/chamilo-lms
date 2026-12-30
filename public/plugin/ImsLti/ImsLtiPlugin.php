<?php

/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CourseBundle\Entity\CShortcut;
use Chamilo\CourseBundle\Repository\CShortcutRepository;
use Chamilo\LtiBundle\Entity\ExternalTool;
use Chamilo\LtiBundle\Entity\LineItem;
use Chamilo\LtiBundle\Entity\Platform;
use Chamilo\LtiBundle\Entity\Token;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\SafeHttpClientHelper;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Firebase\JWT\JWK;

/**
 * Description of MsiLti.
 *
 * @author Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 */
class ImsLtiPlugin extends Plugin
{
    const TABLE_TOOL = 'plugin_ims_lti_tool';
    const TABLE_PLATFORM = 'plugin_ims_lti_platform';

    public $isAdminPlugin = true;

    protected function __construct()
    {
        $version = '1.9.0';
        $author = 'Angel Fernando Quiroz Campos';

        $settings = [
            Display::return_message(
                'Platform keys are shown after installation and when the plugin is enabled.',
                'info',
                false
            ) => 'html',
        ];

        if (!self::isOpenSslAvailable()) {
            $settings = [
                self::getOpenSslRequirementMessageHtml() => 'html',
            ] + $settings;
        }

        parent::__construct($version, $author, $settings);

        $this->setCourseSettings();
    }

    /**
     * Get the class instance.
     *
     * @staticvar MsiLtiPlugin $result
     *
     * @return ImsLtiPlugin
     */
    public static function create()
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    public function syncPlatformKeyPairWithPluginState(): void
    {
        $em = Database::getManager();

        try {
            /** @var Platform|null $platform */
            $platform = $em->getRepository(Platform::class)->findOneBy([]);
        } catch (\Throwable $e) {
            error_log('[ImsLti] Unable to sync platform key pair: '.$e->getMessage());

            return;
        }

        if ($this->isEnabledForCurrentAccessUrl()) {
            if (!self::isOpenSslAvailable()) {
                error_log('[ImsLti] PHP OpenSSL extension is not available. Platform keys cannot be generated.');

                return;
            }

            if (!$platform) {
                $this->ensurePlatformKeys();
            }

            return;
        }

        if ($platform) {
            $em->remove($platform);
            $em->flush();
        }
    }

    private function getPlatformKeyPairStatusMessage(): string
    {
        $platform = null;
        $platformStateNote = null;

        try {
            $em = Database::getManager();

            /** @var Platform|null $platform */
            $platform = $em->getRepository(Platform::class)->findOneBy([]);
        } catch (\Throwable $e) {
            error_log('[ImsLti] Unable to read platform key pair status: '.$e->getMessage());
            $platformStateNote = 'Platform key storage is not available yet.';
        }

        $isOpenSslAvailable = self::isOpenSslAvailable();
        $isEnabled = $this->isEnabledForCurrentAccessUrl();
        $kid = $platform ? (string) $platform->getKid() : 'Not generated';
        $hasPublicKey = $platform && !empty($platform->publicKey);
        $hasPrivateKey = $platform && '' !== trim((string) $platform->getPrivateKey());

        $rows = [
            '<li><strong>Status:</strong> '.($isEnabled ? 'Enabled' : 'Disabled').'</li>',
            '<li><strong>KID:</strong> '.htmlspecialchars($kid, ENT_QUOTES).'</li>',
            '<li><strong>Public key configured:</strong> '.($hasPublicKey ? 'Yes' : 'No').'</li>',
            '<li><strong>Private key configured:</strong> '.($hasPrivateKey ? 'Yes' : 'No').'</li>',
        ];

        if (!$isOpenSslAvailable) {
            $rows[] = '<li><strong>OpenSSL:</strong> Not available. Enable the PHP OpenSSL extension before enabling this plugin or generating platform keys.</li>';
        }

        if ($platformStateNote) {
            $rows[] = '<li><strong>Note:</strong> '.htmlspecialchars($platformStateNote, ENT_QUOTES).'</li>';
        } elseif (!$isEnabled) {
            $rows[] = '<li><strong>Note:</strong> Keys are generated when the plugin is enabled from the plugins list.</li>';
        }

        $message = '<div class="space-y-2">'
            .'<p class="mb-2">Current platform key pair status.</p>'
            .'<ul class="list-disc ps-5 space-y-1">'.implode('', $rows).'</ul>'
            .'</div>';

        $messageType = $isOpenSslAvailable ? ($isEnabled ? 'info' : 'warning') : 'error';

        return Display::return_message($message, $messageType, false);
    }

    /**
     * Install the plugin. Setup the database.
     *
     * @throws \Doctrine\ORM\Tools\ToolsException
     */
    public function install()
    {
        $this->createPluginTables();
    }

    /**
     * Save configuration for plugin.
     *
     * Generate a new key pair for platform when enabling plugin.
     *
     * @throws \Doctrine\ORM\OptimisticLockException
     *
     * @return $this|Plugin
     */
    public function performActionsAfterConfigure()
    {
        $this->syncPlatformKeyPairWithPluginState();

        return $this;
    }

    /**
     * Unistall plugin. Clear the database.
     */
    public function uninstall()
    {
        try {
            // The course shortcuts are found through the external tools: remove them before dropping the tables.
            $this->removeTools();
            $this->dropPluginTables();
        } catch (Exception $e) {
            error_log('Error while uninstalling IMS/LTI plugin: '.$e->getMessage());
        }
    }

    public function findCourseToolByLink(Course $course, ExternalTool $ltiTool): ?CShortcut
    {
        if (!$ltiTool->hasResourceNode()) {
            return null;
        }

        $em = Database::getManager();

        /** @var CShortcutRepository $shortcutRepository */
        $shortcutRepository = $em->getRepository(CShortcut::class);

        return $shortcutRepository->findShortcutFromResourceInCourse($ltiTool, $course);
    }

    public function updateCourseTool(CShortcut $courseTool, ExternalTool $ltiTool): void
    {
        if (!$ltiTool->hasResourceNode()) {
            throw new RuntimeException('External LTI tool has no resource node.');
        }

        $courseTool
            ->setTitle($ltiTool->getTitle())
            ->setShortCutNode($ltiTool->getResourceNode())
        ;
        $courseTool->target = 'iframe' === $ltiTool->getDocumentTarget() ? '_self' : '_blank';

        $em = Database::getManager();
        $em->persist($courseTool);
        $em->flush();
    }

    /**
     * Add the course tool shortcut.
     */
    public function addCourseTool(Course $course, ExternalTool $ltiTool, bool $isVisible = true): void
    {
        $this->addCourseShortcut($course, null, $ltiTool, $isVisible);
    }

    private function toolBelongsToCourse(Course $course, ExternalTool $tool): bool
    {
        return null !== $this->findCourseToolByLink($course, $tool)
            || null !== $tool->getFirstResourceLinkFromCourseSession($course);
    }

    /**
     * Add the course session tool shortcut.
     */
    public function addCourseSessionTool(
        Course $course,
        Session $session,
        ExternalTool $ltiTool,
        bool $isVisible = true
    ): void {
        $this->addCourseShortcut($course, $session, $ltiTool, $isVisible);
    }

    private function addCourseShortcut(
        Course $course,
        ?Session $session,
        ExternalTool $ltiTool,
        bool $isVisible
    ): void {
        if (!$ltiTool->hasResourceNode()) {
            throw new RuntimeException('External LTI tool has no resource node.');
        }

        $user = api_get_user_entity();
        if (!$user instanceof User) {
            throw new RuntimeException('Current user not found.');
        }

        $em = Database::getManager();

        if (null === $ltiTool->getFirstResourceLinkFromCourseSession($course, $session)) {
            $ltiTool->addCourseLink($course, $session);
            $em->persist($ltiTool);
        }

        /** @var CShortcutRepository $shortcutRepository */
        $shortcutRepository = $em->getRepository(CShortcut::class);
        $shortcut = $shortcutRepository->addShortCut($ltiTool, $user, $course, $session);
        $shortcut
            ->setTitle($ltiTool->getTitle())
            ->setShortCutNode($ltiTool->getResourceNode())
        ;
        $shortcut->target = 'iframe' === $ltiTool->getDocumentTarget() ? '_self' : '_blank';

        $em->persist($shortcut);

        if ($isVisible) {
            $shortcutRepository->setVisibilityPublished($shortcut, $course, $session);
        } else {
            $shortcutRepository->setVisibilityDraft($shortcut, $course, $session);
        }

        $em->flush();
    }

    public static function isInstructor()
    {
        api_is_allowed_to_edit(false, true);
    }

    /**
     * @return array
     */
    public static function getRoles(User $user)
    {
        $roles = ['http://purl.imsglobal.org/vocab/lis/v2/system/person#User'];

        if (HRM === $user->getStatus()) {
            $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/membership#Mentor';
            $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/institution/person#Mentor';

            return $roles;
        }

        if (!api_is_allowed_to_edit(false, true)) {
            $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/membership#Learner';
            $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/institution/person#Student';

            if ($user->getStatus() === INVITEE) {
                $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/institution/person#Guest';
            }

            return $roles;
        }

        $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/institution/person#Instructor';
        $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/membership#Instructor';

        if (api_is_platform_admin_by_id($user->getId())) {
            $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/institution/person#Administrator';
            $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/system/person#SysAdmin';
            $roles[] = 'http://purl.imsglobal.org/vocab/lis/v2/system/person#Administrator';
        }

        return $roles;
    }

    /**
     * @return string
     */
    public static function getUserRoles(User $user)
    {
        if (HRM === $user->getStatus()) {
            return 'urn:lti:role:ims/lis/Mentor';
        }

        if ($user->getStatus() === INVITEE) {
            return 'Learner,urn:lti:role:ims/lis/Learner/GuestLearner';
        }

        if (!api_is_allowed_to_edit(false, true)) {
            return 'Learner';
        }

        $roles = ['Instructor'];

        if (api_is_platform_admin_by_id($user->getId())) {
            $roles[] = 'urn:lti:role:ims/lis/Administrator';
        }

        return implode(',', $roles);
    }

    /**
     * @param int $userId
     *
     * @return string
     */
    public static function generateToolUserId($userId)
    {
        $siteName = api_get_setting('siteName');
        $institution = api_get_setting('Institution');
        $toolUserId = "$siteName - $institution - $userId";
        $toolUserId = api_replace_dangerous_char($toolUserId);

        return $toolUserId;
    }

    /**
     * @return string
     */
    public static function getLaunchUserIdClaim(ExternalTool $tool, User $user)
    {
        if (null !== $tool->getParent()) {
            $tool = $tool->getParent();
        }

        $replacement = $tool->getReplacementForUserId();

        if (empty($replacement)) {
            if ($tool->getVersion() === ImsLti::V_1P1) {
                return self::generateToolUserId($user->getId());
            }

            return (string) $user->getId();
        }

        $replaced = str_replace(
            ['$User.id', '$User.username'],
            [$user->getId(), $user->getUsername()],
            $replacement
        );

        return $replaced;
    }

    /**
     * @return string
     */
    public static function getRoleScopeMentor(User $currentUser, ExternalTool $tool)
    {
        $scope = self::getRoleScopeMentorAsArray($currentUser, $tool, true);

        return implode(',', $scope);
    }

    /**
     * Tool User IDs which the user HRM can access as a mentor.
     *
     * @param bool $generateIdForTool. Optional. Set TRUE for LTI 1.x.
     *
     * @return array
     */
    public static function getRoleScopeMentorAsArray(User $user, ExternalTool $tool, $generateIdForTool = false)
    {
        if (HRM !== $user->getStatus()) {
            return [];
        }

        $followedUsers = UserManager::get_users_followed_by_hrm($user->getId(), 0, true);
        $scope = [];
        /** @var array $userInfo */
        foreach ($followedUsers as $userInfo) {
            if ($generateIdForTool) {
                $followedUser = api_get_user_entity($userInfo['user_id']);

                $scope[] = self::getLaunchUserIdClaim($tool, $followedUser);
            } else {
                $scope[] = (string) $userInfo['user_id'];
            }
        }

        return $scope;
    }

    /**
     * @throws \Doctrine\ORM\OptimisticLockException
     */
    public function saveItemAsLtiLink(array $contentItem, ExternalTool $baseLtiTool, Course $course)
    {
        $em = Database::getManager();
        $ltiToolRepo = $em->getRepository(ExternalTool::class);

        $url = empty($contentItem['url']) ? $baseLtiTool->getLaunchUrl() : $contentItem['url'];

        /** @var ExternalTool|null $newLtiTool */
        $newLtiTool = null;

        /** @var ExternalTool[] $candidates */
        $candidates = $ltiToolRepo->findBy(['launchUrl' => $url]);

        foreach ($candidates as $candidate) {
            if ($this->toolBelongsToCourse($course, $candidate)) {
                $newLtiTool = $candidate;
                break;
            }
        }

        if (null === $newLtiTool) {
            $newLtiTool = new ExternalTool();
            $newLtiTool
                ->setLaunchUrl($url)
                ->setParent($baseLtiTool)
                ->setTitle($baseLtiTool->getTitle())
                ->setDescription($baseLtiTool->getDescription())
                ->setDocumenTarget($baseLtiTool->getDocumentTarget())
                ->setVersion($baseLtiTool->getVersion())
                ->setCustomParams($baseLtiTool->getCustomParams())
                ->setPrivacy(
                    $baseLtiTool->isSharingName(),
                    $baseLtiTool->isSharingEmail(),
                    $baseLtiTool->isSharingPicture()
                )
                ->setReplacementForUserId($baseLtiTool->getReplacementForUserId());

            if ($baseLtiTool->getVersion() === ImsLti::V_1P3) {
                $newLtiTool
                    ->setClientId($baseLtiTool->getClientId())
                    ->setLoginUrl($baseLtiTool->getLoginUrl())
                    ->setRedirectUrl($baseLtiTool->getRedirectUrl())
                    ->setAdvantageServices($baseLtiTool->getAdvantageServices())
                    ->setJwksUrl($baseLtiTool->getJwksUrl());

                $newLtiTool->publicKey = $baseLtiTool->publicKey;
            } elseif ($baseLtiTool->getVersion() === ImsLti::V_1P1) {
                $newLtiTool
                    ->setConsumerKey($baseLtiTool->getConsumerKey())
                    ->setSharedSecret($baseLtiTool->getSharedSecret());
            }
        }

        $newLtiTool
            ->setTitle(
                !empty($contentItem['title']) ? $contentItem['title'] : $baseLtiTool->getTitle()
            )
            ->setDescription(
                !empty($contentItem['text']) ? $contentItem['text'] : null
            );

        if (!empty($contentItem['custom'])) {
            $newLtiTool->setCustomParams(
                $newLtiTool->encodeCustomParams($contentItem['custom'])
            );
        }

        $em->persist($newLtiTool);
        $em->flush();

        $courseTool = $this->findCourseToolByLink($course, $newLtiTool);

        if ($courseTool) {
            $this->updateCourseTool($courseTool, $newLtiTool);

            return;
        }

        $this->addCourseTool($course, $newLtiTool);
    }

    /**
     * @return ImsLtiServiceResponse|null
     */
    public function processServiceRequest(array $allowedEvaluationIds = [])
    {
        $xml = $this->getRequestXmlElement();

        if (empty($xml)) {
            return null;
        }

        $request = ImsLtiServiceRequestFactory::create($xml);
        $request->setAllowedEvaluationIds($allowedEvaluationIds);

        return $request->process();
    }

    /**
     * @param int $toolId
     *
     * @return bool
     */
    public static function existsToolInCourse($toolId, Course $course)
    {
        $em = Database::getManager();

        /** @var ExternalTool|null $tool */
        $tool = $em->find(ExternalTool::class, (int) $toolId);

        if (!$tool) {
            return false;
        }

        $plugin = self::create();

        return null !== $plugin->findCourseToolByLink($course, $tool)
            || null !== $tool->getFirstResourceLinkFromCourseSession($course);
    }

    /**
     * @param string $configUrl
     *
     * @throws Exception
     *
     * @return string
     */
    public function getLaunchUrlFromCartridge($configUrl)
    {
        $launchUrl = ImsLtiCartridge::resolveLaunchUrl($configUrl);

        if (null === $launchUrl) {
            throw new Exception($this->get_lang('LaunchUrlNotFound'));
        }

        return $launchUrl;
    }

    public function trimParams(array &$params)
    {
        foreach ($params as $key => $value) {
            $newValue = preg_replace('/\s+/', ' ', $value);
            $params[$key] = trim($newValue);
        }
    }

    /**
     * @return array
     */
    public function removeUrlParamsFromLaunchParams(ExternalTool $tool, array &$params)
    {
        $urlQuery = parse_url($tool->getLaunchUrl(), PHP_URL_QUERY);

        if (empty($urlQuery)) {
            return $params;
        }

        $queryParams = [];
        parse_str($urlQuery, $queryParams);
        $queryKeys = array_keys($queryParams);

        foreach ($queryKeys as $key) {
            if (isset($params[$key])) {
                unset($params[$key]);
            }
        }
    }

    /**
     * @return string
     */
    public static function getIssuerUrl()
    {
        $webPath = api_get_path(WEB_PATH);

        return trim($webPath, " /");
    }

    public static function getCoursesForParentTool(ExternalTool $tool, Session $session = null)
    {
        if (!$tool->isGlobal()) {
            return [];
        }

        $resourceNode = $tool->getResourceNode();

        if (!$resourceNode) {
            return [];
        }

        $courses = [];

        foreach ($resourceNode->getChildren() as $childNode) {
            foreach ($childNode->getResourceLinks() as $link) {
                $course = $link->getCourse();

                if (!$course) {
                    continue;
                }

                if ($session) {
                    $linkSession = $link->getSession();

                    if (!$linkSession || $linkSession->getId() !== $session->getId()) {
                        continue;
                    }
                }

                $courses[$course->getId()] = $course;
            }
        }

        return array_values($courses);
    }

    /**
     * Only http(s) may be saved for any tool URL (jwks_url, launch_url, login_url, redirect_url).
     * The JWKS fetch itself (getToolPublicKey()) is already protected against SSRF by
     * SafeHttpClientHelper (private/loopback/reserved ranges, redirects, scheme); the other three
     * are never fetched server-side, but are echoed back into a <form action> at launch time
     * (form.php, login.php, auth.php), so rejecting an unsafe scheme (file://, javascript:, ...) at
     * save time keeps that output from ever being asked to render one.
     *
     * Beyond the scheme, the URL must also be well-formed (FILTER_VALIDATE_URL, non-empty host)
     * and contain none of the characters that would break out of an HTML attribute if it is ever
     * echoed without being re-escaped at that point: quotes, angle brackets, whitespace and
     * control characters are all rejected, even though some of them are technically legal in a
     * URL. This matters most for a value extracted from cartridge XML (see
     * ImsLtiCartridge::extractLaunchUrlFromCartridgeXml()), which is not otherwise trusted.
     */
    public static function isHttpUrl(string $url): bool
    {
        $scheme = parse_url($url, \PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return false;
        }

        $host = parse_url($url, \PHP_URL_HOST);
        if (!is_string($host) || '' === $host) {
            return false;
        }

        if (1 === preg_match('/[\s"\'<>\x00-\x1f\x7f]/', $url)) {
            return false;
        }

        return false !== filter_var($url, \FILTER_VALIDATE_URL);
    }

    /**
     * It gets the public key from jwks or rsa keys.
     *
     * @return mixed|string|null
     */
    public function getToolPublicKey($tool): string
    {
        if (empty($tool)) {
            return '';
        }

        if (!empty($tool->publicKey)) {
            return (string) $tool->publicKey;
        }

        if (empty($tool->getJwksUrl())) {
            return '';
        }

        try {
            $jwksRaw = SafeHttpClientHelper::create()
                ->request('GET', (string) $tool->getJwksUrl(), SafeHttpClientHelper::withChamiloProxy(['timeout' => 10]))
                ->getContent();
        } catch (\Throwable $e) {
            return '';
        }
        if (false === $jwksRaw || '' === trim($jwksRaw)) {
            return '';
        }

        $publicKeySet = json_decode($jwksRaw, true);
        if (
            !is_array($publicKeySet) ||
            empty($publicKeySet['keys']) ||
            !is_array($publicKeySet['keys'])
        ) {
            return '';
        }

        $keys = \Firebase\JWT\JWK::parseKeySet($publicKeySet);

        if (empty($keys) || !is_array($keys)) {
            return '';
        }

        foreach ($keys as $kid => $parsedKey) {
            if (!$parsedKey instanceof \Firebase\JWT\Key) {
                continue;
            }

            $keyMaterial = $parsedKey->getKeyMaterial();

            if (is_string($keyMaterial) && '' !== trim($keyMaterial)) {
                return $keyMaterial;
            }

            if (
                class_exists(\OpenSSLAsymmetricKey::class)
                && $keyMaterial instanceof \OpenSSLAsymmetricKey
                && function_exists('openssl_pkey_get_details')
            ) {
                $details = openssl_pkey_get_details($keyMaterial);
                if (!empty($details['key'])) {
                    return $details['key'];
                }
            }
        }

        return '';
    }

    /**
     * @return string
     */
    protected function getConfigExtraText()
    {
        $text = $this->get_lang('ImsLtiDescription');
        $text .= sprintf(
            $this->get_lang('ManageToolButton'),
            api_get_path(WEB_PLUGIN_PATH).'ImsLti/admin.php'
        );

        return $text;
    }

    /**
     * Creates the plugin tables on database.
     *
     * @throws \Doctrine\ORM\Tools\ToolsException
     */
    private function createPluginTables()
    {
        $em = Database::getManager();

        $metadata = $this->getLtiMetadata();
        $tableNames = array_map(
            static fn ($classMetadata) => $classMetadata->getTableName(),
            $metadata
        );

        if ($em->getConnection()->createSchemaManager()->tablesExist($tableNames)) {
            return;
        }

        PluginSchemaHelper::update($em, $metadata);
    }

    /**
     * Drops the plugin tables on database.
     */
    private function dropPluginTables()
    {
        $em = Database::getManager();

        $metadata = $this->getLtiMetadata();
        $tableNames = array_map(
            static fn ($classMetadata) => $classMetadata->getTableName(),
            $metadata
        );

        if (!$em->getConnection()->createSchemaManager()->tablesExist([$tableNames[0]])) {
            return;
        }

        PluginSchemaHelper::drop($em, $metadata);
    }

    /**
     * Remove the course shortcuts (CShortcut) pointing to the external tools, as delete.php does for one tool.
     */
    private function removeTools(): void
    {
        $em = Database::getManager();
        $toolTable = $em->getClassMetadata(ExternalTool::class)->getTableName();
        if (!$em->getConnection()->createSchemaManager()->tablesExist([$toolTable])) {
            return;
        }

        /** @var CShortcutRepository $shortcutRepository */
        $shortcutRepository = $em->getRepository(CShortcut::class);

        foreach ($em->getRepository(ExternalTool::class)->findAll() as $tool) {
            if (!$tool->hasResourceNode()) {
                continue;
            }

            foreach ($shortcutRepository->getShortcutsFromResource($tool) as $shortcut) {
                $em->remove($shortcut);
            }
        }

        $em->flush();
    }

    /**
     * Set the course settings.
     */
    private function setCourseSettings()
    {
        $button = Display::toolbarButton(
            $this->get_lang('ConfigureExternalTool'),
            api_get_path(WEB_PLUGIN_PATH).'ImsLti/configure.php?'.api_get_cidreq(),
            'cog',
            'primary'
        );

        // This setting won't be saved in the database.
        $this->course_settings = [
            [
                'name' => $this->get_lang('ImsLtiDescription').$button.'<hr>',
                'type' => 'html',
            ],
        ];
    }

    /**
     * @return SimpleXMLElement|null
     */
    private function getRequestXmlElement()
    {
        $request = file_get_contents("php://input");

        if (empty($request)) {
            return null;
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($request, SimpleXMLElement::class, LIBXML_NONET);

        return $xml !== false ? $xml : null;
    }

    /**
     * Generate a key pair and key id for the platform.
     *
     * Rerturn a associative array like ['kid' => '...', 'private' => '...', 'public' => '...'].
     *
     * @return array
     */
    private static function generatePlatformKeys()
    {
        if (!self::isOpenSslAvailable()) {
            throw new RuntimeException(self::getOpenSslRequirementText());
        }

        $resource = openssl_pkey_new(
            [
                'digest_alg' => 'sha256',
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]
        );

        if (false === $resource) {
            throw new RuntimeException('Unable to generate an OpenSSL private key for the IMS/LTI platform.');
        }

        $privateKey = '';
        if (!openssl_pkey_export($resource, $privateKey) || '' === trim($privateKey)) {
            throw new RuntimeException('Unable to export the generated IMS/LTI private key.');
        }

        $publicKey = openssl_pkey_get_details($resource);
        if (!is_array($publicKey) || empty($publicKey['key'])) {
            throw new RuntimeException('Unable to extract the generated IMS/LTI public key.');
        }

        $kidBytes = openssl_random_pseudo_bytes(10);
        if (false === $kidBytes) {
            throw new RuntimeException('Unable to generate a key identifier for the IMS/LTI platform.');
        }

        return [
            'kid' => bin2hex($kidBytes),
            'private' => $privateKey,
            'public' => $publicKey['key'],
        ];
    }

    private static function isOpenSslAvailable(): bool
    {
        return extension_loaded('openssl')
            && function_exists('openssl_pkey_new')
            && function_exists('openssl_pkey_export')
            && function_exists('openssl_pkey_get_details')
            && function_exists('openssl_random_pseudo_bytes')
            && defined('OPENSSL_KEYTYPE_RSA');
    }

    private static function getOpenSslRequirementText(): string
    {
        return 'The IMS/LTI client plugin requires the PHP OpenSSL extension to generate LTI 1.3 platform keys. Enable the OpenSSL extension in PHP and reload the web server before enabling this plugin.';
    }

    private static function getOpenSslRequirementMessageHtml(): string
    {
        return Display::return_message(self::getOpenSslRequirementText(), 'error', false);
    }

    private function getLtiMetadata(): array
    {
        $em = Database::getManager();

        return [
            $em->getClassMetadata(ExternalTool::class),
            $em->getClassMetadata(LineItem::class),
            $em->getClassMetadata(Platform::class),
            $em->getClassMetadata(Token::class),
        ];
    }

    public function ensurePlatformKeys(): Platform
    {
        $em = Database::getManager();

        /** @var Platform|null $platform */
        $platform = $em->getRepository(Platform::class)->findOneBy([]);

        if ($platform) {
            return $platform;
        }

        $platform = new Platform();

        $keyPair = self::generatePlatformKeys();

        $platform->setKid($keyPair['kid']);
        $platform->publicKey = $keyPair['public'];
        $platform->setPrivateKey($keyPair['private']);

        $em->persist($platform);
        $em->flush();

        return $platform;
    }
}
