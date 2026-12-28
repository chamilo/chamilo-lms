<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\PluginBundle\UserRemoteService\UserRemoteService;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

class UserRemoteServicePlugin extends Plugin
{
    public const TABLE = 'plugin_user_remote_service';
    public const DEFAULT_ICON = 'mdi-web';

    /**
     * The icons an administrator can choose for the menu entry of a service (MDI classes).
     */
    public const ICONS = [
        'mdi-web',
        'mdi-link-variant',
        'mdi-open-in-new',
        'mdi-application',
        'mdi-apps',
        'mdi-home',
        'mdi-office-building',
        'mdi-school',
        'mdi-book-open-variant',
        'mdi-library',
        'mdi-certificate',
        'mdi-clipboard-check',
        'mdi-file-document',
        'mdi-folder',
        'mdi-cloud',
        'mdi-database',
        'mdi-chart-bar',
        'mdi-calendar',
        'mdi-email',
        'mdi-forum',
        'mdi-chat',
        'mdi-video',
        'mdi-video-account',
        'mdi-podcast',
        'mdi-newspaper',
        'mdi-account-group',
        'mdi-account-tie',
        'mdi-shield-account',
        'mdi-briefcase',
        'mdi-store',
        'mdi-cart',
        'mdi-tools',
        'mdi-puzzle',
        'mdi-robot',
        'mdi-translate',
        'mdi-star',
        'mdi-heart',
        'mdi-information',
        'mdi-help-circle',
        'mdi-lifebuoy',
    ];

    protected function __construct()
    {
        parent::__construct(
            '1.1',
            'Sébastien Ducoulombier',
            [
                'salt' => 'text',
                'hide_link_from_navigation_menu' => 'boolean',
            ]
        );

        $this->isAdminPlugin = true;
    }

    public static function create()
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    public function install()
    {
        $tableName = Database::get_main_table(self::TABLE);
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$tableName])) {
            return;
        }

        $table = new Table($tableName);
        $table->addColumn('id', Types::INTEGER, ['unsigned' => true, 'autoincrement' => true]);
        $table->addColumn('title', Types::TEXT);
        $table->addColumn('url', Types::TEXT);
        $table->addColumn('roles', Types::TEXT, ['notnull' => false, 'default' => null]);
        $table->addColumn('icon', Types::STRING, ['length' => 100, 'notnull' => false, 'default' => null]);
        $table->setPrimaryKey(['id']);
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collate', 'utf8mb4_unicode_ci');
        PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
    }

    public function uninstall()
    {
        $tableName = Database::get_main_table(self::TABLE);
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$tableName])) {
            $schemaManager->dropTable($tableName);
        }
    }

    public function salt()
    {
        return trim((string) $this->get('salt'));
    }

    public function get_hide_link_from_navigation_menu()
    {
        return 'true' === (string) $this->get('hide_link_from_navigation_menu');
    }

    public function isConfigured()
    {
        return '' !== $this->salt();
    }

    public function getServices()
    {
        $rows = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('id', 'title', 'url', 'roles', 'icon')
            ->from(Database::get_main_table(self::TABLE))
            ->orderBy('title', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative()
        ;
        $services = [];

        foreach ($rows as $row) {
            $service = new UserRemoteService();
            $service
                ->setId((int) $row['id'])
                ->setTitle((string) $row['title'])
                ->setURL((string) $row['url'])
                ->setRoles($this->decodeRoles($row['roles']))
                ->setIcon(null === $row['icon'] ? null : (string) $row['icon'])
            ;
            $services[] = $service;
        }

        return $services;
    }

    /**
     * @param string       $title
     * @param string       $url
     * @param list<string> $roles the role codes allowed to see the service, empty for every user
     * @param string       $icon  one of self::ICONS (see filterIcon())
     */
    public function addService($title, $url, array $roles = [], string $icon = self::DEFAULT_ICON)
    {
        $title = trim((string) $title);
        $url = $this->normalizeUrl((string) $url);

        if ('' === $title || !$this->isValidHttpUrl($url)) {
            return false;
        }

        Database::getManager()->getConnection()->createQueryBuilder()
            ->insert(Database::get_main_table(self::TABLE))
            ->values(['title' => ':title', 'url' => ':url', 'roles' => ':roles', 'icon' => ':icon'])
            ->setParameter('title', $title)
            ->setParameter('url', $url)
            ->setParameter('roles', $this->encodeRoles($roles))
            ->setParameter('icon', $this->filterIcon($icon))
            ->executeStatement()
        ;

        return true;
    }

    /**
     * @param list<string> $roles the role codes allowed to see the service, empty for every user
     */
    public function updateServiceRoles(int $serviceId, array $roles): bool
    {
        if ($serviceId <= 0) {
            return false;
        }

        Database::getManager()->getConnection()->createQueryBuilder()
            ->update(Database::get_main_table(self::TABLE))
            ->set('roles', ':roles')
            ->where('id = :id')
            ->setParameter('roles', $this->encodeRoles($roles))
            ->setParameter('id', $serviceId)
            ->executeStatement()
        ;

        return true;
    }

    public function updateServiceIcon(int $serviceId, string $icon): bool
    {
        if ($serviceId <= 0) {
            return false;
        }

        Database::getManager()->getConnection()->createQueryBuilder()
            ->update(Database::get_main_table(self::TABLE))
            ->set('icon', ':icon')
            ->where('id = :id')
            ->setParameter('icon', $this->filterIcon($icon))
            ->setParameter('id', $serviceId)
            ->executeStatement()
        ;

        return true;
    }

    /**
     * Keeps the posted icon only if the administrator could choose it, the default one otherwise:
     * the value ends up in a class attribute of the menu.
     */
    public function filterIcon(mixed $postedIcon): string
    {
        return \is_string($postedIcon) && \in_array($postedIcon, self::ICONS, true) ? $postedIcon : self::DEFAULT_ICON;
    }

    /**
     * The icon of the menu entry of a service: the default one for a service saved without one.
     */
    public function getServiceIcon(UserRemoteService $service): string
    {
        return $this->filterIcon($service->getIcon());
    }

    /**
     * The roles an administrator can choose from: the ones of the user form, by normalized code.
     *
     * @return array<string, string> role code => label
     */
    public function getRoleOptions(): array
    {
        $options = [];

        foreach (UserManager::getAllowedRoleOptionsForUserForm() as $code => $label) {
            $options[api_normalize_role_code((string) $code)] = (string) $label;
        }

        return $options;
    }

    /**
     * Keeps only the posted role codes that the administrator could choose (mass-assignment defense).
     *
     * @return list<string>
     */
    public function filterRoles(mixed $postedRoles): array
    {
        if (!is_array($postedRoles)) {
            return [];
        }

        $allowed = array_keys($this->getRoleOptions());
        $roles = array_map('api_normalize_role_code', array_filter($postedRoles, 'is_string'));

        return array_values(array_unique(array_intersect($roles, $allowed)));
    }

    /**
     * A service without roles is for every user. Otherwise the user must hold one of its roles
     * themselves: the role hierarchy is not applied, because every staff role implies ROLE_STUDENT
     * and "Learner" would then mean everyone.
     */
    public function isServiceVisibleToUser(UserRemoteService $service, User $user): bool
    {
        $allowedRoles = $service->getRoles();

        if ([] === $allowedRoles) {
            return true;
        }

        $userRoles = array_map('api_normalize_role_code', $user->getRoles());

        return [] !== array_intersect($allowedRoles, $userRoles);
    }

    /**
     * The entries of the left sidebar menu (see UserRemoteServiceEventSubscriber): one per service
     * the user may see, opening the service in the iframe page.
     *
     * @return list<array{label: string, url: string, icon: string}>
     */
    public function getSidebarMenuItems(User $user): array
    {
        $items = [];

        foreach ($this->getMenuServices($user) as $service) {
            $items[] = [
                'label' => $service->getTitle(),
                'url' => '/plugin/'.$this->get_name().'/iframe.php?serviceId='.$service->getId(),
                'icon' => $this->getServiceIcon($service),
            ];
        }

        return $items;
    }

    public function removeService($service)
    {
        if ($service instanceof UserRemoteService) {
            $serviceId = (int) $service->getId();
        } else {
            $serviceId = (int) $service;
        }

        if (empty($serviceId)) {
            return false;
        }

        Database::getManager()->getConnection()->createQueryBuilder()
            ->delete(Database::get_main_table(self::TABLE))
            ->where('id = :id')
            ->setParameter('id', $serviceId)
            ->executeStatement()
        ;

        return true;
    }

    public function updateService($service)
    {
        if (!$service instanceof UserRemoteService) {
            return false;
        }

        $serviceId = (int) $service->getId();
        $title = trim((string) $service->getTitle());
        $url = $this->normalizeUrl((string) $service->getURL());

        if (empty($serviceId) || '' === $title || !$this->isValidHttpUrl($url)) {
            return false;
        }

        Database::getManager()->getConnection()->createQueryBuilder()
            ->update(Database::get_main_table(self::TABLE))
            ->set('title', ':title')
            ->set('url', ':url')
            ->where('id = :id')
            ->setParameter('title', $title)
            ->setParameter('url', $url)
            ->setParameter('id', $serviceId)
            ->executeStatement()
        ;

        return true;
    }

    public function getActiveServiceId()
    {
        if (!isset($_GET['serviceId'])) {
            return null;
        }

        $serviceId = (int) $_GET['serviceId'];

        return $serviceId > 0 ? $serviceId : null;
    }

    public function getNavigationMenu()
    {
        $user = api_is_anonymous() ? null : api_get_user_entity();

        if (null === $user) {
            return [];
        }

        $menu = [];
        $activeServiceId = $this->getActiveServiceId();

        foreach ($this->getMenuServices($user) as $service) {
            $key = 'service_'.$service->getId();
            $current = (int) $service->getId() === (int) $activeServiceId;

            $menu[$key] = [
                'key' => $key,
                'current' => $current ? 'active' : '',
                'url' => sprintf(
                    '%s%s/iframe.php?serviceId=%d',
                    api_get_path(WEB_PLUGIN_PATH),
                    $this->get_name(),
                    $service->getId()
                ),
                'title' => $service->getTitle(),
            ];
        }

        return $menu;
    }

    public function getServiceHTMLTable()
    {
        return $this->getAdminServicesTableHtml();
    }

    public function getCreationForm()
    {
        $form = new FormValidator('creationForm');
        $titleText = $form->addText('title', $this->get_lang('ServiceTitle'));
        $urlText = $form->addText('url', $this->get_lang('ServiceURL'));
        $form->addButtonCreate($this->get_lang('CreateService'));

        if ($form->validate()) {
            $this->addService($titleText->getValue(), $urlText->getValue());
        }

        return $form;
    }

    public function getDeletionForm()
    {
        $form = new FormValidator('deletionForm');
        $services = $this->getServices();
        $options = [];

        foreach ($services as $service) {
            $options[$service->getId()] = $service->getTitle();
        }

        $serviceIdSelect = $form->addSelect('serviceId', $this->get_lang('ServicesToDelete'), $options);
        $serviceIdSelect->setMultiple(true);
        $form->addButtonDelete($this->get_lang('DeleteServices'));

        if ($form->validate()) {
            foreach ($serviceIdSelect->getValue() as $serviceId) {
                $this->removeService((int) $serviceId);
            }
        }

        return $form;
    }

    public function getService($id)
    {
        $id = (int) $id;

        if (empty($id)) {
            return null;
        }

        $row = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('id', 'title', 'url', 'roles', 'icon')
            ->from(Database::get_main_table(self::TABLE))
            ->where('id = :id')
            ->setParameter('id', $id)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative()
        ;

        if (empty($row)) {
            return null;
        }

        $service = new UserRemoteService();

        return $service
            ->setId((int) $row['id'])
            ->setTitle((string) $row['title'])
            ->setURL((string) $row['url'])
            ->setRoles($this->decodeRoles($row['roles']))
            ->setIcon(null === $row['icon'] ? null : (string) $row['icon'])
        ;
    }

    public function getIFrame()
    {
        $service = $this->getService($this->getActiveServiceId());

        if (!$this->canUseService($service)) {
            return Display::return_message($this->get_lang('ServiceUnavailable'), 'warning');
        }

        $userInfo = api_get_user_info();
        $sourceUrl = $service->getCustomUserURL($userInfo['username'], $userInfo['id'], $this->salt());

        return sprintf(
            '<div class="rounded-2xl border border-gray-25 bg-white p-2 shadow-sm"><iframe class="h-[75vh] w-full rounded-xl border-0" src="%s" referrerpolicy="no-referrer-when-downgrade"></iframe></div>',
            $this->escape($sourceUrl)
        );
    }

    public function getActiveServiceSpecificUserUrl()
    {
        $service = $this->getService($this->getActiveServiceId());

        if (!$this->canUseService($service)) {
            return null;
        }

        $userInfo = api_get_user_info();

        return $service->getCustomUserRedirectURL($userInfo['id'], $userInfo['username'], $this->salt());
    }

    public function handleAdminPost()
    {
        if ('POST' !== $_SERVER['REQUEST_METHOD']) {
            return;
        }

        $postedToken = isset($_POST['sec_token']) ? (string) $_POST['sec_token'] : '';

        if (!hash_equals($this->getAdminSecurityToken(), $postedToken)) {
            Display::addFlash(Display::return_message($this->get_lang('InvalidSecurityToken'), 'error'));
            $this->redirectToAdmin();
        }

        $action = isset($_POST['form_action']) ? (string) $_POST['form_action'] : '';

        if ('create_service' === $action) {
            $title = isset($_POST['title']) ? trim((string) $_POST['title']) : '';
            $url = isset($_POST['url']) ? trim((string) $_POST['url']) : '';

            if ('' === $title) {
                Display::addFlash(Display::return_message($this->get_lang('InvalidServiceTitle'), 'warning'));
                $this->redirectToAdmin();
            }

            if (!$this->isValidHttpUrl($this->normalizeUrl($url))) {
                Display::addFlash(Display::return_message($this->get_lang('InvalidServiceUrl'), 'warning'));
                $this->redirectToAdmin();
            }

            $this->addService(
                $title,
                $url,
                $this->filterRoles($_POST['roles'] ?? []),
                $this->filterIcon($_POST['icon'] ?? null)
            );
            Display::addFlash(Display::return_message($this->get_lang('ServiceCreated')));
            $this->redirectToAdmin();
        }

        if ('update_service_roles' === $action) {
            $serviceId = isset($_POST['service_id']) ? (int) $_POST['service_id'] : 0;

            if ($this->updateServiceRoles($serviceId, $this->filterRoles($_POST['roles'] ?? []))) {
                Display::addFlash(Display::return_message($this->get_lang('ServiceRolesUpdated')));
            }

            $this->redirectToAdmin();
        }

        if ('update_service_icon' === $action) {
            $serviceId = isset($_POST['service_id']) ? (int) $_POST['service_id'] : 0;

            if ($this->updateServiceIcon($serviceId, $this->filterIcon($_POST['icon'] ?? null))) {
                Display::addFlash(Display::return_message($this->get_lang('ServiceIconUpdated')));
            }

            $this->redirectToAdmin();
        }

        if ('delete_service' === $action) {
            $serviceId = isset($_POST['service_id']) ? (int) $_POST['service_id'] : 0;

            if (!empty($serviceId)) {
                $this->removeService($serviceId);
                Display::addFlash(Display::return_message($this->get_lang('ServiceDeleted')));
            }

            $this->redirectToAdmin();
        }
    }

    public function getAdminPageHtml()
    {
        $html = '<div class="space-y-6">';

        if (!$this->isEnabled()) {
            $html .= Display::return_message($this->get_lang('PluginDisabledWarning'), 'warning');
        }

        if (!$this->isConfigured()) {
            $html .= Display::return_message($this->get_lang('MissingSaltWarning'), 'warning');
        }

        $html .= '<section class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm">';
        $html .= '<div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">';
        $html .= '<div>';
        $html .= '<div class="text-sm font-semibold uppercase tracking-wide text-primary">'.$this->escape($this->get_title()).'</div>';
        $html .= '<h2 class="mt-1 text-2xl font-semibold text-gray-90">'.$this->escape($this->get_lang('ServiceManagement')).'</h2>';
        $html .= '<p class="mt-2 max-w-3xl text-sm text-gray-90">'.$this->escape($this->get_lang('RemoteServicesDescription')).'</p>';
        $html .= '</div>';
        $html .= '<a class="inline-flex items-center gap-2 rounded-lg border border-gray-25 bg-white px-4 py-2 text-sm font-semibold text-gray-90 hover:bg-gray-10" href="'.
            $this->escape(api_get_path(WEB_CODE_PATH).'admin/plugins.php').'">'.
            '<span class="mdi mdi-arrow-left rtl:rotate-180 ch-tool-icon" aria-hidden="true"></span>'.$this->escape(get_lang('Back to plugins')).'</a>';
        $html .= '</div>';
        $html .= '</section>';

        $html .= '<section class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm">';
        $html .= '<h3 class="text-lg font-semibold text-gray-90">'.$this->escape($this->get_lang('AddRemoteService')).'</h3>';
        $html .= '<form class="mt-4 grid gap-4 md:grid-cols-[1fr_2fr_auto] md:items-end" method="post" action="'.$this->escape(api_get_self()).'">';
        $html .= '<input type="hidden" name="sec_token" value="'.$this->escape($this->getAdminSecurityToken()).'">';
        $html .= '<input type="hidden" name="form_action" value="create_service">';
        $html .= '<label class="block"><span class="mb-1 block text-sm font-semibold text-gray-90">'.$this->escape($this->get_lang('ServiceTitle')).'</span>';
        $html .= '<input class="w-full rounded-lg border border-gray-25 px-3 py-2 text-sm" type="text" name="title" required maxlength="255"></label>';
        $html .= '<label class="block"><span class="mb-1 block text-sm font-semibold text-gray-90">'.$this->escape($this->get_lang('ServiceURL')).'</span>';
        $html .= '<input class="w-full rounded-lg border border-gray-25 px-3 py-2 text-sm" type="url" name="url" required placeholder="https://example.org/service"></label>';
        $html .= '<button class="btn btn--primary inline-flex items-center gap-2" type="submit">'.
            '<span class="mdi mdi-plus-box ch-tool-icon" aria-hidden="true"></span>'.$this->escape($this->get_lang('CreateService')).'</button>';
        $html .= '<fieldset class="md:col-span-3">';
        $html .= '<legend class="mb-1 block text-sm font-semibold text-gray-90">'.$this->escape($this->get_lang('Icon')).'</legend>';
        $html .= $this->getIconPickerHtml(self::DEFAULT_ICON, 'create-service');
        $html .= '<p class="mt-1 text-xs text-gray-90">'.$this->escape($this->get_lang('IconHelp')).'</p>';
        $html .= '</fieldset>';
        $html .= '<fieldset class="md:col-span-3">';
        $html .= '<legend class="mb-1 block text-sm font-semibold text-gray-90">'.$this->escape($this->get_lang('Roles')).'</legend>';
        $html .= $this->getRoleCheckboxesHtml([], 'create-service');
        $html .= '<p class="mt-1 text-xs text-gray-90">'.$this->escape($this->get_lang('RolesHelp')).'</p>';
        $html .= '</fieldset>';
        $html .= '</form>';
        $html .= '</section>';

        $html .= '<section class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm">';
        $html .= '<h3 class="text-lg font-semibold text-gray-90">'.$this->escape($this->get_lang('CurrentServices')).'</h3>';
        $html .= '<div class="mt-4">'.$this->getAdminServicesTableHtml().'</div>';
        $html .= '</section>';

        $html .= '</div>';

        return $html;
    }

    public function getAdminServicesTableHtml()
    {
        $services = $this->getServices();

        if (empty($services)) {
            return '<div class="rounded-xl border border-dashed border-gray-25 bg-gray-10 p-6 text-center text-sm text-gray-90">'.
                $this->escape($this->get_lang('NoServicesConfigured')).'</div>';
        }

        $html = '<div class="overflow-x-auto">';
        $html .= '<table class="w-full table-auto border-collapse text-start text-sm">';
        $html .= '<thead class="border-b border-gray-25 bg-gray-10 text-xs uppercase tracking-wide text-gray-90">';
        $html .= '<tr>';
        $html .= '<th class="px-4 py-3">'.$this->escape($this->get_lang('Icon')).'</th>';
        $html .= '<th class="px-4 py-3">'.$this->escape($this->get_lang('ServiceTitle')).'</th>';
        $html .= '<th class="px-4 py-3">'.$this->escape($this->get_lang('ServiceURL')).'</th>';
        $html .= '<th class="px-4 py-3">'.$this->escape($this->get_lang('Roles')).'</th>';
        $html .= '<th class="px-4 py-3">'.$this->escape($this->get_lang('RedirectAccessURL')).'</th>';
        $html .= '<th class="px-4 py-3">'.$this->escape($this->get_lang('VerificationKey')).'</th>';
        $html .= '<th class="px-4 py-3 text-end">'.$this->escape($this->get_lang('Actions')).'</th>';
        $html .= '</tr>';
        $html .= '</thead>';
        $html .= '<tbody class="divide-y divide-gray-25">';
        $roleOptions = $this->getRoleOptions();

        foreach ($services as $service) {
            $redirectUrl = $service->getAccessURL($this->get_name());
            $iframeUrl = sprintf(
                '%s%s/iframe.php?serviceId=%d',
                api_get_path(WEB_PLUGIN_PATH),
                $this->get_name(),
                $service->getId()
            );
            $invalidUrl = !$this->isValidHttpUrl($service->getURL());

            $html .= '<tr class="align-top hover:bg-gray-10">';
            $html .= '<td class="px-4 py-3">'.$this->getServiceIconCellHtml($service).'</td>';
            $html .= '<td class="px-4 py-3 font-semibold text-gray-90">'.$this->escape($service->getTitle()).'</td>';
            $html .= '<td class="px-4 py-3">';
            $html .= '<a class="text-primary hover:underline" href="'.$this->escape($service->getURL()).'" target="_blank" rel="noopener noreferrer">'.$this->escape($service->getURL()).'</a>';
            if ($invalidUrl) {
                $html .= '<div class="mt-1 inline-flex rounded-full bg-danger-light px-2 py-1 text-xs font-semibold text-gray-90">'.$this->escape($this->get_lang('InvalidServiceUrl')).'</div>';
            }
            $html .= '</td>';
            $html .= '<td class="px-4 py-3">'.$this->getServiceRolesCellHtml($service, $roleOptions).'</td>';
            $html .= '<td class="px-4 py-3"><code class="break-all rounded bg-gray-10 px-2 py-1 text-xs text-gray-90">'.$this->escape($redirectUrl).'</code></td>';
            $html .= '<td class="px-4 py-3">';
            if ($this->isConfigured()) {
                $html .= '<code class="break-all rounded bg-gray-10 px-2 py-1 text-xs text-gray-90">'.$this->escape($service->getVerificationKey($this->salt())).'</code>';
                $html .= '<p class="mt-1 text-xs text-gray-90">'.$this->escape($this->get_lang('VerificationKeyHelp')).'</p>';
            } else {
                $html .= '<p class="text-xs text-gray-90">'.$this->escape($this->get_lang('ConfigureSaltFirst')).'</p>';
            }
            $html .= '</td>';
            $html .= '<td class="px-4 py-3 text-end">';
            $html .= '<div class="inline-flex items-center gap-2">';
            $html .= '<a class="ch-tool-icon-button" href="'.$this->escape($iframeUrl).'" title="'.$this->escape($this->get_lang('OpenInIframe')).'">'.
                '<span class="mdi mdi-open-in-new ch-tool-icon" aria-hidden="true"></span><span class="sr-only">'.$this->escape($this->get_lang('OpenInIframe')).'</span></a>';
            $html .= '<a class="ch-tool-icon-button" href="'.$this->escape($redirectUrl).'" title="'.$this->escape($this->get_lang('OpenRedirect')).'">'.
                '<span class="mdi mdi-login-variant ch-tool-icon" aria-hidden="true"></span><span class="sr-only">'.$this->escape($this->get_lang('OpenRedirect')).'</span></a>';
            $html .= '<form method="post" action="'.$this->escape(api_get_self()).'" onsubmit="return confirm(\''.$this->escape($this->escapeJs(get_lang('Please confirm your choice'))).'\');">';
            $html .= '<input type="hidden" name="sec_token" value="'.$this->escape($this->getAdminSecurityToken()).'">';
            $html .= '<input type="hidden" name="form_action" value="delete_service">';
            $html .= '<input type="hidden" name="service_id" value="'.$this->escape((string) $service->getId()).'">';
            $html .= '<button class="ch-tool-icon-button" type="submit" title="'.$this->escape($this->get_lang('DeleteService')).'">'.
                '<span class="mdi mdi-delete ch-tool-icon text-danger" aria-hidden="true"></span><span class="sr-only">'.$this->escape($this->get_lang('DeleteService')).'</span></button>';
            $html .= '</form>';
            $html .= '</div>';
            $html .= '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody>';
        $html .= '</table>';
        $html .= '</div>';

        return $html;
    }

    public function canUseService($service)
    {
        if (!$service instanceof UserRemoteService
            || !$this->isEnabled()
            || !$this->isConfigured()
            || !$this->isValidHttpUrl($service->getURL())
        ) {
            return false;
        }

        return $this->isServiceAllowedToCurrentUser($service);
    }

    /**
     * Administrators may open every service, so that the links of the administration page work
     * whatever roles they chose; the menu itself only follows the roles.
     */
    public function isServiceAllowedToCurrentUser(UserRemoteService $service): bool
    {
        $user = api_get_user_entity();

        return null !== $user && ($this->isServiceVisibleToUser($service, $user) || api_is_platform_admin());
    }

    public function isValidHttpUrl($url)
    {
        $url = trim((string) $url);

        if ('' === $url || false === filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    public function normalizeUrl($url)
    {
        return trim((string) $url);
    }

    /**
     * The services shown in the navigation menus to this user.
     *
     * @return list<UserRemoteService>
     */
    private function getMenuServices(User $user): array
    {
        if (!$this->isEnabled() || $this->get_hide_link_from_navigation_menu() || !$this->isConfigured()) {
            return [];
        }

        return array_values(array_filter(
            $this->getServices(),
            fn (UserRemoteService $service) => $this->isValidHttpUrl($service->getURL())
                && $this->isServiceVisibleToUser($service, $user)
        ));
    }

    /**
     * @param list<string> $selectedRoles
     */
    private function getRoleCheckboxesHtml(array $selectedRoles, string $idPrefix): string
    {
        $html = '<div class="flex flex-wrap gap-x-6 gap-y-2">';

        foreach ($this->getRoleOptions() as $code => $label) {
            $id = $idPrefix.'-'.strtolower($code);
            $html .= '<label class="inline-flex items-center gap-2 text-sm text-gray-90" for="'.$this->escape($id).'">';
            $html .= '<input type="checkbox" name="roles[]" id="'.$this->escape($id).'" value="'.$this->escape($code).'"'.
                (in_array($code, $selectedRoles, true) ? ' checked' : '').'>';
            $html .= $this->escape($label).'</label>';
        }

        return $html.'</div>';
    }

    /**
     * One radio button per icon of self::ICONS, showing the icon itself, its class as tooltip.
     */
    private function getIconPickerHtml(string $selectedIcon, string $idPrefix): string
    {
        $html = '<div class="flex flex-wrap gap-2">';

        foreach (self::ICONS as $icon) {
            $id = $idPrefix.'-icon-'.$icon;
            $html .= '<label class="cursor-pointer" for="'.$this->escape($id).'" title="'.$this->escape($icon).'">';
            $html .= '<input class="peer sr-only" type="radio" name="icon" id="'.$this->escape($id).'" value="'.$this->escape($icon).'"'.
                ($icon === $selectedIcon ? ' checked' : '').'>';
            $html .= '<span class="flex h-10 w-10 items-center justify-center rounded-lg border border-gray-25 text-xl text-gray-90 hover:bg-gray-10 peer-checked:border-primary peer-checked:bg-primary-light peer-checked:text-primary peer-focus-visible:ring-2 peer-focus-visible:ring-primary">';
            $html .= '<span class="mdi '.$this->escape($icon).'" aria-hidden="true"></span><span class="sr-only">'.$this->escape($icon).'</span></span>';
            $html .= '</label>';
        }

        return $html.'</div>';
    }

    private function getServiceIconCellHtml(UserRemoteService $service): string
    {
        $icon = $this->getServiceIcon($service);
        $html = '<span class="mdi '.$this->escape($icon).' ch-tool-icon text-2xl" title="'.$this->escape($icon).'" aria-hidden="true"></span>';
        $html .= '<details class="mt-2">';
        $html .= '<summary class="cursor-pointer text-xs font-semibold text-primary">'.$this->escape($this->get_lang('EditIcon')).'</summary>';
        $html .= '<form class="mt-2 w-72 space-y-2" method="post" action="'.$this->escape(api_get_self()).'">';
        $html .= '<input type="hidden" name="sec_token" value="'.$this->escape($this->getAdminSecurityToken()).'">';
        $html .= '<input type="hidden" name="form_action" value="update_service_icon">';
        $html .= '<input type="hidden" name="service_id" value="'.$this->escape((string) $service->getId()).'">';
        $html .= $this->getIconPickerHtml($icon, 'service-'.(int) $service->getId());
        $html .= '<button class="btn btn--secondary inline-flex items-center gap-2" type="submit">'.
            '<span class="mdi mdi-content-save" aria-hidden="true"></span>'.$this->escape($this->get_lang('SaveIcon')).'</button>';
        $html .= '</form>';
        $html .= '</details>';

        return $html;
    }

    /**
     * @param array<string, string> $roleOptions
     */
    private function getServiceRolesCellHtml(UserRemoteService $service, array $roleOptions): string
    {
        $roles = $service->getRoles();
        $html = '<div class="flex flex-wrap gap-1">';

        if ([] === $roles) {
            $html .= '<span class="rounded-full bg-gray-15 px-2 py-1 text-xs font-semibold text-gray-90">'.$this->escape($this->get_lang('AllUsers')).'</span>';
        }

        foreach ($roles as $role) {
            $html .= '<span class="rounded-full bg-info-light px-2 py-1 text-xs font-semibold text-gray-90">'.$this->escape($roleOptions[$role] ?? $role).'</span>';
        }

        $html .= '</div>';
        $html .= '<details class="mt-2">';
        $html .= '<summary class="cursor-pointer text-xs font-semibold text-primary">'.$this->escape($this->get_lang('EditRoles')).'</summary>';
        $html .= '<form class="mt-2 space-y-2" method="post" action="'.$this->escape(api_get_self()).'">';
        $html .= '<input type="hidden" name="sec_token" value="'.$this->escape($this->getAdminSecurityToken()).'">';
        $html .= '<input type="hidden" name="form_action" value="update_service_roles">';
        $html .= '<input type="hidden" name="service_id" value="'.$this->escape((string) $service->getId()).'">';
        $html .= $this->getRoleCheckboxesHtml($roles, 'service-'.(int) $service->getId());
        $html .= '<button class="btn btn--secondary inline-flex items-center gap-2" type="submit">'.
            '<span class="mdi mdi-content-save" aria-hidden="true"></span>'.$this->escape($this->get_lang('SaveRoles')).'</button>';
        $html .= '</form>';
        $html .= '</details>';

        return $html;
    }

    /**
     * @return list<string>
     */
    private function decodeRoles(mixed $json): array
    {
        $roles = is_string($json) ? json_decode($json, true) : null;

        return is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];
    }

    /**
     * @param list<string> $roles
     */
    private function encodeRoles(array $roles): ?string
    {
        $roles = array_values(array_unique($roles));

        return [] === $roles ? null : json_encode($roles);
    }

    private function getAdminSecurityToken()
    {
        if (empty($_SESSION['user_remote_service_admin_token'])) {
            $_SESSION['user_remote_service_admin_token'] = bin2hex(random_bytes(16));
        }

        return (string) $_SESSION['user_remote_service_admin_token'];
    }

    private function redirectToAdmin()
    {
        header('Location: '.api_get_self());
        exit;
    }

    private function escape($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    private function escapeJs($value)
    {
        return str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $value);
    }
}
