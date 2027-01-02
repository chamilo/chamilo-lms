<?php

declare(strict_types=1);
/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\BuyCoursesExpiryHelper;
use Chamilo\CoreBundle\Helpers\BuyCoursesPurchaseReminderHelper;
use Chamilo\CoreBundle\Helpers\NamedLock;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\DecimalType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Stripe\Invoice;
use Stripe\Price;
use Stripe\Product;
use Stripe\Stripe;
use Stripe\Subscription;
use Symfony\Component\Intl\Currencies;

/**
 * Plugin class for the BuyCourses plugin.
 *
 * @author  Jose Angel Ruiz <jaruiz@nosolored.com>
 * @author  Imanol Losada <imanol.losada@beeznest.com>
 * @author  Alex Aragón <alex.aragon@beeznest.com>
 * @author  Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 * @author  José Loguercio Silva  <jose.loguercio@beeznest.com>
 * @author  Julio Montoya
 */
class BuyCoursesPlugin extends Plugin
{
    /**
     * @var array<string, bool> Plugin tables found (or not) by hasPluginTable(), per process. Kept as a property rather than
     *                          a static variable of the method so the tests can empty it once they have installed the schema.
     */
    private static array $tableExists = [];
    private string $lastServiceSaleError = '';
    private bool $lastServiceSaleWasReused = false;
    private bool $stripeInvoiceReadPermissionDenied = false;
    /**
     * The coupon id actually applied (its usage slot claimed) by the last registerSale(),
     * registerServiceSale() or registerSubscriptionSale() call, or null if none was applied
     * (no coupon was submitted, or its usage limit was reached by a concurrent sale).
     */
    private ?int $lastAppliedCouponId = null;

    private ?string $translationLanguageOverride = null;

    public const TABLE_PAYPAL = 'plugin_buycourses_paypal_account';
    public const TABLE_RECURRING_IPN_LOG = 'plugin_buycourses_recurring_ipn_log';
    public const TABLE_CURRENCY = 'plugin_buycourses_currency';
    public const TABLE_ITEM = 'plugin_buycourses_item';
    public const TABLE_ITEM_BENEFICIARY = 'plugin_buycourses_item_rel_beneficiary';
    public const TABLE_SALE = 'plugin_buycourses_sale';
    public const TABLE_TRANSFER = 'plugin_buycourses_transfer';
    public const TABLE_COMMISSION = 'plugin_buycourses_commission';
    public const TABLE_PAYPAL_PAYOUTS = 'plugin_buycourses_paypal_payouts';
    public const TABLE_SERVICES = 'plugin_buycourses_services';
    public const TABLE_SERVICES_SALE = 'plugin_buycourses_service_sale';
    public const TABLE_AUDIT = 'plugin_buycourses_audit';
    public const TABLE_SERVICE_REL_EXTRA_FIELD = 'plugin_buycourses_service_rel_extra_field';
    public const TABLE_FROZEN_ENROLLMENT = 'plugin_buycourses_frozen_enrollment';
    public const TABLE_SUBSCRIPTION_COURSE = 'plugin_buycourses_subscription_course';
    public const TABLE_CULQI = 'plugin_buycourses_culqi';
    public const TABLE_GLOBAL_CONFIG = 'plugin_buycourses_global_config';
    public const TABLE_INVOICE = 'plugin_buycourses_invoices';
    public const TABLE_TPV_REDSYS = 'plugin_buycourses_tpvredsys_account';
    public const TABLE_COUPON = 'plugin_buycourses_coupon';
    public const TABLE_COUPON_ITEM = 'plugin_buycourses_coupon_rel_item';
    public const TABLE_COUPON_SERVICE = 'plugin_buycourses_coupon_rel_service';
    public const TABLE_SUBSCRIPTION = 'plugin_buycourses_subscription';
    public const TABLE_SUBSCRIPTION_SALE = 'plugin_buycourses_subscription_rel_sale';
    public const TABLE_SUBSCRIPTION_PERIOD = 'plugin_buycourses_subscription_period';
    public const TABLE_COUPON_SALE = 'plugin_buycourses_coupon_rel_sale';
    public const TABLE_COUPON_SERVICE_SALE = 'plugin_buycourses_coupon_rel_service_sale';
    public const TABLE_COUPON_SUBSCRIPTION_SALE = 'plugin_buycourses_coupon_rel_subscription_sale';
    public const TABLE_STRIPE = 'plugin_buycourses_stripe_account';
    public const TABLE_BTCPAY = 'plugin_buycourses_btcpay_account';
    public const TABLE_TPV_CECABANK = 'plugin_buycourses_cecabank_account';
    public const TABLE_NANO = 'plugin_buycourses_nano_account';
    public const TABLE_NANO_CLAIM = 'plugin_buycourses_nano_claim';
    public const TABLE_REMINDER = 'plugin_buycourses_reminder';
    public const TABLE_REMINDER_ITEM = 'plugin_buycourses_reminder_rel_item';
    public const TABLE_REMINDER_SENT = 'plugin_buycourses_reminder_sent';
    public const PRODUCT_TYPE_COURSE = 1;
    public const PRODUCT_TYPE_SESSION = 2;
    public const PRODUCT_TYPE_SERVICE = 3;
    public const PAYMENT_TYPE_PAYPAL = 1;
    public const PAYMENT_TYPE_TRANSFER = 2;
    public const PAYMENT_TYPE_CULQI = 3;
    public const PAYMENT_TYPE_TPV_REDSYS = 4;
    public const PAYMENT_TYPE_STRIPE = 5;
    public const PAYMENT_TYPE_TPV_CECABANK = 6;
    public const PAYMENT_TYPE_BTCPAY = 7;
    public const PAYMENT_TYPE_NANO = 8;
    public const PAYOUT_STATUS_CANCELED = 2;
    public const PAYOUT_STATUS_PENDING = 0;
    public const PAYOUT_STATUS_COMPLETED = 1;
    public const SALE_STATUS_CANCELED = -1;
    public const SALE_STATUS_PENDING = 0;
    public const SALE_STATUS_COMPLETED = 1;
    public const SERVICE_STATUS_PENDING = 0;
    public const SERVICE_STATUS_COMPLETED = 1;
    public const SERVICE_STATUS_CANCELLED = -1;
    public const SERVICE_TYPE_NONE = 0;
    public const SERVICE_TYPE_USER = 1;
    public const SERVICE_TYPE_COURSE = 2;
    public const SERVICE_TYPE_SESSION = 3;
    public const SERVICE_TYPE_TEMPLATE_CERTIFICATE = 4;
    public const SERVICE_TYPE_LP_FINAL_ITEM = 4;
    public const SERVICE_TYPE_SUBSCRIPTION_PACKAGE = 5;
    public const SERVICE_RECURRING_PAYMENT_DISABLED = 0;
    public const SERVICE_RECURRING_PAYMENT_ENABLED = 1;
    public const SERVICE_RECURRING_PAYMENT_SUSPENDED = 2;
    public const SERVICE_RECURRING_PAYMENT_CANCELLED = -1;
    public const INVOICE_SOURCE_SALE = 0;
    public const INVOICE_SOURCE_SERVICE = 1;
    public const INVOICE_SOURCE_SUBSCRIPTION = 2;

    public const AUDIT_OBJECT_SERVICE_SALE = 'service_sale';

    public const AUDIT_ACTION_SERVICE_SALE_CREATED = 'service_sale_created';
    public const AUDIT_ACTION_SERVICE_SALE_COMPLETED = 'service_sale_completed';
    public const AUDIT_ACTION_SERVICE_SALE_CANCELLED = 'service_sale_cancelled';
    public const AUDIT_ACTION_SERVICE_UPGRADE_COMPLETED = 'service_upgrade_completed';
    public const AUDIT_ACTION_SERVICE_REPLACED_BY_UPGRADE = 'service_replaced_by_upgrade';
    public const AUDIT_ACTION_RENEWAL_ENABLED = 'renewal_enabled';
    public const AUDIT_ACTION_RENEWAL_CANCELLED = 'renewal_cancelled';
    public const AUDIT_ACTION_RENEWAL_RESTORED = 'renewal_restored';
    public const AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED = 'renewal_payment_succeeded';
    public const AUDIT_ACTION_RENEWAL_PAYMENT_FAILED = 'renewal_payment_failed';

    public const AUDIT_SOURCE_USER = 'user';
    public const AUDIT_SOURCE_ADMIN = 'admin';
    public const AUDIT_SOURCE_GATEWAY = 'gateway';
    public const AUDIT_SOURCE_SYSTEM = 'system';

    public const PAYPAL_RECURRING_PAYMENT_CANCEL = 'Cancel';
    public const PAYPAL_RECURRING_PAYMENT_SUSPEND = 'Suspend';
    public const PAYPAL_RECURRING_PAYMENT_REACTIVATE = 'Reactivate';
    public const CULQI_INTEGRATION_TYPE = 'INTEG';
    public const CULQI_PRODUCTION_TYPE = 'PRODUC';
    public const TAX_APPLIES_TO_ALL = 1;
    public const TAX_APPLIES_TO_ONLY_COURSE = 2;
    public const TAX_APPLIES_TO_ONLY_SESSION = 3;
    public const TAX_APPLIES_TO_ONLY_SERVICES = 4;
    public const PAGINATION_PAGE_SIZE = 6;
    public const COUPON_DISCOUNT_TYPE_PERCENTAGE = 1;
    public const COUPON_DISCOUNT_TYPE_AMOUNT = 2;
    public const COUPON_STATUS_ACTIVE = 1;
    public const COUPON_STATUS_DISABLE = 0;

    public const EXTRA_FIELD_COMPANY = 'buycourses_company';
    public const EXTRA_FIELD_VAT = 'buycourses_vat';
    public const EXTRA_FIELD_ADDRESS = 'buycourses_address';
    public const EXTRA_FIELD_MAX_COURSES = 'buycourses_max_courses';
    public const EXTRA_FIELD_HOSTING_LIMIT = 'buycourses_hosting_limit';
    public const EXTRA_FIELD_DOCUMENT_QUOTA = 'buycourses_document_quota';

    public const AI_COURSE_FEATURE_LEARNING_PATH_GENERATOR = 'learning_path_generator';
    public const AI_COURSE_FEATURE_EXERCISE_GENERATOR = 'exercise_generator';
    public const AI_COURSE_FEATURE_OPEN_ANSWERS_GRADER = 'open_answers_grader';
    public const AI_COURSE_FEATURE_TUTOR_CHATBOT = 'tutor_chatbot';
    public const AI_COURSE_FEATURE_TASK_GRADER = 'task_grader';
    public const AI_COURSE_FEATURE_CONTENT_ANALYSER = 'content_analyser';
    public const AI_COURSE_FEATURE_IMAGE_GENERATOR = 'image_generator';
    public const AI_COURSE_FEATURE_GLOSSARY_TERMS_GENERATOR = 'glossary_terms_generator';
    public const AI_COURSE_FEATURE_COURSE_ANALYSER = 'course_analyser';
    public const AI_COURSE_FEATURE_TOOLBOX = 'toolbox';
    public const AI_COURSE_FEATURE_VIDEO_GENERATOR = 'video_generator';

    /**
     * @var bool
     */
    public $isAdminPlugin = true;

    public function __construct()
    {
        parent::__construct(
            '7.6',
            '
                Jose Angel Ruiz - NoSoloRed (original author) <br/>
                Francis Gonzales and Yannick Warnier - BeezNest (integration) <br/>
                Alex Aragón - BeezNest (Design icons and css styles) <br/>
                Imanol Losada - BeezNest (introduction of sessions purchase) <br/>
                Angel Fernando Quiroz Campos - BeezNest (cleanup and new reports) <br/>
                José Loguercio Silva - BeezNest (Payouts and buy Services) <br/>
                Julio Montoya
            ',
            [
                'show_main_menu_tab' => 'boolean',
                'public_main_menu_tab' => 'boolean',
                'include_sessions' => 'boolean',
                'include_services' => 'boolean',
                'paypal_enable' => 'boolean',
                'transfer_enable' => 'boolean',
                'culqi_enable' => 'boolean',
                'commissions_enable' => 'boolean',
                'unregistered_users_enable' => 'boolean',
                'hide_free_text' => 'boolean',
                'hide_shopping_cart_from_course_catalogue' => 'boolean',
                'invoicing_enable' => 'boolean',
                'tax_enable' => 'boolean',
                'use_currency_symbol' => 'boolean',
                'tpv_redsys_enable' => 'boolean',
                'stripe_enable' => 'boolean',
                'btcpay_enable' => 'boolean',
                'cecabank_enable' => 'boolean',
                'nano_enable' => 'boolean',
                'purchase_reminders_enable' => 'boolean',
            ]
        );
    }

    public static function create(): self
    {
        static $result = null;

        return $result ? $result : $result = new self();
    }

    private function getCurrentLanguageIsoCode(): string
    {
        if (null !== $this->translationLanguageOverride && '' !== $this->translationLanguageOverride) {
            return $this->translationLanguageOverride;
        }

        $language = '';
        $userInfo = api_get_user_info();

        if (!empty($userInfo['language'])) {
            $language = (string) $userInfo['language'];
        }

        if ('' === $language && function_exists('api_get_language_isocode')) {
            $language = (string) api_get_language_isocode();
        }

        if ('' === $language) {
            $language = (string) api_get_setting('platformLanguage');
        }

        $languageId = api_get_language_id($language);
        if (!empty($languageId)) {
            $languageInfo = api_get_language_info($languageId);
            if (!empty($languageInfo['isocode'])) {
                $language = (string) $languageInfo['isocode'];
            }
        }

        return $this->normalizeServiceTranslationLanguageCode($language) ?: 'en_US';
    }

    public function filterServiceMultilingualHtml(string $html, ?string $preferredLanguage = null): string
    {
        $previousLanguageOverride = $this->translationLanguageOverride;
        if (null !== $preferredLanguage && '' !== trim($preferredLanguage)) {
            $normalized = $this->normalizeServiceTranslationLanguageCode($preferredLanguage);
            $this->translationLanguageOverride = '' !== $normalized ? $normalized : $preferredLanguage;
        }

        try {
            return $this->doFilterServiceMultilingualHtml($html);
        } finally {
            $this->translationLanguageOverride = $previousLanguageOverride;
        }
    }

    private function doFilterServiceMultilingualHtml(string $html): string
    {
        if ('' === trim($html) || 'true' !== api_get_setting('editor.translate_html')) {
            return $html;
        }

        if (!str_contains($html, 'mce-translatehtml')) {
            return Security::remove_XSS($html);
        }

        if (!class_exists(DOMDocument::class) || !class_exists(DOMXPath::class)) {
            return $this->filterServiceMultilingualHtmlWithRegex($html);
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previousUseInternalErrors = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="buycourses-translation-root">'.$html.'</div>',
            \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);

        if (false === $loaded) {
            return $this->filterServiceMultilingualHtmlWithRegex($html);
        }

        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('//*[@lang and contains(concat(" ", normalize-space(@class), " "), " mce-translatehtml ")]');

        if (false === $nodes || 0 === $nodes->length) {
            return Security::remove_XSS($html);
        }

        $availableLanguages = [];

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            $nodeLanguage = $this->normalizeServiceTranslationLanguageCode($node->getAttribute('lang'));
            if ('' !== $nodeLanguage) {
                $availableLanguages[] = $nodeLanguage;
            }
        }

        $targetLanguage = $this->resolveServiceTranslationTargetLanguage($availableLanguages);

        for ($i = $nodes->length - 1; $i >= 0; $i--) {
            $node = $nodes->item($i);

            if (!$node instanceof DOMElement || null === $node->parentNode) {
                continue;
            }

            $nodeLanguage = $this->normalizeServiceTranslationLanguageCode($node->getAttribute('lang'));

            if ($nodeLanguage !== $targetLanguage) {
                $node->parentNode->removeChild($node);

                continue;
            }

            while ($node->firstChild) {
                $node->parentNode->insertBefore($node->firstChild, $node);
            }

            $node->parentNode->removeChild($node);
        }

        $this->removeEmptyServiceTranslationNodes($xpath);

        $root = $xpath->query('//*[@id="buycourses-translation-root"]')->item(0);
        if (!$root instanceof DOMElement) {
            return $this->filterServiceMultilingualHtmlWithRegex($html);
        }

        $filteredHtml = '';
        foreach ($root->childNodes as $childNode) {
            $filteredHtml .= $document->saveHTML($childNode);
        }

        return Security::remove_XSS($filteredHtml);
    }

    private function normalizeServiceTranslationLanguageCode(string $language): string
    {
        $language = trim(str_replace('-', '_', $language));

        if (preg_match('/^([a-z]{2})(?:_([a-z]{2}))?$/i', $language, $matches)) {
            return strtolower((string) $matches[1]).(!empty($matches[2]) ? '_'.strtoupper((string) $matches[2]) : '');
        }

        return '';
    }

    private function resolveServiceTranslationTargetLanguage(array $availableLanguages): string
    {
        $availableLanguages = array_values(array_unique(array_filter($availableLanguages)));
        if (empty($availableLanguages)) {
            return $this->getCurrentLanguageIsoCode();
        }

        $targetLanguage = $this->getCurrentLanguageIsoCode();
        if (in_array($targetLanguage, $availableLanguages, true)) {
            return $targetLanguage;
        }

        $targetPrimaryLanguage = $this->getServiceTranslationPrimaryLanguageCode($targetLanguage);
        foreach ($availableLanguages as $availableLanguage) {
            if ($targetPrimaryLanguage === $this->getServiceTranslationPrimaryLanguageCode($availableLanguage)) {
                return $availableLanguage;
            }
        }

        foreach (['en_US', 'en'] as $fallbackLanguage) {
            if (in_array($fallbackLanguage, $availableLanguages, true)) {
                return $fallbackLanguage;
            }
        }

        foreach ($availableLanguages as $availableLanguage) {
            if ('en' === $this->getServiceTranslationPrimaryLanguageCode($availableLanguage)) {
                return $availableLanguage;
            }
        }

        return (string) ($availableLanguages[0] ?? $targetLanguage);
    }

    private function getServiceTranslationPrimaryLanguageCode(string $language): string
    {
        return strtolower(strtok(str_replace('-', '_', $language), '_') ?: $language);
    }

    private function removeEmptyServiceTranslationNodes(DOMXPath $xpath): void
    {
        $emptyNodes = $xpath->query(
            '//*[self::p or self::div][not(@id="buycourses-translation-root") and not(.//img) and not(.//video) and not(.//audio) and not(.//iframe) and not(.//table) and not(.//ul) and not(.//ol) and normalize-space(.) = ""]'
        );

        if (false === $emptyNodes) {
            return;
        }

        for ($i = $emptyNodes->length - 1; $i >= 0; $i--) {
            $node = $emptyNodes->item($i);
            if (null !== $node?->parentNode) {
                $node->parentNode->removeChild($node);
            }
        }
    }

    private function filterServiceMultilingualHtmlWithRegex(string $html): string
    {
        $pattern = '/<(?P<tag>div|section|article|p|span)\b(?=[^>]*\blang\s*=\s*(["\'])([a-z]{2}(?:[-_][a-z]{2})?)\2)(?=[^>]*\bclass\s*=\s*(["\'])[^"\']*\bmce-translatehtml\b[^"\']*\4)[^>]*>(?P<content>.*?)<\/\k<tag>>/is';

        if (!preg_match_all($pattern, $html, $matches, \PREG_SET_ORDER)) {
            return Security::remove_XSS($html);
        }

        $availableLanguages = [];

        foreach ($matches as $match) {
            $nodeLanguage = $this->normalizeServiceTranslationLanguageCode((string) $match[3]);
            if ('' !== $nodeLanguage) {
                $availableLanguages[] = $nodeLanguage;
            }
        }

        $targetLanguage = $this->resolveServiceTranslationTargetLanguage($availableLanguages);

        $filteredHtml = preg_replace_callback(
            $pattern,
            function (array $match) use ($targetLanguage): string {
                $nodeLanguage = $this->normalizeServiceTranslationLanguageCode((string) $match[3]);

                if ($nodeLanguage !== $targetLanguage) {
                    return '';
                }

                return (string) $match['content'];
            },
            $html
        );

        if (null === $filteredHtml) {
            return Security::remove_XSS($html);
        }

        $filteredHtml = preg_replace(
            '/<(p|div|li|h[1-6])\b[^>]*>\s*(?:&nbsp;|\xC2\xA0|\s)*<\/\1>/iu',
            '',
            $filteredHtml
        );

        if (null === $filteredHtml) {
            return Security::remove_XSS($html);
        }

        return Security::remove_XSS($filteredHtml);
    }

    public function filterServiceMultilingualPlainText(string $html): string
    {
        $filteredHtml = $this->filterServiceMultilingualHtml($html);
        $text = trim(strip_tags($filteredHtml));

        if (function_exists('api_html_entity_decode')) {
            $text = api_html_entity_decode($text);
        } else {
            $text = html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @return string[]
     */
    private function getPluginTables(): array
    {
        return [
            self::TABLE_PAYPAL,
            self::TABLE_TRANSFER,
            self::TABLE_CULQI,
            self::TABLE_ITEM_BENEFICIARY,
            self::TABLE_ITEM,
            self::TABLE_SALE,
            self::TABLE_CURRENCY,
            self::TABLE_COMMISSION,
            self::TABLE_PAYPAL_PAYOUTS,
            self::TABLE_SERVICES,
            self::TABLE_SERVICES_SALE,
            self::TABLE_AUDIT,
            self::TABLE_SERVICE_REL_EXTRA_FIELD,
            self::TABLE_FROZEN_ENROLLMENT,
            self::TABLE_SUBSCRIPTION_COURSE,
            self::TABLE_GLOBAL_CONFIG,
            self::TABLE_INVOICE,
            self::TABLE_TPV_REDSYS,
            self::TABLE_COUPON,
            self::TABLE_COUPON_ITEM,
            self::TABLE_COUPON_SERVICE,
            self::TABLE_SUBSCRIPTION,
            self::TABLE_SUBSCRIPTION_SALE,
            self::TABLE_SUBSCRIPTION_PERIOD,
            self::TABLE_COUPON_SALE,
            self::TABLE_COUPON_SERVICE_SALE,
            self::TABLE_COUPON_SUBSCRIPTION_SALE,
            self::TABLE_STRIPE,
            self::TABLE_BTCPAY,
            self::TABLE_TPV_CECABANK,
            self::TABLE_NANO,
            self::TABLE_NANO_CLAIM,
            self::TABLE_REMINDER,
            self::TABLE_REMINDER_ITEM,
            self::TABLE_REMINDER_SENT,
            self::TABLE_RECURRING_IPN_LOG,
        ];
    }

    /**
     * @return string[]
     */
    private function getPluginTablesWithPrefix(): array
    {
        return array_map(
            static fn (string $table): string => Database::get_main_table($table),
            $this->getPluginTables()
        );
    }

    private function hasPluginTable(string $table): bool
    {
        $tableName = Database::get_main_table($table);
        if (isset(self::$tableExists[$tableName])) {
            return self::$tableExists[$tableName];
        }

        self::$tableExists[$tableName] = $this->getSchemaManager()->tablesExist([$tableName]);

        return self::$tableExists[$tableName];
    }

    // Public because BuyCoursesCourseDeletedEventSubscriber checks it too
    public function hasSubscriptionCourseInfrastructure(): bool
    {
        return $this->hasPluginTable(self::TABLE_SERVICES_SALE)
            && $this->hasPluginTable(self::TABLE_SUBSCRIPTION_COURSE);
    }

    private function hasCourseCreationServiceInfrastructure(): bool
    {
        return $this->hasPluginTable(self::TABLE_SERVICES)
            && $this->hasPluginTable(self::TABLE_SERVICES_SALE)
            && $this->hasPluginTable(self::TABLE_SERVICE_REL_EXTRA_FIELD)
            && $this->hasPluginTable(self::TABLE_SUBSCRIPTION_COURSE);
    }

    private function hasFrozenEnrollmentInfrastructure(): bool
    {
        return $this->hasPluginTable(self::TABLE_FROZEN_ENROLLMENT);
    }

    /**
     * Check if plugin is enabled.
     */
    public function isEnabled(): bool
    {
        // Settings are strings: 'false' is truthy, so only 'true' (or a real true) switches a method on.
        foreach (['paypal_enable', 'transfer_enable', 'culqi_enable', 'stripe_enable', 'cecabank_enable', 'btcpay_enable', 'nano_enable'] as $method) {
            $value = $this->get($method);
            if (true === $value || 'true' === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * This method creates the tables required to this plugin.
     *
     * @throws Doctrine\DBAL\Exception
     */
    public function install(): void
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'BuyCourses/database.php';

        $this->update();
    }

    /**
     * This method drops the plugin tables.
     *
     * @throws Exception
     */
    public function uninstall(): void
    {
        $schemaManager = $this->getSchemaManager();
        $tablesToBeDeleted = array_filter(
            array_reverse($this->getPluginTablesWithPrefix()),
            static fn (string $table): bool => $schemaManager->tablesExist([$table])
        );

        // The plugin tables reference each other (sale -> currency...): free them before dropping any.
        foreach ($tablesToBeDeleted as $tableToBeDeleted) {
            foreach ($schemaManager->introspectTable($tableToBeDeleted)->getForeignKeys() as $foreignKey) {
                $schemaManager->dropForeignKey($foreignKey->getName(), $tableToBeDeleted);
            }
        }

        foreach ($tablesToBeDeleted as $tableToBeDeleted) {
            $schemaManager->dropTable($tableToBeDeleted);
            unset(self::$tableExists[$tableToBeDeleted]);
        }

        $this->manageTab(false);
    }

    /**
     * @throws Exception
     */
    public function update(): void
    {
        $table = Database::get_main_table(self::TABLE_GLOBAL_CONFIG);
        $this->addMissingColumns($table, [
            'sale_email' => self::stringColumn(255),
            'global_tax_perc' => self::unsignedIntColumn(),
            'tax_applies_to' => self::unsignedIntColumn(),
            'tax_name' => self::stringColumn(255),
            'seller_name' => self::stringColumn(255),
            'seller_id' => self::stringColumn(255),
            'seller_address' => self::stringColumn(255),
            'seller_email' => self::stringColumn(255),
            'next_number_invoice' => self::unsignedIntColumn(),
            'invoice_series' => self::stringColumn(255),
        ]);
        $this->addMissingColumns($table, ['info_email_extra' => [Types::TEXT, ['length' => 65535]]]);
        $this->addMissingColumns($table, [
            'seller_country' => self::stringColumn(2, ['notnull' => false]),
            'seller_postcode' => self::stringColumn(32, ['notnull' => false]),
            'seller_vat_number' => self::stringColumn(255, ['notnull' => false]),
            'seller_vat_registered' => [Types::BOOLEAN, ['default' => false]],
            'seller_annual_eu_tbe_turnover' => [Types::DECIMAL, ['precision' => 12, 'scale' => 2, 'default' => '0.00']],
            'vat_geoip_provider' => self::stringColumn(32, ['default' => 'none']),
            'vat_maxmind_account_id' => self::stringColumn(255, ['notnull' => false]),
            'vat_maxmind_license_key' => self::stringColumn(255, ['notnull' => false]),
        ]);

        $this->addMissingColumns(Database::get_main_table(self::TABLE_ITEM), [
            'tax_perc' => self::unsignedIntColumn(['notnull' => false]),
        ]);

        // An empty tax rate must be stored as NULL so the service falls back to the
        // global tax rate. Older installations created this column as NOT NULL.
        $table = Database::get_main_table(self::TABLE_SERVICES);
        $this->addMissingColumns($table, ['tax_perc' => self::unsignedIntColumn(['notnull' => false])]);
        $this->makeUnsignedIntColumnNullable($table, 'tax_perc');

        $table = Database::get_main_table(self::TABLE_SALE);
        $priceColumns = [
            'price_without_tax' => self::decimalColumn(10, 2, ['notnull' => false]),
            'tax_perc' => self::unsignedIntColumn(['notnull' => false]),
            'tax_amount' => self::decimalColumn(10, 2, ['notnull' => false]),
            'invoice' => self::unsignedIntColumn(['notnull' => false]),
        ];
        $discountColumns = [
            'price_without_discount' => self::decimalColumn(10, 2, ['notnull' => false]),
            'discount_amount' => self::decimalColumn(10, 2, ['notnull' => false]),
        ];
        $this->addMissingColumns($table, $priceColumns);
        $this->addMissingColumns($table, $discountColumns);

        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);
        $this->addMissingColumns($serviceSaleTable, $priceColumns);
        $this->addMissingColumns($serviceSaleTable, $discountColumns);

        // BuyCourses recurring service fields migration.
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $this->addMissingColumns($servicesTable, [
            'renewable' => [Types::BOOLEAN, ['default' => false]],
            'total_charges' => [Types::INTEGER, ['default' => 0]],
            'allow_trial' => [Types::BOOLEAN, ['default' => false]],
            'trial_period' => self::stringColumn(32, ['notnull' => false]),
            'trial_frequency' => [Types::INTEGER, ['default' => 0]],
            'trial_total_charges' => [Types::INTEGER, ['default' => 0]],
            'max_subscribers' => [Types::INTEGER, ['default' => 0]],
            'subscription_behavior_json' => self::longTextColumn(['notnull' => false]),
            'stripe_price_id' => self::stringColumn(255, ['notnull' => false]),
            'display_on_course_creation_page' => [Types::BOOLEAN, ['default' => false]],
            'ai_course_features_json' => self::longTextColumn(['notnull' => false]),
            'upsale_from_id' => self::unsignedIntColumn(['notnull' => false]),
            'active' => [Types::BOOLEAN, ['default' => true]],
        ]);

        $this->addMissingColumns($serviceSaleTable, [
            'trial' => [Types::BOOLEAN, ['default' => false]],
            'recurring_payment' => [Types::INTEGER, ['default' => 0]],
            'recurring_profile_id' => self::stringColumn(255, ['notnull' => false]),
            'next_charge_date' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
            'cancelled_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
            'recurring_gateway' => self::stringColumn(50, ['notnull' => false]),
            'gateway_customer_id' => self::stringColumn(255, ['notnull' => false]),
            'gateway_checkout_session_id' => self::stringColumn(255, ['notnull' => false]),
            'gateway_subscription_id' => self::stringColumn(255, ['notnull' => false]),
            'gateway_last_event_id' => self::stringColumn(255, ['notnull' => false]),
            'gateway_transaction_id' => self::stringColumn(255, ['notnull' => false]),
        ]);

        $this->addMissingColumns($serviceSaleTable, [
            'upgrade_from_sale_id' => self::unsignedIntColumn(['notnull' => false]),
            'upgrade_credit_amount' => self::decimalColumn(10, 2, ['notnull' => false]),
            'recurring_amount' => self::decimalColumn(10, 2, ['notnull' => false]),
            'upgraded_to_sale_id' => self::unsignedIntColumn(['notnull' => false]),
            'upgrade_completed_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
        ]);

        $serviceSaleVatColumns = [
            'buyer_country' => self::stringColumn(2, ['notnull' => false]),
            'buyer_postcode' => self::stringColumn(32, ['notnull' => false]),
            'buyer_ip' => self::stringColumn(45, ['notnull' => false]),
            'buyer_ip_country' => self::stringColumn(2, ['notnull' => false]),
            'buyer_vat_number' => self::stringColumn(255, ['notnull' => false]),
            'buyer_vat_valid' => [Types::BOOLEAN, ['notnull' => false]],
            'buyer_business_name' => self::stringColumn(255, ['notnull' => false]),
            'buyer_business_address' => [Types::TEXT, ['length' => 65535, 'notnull' => false]],
            'vat_treatment' => self::stringColumn(255, ['notnull' => false]),
            'vat_rate' => self::decimalColumn(5, 2, ['notnull' => false]),
            'vat_evidence_json' => self::longTextColumn(['notnull' => false]),
        ];
        $this->addMissingColumns($serviceSaleTable, $serviceSaleVatColumns);

        // Course/session and subscription sales share the same per-country VAT evidence
        // columns as service sales, so they can apply and record the destination VAT rate.
        foreach ([self::TABLE_SALE, self::TABLE_SUBSCRIPTION_SALE] as $vatEvidenceTable) {
            $this->addMissingColumns(Database::get_main_table($vatEvidenceTable), $serviceSaleVatColumns);
        }

        $this->addMissingColumns(Database::get_main_table(self::TABLE_COUPON), [
            'times_applied' => self::unsignedIntColumn(['default' => 0]),
        ]);

        $this->addMissingColumns(Database::get_main_table(self::TABLE_COUPON_SERVICE_SALE), [
            'applied_count' => self::unsignedIntColumn(['default' => 1]),
        ]);

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_INVOICE),
            [
                'id' => self::autoIncrementColumn(),
                'sale_id' => self::unsignedIntColumn(),
                'is_service' => self::unsignedIntColumn(),
                'num_invoice' => self::unsignedIntColumn(),
                // The column used to be declared int(4): the display width is not expressible with the schema API.
                'year' => self::unsignedIntColumn(),
                'serie' => self::stringColumn(255),
                'date_invoice' => [Types::DATETIME_MUTABLE, []],
            ],
            ['id']
        ));

        $table = Database::get_main_table(self::TABLE_TPV_REDSYS);
        $this->createTableIfMissing($this->newPluginTable(
            $table,
            [
                'id' => self::autoIncrementColumn(),
                'merchantcode' => self::stringColumn(255),
                'terminal' => self::stringColumn(255),
                'currency' => self::stringColumn(255),
                'kc' => self::stringColumn(255),
                'url_redsys' => self::stringColumn(255),
                'url_redsys_sandbox' => self::stringColumn(255),
                'sandbox' => self::unsignedIntColumn(['notnull' => false]),
            ],
            ['id']
        ));

        if ($this->isPluginTableEmpty($table)) {
            // Every NOT NULL column gets a value (as in database.php): a strict server refuses the row otherwise.
            Database::insert($table, [
                'merchantcode' => '',
                'terminal' => '',
                'currency' => '',
                'kc' => '',
                'url_redsys' => 'https://sis.redsys.es/sis/realizarPago',
                'url_redsys_sandbox' => 'https://sis-t.redsys.es:25443/sis/realizarPago',
                'sandbox' => 1,
            ]);
        }

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_COUPON),
            [
                'id' => self::autoIncrementColumn(),
                'code' => self::stringColumn(255),
                'discount_type' => self::unsignedIntColumn(),
                'discount_amount' => self::decimalColumn(10, 2),
                'times_applied' => self::unsignedIntColumn(['default' => 0]),
                'valid_start' => [Types::DATETIME_MUTABLE, []],
                'valid_end' => [Types::DATETIME_MUTABLE, []],
                'delivered' => [Types::INTEGER, []],
                // Declared tinyint (width 4) before: a boolean column is tinyint(1), the same storage.
                'active' => [Types::BOOLEAN, []],
            ],
            ['id']
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_COUPON_ITEM),
            [
                'id' => self::autoIncrementColumn(),
                'coupon_id' => self::unsignedIntColumn(),
                'product_type' => self::unsignedIntColumn(),
                'product_id' => self::unsignedIntColumn(),
            ],
            ['id']
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_COUPON_SERVICE),
            [
                'id' => self::autoIncrementColumn(),
                'coupon_id' => self::unsignedIntColumn(),
                'service_id' => self::unsignedIntColumn(),
            ],
            ['id']
        ));

        $table = Database::get_main_table(self::TABLE_SUBSCRIPTION);
        $this->createTableIfMissing($this->newPluginTable(
            $table,
            [
                'product_type' => self::unsignedIntColumn(),
                'product_id' => self::unsignedIntColumn(),
                'duration' => self::unsignedIntColumn(),
                'currency_id' => self::unsignedIntColumn(),
                'price' => self::decimalColumn(10, 2),
                'tax_perc' => self::unsignedIntColumn(['notnull' => false]),
            ],
            ['product_type', 'product_id', 'duration']
        ));

        // An empty tax rate must be stored as NULL so the subscription falls back to the
        // global tax rate. Older installations created this column as NOT NULL.
        $this->makeUnsignedIntColumnNullable($table, 'tax_perc');

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE),
            [
                'id' => self::autoIncrementColumn(),
                'currency_id' => self::unsignedIntColumn(),
                'reference' => self::stringColumn(255),
                'date' => [Types::DATETIME_MUTABLE, []],
                'user_id' => self::unsignedIntColumn(),
                'product_type' => [Types::INTEGER, []],
                'product_name' => self::stringColumn(255),
                'product_id' => self::unsignedIntColumn(),
                'price' => self::decimalColumn(10, 2),
                'price_without_tax' => self::decimalColumn(10, 2, ['notnull' => false]),
                'tax_perc' => self::unsignedIntColumn(['notnull' => false]),
                'tax_amount' => self::decimalColumn(10, 2, ['notnull' => false]),
                'status' => [Types::INTEGER, []],
                'payment_type' => [Types::INTEGER, []],
                'invoice' => [Types::INTEGER, []],
                'price_without_discount' => self::decimalColumn(10, 2, ['notnull' => false]),
                'discount_amount' => self::decimalColumn(10, 2, ['notnull' => false]),
                'subscription_end' => [Types::DATETIME_MUTABLE, []],
                'expired' => [Types::BOOLEAN, ['notnull' => false]],
            ],
            ['id']
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_SUBSCRIPTION_PERIOD),
            [
                'duration' => self::unsignedIntColumn(),
                'name' => self::stringColumn(50),
            ],
            ['duration']
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_COUPON_SALE),
            [
                'id' => self::autoIncrementColumn(),
                'coupon_id' => self::unsignedIntColumn(),
                'sale_id' => self::unsignedIntColumn(),
            ],
            ['id']
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_COUPON_SERVICE_SALE),
            [
                'id' => self::autoIncrementColumn(),
                'coupon_id' => self::unsignedIntColumn(),
                'service_sale_id' => self::unsignedIntColumn(),
                'applied_count' => self::unsignedIntColumn(['default' => 1]),
            ],
            ['id']
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_COUPON_SUBSCRIPTION_SALE),
            [
                'id' => self::autoIncrementColumn(),
                'coupon_id' => self::unsignedIntColumn(),
                'sale_id' => self::unsignedIntColumn(),
            ],
            ['id']
        ));

        $table = Database::get_main_table(self::TABLE_STRIPE);
        $this->createTableIfMissing($this->newPluginTable(
            $table,
            [
                'id' => self::autoIncrementColumn(),
                'account_id' => self::stringColumn(255),
                'secret_key' => self::stringColumn(255),
                'endpoint_secret' => self::stringColumn(255),
            ],
            ['id']
        ));

        if ($this->isPluginTableEmpty($table)) {
            Database::insert($table, [
                'account_id' => '',
                'secret_key' => '',
                'endpoint_secret' => '',
            ]);
        }

        $table = Database::get_main_table(self::TABLE_BTCPAY);
        $this->createTableIfMissing($this->newBtcPayTable());

        if ($this->isPluginTableEmpty($table)) {
            Database::insert($table, [
                'server_url' => '',
                'store_id' => '',
                'api_key' => '',
                'webhook_secret' => '',
            ]);
        }

        $this->ensureNanoTables();

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_TPV_CECABANK),
            [
                'id' => self::autoIncrementColumn(),
                'crypto_key' => self::stringColumn(255),
                'merchant_id' => self::stringColumn(255),
                'acquirer_bin' => self::stringColumn(255),
                'terminal_id' => self::stringColumn(255),
                'cypher' => self::stringColumn(255),
                'exponent' => self::stringColumn(255),
                'supported_payment' => self::stringColumn(255),
                'url' => self::stringColumn(255),
            ],
            ['id']
        ));

        $this->ensureAuditTable();
        $this->ensurePurchaseReminderInfrastructure();

        Display::addFlash(
            Display::return_message(
                $this->get_lang('Updated'),
                'info',
                false
            )
        );

        $this->ensureBaseUserExtraFields();
        $this->ensureBenefitInfrastructure();

        $this->redefineColumn(
            Database::get_main_table(self::TABLE_CURRENCY),
            'iso_code',
            Types::STRING,
            ['length' => 4, 'notnull' => true]
        );

        // The subscription amounts were created as DECIMAL(10,0), which rounded every price to a whole unit.
        $moneyColumns = [
            self::TABLE_SUBSCRIPTION => ['price' => true],
            self::TABLE_SUBSCRIPTION_SALE => [
                'price' => true,
                'price_without_tax' => false,
                'tax_amount' => false,
                'price_without_discount' => true,
                'discount_amount' => true,
            ],
        ];

        foreach ($moneyColumns as $tableName => $columns) {
            $moneyTable = Database::get_main_table($tableName);
            foreach ($columns as $field => $notNull) {
                $column = $this->getColumnOrNull($moneyTable, $field);
                if ($column instanceof Column
                    && $column->getType() instanceof DecimalType
                    && 10 === $column->getPrecision()
                    && 0 === $column->getScale()
                ) {
                    $this->redefineColumn($moneyTable, $field, Types::DECIMAL, ['precision' => 10, 'scale' => 2, 'notnull' => $notNull]);
                }
            }
        }

        // The amount of a coupon was created as an INT, which rounded 7.50 to 8 (and a 7.5% coupon to 8%).
        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $column = $this->getColumnOrNull($couponTable, 'discount_amount');
        if ($column instanceof Column && $column->getType() instanceof IntegerType) {
            $this->redefineColumn($couponTable, 'discount_amount', Types::DECIMAL, ['precision' => 10, 'scale' => 2, 'notnull' => true]);
        }

        // "delivered" was created as a VARCHAR(255) by the older installers (database.php declares it INT, as does the
        // schema above) although it is a counter incremented by updateCouponDelivered() and compared with times_applied.
        $column = $this->getColumnOrNull($couponTable, 'delivered');
        if ($column instanceof Column && $column->getType() instanceof StringType) {
            // Anything that is not a plain number cannot be converted: such a coupon has delivered nothing.
            foreach (Database::select('id, delivered', $couponTable) as $coupon) {
                if (!ctype_digit((string) $coupon['delivered'])) {
                    Database::update($couponTable, ['delivered' => 0], ['id = ?' => (int) $coupon['id']]);
                }
            }
            $this->redefineColumn($couponTable, 'delivered', Types::INTEGER, ['notnull' => true]);
        }

        // Last, so that the tables created above (already utf8mb4) are skipped and the columns added to older ones are converted too.
        $this->convertTablesToUtf8mb4();
    }

    /**
     * The tables that database.php created before it named a character set are utf8 (utf8mb3): bring the plugin tables to
     * utf8mb4 with utf8mb4_unicode_ci, like the tables created by update() and the rest of the platform (4-byte characters
     * such as emoji in a coupon code or a reminder subject could not be stored).
     *
     * A table that is utf8mb4 already is left alone. The text columns are redefined with the schema API (the column
     * conversion rewrites the stored text), then the default of the table is set so that the columns added later inherit
     * utf8mb4: DBAL has no way to alter that table option, hence the one statement of the MySQL platform.
     *
     * No index of these tables comes near the key length limit: the longest key is 512 bytes in utf8mb4 (the 128 characters of
     * the event key of the recurring IPN log), under the 3072 bytes that InnoDB accepts for the DYNAMIC row format of MySQL
     * 5.7+ and MariaDB 10.2+.
     */
    private function convertTablesToUtf8mb4(): void
    {
        $schemaManager = $this->getSchemaManager();
        $connection = Database::getManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        if (!$platform instanceof AbstractMySQLPlatform) {
            // Character sets are a MySQL/MariaDB notion.
            return;
        }

        foreach ($this->getPluginTablesWithPrefix() as $tableName) {
            if (!$schemaManager->tablesExist([$tableName])) {
                continue;
            }

            $current = $schemaManager->introspectTable($tableName);
            $desired = clone $current;
            foreach ($desired->getColumns() as $column) {
                $collation = $column->getPlatformOptions()['collation'] ?? null;
                if (null !== $collation && !str_starts_with($collation, 'utf8mb4_')) {
                    $column->setPlatformOption('charset', 'utf8mb4')->setPlatformOption('collation', 'utf8mb4_unicode_ci');
                }
            }

            $diff = $schemaManager->createComparator()->compareTables($current, $desired);
            if (!$diff->isEmpty()) {
                PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $diff);
            }

            $tableCollation = (string) $current->getOption('collation');
            if ('' !== $tableCollation && !str_starts_with($tableCollation, 'utf8mb4_')) {
                $connection->executeStatement(
                    'ALTER TABLE '.$platform->quoteIdentifier($tableName).' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                );
            }
        }
    }

    private function getSchemaManager(): AbstractSchemaManager
    {
        return Database::getManager()->getConnection()->createSchemaManager();
    }

    /**
     * The tables the plugin creates are InnoDB with the character set the platform uses everywhere else: the former
     * CREATE TABLE statements named neither and got those of the database.
     *
     * @param array<string, array{0: string, 1: array<string, mixed>}> $columns
     * @param string[]                                                  $primaryKey
     * @param array<string, string[]>                                   $indexes
     * @param array<string, string[]>                                   $uniqueIndexes
     */
    private function newPluginTable(string $name, array $columns, array $primaryKey, array $indexes = [], array $uniqueIndexes = []): Table
    {
        $table = new Table($name);
        foreach ($columns as $column => [$type, $options]) {
            $table->addColumn($column, $type, $options);
        }
        $table->setPrimaryKey($primaryKey);
        foreach ($uniqueIndexes as $indexName => $indexColumns) {
            $table->addUniqueIndex($indexColumns, $indexName);
        }
        foreach ($indexes as $indexName => $indexColumns) {
            $table->addIndex($indexColumns, $indexName);
        }
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collate', 'utf8mb4_unicode_ci');

        return $table;
    }

    private function createTableIfMissing(Table $table): void
    {
        $schemaManager = $this->getSchemaManager();
        if ($schemaManager->tablesExist([$table->getName()])) {
            return;
        }

        PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
        // hasPluginTable() may have answered "no" for it earlier in this process.
        unset(self::$tableExists[$table->getName()]);
    }

    /**
     * Add the columns of the list that the table does not have yet, after the existing ones, in the order of the list.
     *
     * @param array<string, array{0: string, 1: array<string, mixed>}> $columns
     */
    private function addMissingColumns(string $tableName, array $columns): void
    {
        $schemaManager = $this->getSchemaManager();
        $current = $schemaManager->introspectTable($tableName);
        $desired = clone $current;
        $changed = false;
        foreach ($columns as $column => [$type, $options]) {
            if (!$current->hasColumn($column)) {
                $desired->addColumn($column, $type, $options);
                $changed = true;
            }
        }

        if ($changed) {
            PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $schemaManager->createComparator()->compareTables($current, $desired));
        }
    }

    private function getColumnOrNull(string $tableName, string $column): ?Column
    {
        $table = $this->getSchemaManager()->introspectTable($tableName);

        return $table->hasColumn($column) ? $table->getColumn($column) : null;
    }

    /**
     * Make an unsigned INT column nullable. Its whole definition is restated, as the MODIFY it replaces did: an older install
     * may also have it signed.
     */
    private function makeUnsignedIntColumnNullable(string $tableName, string $column): void
    {
        $current = $this->getColumnOrNull($tableName, $column);
        if ($current instanceof Column && $current->getNotnull()) {
            $this->redefineColumn($tableName, $column, Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
        }
    }

    /**
     * Give a column a new definition, as MODIFY did: what the options do not name goes back to the default (no default
     * value, signed, no length). Nothing is done when the column already has that definition.
     *
     * @param array<string, mixed> $options
     */
    private function redefineColumn(string $tableName, string $column, string $type, array $options): void
    {
        $schemaManager = $this->getSchemaManager();
        $current = $schemaManager->introspectTable($tableName);
        if (!$current->hasColumn($column)) {
            return;
        }

        $desired = clone $current;
        $desired->getColumn($column)
            ->setType(Type::getType($type))
            ->setOptions($options + ['length' => null, 'precision' => 10, 'scale' => 0, 'unsigned' => false, 'fixed' => false, 'notnull' => true, 'default' => null]);
        PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $schemaManager->createComparator()->compareTables($current, $desired));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function stringColumn(int $length, array $options = []): array
    {
        return [Types::STRING, ['length' => $length] + $options];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function unsignedIntColumn(array $options = []): array
    {
        return [Types::INTEGER, ['unsigned' => true] + $options];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function autoIncrementColumn(): array
    {
        return [Types::INTEGER, ['unsigned' => true, 'autoincrement' => true]];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function decimalColumn(int $precision, int $scale, array $options = []): array
    {
        return [Types::DECIMAL, ['precision' => $precision, 'scale' => $scale] + $options];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function longTextColumn(array $options = []): array
    {
        // A length above 16 MB makes it a LONGTEXT.
        return [Types::TEXT, ['length' => 4294967295] + $options];
    }

    /**
     * The table where paypal_recurring_ipn.php remembers the notifications it has handled (one row per event key).
     */
    public function ensureRecurringIpnLogTable(): void
    {
        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_RECURRING_IPN_LOG),
            [
                'id' => [Types::INTEGER, ['autoincrement' => true]],
                'event_key' => self::stringColumn(128),
                'profile_id' => self::stringColumn(255),
                'txn_id' => self::stringColumn(255, ['notnull' => false]),
                'txn_type' => self::stringColumn(128, ['notnull' => false]),
                'payment_status' => self::stringColumn(64, ['notnull' => false]),
                'raw_payload' => self::longTextColumn(),
                'processed_at' => [Types::DATETIME_MUTABLE, []],
            ],
            ['id'],
            [],
            ['uniq_event_key' => ['event_key']]
        ));
    }

    /**
     * Records a recurring IPN event once (the unique key is event_key).
     *
     * @return bool true when the event was recorded, false when it was already there (duplicate delivery)
     */
    public function recordRecurringIpnEvent(
        string $eventKey,
        string $profileId,
        string $txnId,
        string $txnType,
        string $paymentStatus,
        string $rawPayload,
        string $processedAt
    ): bool {
        // event_key is the unique key (uniq_event_key) that decides whether the event is already there.
        return Database::insertIfAbsent(
            Database::get_main_table(self::TABLE_RECURRING_IPN_LOG),
            [
                'event_key' => $eventKey,
                'profile_id' => $profileId,
                'txn_id' => $txnId,
                'txn_type' => $txnType,
                'payment_status' => $paymentStatus,
                'raw_payload' => $rawPayload,
                'processed_at' => $processedAt,
            ],
            ['event_key']
        );
    }

    /**
     * Closed courses of a recurring sale that have been closed for at least $hideAfterDays days at $now.
     *
     * @param string $now UTC datetime, Y-m-d H:i:s
     *
     * @return array<int, array<string, mixed>>
     */
    public function getClosedSubscriptionCoursesDueForHiding(int $serviceSaleId, string $now, int $hideAfterDays): array
    {
        // The cut-off is computed in UTC here: $now is already a UTC datetime and DATE_SUB() on a literal did the same
        // calendar arithmetic, without the session time zone.
        $cutoff = (new \DateTimeImmutable($now, new \DateTimeZone('UTC')))
            ->modify('-'.max(0, $hideAfterDays).' days')
            ->format('Y-m-d H:i:s');

        return Database::getConnection()->createQueryBuilder()
            ->select('sc.id', 'sc.course_id', 'sc.closed_at', 'sc.context_json', 'c.visibility AS current_visibility')
            ->from(Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE), 'sc')
            ->innerJoin('sc', Database::get_main_table(TABLE_MAIN_COURSE), 'c', 'c.id = sc.course_id AND c.deleted_at IS NULL')
            ->where('sc.service_sale_id = :sale')
            ->andWhere("sc.status = 'closed'")
            ->andWhere('sc.closed_at IS NOT NULL')
            ->andWhere('sc.closed_at <= :cutoff')
            ->orderBy('sc.id', 'ASC')
            ->setParameter('sale', $serviceSaleId)
            ->setParameter('cutoff', $cutoff)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Open subscription courses of a sale, with the visibility their course has now.
     *
     * @param int[] $excludedIds subscription course ids to leave out
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActiveSubscriptionCoursesOfSale(int $serviceSaleId, array $excludedIds = []): array
    {
        $excludedIds = array_values(array_unique(array_filter(
            array_map('intval', $excludedIds),
            static fn (int $id): bool => $id > 0
        )));

        $qb = Database::getConnection()->createQueryBuilder()
            ->select('sc.id', 'sc.course_id', 'sc.status', 'sc.context_json', 'c.visibility AS current_visibility')
            ->from(Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE), 'sc')
            ->innerJoin('sc', Database::get_main_table(TABLE_MAIN_COURSE), 'c', 'c.id = sc.course_id AND c.deleted_at IS NULL')
            ->where('sc.service_sale_id = :sale')
            ->andWhere("sc.status = 'active'")
            ->orderBy('sc.id', 'ASC')
            ->setParameter('sale', $serviceSaleId);

        if (!empty($excludedIds)) {
            $qb->andWhere($qb->expr()->notIn('sc.id', ':excluded'))
                ->setParameter('excluded', $excludedIds, ArrayParameterType::INTEGER);
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Closed or hidden subscription courses of a sale (the ones a renewal gives back).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getClosedOrHiddenSubscriptionCoursesOfSale(int $serviceSaleId): array
    {
        return Database::getConnection()->createQueryBuilder()
            ->select('id', 'course_id', 'status', 'context_json')
            ->from(Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE))
            ->where('service_sale_id = :sale')
            ->andWhere("status IN ('closed', 'hidden')")
            ->orderBy('id', 'ASC')
            ->setParameter('sale', $serviceSaleId)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Sets the visibility of a course.
     */
    public function setCourseVisibility(int $courseId, int $visibility): bool
    {
        return $this->runWrite(static fn (): int|string => Database::getConnection()->update(
            Database::get_main_table(TABLE_MAIN_COURSE),
            ['visibility' => $visibility],
            ['id' => $courseId]
        ));
    }

    /**
     * Updates columns of a subscription course row (null values are written as NULL).
     *
     * @param array<string, int|string|null> $values
     */
    public function updateSubscriptionCourse(int $subscriptionCourseId, array $values): bool
    {
        return $this->runWrite(static fn (): int|string => Database::getConnection()->update(
            Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE),
            $values,
            ['id' => $subscriptionCourseId]
        ));
    }

    /**
     * Sets the recurring payment state of a service sale.
     */
    public function setServiceSaleRecurringPayment(int $serviceSaleId, int $recurringPayment): bool
    {
        return $this->runWrite(static fn (): int|string => Database::getConnection()->update(
            Database::get_main_table(self::TABLE_SERVICES_SALE),
            ['recurring_payment' => $recurringPayment],
            ['id' => $serviceSaleId]
        ));
    }

    /**
     * Completed sales of renewable services whose end date is before $now and whose recurring payment is in one of
     * the given states.
     *
     * @param string $now UTC datetime, Y-m-d H:i:s
     * @param int[]  $recurringStates
     *
     * @return array<int, array<string, mixed>>
     */
    public function getExpiredRenewableServiceSales(string $now, array $recurringStates): array
    {
        $qb = $this->renewableServiceSalesQuery(
            ['ss.id', 'ss.service_id', 'ss.reference', 'ss.buyer_id', 'ss.date_start', 'ss.date_end', 'ss.next_charge_date',
                'ss.recurring_payment', 'ss.recurring_profile_id', 's.name AS service_name', 's.duration_days',
                's.subscription_behavior_json'],
        );
        $qb->andWhere($qb->expr()->in('ss.recurring_payment', ':states'))
            ->andWhere('ss.date_end < :now')
            ->setParameter('states', array_map('intval', $recurringStates), ArrayParameterType::INTEGER)
            ->setParameter('now', $now);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Completed sales of renewable services still running at $now with recurring payment enabled.
     *
     * @param string $now UTC datetime, Y-m-d H:i:s
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRunningRecurringServiceSales(string $now): array
    {
        $qb = $this->renewableServiceSalesQuery(
            ['ss.id', 'ss.reference', 'ss.date_end', 'ss.recurring_profile_id', 's.name AS service_name']
        );
        $qb->andWhere('ss.recurring_payment = :enabled')
            ->andWhere('ss.date_end >= :now')
            ->setParameter('enabled', self::SERVICE_RECURRING_PAYMENT_ENABLED)
            ->setParameter('now', $now);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Forgets a recorded recurring IPN event, so that its next delivery is processed again.
     */
    public function releaseRecurringIpnEvent(string $eventKey): bool
    {
        return $this->runWrite(static fn (): int|string => Database::getConnection()->delete(
            Database::get_main_table(self::TABLE_RECURRING_IPN_LOG),
            ['event_key' => $eventKey]
        ));
    }

    /**
     * Rows of the sales export: one source at a time, newest first is left to the caller.
     *
     * @param string $source       course_session, service or subscription
     * @param string $dateStart    first moment included, Y-m-d H:i:s
     * @param string $dateEnd      last moment included, Y-m-d H:i:s
     * @param string $status       'all' or a sale status
     * @param string $search       free text looked for in the reference, product, buyer and coupon
     *
     * @return array<int, array<string, mixed>>
     */
    public function getSalesReportRows(string $source, string $dateStart, string $dateEnd, string $status, string $search): array
    {
        $user = Database::get_main_table(TABLE_MAIN_USER);
        $currency = Database::get_main_table(self::TABLE_CURRENCY);
        $coupon = Database::get_main_table(self::TABLE_COUPON);
        $qb = Database::getConnection()->createQueryBuilder();

        if ('service' === $source) {
            $qb->select(
                'ss.id', 'ss.reference', 'ss.buy_date AS order_date', 'ss.status', 'ss.price', 'ss.tax_amount',
                'ss.discount_amount', 'ss.payment_type', 'ss.gateway_subscription_id', 'service.applies_to AS product_type',
                'service.name AS product_name', 'c.iso_code', 'u.firstname', 'u.lastname', 'u.username', 'u.email',
                'coupon.code AS coupon_code'
            )
                ->from(Database::get_main_table(self::TABLE_SERVICES_SALE), 'ss')
                ->innerJoin('ss', Database::get_main_table(self::TABLE_SERVICES), 'service', 'ss.service_id = service.id')
                ->innerJoin('ss', $currency, 'c', 'ss.currency_id = c.id')
                ->innerJoin('ss', $user, 'u', 'ss.buyer_id = u.id')
                ->leftJoin('ss', Database::get_main_table(self::TABLE_COUPON_SERVICE_SALE), 'coupon_sale', 'coupon_sale.service_sale_id = ss.id')
                ->leftJoin('coupon_sale', $coupon, 'coupon', 'coupon.id = coupon_sale.coupon_id');
            $dateColumn = 'ss.buy_date';
            $statusColumn = 'ss.status';
            $searchColumns = ['ss.reference', 'service.name', 'u.username', 'u.firstname', 'u.lastname', 'u.email', 'coupon.code',
                'ss.gateway_subscription_id'];
        } else {
            $saleTable = 'subscription' === $source ? self::TABLE_SUBSCRIPTION_SALE : self::TABLE_SALE;
            $couponSaleTable = 'subscription' === $source ? self::TABLE_COUPON_SUBSCRIPTION_SALE : self::TABLE_COUPON_SALE;
            $qb->select(
                's.id', 's.reference', 's.date AS order_date', 's.status', 's.price', 's.tax_amount', 's.discount_amount',
                's.payment_type', 's.product_type', 's.product_name', 'c.iso_code', 'u.firstname', 'u.lastname',
                'u.username', 'u.email', 'coupon.code AS coupon_code', 'NULL AS gateway_subscription_id'
            )
                ->from(Database::get_main_table($saleTable), 's')
                ->innerJoin('s', $currency, 'c', 's.currency_id = c.id')
                ->innerJoin('s', $user, 'u', 's.user_id = u.id')
                ->leftJoin('s', Database::get_main_table($couponSaleTable), 'coupon_sale', 'coupon_sale.sale_id = s.id')
                ->leftJoin('coupon_sale', $coupon, 'coupon', 'coupon.id = coupon_sale.coupon_id');
            $dateColumn = 's.date';
            $statusColumn = 's.status';
            $searchColumns = ['s.reference', 's.product_name', 'u.username', 'u.firstname', 'u.lastname', 'u.email', 'coupon.code'];
        }

        $qb->where($dateColumn.' BETWEEN :start AND :end')
            ->setParameter('start', $dateStart)
            ->setParameter('end', $dateEnd);

        if ('all' !== $status) {
            $qb->andWhere($statusColumn.' = :status')->setParameter('status', (int) $status);
        }

        if ('' !== $search) {
            $likes = [];
            foreach ($searchColumns as $column) {
                $likes[] = $column.' LIKE :search';
            }
            $qb->andWhere('('.implode(' OR ', $likes).')')->setParameter('search', '%'.$search.'%');
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Whether a plugin table has no row at all.
     */
    private function isPluginTableEmpty(string $table): bool
    {
        return false === Database::getConnection()->createQueryBuilder()
            ->select('1')
            ->from($table)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Completed sales of renewable services: the base of the recurring cron selections.
     *
     * @param string[] $columns
     */
    private function renewableServiceSalesQuery(array $columns): DbalQueryBuilder
    {
        return Database::getConnection()->createQueryBuilder()
            ->select(...$columns)
            ->from(Database::get_main_table(self::TABLE_SERVICES_SALE), 'ss')
            ->innerJoin('ss', Database::get_main_table(self::TABLE_SERVICES), 's', 's.id = ss.service_id')
            ->where('ss.status = :completed')
            ->andWhere('s.renewable = 1')
            ->setParameter('completed', self::SERVICE_STATUS_COMPLETED);
    }

    /**
     * Runs a write and tells whether it went through (the statement raising is a failure, zero affected rows is not).
     *
     * @param callable(): (int|string) $write
     */
    private function runWrite(callable $write): bool
    {
        try {
            $write();
        } catch (\Throwable $exception) {
            error_log('[BuyCourses] '.$exception->getMessage());

            return false;
        }

        return true;
    }

    private function newBtcPayTable(): Table
    {
        return $this->newPluginTable(
            Database::get_main_table(self::TABLE_BTCPAY),
            [
                'id' => self::autoIncrementColumn(),
                'server_url' => self::stringColumn(2048),
                'store_id' => self::stringColumn(255),
                'api_key' => self::stringColumn(512),
                'webhook_secret' => self::stringColumn(255),
            ],
            ['id']
        );
    }

    private function ensureAuditTable(): void
    {
        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_AUDIT),
            [
                'id' => self::autoIncrementColumn(),
                'subject_user_id' => self::unsignedIntColumn(['notnull' => false]),
                'action' => self::stringColumn(64),
                'object_type' => self::stringColumn(64),
                'object_id' => self::unsignedIntColumn(),
                'source' => self::stringColumn(32),
                'created_at' => [Types::DATETIME_MUTABLE, []],
                'ip_address' => self::stringColumn(45, ['notnull' => false]),
                'data_json' => self::longTextColumn(['notnull' => false]),
            ],
            ['id'],
            [
                'idx_buycourses_audit_subject' => ['subject_user_id'],
                'idx_buycourses_audit_action' => ['action'],
                'idx_buycourses_audit_object' => ['object_type', 'object_id'],
                'idx_buycourses_audit_created_at' => ['created_at'],
            ]
        ));
    }

    public function recordAudit(
        string $action,
        string $objectType,
        int $objectId,
        array $data = [],
        ?int $subjectUserId = null,
        ?string $source = null,
        ?string $ipAddress = null,
        ?string $createdAt = null
    ): bool {
        $action = trim($action);
        $objectType = trim($objectType);

        if ('' === $action || '' === $objectType || $objectId <= 0 || !$this->hasPluginTable(self::TABLE_AUDIT)) {
            return false;
        }

        if (null === $subjectUserId) {
            $currentUserId = api_get_user_id();
            $subjectUserId = $currentUserId > 0 ? $currentUserId : null;
        } elseif ($subjectUserId <= 0) {
            $subjectUserId = null;
        }

        if (null === $source || '' === trim($source)) {
            if (null !== $subjectUserId && $subjectUserId > 0) {
                $source = api_is_platform_admin()
                    ? self::AUDIT_SOURCE_ADMIN
                    : self::AUDIT_SOURCE_USER;
            } else {
                $source = self::AUDIT_SOURCE_SYSTEM;
            }
        }

        $allowedSources = [
            self::AUDIT_SOURCE_USER,
            self::AUDIT_SOURCE_ADMIN,
            self::AUDIT_SOURCE_GATEWAY,
            self::AUDIT_SOURCE_SYSTEM,
        ];

        if (!in_array($source, $allowedSources, true)) {
            $source = self::AUDIT_SOURCE_SYSTEM;
        }

        if (null === $ipAddress) {
            $ipAddress = $this->getBuyerIpForVatEvidence();
        }

        $dataJson = null;
        if ([] !== $data) {
            try {
                $dataJson = json_encode(
                    $data,
                    \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES
                );
            } catch (JsonException $exception) {
                error_log('[BuyCourses][Audit] Could not encode audit data: '.$exception->getMessage());
            }
        }

        $auditCreatedAt = api_get_utc_datetime();
        if (null !== $createdAt && '' !== trim($createdAt)) {
            $createdAtTimestamp = strtotime($createdAt);
            if (false !== $createdAtTimestamp) {
                $auditCreatedAt = gmdate('Y-m-d H:i:s', $createdAtTimestamp);
            }
        }

        return false !== Database::insert(
            Database::get_main_table(self::TABLE_AUDIT),
            [
                'subject_user_id' => $subjectUserId,
                'action' => mb_substr($action, 0, 64),
                'object_type' => mb_substr($objectType, 0, 64),
                'object_id' => $objectId,
                'source' => mb_substr($source, 0, 32),
                'created_at' => $auditCreatedAt,
                'ip_address' => '' !== trim((string) $ipAddress) ? mb_substr((string) $ipAddress, 0, 45) : null,
                'data_json' => $dataJson,
            ]
        );
    }

    public function getAuditEntries(string $objectType, int $objectId): array
    {
        $objectType = trim($objectType);

        if ('' === $objectType || $objectId <= 0 || !$this->hasPluginTable(self::TABLE_AUDIT)) {
            return [];
        }

        $auditTable = Database::get_main_table(self::TABLE_AUDIT);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);

        return Database::select(
            'a.*, a.id AS audit_entry_id, u.firstname, u.lastname, u.username, u.email',
            "$auditTable a LEFT JOIN $userTable u ON a.subject_user_id = u.id",
            [
                'where' => [
                    'a.object_type = ? AND a.object_id = ?' => [$objectType, $objectId],
                ],
                'order' => 'audit_entry_id DESC',
            ]
        );
    }

    /**
     * Return the last successful payment date and the total amount collected for a service sale.
     */
    public function getServiceSalePaymentSummary(array $serviceSale): array
    {
        $serviceSaleId = (int) ($serviceSale['id'] ?? 0);
        $status = (int) ($serviceSale['status'] ?? self::SERVICE_STATUS_PENDING);
        $baseAmount = (float) ($serviceSale['price'] ?? 0);
        $basePaymentCollected = self::SERVICE_STATUS_COMPLETED === $status
            || (int) ($serviceSale['upgraded_to_sale_id'] ?? 0) > 0;
        $initialPaymentDate = '';
        $lastPaymentDate = '';
        $renewalPayments = [];
        $seenRenewalPaymentEvents = [];

        if ($serviceSaleId > 0 && $this->hasPluginTable(self::TABLE_AUDIT)) {
            $auditEntries = Database::select(
                'action, created_at, data_json',
                Database::get_main_table(self::TABLE_AUDIT),
                [
                    'where' => [
                        'object_type = ? AND object_id = ?' => [self::AUDIT_OBJECT_SERVICE_SALE, $serviceSaleId],
                    ],
                    'order' => 'id ASC',
                ]
            );

            foreach ($auditEntries as $auditEntry) {
                $action = (string) ($auditEntry['action'] ?? '');
                $paymentDate = trim((string) ($auditEntry['created_at'] ?? ''));

                if (self::AUDIT_ACTION_SERVICE_SALE_COMPLETED === $action) {
                    $basePaymentCollected = true;
                    if ('' !== $paymentDate) {
                        $initialPaymentDate = $paymentDate;
                        if ('' === $lastPaymentDate || strtotime($paymentDate) > strtotime($lastPaymentDate)) {
                            $lastPaymentDate = $paymentDate;
                        }
                    }

                    continue;
                }

                if (self::AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED !== $action) {
                    continue;
                }

                $auditData = [];
                $dataJson = trim((string) ($auditEntry['data_json'] ?? ''));
                if ('' !== $dataJson) {
                    $decoded = json_decode($dataJson, true);
                    if (is_array($decoded)) {
                        $auditData = $decoded;
                    }
                }

                $amount = null;
                if (isset($auditData['amount_paid']) && is_numeric($auditData['amount_paid'])) {
                    $amount = (float) $auditData['amount_paid'];
                } elseif (isset($auditData['amount']) && is_numeric($auditData['amount'])) {
                    $amount = (float) $auditData['amount'];
                }

                $gateway = strtolower(trim((string) ($auditData['gateway'] ?? $serviceSale['recurring_gateway'] ?? '')));
                $paymentEventId = trim((string) (
                    $auditData['event_id']
                    ?? $auditData['event_key']
                    ?? $auditData['transaction_id']
                    ?? ''
                ));
                if ('' !== $paymentEventId) {
                    $deduplicationKey = $gateway.':'.$paymentEventId;
                    if (isset($seenRenewalPaymentEvents[$deduplicationKey])) {
                        continue;
                    }
                    $seenRenewalPaymentEvents[$deduplicationKey] = true;
                }

                $renewalPayments[] = [
                    'amount' => $amount,
                    'billing_reason' => strtolower(trim((string) ($auditData['billing_reason'] ?? ''))),
                    'gateway' => $gateway,
                    'payment_date' => $paymentDate,
                ];

                if ('' !== $paymentDate
                    && ('' === $lastPaymentDate || strtotime($paymentDate) > strtotime($lastPaymentDate))
                ) {
                    $lastPaymentDate = $paymentDate;
                }
            }
        }

        if ($basePaymentCollected && '' === $initialPaymentDate) {
            $initialPaymentDate = trim((string) ($serviceSale['buy_date'] ?? ''));
            if ('' !== $initialPaymentDate
                && ('' === $lastPaymentDate || strtotime($initialPaymentDate) > strtotime($lastPaymentDate))
            ) {
                $lastPaymentDate = $initialPaymentDate;
            }
        }

        $totalCollected = $basePaymentCollected ? $baseAmount : 0.0;
        $stripeInitialChargeMatched = false;
        $initialPaymentTimestamp = '' !== $initialPaymentDate ? strtotime($initialPaymentDate) : false;

        foreach ($renewalPayments as $renewalPayment) {
            $amount = $renewalPayment['amount'];
            if (null === $amount) {
                continue;
            }

            $isInitialStripeCharge = false;
            if ($basePaymentCollected && 'stripe' === $renewalPayment['gateway']) {
                if ('subscription_create' === $renewalPayment['billing_reason']) {
                    $isInitialStripeCharge = true;
                } elseif (!$stripeInitialChargeMatched
                    && '' === $renewalPayment['billing_reason']
                    && false !== $initialPaymentTimestamp
                    && '' !== $renewalPayment['payment_date']
                    && abs((float) $amount - $baseAmount) < 0.005
                ) {
                    $renewalTimestamp = strtotime($renewalPayment['payment_date']);
                    $isInitialStripeCharge = false !== $renewalTimestamp
                        && abs($renewalTimestamp - $initialPaymentTimestamp) <= 900;
                }
            }

            if ($isInitialStripeCharge) {
                $stripeInitialChargeMatched = true;

                continue;
            }

            $totalCollected += $amount;
        }

        return [
            'last_payment_date' => $lastPaymentDate,
            'total_collected' => round($totalCollected, 2),
        ];
    }

    public function getAuditActionLabel(string $action): string
    {
        return match ($action) {
            self::AUDIT_ACTION_SERVICE_SALE_CREATED => $this->get_lang('AuditActionServiceSaleCreated'),
            self::AUDIT_ACTION_SERVICE_SALE_COMPLETED => $this->get_lang('AuditActionServiceSaleCompleted'),
            self::AUDIT_ACTION_SERVICE_SALE_CANCELLED => $this->get_lang('AuditActionServiceSaleCancelled'),
            self::AUDIT_ACTION_SERVICE_UPGRADE_COMPLETED => $this->get_lang('AuditActionServiceUpgradeCompleted'),
            self::AUDIT_ACTION_SERVICE_REPLACED_BY_UPGRADE => $this->get_lang('AuditActionServiceReplacedByUpgrade'),
            self::AUDIT_ACTION_RENEWAL_ENABLED => $this->get_lang('AuditActionRenewalEnabled'),
            self::AUDIT_ACTION_RENEWAL_CANCELLED => $this->get_lang('AuditActionRenewalCancelled'),
            self::AUDIT_ACTION_RENEWAL_RESTORED => $this->get_lang('AuditActionRenewalRestored'),
            self::AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED => $this->get_lang('AuditActionRenewalPaymentSucceeded'),
            self::AUDIT_ACTION_RENEWAL_PAYMENT_FAILED => $this->get_lang('AuditActionRenewalPaymentFailed'),
            default => $action,
        };
    }

    public function getAuditSourceLabel(string $source): string
    {
        return match ($source) {
            self::AUDIT_SOURCE_USER => $this->get_lang('AuditSourceUser'),
            self::AUDIT_SOURCE_ADMIN => $this->get_lang('AuditSourceAdmin'),
            self::AUDIT_SOURCE_GATEWAY => $this->get_lang('AuditSourceGateway'),
            default => $this->get_lang('AuditSourceSystem'),
        };
    }

    public function ensureBenefitInfrastructure(): void
    {
        $this->ensureBenefitTables();
        $this->ensureBenefitExtraFields();
    }

    private function ensureBenefitTables(): void
    {
        $serviceRelTable = Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD);
        $this->createTableIfMissing($this->newPluginTable(
            $serviceRelTable,
            [
                'service_id' => self::unsignedIntColumn(),
                'extra_field_id' => self::unsignedIntColumn(),
                'granted_value' => self::unsignedIntColumn(),
            ],
            ['service_id', 'extra_field_id'],
            ['idx_bc_service_extra_field' => ['extra_field_id']]
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_FROZEN_ENROLLMENT),
            [
                'id' => self::autoIncrementColumn(),
                'course_id' => self::unsignedIntColumn(),
                'user_id' => self::unsignedIntColumn(),
                'frozen_since' => [Types::DATETIME_MUTABLE, []],
            ],
            ['id'],
            ['idx_bc_frozen_course' => ['course_id'], 'idx_bc_frozen_user' => ['user_id']],
            ['uniq_bc_frozen_course_user' => ['course_id', 'user_id']]
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE),
            [
                'id' => self::autoIncrementColumn(),
                'service_sale_id' => self::unsignedIntColumn(),
                'service_id' => self::unsignedIntColumn(),
                'course_id' => self::unsignedIntColumn(),
                'user_id' => self::unsignedIntColumn(),
                'status' => self::stringColumn(32, ['default' => 'active']),
                'context_json' => self::longTextColumn(['notnull' => false]),
                'created_at' => [Types::DATETIME_MUTABLE, []],
                'updated_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
                'closed_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
                'hidden_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
                'deleted_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
                'last_action' => self::stringColumn(32, ['notnull' => false]),
            ],
            ['id'],
            [
                'idx_buycourses_subscription_course_sale' => ['service_sale_id'],
                'idx_buycourses_subscription_course_user' => ['user_id'],
                'idx_buycourses_subscription_course_status' => ['status'],
            ],
            ['uniq_buycourses_subscription_course_course' => ['course_id']]
        ));

        $this->addMissingColumns($serviceRelTable, ['granted_value' => self::unsignedIntColumn(['default' => 0])]);
    }

    private function ensureBenefitExtraFields(): void
    {
        foreach ($this->getBenefitExtraFieldDefinitions() as $definition) {
            $fieldId = $this->ensureUserExtraField(
                $definition['variable'],
                $definition['title'],
                $definition['description'] ?? ''
            );

            $this->lockUserExtraFieldVisibility($fieldId);
        }
    }

    private function ensureBaseUserExtraFields(): void
    {
        $companyId = $this->ensureUserExtraField(self::EXTRA_FIELD_COMPANY, $this->get_lang('Company'));
        $vatId = $this->ensureUserExtraField(self::EXTRA_FIELD_VAT, $this->get_lang('VAT'));
        $addressId = $this->ensureUserExtraField(self::EXTRA_FIELD_ADDRESS, $this->get_lang('Address'));

        $this->lockUserExtraFieldVisibility($companyId);
        $this->lockUserExtraFieldVisibility($vatId);
        $this->lockUserExtraFieldVisibility($addressId);
    }

    private function ensureUserExtraField(
        string $variable,
        string $displayText,
        string $description = '',
        ?string $defaultValue = null
    ): int {
        $info = $this->getUserExtraFieldInfo($variable);

        $table = Database::get_main_table(TABLE_EXTRA_FIELD);

        $data = [
            'item_type' => ExtraField::USER_FIELD_TYPE,
            'value_type' => ExtraField::FIELD_TYPE_TEXT,
            'variable' => $variable,
            'display_text' => $displayText,
            'description' => $description,
            'default_value' => $defaultValue,
            'visible_to_self' => 0,
            'visible_to_others' => 0,
            'changeable' => 0,
            'filter' => 0,
            'auto_remove' => 0,
        ];

        if ($info) {
            Database::update(
                $table,
                $data,
                ['id = ?' => [(int) $info['id']]]
            );

            return (int) $info['id'];
        }

        return (int) Database::insert($table, $data);
    }

    private function lockUserExtraFieldVisibility(int $fieldId): void
    {
        if ($fieldId <= 0) {
            return;
        }

        $extraFieldTable = $this->getUserExtraFieldTable();
        if (empty($extraFieldTable)) {
            return;
        }

        $availableColumns = Database::getManager()->getConnection()->createSchemaManager()->introspectTable($extraFieldTable);

        $values = [];
        foreach (['visible_to_self', 'visible_to_others', 'changeable', 'filter', 'searchable'] as $column) {
            if ($availableColumns->hasColumn($column)) {
                $values[$column] = 0;
            }
        }

        if (!empty($values)) {
            Database::update($extraFieldTable, $values, ['id = ?' => $fieldId]);
        }
    }

    private function getUserExtraFieldTable(): string
    {
        if (defined('TABLE_EXTRA_FIELD')) {
            return Database::get_main_table(TABLE_EXTRA_FIELD);
        }

        return Database::get_main_table('extra_field');
    }

    private function getUserExtraFieldInfo(string $variable): ?array
    {
        $table = Database::get_main_table(TABLE_EXTRA_FIELD);

        $row = Database::select(
            '*',
            $table,
            [
                'where' => [
                    'variable = ? AND item_type = ?' => [
                        $variable,
                        ExtraField::USER_FIELD_TYPE,
                    ],
                ],
            ],
            'first'
        );

        if (empty($row) || !is_array($row)) {
            return null;
        }

        return $row;
    }

    public function getBenefitExtraFieldDefinitions(): array
    {
        return [
            self::EXTRA_FIELD_MAX_COURSES => [
                'variable' => self::EXTRA_FIELD_MAX_COURSES,
                'title' => $this->get_lang('BenefitMaxCoursesTitle'),
                'description' => $this->get_lang('BenefitMaxCoursesDescription'),
                'payload_key' => 'limit',
                'unit' => $this->get_lang('BenefitCoursesUnit'),
                'form_field' => 'benefit_max_courses',
            ],
            self::EXTRA_FIELD_HOSTING_LIMIT => [
                'variable' => self::EXTRA_FIELD_HOSTING_LIMIT,
                'title' => $this->get_lang('BenefitHostingLimitTitle'),
                'description' => $this->get_lang('BenefitHostingLimitDescription'),
                'payload_key' => 'limit',
                'unit' => $this->get_lang('BenefitUsersUnit'),
                'form_field' => 'benefit_hosting_limit',
            ],
            self::EXTRA_FIELD_DOCUMENT_QUOTA => [
                'variable' => self::EXTRA_FIELD_DOCUMENT_QUOTA,
                'title' => $this->get_lang('BenefitDocumentQuotaTitle'),
                'description' => $this->get_lang('BenefitDocumentQuotaDescription'),
                'payload_key' => 'quota_mb',
                'unit' => $this->get_lang('BenefitMegabytesUnit'),
                'form_field' => 'benefit_document_quota',
            ],
        ];
    }

    public function getAiCourseFeatureDefinitions(): array
    {
        return [
            self::AI_COURSE_FEATURE_LEARNING_PATH_GENERATOR => [
                'variable' => self::AI_COURSE_FEATURE_LEARNING_PATH_GENERATOR,
                'title' => $this->get_lang('AiCourseFeatureLearningPathGeneratorTitle'),
                'description' => $this->get_lang('AiCourseFeatureLearningPathGeneratorDescription'),
            ],
            self::AI_COURSE_FEATURE_EXERCISE_GENERATOR => [
                'variable' => self::AI_COURSE_FEATURE_EXERCISE_GENERATOR,
                'title' => $this->get_lang('AiCourseFeatureExerciseGeneratorTitle'),
                'description' => $this->get_lang('AiCourseFeatureExerciseGeneratorDescription'),
            ],
            self::AI_COURSE_FEATURE_OPEN_ANSWERS_GRADER => [
                'variable' => self::AI_COURSE_FEATURE_OPEN_ANSWERS_GRADER,
                'title' => $this->get_lang('AiCourseFeatureOpenAnswersGraderTitle'),
                'description' => $this->get_lang('AiCourseFeatureOpenAnswersGraderDescription'),
            ],
            self::AI_COURSE_FEATURE_TUTOR_CHATBOT => [
                'variable' => self::AI_COURSE_FEATURE_TUTOR_CHATBOT,
                'title' => $this->get_lang('AiCourseFeatureTutorChatbotTitle'),
                'description' => $this->get_lang('AiCourseFeatureTutorChatbotDescription'),
            ],
            self::AI_COURSE_FEATURE_TASK_GRADER => [
                'variable' => self::AI_COURSE_FEATURE_TASK_GRADER,
                'title' => $this->get_lang('AiCourseFeatureTaskGraderTitle'),
                'description' => $this->get_lang('AiCourseFeatureTaskGraderDescription'),
            ],
            self::AI_COURSE_FEATURE_CONTENT_ANALYSER => [
                'variable' => self::AI_COURSE_FEATURE_CONTENT_ANALYSER,
                'title' => $this->get_lang('AiCourseFeatureContentAnalyserTitle'),
                'description' => $this->get_lang('AiCourseFeatureContentAnalyserDescription'),
            ],
            self::AI_COURSE_FEATURE_IMAGE_GENERATOR => [
                'variable' => self::AI_COURSE_FEATURE_IMAGE_GENERATOR,
                'title' => $this->get_lang('AiCourseFeatureImageGeneratorTitle'),
                'description' => $this->get_lang('AiCourseFeatureImageGeneratorDescription'),
            ],
            self::AI_COURSE_FEATURE_GLOSSARY_TERMS_GENERATOR => [
                'variable' => self::AI_COURSE_FEATURE_GLOSSARY_TERMS_GENERATOR,
                'title' => $this->get_lang('AiCourseFeatureGlossaryTermsGeneratorTitle'),
                'description' => $this->get_lang('AiCourseFeatureGlossaryTermsGeneratorDescription'),
            ],
            self::AI_COURSE_FEATURE_COURSE_ANALYSER => [
                'variable' => self::AI_COURSE_FEATURE_COURSE_ANALYSER,
                'title' => $this->get_lang('AiCourseFeatureCourseAnalyserTitle'),
                'description' => $this->get_lang('AiCourseFeatureCourseAnalyserDescription'),
            ],
            self::AI_COURSE_FEATURE_TOOLBOX => [
                'variable' => self::AI_COURSE_FEATURE_TOOLBOX,
                'title' => $this->get_lang('AiCourseFeatureToolboxTitle'),
                'description' => $this->get_lang('AiCourseFeatureToolboxDescription'),
            ],
            self::AI_COURSE_FEATURE_VIDEO_GENERATOR => [
                'variable' => self::AI_COURSE_FEATURE_VIDEO_GENERATOR,
                'title' => $this->get_lang('AiCourseFeatureVideoGeneratorTitle'),
                'description' => $this->get_lang('AiCourseFeatureVideoGeneratorDescription'),
                'expensive' => true,
            ],
        ];
    }

    public function getAiCourseFeatureFormField(string $feature): string
    {
        return 'ai_course_feature_'.$feature;
    }

    public function getAiCourseFeatureFormDefaults(array $service = []): array
    {
        $enabledFeatures = $this->normalizeAiCourseFeatures($service['ai_course_features_json'] ?? []);
        $defaults = [];

        foreach (array_keys($this->getAiCourseFeatureDefinitions()) as $feature) {
            $defaults[$this->getAiCourseFeatureFormField($feature)] = in_array($feature, $enabledFeatures, true) ? 1 : 0;
        }

        return $defaults;
    }

    public function getAiCourseFeaturesFromServiceData(array $serviceData): array
    {
        $features = [];

        foreach (array_keys($this->getAiCourseFeatureDefinitions()) as $feature) {
            $formField = $this->getAiCourseFeatureFormField($feature);
            if (!empty($serviceData[$formField])) {
                $features[] = $feature;
            }
        }

        return $this->normalizeAiCourseFeatures($features);
    }

    public function normalizeAiCourseFeatures(mixed $rawFeatures): array
    {
        if (is_string($rawFeatures)) {
            $decoded = json_decode($rawFeatures, true);
            $rawFeatures = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($rawFeatures)) {
            return [];
        }

        $allowed = array_keys($this->getAiCourseFeatureDefinitions());
        $features = [];

        foreach ($rawFeatures as $feature) {
            $feature = (string) $feature;
            if (in_array($feature, $allowed, true)) {
                $features[] = $feature;
            }
        }

        return array_values(array_unique($features));
    }

    public function buildAiCourseFeaturesJson(array $features): ?string
    {
        $features = $this->normalizeAiCourseFeatures($features);
        if (empty($features)) {
            return null;
        }

        return json_encode($features, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    public function getAiCourseFeatureSummary(array|string|null $rawFeatures): string
    {
        $features = $this->normalizeAiCourseFeatures($rawFeatures ?? []);
        if (empty($features)) {
            return '';
        }

        $definitions = $this->getAiCourseFeatureDefinitions();
        $labels = [];
        foreach ($features as $feature) {
            if (isset($definitions[$feature])) {
                $labels[] = $definitions[$feature]['title'];
            }
        }

        return implode(', ', $labels);
    }

    public function getAvailableBenefitExtraFields(): array
    {
        $fields = [];
        foreach ($this->getBenefitExtraFieldDefinitions() as $variable => $definition) {
            $fieldInfo = $this->getUserExtraFieldInfo($variable);
            if (empty($fieldInfo)) {
                continue;
            }

            $fields[$variable] = $definition + ['id' => (int) $fieldInfo['id']];
        }

        return $fields;
    }

    public function getServiceBenefitConfigurations(int $serviceId): array
    {
        if ($serviceId <= 0) {
            return [];
        }

        $availableFields = $this->getAvailableBenefitExtraFields();
        if (empty($availableFields)) {
            return [];
        }

        $serviceRelTable = Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD);
        $rows = Database::select(
            '*',
            $serviceRelTable,
            [
                'where' => [
                    'service_id = ?' => $serviceId,
                ],
            ]
        );

        $byFieldId = [];
        foreach ($availableFields as $variable => $definition) {
            $byFieldId[(int) $definition['id']] = $variable;
        }

        $configurations = [];
        foreach ($rows as $row) {
            $fieldId = (int) ($row['extra_field_id'] ?? 0);
            $variable = $byFieldId[$fieldId] ?? null;
            if (null === $variable) {
                continue;
            }

            $configurations[$variable] = $availableFields[$variable] + [
                'granted_value' => (int) ($row['granted_value'] ?? 0),
            ];
        }

        return $configurations;
    }

    public function buildBenefitFormDefaults(int $serviceId = 0): array
    {
        $defaults = [];
        foreach ($this->getBenefitExtraFieldDefinitions() as $definition) {
            $defaults[$definition['form_field']] = 0;
        }

        $defaults = array_merge($defaults, $this->getAiCourseFeatureFormDefaults());

        if ($serviceId <= 0) {
            return $defaults;
        }

        foreach ($this->getServiceBenefitConfigurations($serviceId) as $configuration) {
            $defaults[$configuration['form_field']] = (int) ($configuration['granted_value'] ?? 0);
        }

        $service = $this->getService($serviceId);
        if (!empty($service) && is_array($service)) {
            $defaults = array_replace($defaults, $this->getAiCourseFeatureFormDefaults($service));
        }

        return $defaults;
    }

    public function applyServiceBenefitsFromSale(int $serviceSaleId): void
    {
        $serviceSale = $this->getServiceSale($serviceSaleId);
        if (empty($serviceSale)) {
            return;
        }

        $buyerId = (int) ($serviceSale['buyer']['id'] ?? 0);
        if ($buyerId <= 0) {
            return;
        }

        // Reopen any course this buyer had closed for exceeding their course-creation
        // limit while unsubscribed. This must run regardless of whether the service
        // below has benefit extra-field configurations, so it happens before that check.
        // Passing this sale's own id/service repoints the reactivated course's stale
        // service_sale_id to it, so the recurring subscriptions processor stops matching
        // the old, permanently-expired sale it was originally linked under.
        (new BuyCoursesExpiryHelper(Database::getManager()->getConnection()))
            ->reactivateClosedCoursesForUser($buyerId, $serviceSaleId, (int) $serviceSale['service_id'])
        ;

        $configurations = $this->getServiceBenefitConfigurations((int) $serviceSale['service_id']);
        if (empty($configurations)) {
            return;
        }

        $shouldRestoreFrozenEnrollments = false;

        foreach ($configurations as $configuration) {
            $payload = $this->buildBenefitPayload(
                $configuration['variable'],
                (int) $configuration['granted_value'],
                (string) $serviceSale['date_end']
            );

            if (null === $payload) {
                continue;
            }

            UserManager::update_extra_field_value(
                $buyerId,
                $configuration['variable'],
                json_encode($payload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)
            );

            if (self::EXTRA_FIELD_HOSTING_LIMIT === $configuration['variable']) {
                $shouldRestoreFrozenEnrollments = true;
            }
        }

        if ($shouldRestoreFrozenEnrollments) {
            $this->restoreFrozenEnrollmentsForUser($buyerId);
        }
    }

    public function restoreFrozenEnrollmentsForUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $teacherCourseRows = Database::select(
            'c_id',
            Database::get_main_table(TABLE_MAIN_COURSE_USER),
            [
                'where' => [
                    'user_id = ? AND status = ?' => [
                        $userId,
                        COURSEMANAGER,
                    ],
                ],
            ]
        );

        if (empty($teacherCourseRows)) {
            return;
        }

        $courseIds = array_map(
            static fn (array $row): int => (int) ($row['c_id'] ?? 0),
            $teacherCourseRows
        );
        $courseIds = array_values(array_unique(array_filter($courseIds)));

        if (empty($courseIds)) {
            return;
        }

        $frozenTable = Database::get_main_table(self::TABLE_FROZEN_ENROLLMENT);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $qb->delete($frozenTable)
            ->where('course_id IN (:courseIds)')
            ->setParameter('courseIds', $courseIds, ArrayParameterType::INTEGER)
            ->executeStatement()
        ;
    }

    private function buildBenefitPayload(string $variable, int $grantedValue, string $expiry): ?array
    {
        if ($grantedValue <= 0 || empty($expiry)) {
            return null;
        }

        $definitions = $this->getBenefitExtraFieldDefinitions();
        $definition = $definitions[$variable] ?? null;
        if (null === $definition) {
            return null;
        }

        return [
            $definition['payload_key'] => $grantedValue,
            'expiry' => $expiry,
        ];
    }

    public function getActiveBenefitPayload(int $userId, string $variable): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $extraData = UserManager::get_extra_user_data($userId);
        $payload = $this->parseBenefitPayload($extraData[$variable] ?? null);

        if (null !== $payload && !$this->isBenefitPayloadExpired($payload)) {
            return $payload;
        }

        return $this->refreshBenefitPayloadFromSales($userId, $variable);
    }

    public function refreshAllBenefitPayloadsFromSales(int $userId): void
    {
        foreach (array_keys($this->getBenefitExtraFieldDefinitions()) as $variable) {
            $this->refreshBenefitPayloadFromSales($userId, $variable);
        }
    }

    public function refreshBenefitPayloadFromSales(int $userId, string $variable): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $benefitPayload = $this->getLatestActiveBenefitPayloadFromSales($userId, $variable);

        UserManager::update_extra_field_value(
            $userId,
            $variable,
            null === $benefitPayload ? '' : json_encode($benefitPayload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)
        );

        return $benefitPayload;
    }

    private function getLatestActiveBenefitPayloadFromSales(int $userId, string $variable): ?array
    {
        $availableFields = $this->getAvailableBenefitExtraFields();
        $field = $availableFields[$variable] ?? null;
        if (null === $field) {
            return null;
        }

        $serviceRelTable = Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD);
        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $qb->select('rel.granted_value', 'ss.date_end')
            ->from($serviceRelTable, 'rel')
            ->innerJoin('rel', $serviceSaleTable, 'ss', 'rel.service_id = ss.service_id')
            ->where('rel.extra_field_id = :fieldId')
            ->andWhere('ss.buyer_id = :userId')
            ->andWhere('ss.status = :status')
            ->andWhere('ss.date_end >= :now')
            ->orderBy('ss.date_end', 'DESC')
            ->addOrderBy('ss.id', 'DESC')
            ->setMaxResults(1)
            ->setParameter('fieldId', (int) $field['id'])
            ->setParameter('userId', (int) $userId)
            ->setParameter('status', (int) self::SERVICE_STATUS_COMPLETED)
            ->setParameter('now', api_get_utc_datetime())
        ;

        $row = $qb->executeQuery()->fetchAssociative();
        if (empty($row)) {
            return null;
        }

        return $this->buildBenefitPayload(
            $variable,
            (int) ($row['granted_value'] ?? 0),
            (string) ($row['date_end'] ?? '')
        );
    }

    private function parseBenefitPayload($rawValue): ?array
    {
        if (empty($rawValue) || !is_string($rawValue)) {
            return null;
        }

        $payload = json_decode($rawValue, true);
        if (!is_array($payload) || empty($payload['expiry'])) {
            return null;
        }

        return $payload;
    }

    public function formatBenefitPayloadSummary(string $variable, ?array $payload): ?string
    {
        if (null === $payload) {
            return null;
        }

        $definitions = $this->getBenefitExtraFieldDefinitions();
        $definition = $definitions[$variable] ?? null;
        if (null === $definition) {
            return null;
        }

        $value = (int) ($payload[$definition['payload_key']] ?? 0);
        if ($value <= 0) {
            return null;
        }

        $expiry = api_format_date(api_get_local_time((string) $payload['expiry']), DATE_TIME_FORMAT_LONG_24H);

        return sprintf($this->get_lang('BenefitSummaryValueUntil'), $value.' '.$definition['unit'], $expiry);
    }

    private function getServiceSaleAuditPaymentRows(int $serviceSaleId): array
    {
        if ($serviceSaleId <= 0 || !$this->hasPluginTable(self::TABLE_AUDIT)) {
            return [];
        }

        return Database::select(
            'id, action, created_at, data_json',
            Database::get_main_table(self::TABLE_AUDIT),
            [
                'where' => [
                    'object_type = ? AND object_id = ?' => [self::AUDIT_OBJECT_SERVICE_SALE, $serviceSaleId],
                ],
                'order' => 'id ASC',
            ]
        );
    }

    private function decodeAuditData(array $auditEntry): array
    {
        $dataJson = trim((string) ($auditEntry['data_json'] ?? ''));
        if ('' === $dataJson) {
            return [];
        }

        $decoded = json_decode($dataJson, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function getStripeRecurringSubscriptionId(array $serviceSale): string
    {
        $gateway = strtolower(trim((string) ($serviceSale['recurring_gateway'] ?? '')));
        $paymentType = (int) ($serviceSale['payment_type'] ?? 0);

        if ('' === $gateway && self::PAYMENT_TYPE_STRIPE === $paymentType) {
            $gateway = 'stripe';
        }

        if ('stripe' !== $gateway) {
            return '';
        }

        $subscriptionId = trim((string) (
            $serviceSale['gateway_subscription_id']
            ?? $serviceSale['recurring_profile_id']
            ?? ''
        ));
        if ('' !== $subscriptionId) {
            return $subscriptionId;
        }

        $serviceSaleId = (int) ($serviceSale['id'] ?? 0);
        if ($serviceSaleId <= 0) {
            return '';
        }

        foreach ($this->getServiceSaleAuditPaymentRows($serviceSaleId) as $auditEntry) {
            $auditData = $this->decodeAuditData($auditEntry);
            $subscriptionId = trim((string) ($auditData['subscription_id'] ?? ''));
            if ('' === $subscriptionId) {
                continue;
            }

            // Older Stripe service sales could have the subscription only in the
            // audit payload. Persist it once so future webhooks and reconciliation
            // can use the indexed service-sale columns directly.
            $this->updateServiceSaleGatewayData($serviceSaleId, [
                'recurring_gateway' => 'stripe',
                'gateway_subscription_id' => $subscriptionId,
                'recurring_profile_id' => $subscriptionId,
            ]);

            return $subscriptionId;
        }

        return '';
    }

    private function getStripeObjectId(mixed $value): string
    {
        if (is_string($value) || is_numeric($value)) {
            return trim((string) $value);
        }

        if (is_object($value) && isset($value->id)) {
            return trim((string) $value->id);
        }

        if (is_array($value) && isset($value['id'])) {
            return trim((string) $value['id']);
        }

        return '';
    }

    private function getStripeInvoiceTransactionId(object $invoice): string
    {
        foreach (['payment_intent', 'charge'] as $property) {
            if (!isset($invoice->{$property})) {
                continue;
            }

            $id = $this->getStripeObjectId($invoice->{$property});
            if ('' !== $id) {
                return $id;
            }
        }

        $payments = $invoice->payments->data ?? [];
        foreach (is_iterable($payments) ? $payments : [] as $payment) {
            $paymentObject = $payment->payment ?? null;
            if (null === $paymentObject) {
                continue;
            }

            foreach (['payment_intent', 'charge'] as $property) {
                if (!isset($paymentObject->{$property})) {
                    continue;
                }

                $id = $this->getStripeObjectId($paymentObject->{$property});
                if ('' !== $id) {
                    return $id;
                }
            }

            $id = $this->getStripeObjectId($paymentObject);
            if ('' !== $id) {
                return $id;
            }
        }

        return '';
    }

    private function getStripeInvoicePaidDate(object $invoice): string
    {
        $paidAt = (int) ($invoice->status_transitions->paid_at ?? 0);
        if ($paidAt <= 0) {
            $paidAt = (int) ($invoice->created ?? 0);
        }

        return $paidAt > 0 ? gmdate('Y-m-d H:i:s', $paidAt) : api_get_utc_datetime();
    }

    private function getStripeInvoicePeriodEnd(object $invoice): string
    {
        $latestPeriodEnd = 0;
        $lines = $invoice->lines->data ?? [];

        foreach (is_iterable($lines) ? $lines : [] as $line) {
            $periodEnd = (int) ($line->period->end ?? 0);
            if ($periodEnd > $latestPeriodEnd) {
                $latestPeriodEnd = $periodEnd;
            }
        }

        return $latestPeriodEnd > 0 ? gmdate('Y-m-d H:i:s', $latestPeriodEnd) : '';
    }

    private function getStripeSubscriptionPeriodEnd(object $subscription): string
    {
        $latestPeriodEnd = (int) ($subscription->current_period_end ?? 0);
        $items = $subscription->items->data ?? [];

        foreach (is_iterable($items) ? $items : [] as $item) {
            $itemPeriodEnd = (int) ($item->current_period_end ?? 0);
            if ($itemPeriodEnd > $latestPeriodEnd) {
                $latestPeriodEnd = $itemPeriodEnd;
            }
        }

        return $latestPeriodEnd > 0 ? gmdate('Y-m-d H:i:s', $latestPeriodEnd) : '';
    }

    private function getExistingStripePaymentAuditFingerprints(int $serviceSaleId): array
    {
        $identifiers = [];
        $signatures = [];

        foreach ($this->getServiceSaleAuditPaymentRows($serviceSaleId) as $auditEntry) {
            if (self::AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED !== (string) ($auditEntry['action'] ?? '')) {
                continue;
            }

            $auditData = $this->decodeAuditData($auditEntry);

            foreach (['invoice_id', 'event_id', 'event_key', 'transaction_id'] as $key) {
                $value = trim((string) ($auditData[$key] ?? ''));
                if ('' !== $value) {
                    $identifiers[$value] = true;
                }
            }

            $amount = null;
            if (isset($auditData['amount_paid']) && is_numeric($auditData['amount_paid'])) {
                $amount = (float) $auditData['amount_paid'];
            } elseif (isset($auditData['amount']) && is_numeric($auditData['amount'])) {
                $amount = (float) $auditData['amount'];
            }

            $currency = strtoupper(trim((string) ($auditData['currency'] ?? '')));
            $billingReason = strtolower(trim((string) ($auditData['billing_reason'] ?? '')));
            $paymentTimestamp = strtotime((string) ($auditEntry['created_at'] ?? ''));

            if (null !== $amount && '' !== $currency && false !== $paymentTimestamp) {
                $signatures[] = [
                    'amount' => $amount,
                    'currency' => $currency,
                    'billing_reason' => $billingReason,
                    'timestamp' => $paymentTimestamp,
                ];
            }
        }

        return [
            'identifiers' => $identifiers,
            'signatures' => $signatures,
        ];
    }

    private function stripePaymentAuditSignatureExists(
        array $fingerprints,
        float $amount,
        string $currency,
        string $billingReason,
        string $paymentDate
    ): bool {
        $paymentTimestamp = strtotime($paymentDate);
        if (false === $paymentTimestamp) {
            return false;
        }

        foreach ($fingerprints['signatures'] ?? [] as $signature) {
            if (abs((float) ($signature['amount'] ?? 0) - $amount) >= 0.005) {
                continue;
            }

            if ($currency !== strtoupper(trim((string) ($signature['currency'] ?? '')))) {
                continue;
            }

            $existingBillingReason = strtolower(trim((string) ($signature['billing_reason'] ?? '')));
            if ('' !== $billingReason && '' !== $existingBillingReason && $billingReason !== $existingBillingReason) {
                continue;
            }

            $existingTimestamp = (int) ($signature['timestamp'] ?? 0);
            if ($existingTimestamp > 0 && abs($existingTimestamp - $paymentTimestamp) <= 1800) {
                return true;
            }
        }

        return false;
    }

    public function shouldReconcileStripeRecurringServiceSale(array $serviceSale): bool
    {
        $subscriptionId = $this->getStripeRecurringSubscriptionId($serviceSale);
        if ('' === $subscriptionId) {
            return false;
        }

        $dateEnd = trim((string) ($serviceSale['date_end'] ?? ''));
        $dateEndTimestamp = '' !== $dateEnd ? strtotime($dateEnd) : false;
        if (false === $dateEndTimestamp || $dateEndTimestamp < time()) {
            return true;
        }

        $durationDays = max(0, (int) ($serviceSale['service']['duration_days'] ?? $serviceSale['duration_days'] ?? 0));
        $buyDate = trim((string) ($serviceSale['buy_date'] ?? ''));
        $buyTimestamp = '' !== $buyDate ? strtotime($buyDate) : false;

        if ($durationDays <= 0 || false === $buyTimestamp) {
            return false;
        }

        $expectedFirstRenewalTimestamp = strtotime('+'.$durationDays.' days', $buyTimestamp);
        if (false === $expectedFirstRenewalTimestamp || time() < $expectedFirstRenewalTimestamp) {
            return false;
        }

        $firstRenewalTimestamp = null;
        foreach ($this->getServiceSaleAuditPaymentRows((int) ($serviceSale['id'] ?? 0)) as $auditEntry) {
            if (self::AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED !== (string) ($auditEntry['action'] ?? '')) {
                continue;
            }

            $auditData = $this->decodeAuditData($auditEntry);
            if ('subscription_create' === strtolower(trim((string) ($auditData['billing_reason'] ?? '')))) {
                continue;
            }

            $auditTimestamp = strtotime((string) ($auditEntry['created_at'] ?? ''));
            if (false !== $auditTimestamp && (null === $firstRenewalTimestamp || $auditTimestamp < $firstRenewalTimestamp)) {
                $firstRenewalTimestamp = $auditTimestamp;
            }
        }

        if (null === $firstRenewalTimestamp) {
            return true;
        }

        // A renewal recorded much later than the first expected period usually
        // means older Stripe invoices predate the local audit implementation.
        return $firstRenewalTimestamp > strtotime('+7 days', $expectedFirstRenewalTimestamp);
    }

    public function reconcileStripeRecurringServiceSale(int $serviceSaleId, bool $force = false): array
    {
        $serviceSale = $this->getServiceSale($serviceSaleId);
        if (empty($serviceSale)) {
            return ['success' => false, 'imported' => 0, 'error' => 'Service sale not found.'];
        }

        $subscriptionId = $this->getStripeRecurringSubscriptionId($serviceSale);
        if ('' === $subscriptionId) {
            return ['success' => true, 'imported' => 0, 'skipped' => true];
        }

        if ($this->stripeInvoiceReadPermissionDenied) {
            return [
                'success' => false,
                'imported' => 0,
                'skipped' => true,
                'error_code' => 'stripe_invoice_read_permission_missing',
                'error' => 'Stripe restricted API key requires Invoices: Read permission.',
            ];
        }

        if (!$force && !$this->shouldReconcileStripeRecurringServiceSale($serviceSale)) {
            return ['success' => true, 'imported' => 0, 'skipped' => true];
        }

        try {
            $stripeParams = $this->getStripeParams();
            $secretKey = trim((string) ($stripeParams['secret_key'] ?? ''));
            if ('' === $secretKey) {
                return ['success' => false, 'imported' => 0, 'error' => 'Stripe secret key is not configured.'];
            }

            Stripe::setApiKey($secretKey);
            Stripe::setAppInfo('ChamiloBuyCoursesPlugin');

            $subscription = Subscription::retrieve($subscriptionId);
            $subscriptionPeriodEnd = $this->getStripeSubscriptionPeriodEnd($subscription);
            $fingerprints = $this->getExistingStripePaymentAuditFingerprints($serviceSaleId);
            $existingIdentifiers = $fingerprints['identifiers'] ?? [];

            $latestPaymentDate = '';
            $latestPeriodEnd = '';
            $latestTransactionId = '';
            $imported = 0;
            $params = [
                'subscription' => $subscriptionId,
                'limit' => 100,
            ];
            $pageCount = 0;

            do {
                $invoiceCollection = Invoice::all($params);
                $invoices = $invoiceCollection->data ?? [];

                foreach (is_iterable($invoices) ? $invoices : [] as $invoice) {
                    $invoiceId = trim((string) ($invoice->id ?? ''));
                    if ('' === $invoiceId) {
                        continue;
                    }

                    $isPaid = true === (bool) ($invoice->paid ?? false)
                        || 'paid' === strtolower(trim((string) ($invoice->status ?? '')));
                    if (!$isPaid) {
                        continue;
                    }

                    $amountPaid = isset($invoice->amount_paid) && is_numeric($invoice->amount_paid)
                        ? ((float) $invoice->amount_paid / 100)
                        : 0.0;
                    $currency = strtoupper(trim((string) ($invoice->currency ?? '')));
                    $billingReason = strtolower(trim((string) ($invoice->billing_reason ?? '')));
                    $transactionId = $this->getStripeInvoiceTransactionId($invoice);
                    $paymentDate = $this->getStripeInvoicePaidDate($invoice);
                    $periodEnd = $this->getStripeInvoicePeriodEnd($invoice);

                    if ('' !== $paymentDate
                        && ('' === $latestPaymentDate || strtotime($paymentDate) > strtotime($latestPaymentDate))
                    ) {
                        $latestPaymentDate = $paymentDate;
                        $latestTransactionId = $transactionId;
                    }

                    if ('' !== $periodEnd
                        && ('' === $latestPeriodEnd || strtotime($periodEnd) > strtotime($latestPeriodEnd))
                    ) {
                        $latestPeriodEnd = $periodEnd;
                    }

                    if (isset($existingIdentifiers[$invoiceId])
                        || ('' !== $transactionId && isset($existingIdentifiers[$transactionId]))
                        || $this->stripePaymentAuditSignatureExists(
                            $fingerprints,
                            $amountPaid,
                            $currency,
                            $billingReason,
                            $paymentDate
                        )
                    ) {
                        continue;
                    }

                    $auditData = [
                        'gateway' => 'stripe',
                        'event_id' => $invoiceId,
                        'event_type' => 'invoice.paid',
                        'invoice_id' => $invoiceId,
                        'billing_reason' => $billingReason,
                        'subscription_id' => $subscriptionId,
                        'transaction_id' => $transactionId,
                        'next_charge_date' => '' !== $periodEnd ? $periodEnd : null,
                        'amount_paid' => $amountPaid,
                        'currency' => $currency,
                        'reconciled_from_gateway' => true,
                    ];

                    if ($this->recordAudit(
                        self::AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED,
                        self::AUDIT_OBJECT_SERVICE_SALE,
                        $serviceSaleId,
                        $auditData,
                        0,
                        self::AUDIT_SOURCE_GATEWAY,
                        null,
                        $paymentDate
                    )) {
                        ++$imported;
                        $existingIdentifiers[$invoiceId] = true;
                        if ('' !== $transactionId) {
                            $existingIdentifiers[$transactionId] = true;
                        }
                    }
                }

                $pageCount++;
                $hasMore = !empty($invoiceCollection->has_more);
                $lastInvoice = is_array($invoices) && [] !== $invoices ? end($invoices) : null;
                $lastInvoiceId = is_object($lastInvoice) ? trim((string) ($lastInvoice->id ?? '')) : '';

                if ($hasMore && '' !== $lastInvoiceId) {
                    $params['starting_after'] = $lastInvoiceId;
                } else {
                    $hasMore = false;
                }
            } while ($hasMore && $pageCount < 10);

            $candidateDateEnd = $subscriptionPeriodEnd;
            if ('' !== $latestPeriodEnd
                && ('' === $candidateDateEnd || strtotime($latestPeriodEnd) > strtotime($candidateDateEnd))
            ) {
                $candidateDateEnd = $latestPeriodEnd;
            }

            $gatewayData = [
                'recurring_gateway' => 'stripe',
                'gateway_subscription_id' => $subscriptionId,
                'recurring_profile_id' => $subscriptionId,
            ];

            $customerId = $this->getStripeObjectId($subscription->customer ?? null);
            if ('' !== $customerId) {
                $gatewayData['gateway_customer_id'] = $customerId;
            }

            if ('' !== $candidateDateEnd) {
                $storedDateEnd = trim((string) ($serviceSale['date_end'] ?? ''));
                if ('' === $storedDateEnd || strtotime($candidateDateEnd) > strtotime($storedDateEnd)) {
                    $gatewayData['date_end'] = $candidateDateEnd;
                    $gatewayData['next_charge_date'] = $candidateDateEnd;
                }
            }

            if ('' !== $latestTransactionId) {
                $gatewayData['gateway_transaction_id'] = $latestTransactionId;
            }

            $subscriptionStatus = strtolower(trim((string) ($subscription->status ?? '')));
            $cancelAtPeriodEnd = !empty($subscription->cancel_at_period_end);

            if ($cancelAtPeriodEnd || 'canceled' === $subscriptionStatus) {
                $gatewayData['recurring_payment'] = self::SERVICE_RECURRING_PAYMENT_CANCELLED;

                $cancelledTimestamp = (int) (
                    $subscription->canceled_at
                    ?? $subscription->cancel_at
                    ?? 0
                );
                if ($cancelledTimestamp > 0) {
                    $gatewayData['cancelled_at'] = gmdate('Y-m-d H:i:s', $cancelledTimestamp);
                } elseif ('' === trim((string) ($serviceSale['cancelled_at'] ?? ''))) {
                    $gatewayData['cancelled_at'] = api_get_utc_datetime();
                }
            } elseif (in_array($subscriptionStatus, ['past_due', 'unpaid', 'incomplete'], true)) {
                $gatewayData['recurring_payment'] = self::SERVICE_RECURRING_PAYMENT_SUSPENDED;
            } elseif (in_array($subscriptionStatus, ['active', 'trialing'], true)) {
                $gatewayData['recurring_payment'] = self::SERVICE_RECURRING_PAYMENT_ENABLED;
                $gatewayData['cancelled_at'] = null;
            }

            $this->updateServiceSaleGatewayData($serviceSaleId, $gatewayData);

            return [
                'success' => true,
                'imported' => $imported,
                'date_end' => $gatewayData['date_end'] ?? (string) ($serviceSale['date_end'] ?? ''),
                'last_payment_date' => $latestPaymentDate,
            ];
        } catch (Throwable $exception) {
            $errorMessage = $exception->getMessage();
            $normalizedError = strtolower($errorMessage);
            $invoiceReadPermissionDenied = str_contains($normalizedError, 'invoice_read')
                || (str_contains($normalizedError, 'permission denied')
                    && str_contains($normalizedError, 'invoice'));

            if ($invoiceReadPermissionDenied) {
                if (!$this->stripeInvoiceReadPermissionDenied) {
                    error_log(
                        '[BuyCourses][Stripe] Recurring service payment reconciliation stopped for this request: '.
                        'the configured Stripe restricted API key requires Invoices: Read (invoice_read) permission. '.
                        'See public/plugin/BuyCourses/README.md for setup instructions.'
                    );
                }

                $this->stripeInvoiceReadPermissionDenied = true;

                return [
                    'success' => false,
                    'imported' => 0,
                    'error_code' => 'stripe_invoice_read_permission_missing',
                    'error' => $errorMessage,
                ];
            }

            error_log(
                '[BuyCourses][Stripe] Could not reconcile recurring service payment history. service_sale_id='.
                $serviceSaleId.
                ' subscription_id='.
                $subscriptionId.
                ' error='.
                $errorMessage
            );

            return [
                'success' => false,
                'imported' => 0,
                'error' => $errorMessage,
            ];
        }
    }

    public function reconcileStripeRecurringServiceSalesForUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        foreach ($this->getServiceSales($userId) as $serviceSale) {
            if ('' === $this->getStripeRecurringSubscriptionId($serviceSale)) {
                continue;
            }

            $this->reconcileStripeRecurringServiceSale((int) ($serviceSale['id'] ?? 0));
        }
    }

    private function getServiceSaleEffectiveDateEnd(array $serviceSale): string
    {
        $effectiveDateEnd = trim((string) ($serviceSale['date_end'] ?? ''));
        $durationDays = max(0, (int) ($serviceSale['service']['duration_days'] ?? $serviceSale['duration_days'] ?? 0));

        foreach ($this->getServiceSaleAuditPaymentRows((int) ($serviceSale['id'] ?? 0)) as $auditEntry) {
            if (self::AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED !== (string) ($auditEntry['action'] ?? '')) {
                continue;
            }

            $auditData = $this->decodeAuditData($auditEntry);
            $candidateDateEnd = trim((string) (
                $auditData['next_charge_date']
                ?? $auditData['new_date_end']
                ?? ''
            ));

            if ('' === $candidateDateEnd && $durationDays > 0) {
                $paymentDate = trim((string) ($auditEntry['created_at'] ?? ''));
                if ('' !== $paymentDate) {
                    $timestamp = strtotime($paymentDate);
                    if (false !== $timestamp) {
                        $candidateDateEnd = gmdate('Y-m-d H:i:s', strtotime('+'.$durationDays.' days', $timestamp));
                    }
                }
            }

            if ('' !== $candidateDateEnd
                && ('' === $effectiveDateEnd || strtotime($candidateDateEnd) > strtotime($effectiveDateEnd))
            ) {
                $effectiveDateEnd = $candidateDateEnd;
            }
        }

        return $effectiveDateEnd;
    }

    public function getActiveServicesForUser(int $userId): array
    {
        $services = [];

        foreach ($this->getServiceSales($userId, self::SERVICE_STATUS_COMPLETED) as $serviceSale) {
            if (self::SERVICE_STATUS_COMPLETED !== (int) ($serviceSale['status'] ?? self::SERVICE_STATUS_PENDING)) {
                continue;
            }

            $effectiveDateEnd = $this->getServiceSaleEffectiveDateEnd($serviceSale);
            if ('' === $effectiveDateEnd || strtotime($effectiveDateEnd) < time()) {
                continue;
            }

            $serviceSale['date_end'] = $effectiveDateEnd;
            $storedNextChargeDate = trim((string) ($serviceSale['next_charge_date'] ?? ''));
            if ('' === $storedNextChargeDate || strtotime($effectiveDateEnd) > strtotime($storedNextChargeDate)) {
                $serviceSale['next_charge_date'] = $effectiveDateEnd;
            }

            $benefitSummaries = [];
            foreach ($this->getServiceBenefitConfigurations((int) $serviceSale['service_id']) as $configuration) {
                $payload = $this->buildBenefitPayload(
                    $configuration['variable'],
                    (int) $configuration['granted_value'],
                    $effectiveDateEnd
                );

                $benefitSummaries[] = [
                    'title' => $configuration['title'],
                    'description' => $configuration['description'],
                    'granted_value' => (int) $configuration['granted_value'],
                    'unit' => $configuration['unit'],
                    'active_payload' => $payload,
                    'active_summary' => $this->formatBenefitPayloadSummary($configuration['variable'], $payload),
                ];
            }

            $serviceSale['benefit_summaries'] = $benefitSummaries;
            $services[] = $serviceSale;
        }

        usort($services, static function (array $left, array $right): int {
            return strcmp((string) ($right['date_end'] ?? ''), (string) ($left['date_end'] ?? ''));
        });

        return $services;
    }

    public function getPurchaseHistoryForUser(int $userId): array
    {
        $history = [];

        $sales = Database::select(
            '*',
            Database::get_main_table(self::TABLE_SALE),
            [
                'where' => ['user_id = ?' => $userId],
                'order' => 'date DESC',
            ]
        );

        foreach ($sales as $sale) {
            $history[] = [
                'date' => (string) ($sale['date'] ?? ''),
                'type' => self::PRODUCT_TYPE_SESSION === (int) $sale['product_type'] ? get_lang('Session') : get_lang('Course'),
                'product_name' => (string) ($sale['product_name'] ?? ''),
                'reference' => (string) ($sale['reference'] ?? ''),
                'amount' => $this->getPriceWithCurrencyFromIsoCode((float) ($sale['price'] ?? 0), $this->getCurrency((int) $sale['currency_id'])['iso_code'] ?? ''),
                'status' => (int) ($sale['status'] ?? 0),
            ];
        }

        foreach ($this->getServiceSales($userId) as $serviceSale) {
            $history[] = [
                'date' => (string) ($serviceSale['buy_date'] ?? ''),
                'type' => $this->get_lang('Service'),
                'product_name' => (string) ($serviceSale['service']['name'] ?? ''),
                'reference' => (string) ($serviceSale['reference'] ?? ''),
                'amount' => (string) ($serviceSale['service']['total_price'] ?? ''),
                'status' => (int) ($serviceSale['status'] ?? 0),
            ];
        }

        usort($history, static function (array $left, array $right): int {
            return strcmp((string) ($right['date'] ?? ''), (string) ($left['date'] ?? ''));
        });

        return $history;
    }

    public function getServiceSalePaymentEvents(array $serviceSale): array
    {
        $serviceSaleId = (int) ($serviceSale['id'] ?? 0);
        if ($serviceSaleId <= 0) {
            return [];
        }

        $currency = $this->getCurrency((int) ($serviceSale['currency_id'] ?? 0));
        if (empty($currency) || empty($currency['iso_code'])) {
            $currency = $this->getSelectedCurrency();
        }
        $defaultCurrency = strtoupper(trim((string) ($currency['iso_code'] ?? '')));
        $baseAmount = (float) ($serviceSale['price'] ?? 0);
        $events = [];
        $renewalEvents = [];
        $seenPaymentKeys = [];
        $initialAuditFound = false;
        $initialEventIndex = null;
        $initialPaymentDate = trim((string) ($serviceSale['buy_date'] ?? ''));
        $initialPaymentTimestamp = '' !== $initialPaymentDate ? strtotime($initialPaymentDate) : false;

        foreach ($this->getServiceSaleAuditPaymentRows($serviceSaleId) as $auditEntry) {
            $action = (string) ($auditEntry['action'] ?? '');
            $auditData = $this->decodeAuditData($auditEntry);
            $paymentDate = trim((string) ($auditEntry['created_at'] ?? ''));

            if (in_array($action, [self::AUDIT_ACTION_SERVICE_SALE_COMPLETED, self::AUDIT_ACTION_SERVICE_UPGRADE_COMPLETED], true)) {
                if ($initialAuditFound) {
                    continue;
                }

                $initialAuditFound = true;
                if ('' !== $paymentDate) {
                    $initialPaymentDate = $paymentDate;
                    $initialPaymentTimestamp = strtotime($paymentDate);
                }

                $events[] = [
                    'audit_id' => (int) ($auditEntry['id'] ?? 0),
                    'kind' => 'initial',
                    'date' => $initialPaymentDate,
                    'amount' => $baseAmount,
                    'currency' => strtoupper(trim((string) ($auditData['currency'] ?? $defaultCurrency))),
                    'transaction_id' => trim((string) (
                        $auditData['transaction_id']
                        ?? $auditData['charge_id']
                        ?? ''
                    )),
                    'invoice_id' => trim((string) ($auditData['invoice_id'] ?? '')),
                    'gateway' => strtolower(trim((string) ($auditData['gateway'] ?? $serviceSale['recurring_gateway'] ?? ''))),
                ];
                $initialEventIndex = array_key_last($events);

                continue;
            }

            if (self::AUDIT_ACTION_RENEWAL_PAYMENT_SUCCEEDED !== $action) {
                continue;
            }

            $amount = null;
            if (isset($auditData['amount_paid']) && is_numeric($auditData['amount_paid'])) {
                $amount = (float) $auditData['amount_paid'];
            } elseif (isset($auditData['amount']) && is_numeric($auditData['amount'])) {
                $amount = (float) $auditData['amount'];
            }

            if (null === $amount) {
                $amount = (float) ($serviceSale['recurring_amount'] ?? $baseAmount);
            }

            $gateway = strtolower(trim((string) ($auditData['gateway'] ?? $serviceSale['recurring_gateway'] ?? '')));
            $transactionId = trim((string) ($auditData['transaction_id'] ?? ''));
            $eventKey = trim((string) (
                $auditData['event_id']
                ?? $auditData['event_key']
                ?? $transactionId
            ));
            $deduplicationKey = '' !== $eventKey
                ? $gateway.':'.$eventKey
                : 'audit:'.(int) ($auditEntry['id'] ?? 0);

            if (isset($seenPaymentKeys[$deduplicationKey])) {
                continue;
            }
            $seenPaymentKeys[$deduplicationKey] = true;

            $billingReason = strtolower(trim((string) ($auditData['billing_reason'] ?? '')));
            $renewalEvents[] = [
                'audit_id' => (int) ($auditEntry['id'] ?? 0),
                'kind' => 'renewal',
                'date' => $paymentDate,
                'amount' => $amount,
                'currency' => strtoupper(trim((string) ($auditData['currency'] ?? $defaultCurrency))),
                'transaction_id' => $transactionId,
                'invoice_id' => trim((string) ($auditData['invoice_id'] ?? '')),
                'gateway' => $gateway,
                'billing_reason' => $billingReason,
            ];
        }

        $basePaymentCollected = self::SERVICE_STATUS_COMPLETED === (int) ($serviceSale['status'] ?? self::SERVICE_STATUS_PENDING)
            || (int) ($serviceSale['upgraded_to_sale_id'] ?? 0) > 0
            || $initialAuditFound;

        if ($basePaymentCollected && !$initialAuditFound) {
            $events[] = [
                'audit_id' => 0,
                'kind' => 'initial',
                'date' => $initialPaymentDate,
                'amount' => $baseAmount,
                'currency' => $defaultCurrency,
                'transaction_id' => trim((string) ($serviceSale['gateway_transaction_id'] ?? '')),
                'invoice_id' => '',
                'gateway' => strtolower(trim((string) ($serviceSale['recurring_gateway'] ?? ''))),
            ];
            $initialEventIndex = array_key_last($events);
        }

        $stripeInitialChargeMatched = false;
        foreach ($renewalEvents as $renewalEvent) {
            $isInitialStripeCharge = false;

            if ($basePaymentCollected && 'stripe' === $renewalEvent['gateway']) {
                if ('subscription_create' === $renewalEvent['billing_reason']) {
                    $isInitialStripeCharge = true;
                } elseif (!$stripeInitialChargeMatched
                    && '' === $renewalEvent['billing_reason']
                    && false !== $initialPaymentTimestamp
                    && '' !== $renewalEvent['date']
                    && abs((float) $renewalEvent['amount'] - $baseAmount) < 0.005
                ) {
                    $renewalTimestamp = strtotime($renewalEvent['date']);
                    $isInitialStripeCharge = false !== $renewalTimestamp
                        && abs($renewalTimestamp - $initialPaymentTimestamp) <= 900;
                }
            }

            if ($isInitialStripeCharge) {
                $stripeInitialChargeMatched = true;

                if (null !== $initialEventIndex && isset($events[$initialEventIndex])) {
                    $events[$initialEventIndex]['transaction_id'] = (string) ($renewalEvent['transaction_id'] ?? $events[$initialEventIndex]['transaction_id']);
                    $events[$initialEventIndex]['invoice_id'] = (string) ($renewalEvent['invoice_id'] ?? $events[$initialEventIndex]['invoice_id']);
                    $events[$initialEventIndex]['gateway'] = (string) ($renewalEvent['gateway'] ?? $events[$initialEventIndex]['gateway']);
                    $events[$initialEventIndex]['currency'] = (string) ($renewalEvent['currency'] ?? $events[$initialEventIndex]['currency']);
                    if (isset($renewalEvent['amount']) && is_numeric($renewalEvent['amount'])) {
                        $events[$initialEventIndex]['amount'] = (float) $renewalEvent['amount'];
                    }
                    if (0 === (int) ($events[$initialEventIndex]['audit_id'] ?? 0)) {
                        $events[$initialEventIndex]['audit_id'] = (int) ($renewalEvent['audit_id'] ?? 0);
                    }
                }

                continue;
            }

            unset($renewalEvent['billing_reason']);
            $events[] = $renewalEvent;
        }

        usort($events, static function (array $left, array $right): int {
            return strcmp((string) ($right['date'] ?? ''), (string) ($left['date'] ?? ''));
        });

        return $events;
    }

    public function getServiceSalePaymentEvent(int $serviceSaleId, int $auditId): array
    {
        $serviceSale = $this->getServiceSale($serviceSaleId);
        if (empty($serviceSale)) {
            return [];
        }

        foreach ($this->getServiceSalePaymentEvents($serviceSale) as $event) {
            if ((int) ($event['audit_id'] ?? 0) === $auditId) {
                return $event;
            }
        }

        return [];
    }

    public function getPaymentHistoryForUser(int $userId): array
    {
        $history = [];
        $paymentTypeLabels = $this->getPaymentTypes();

        $sales = Database::select(
            '*',
            Database::get_main_table(self::TABLE_SALE),
            [
                'where' => [
                    'user_id = ? AND status = ?' => [$userId, self::SALE_STATUS_COMPLETED],
                ],
                'order' => 'date DESC',
            ]
        );

        foreach ($sales as $sale) {
            $currency = $this->getCurrency((int) ($sale['currency_id'] ?? 0));
            $isoCode = (string) ($currency['iso_code'] ?? '');
            $history[] = [
                'date' => (string) ($sale['date'] ?? ''),
                'type' => self::PRODUCT_TYPE_SESSION === (int) ($sale['product_type'] ?? 0) ? get_lang('Session') : get_lang('Course'),
                'product_name' => (string) ($sale['product_name'] ?? ''),
                'reference' => (string) ($sale['reference'] ?? ''),
                'amount' => $this->getPriceWithCurrencyFromIsoCode((float) ($sale['price'] ?? 0), $isoCode),
                'payment_method' => (string) ($paymentTypeLabels[(int) ($sale['payment_type'] ?? 0)] ?? ''),
                'receipt_url' => api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/receipt.php?sale_id='.(int) ($sale['id'] ?? 0).'&is_service=0',
            ];
        }

        foreach ($this->getServiceSales($userId) as $serviceSale) {
            $paymentMethod = (string) ($paymentTypeLabels[(int) ($serviceSale['payment_type'] ?? 0)] ?? '');

            foreach ($this->getServiceSalePaymentEvents($serviceSale) as $paymentEvent) {
                $auditId = (int) ($paymentEvent['audit_id'] ?? 0);
                $amount = (float) ($paymentEvent['amount'] ?? 0);
                $currencyCode = (string) ($paymentEvent['currency'] ?? '');
                $receiptUrl = api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/receipt.php?sale_id='.(int) $serviceSale['id'].'&is_service=1';
                if ($auditId > 0) {
                    $receiptUrl .= '&payment_audit_id='.$auditId;
                }

                $history[] = [
                    'date' => (string) ($paymentEvent['date'] ?? ''),
                    'type' => $this->get_lang('Service'),
                    'product_name' => (string) ($serviceSale['service']['name'] ?? ''),
                    'reference' => (string) ($serviceSale['reference'] ?? ''),
                    'amount' => $this->getPriceWithCurrencyFromIsoCode($amount, $currencyCode),
                    'payment_method' => $paymentMethod,
                    'receipt_url' => $receiptUrl,
                ];
            }
        }

        usort($history, static function (array $left, array $right): int {
            return strcmp((string) ($right['date'] ?? ''), (string) ($left['date'] ?? ''));
        });

        return $history;
    }

    public function getInvoiceUrl(int $saleId, int $isService = 0): string
    {
        return api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/invoice.php?sale_id='.$saleId.'&is_service='.$isService;
    }

    public function canUserAccessInvoice(int $saleId, int $isService = 0, ?int $userId = null): bool
    {
        $userId ??= api_get_user_id();

        if (api_is_platform_admin()) {
            return true;
        }

        if ($userId <= 0 || $saleId <= 0) {
            return false;
        }

        $sale = $this->getDataSaleInvoice($saleId, $isService);
        if (empty($sale)) {
            return false;
        }

        return (int) ($sale['user_id'] ?? 0) === $userId;
    }

    /**
     * This function verifies if the plugin is enabled and return the price info for a course or session in the new grid
     * catalog for 1.11.x, the main purpose is to show if a course or session is in sale it shows in the main platform
     * course catalog so the old BuyCourses plugin catalog can be deprecated.
     *
     * @param int $productId   course or session id
     * @param int $productType course or session type
     */
    public function buyCoursesForGridCatalogValidator(int $productId, int $productType): ?array
    {
        $return = [];
        $paypal = 'true' === $this->get('paypal_enable');
        $transfer = 'true' === $this->get('transfer_enable');
        $stripe = 'true' === $this->get('stripe_enable');
        $btcpay = 'true' === $this->get('btcpay_enable');

        if ($btcpay) {
            require_once __DIR__.'/btcpay_client.php';
            $btcpay = BuyCoursesBtcPayClient::isConfigured($this);
        }
        $nano = 'true' === $this->get('nano_enable');

        if ($nano) {
            require_once __DIR__.'/nano_client.php';
            $nano = BuyCoursesNanoClient::isConfigured($this);
        }
        $culqi = 'true' === $this->get('culqi_enable');
        $cecabank = 'true' === $this->get('cecabank_enable');
        $tpv_redsys = 'true' === $this->get('tpv_redsys_enable');
        $hideFree = 'true' === $this->get('hide_free_text');

        if ($paypal || $transfer || $stripe || $btcpay || $nano || $culqi || $cecabank || $tpv_redsys) {
            $item = $this->getItemByProduct($productId, $productType);
            $html = '<div class="buycourses-price">';
            if ($item) {
                $html .= '<span class="label label-primary label-price">
                            <strong>'.$item['total_price_formatted'].'</strong>
                          </span>';
                $return['verificator'] = true;
            } else {
                if (!$hideFree) {
                    $html .= '<span class="label label-primary label-free">
                                <strong>'.$this->get_lang('Free').'</strong>
                              </span>';
                }
                $return['verificator'] = false;
            }
            $html .= '</div>';
            $return['html'] = $html;

            return $return;
        }

        return null;
    }

    /**
     * Return the buyCourses plugin button to buy the course.
     */
    public function returnBuyCourseButton(int $productId, int $productType): string
    {
        $url = api_get_path(WEB_PLUGIN_PATH).'buycourses/src/process.php?i='.$productId.'&t='.$productType;
        $buyButton = Display::getMdiIcon('cart');
        if ('true' === $this->get('hide_shopping_cart_from_course_catalogue')) {
            $buyButton = Display::getMdiIcon('check').\PHP_EOL.get_lang('Subscribe');
        }

        return '<a class="btn btn-success btn-sm" title="'.$this->get_lang('Buy').'" href="'.$url.'">'.
            $buyButton.'</a>';
    }

    /**
     * Get the currency for sales.
     *
     * @return array The selected currency. Otherwise, return false
     *
     * @throws Exception
     */
    public function getSelectedCurrency(): array
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_CURRENCY),
            [
                'where' => ['status = ?' => true],
            ],
            'first'
        );
    }

    /**
     * Get a list of currencies.
     */
    public function getCurrencies(): array
    {
        try {
            return Database::select(
                '*',
                Database::get_main_table(self::TABLE_CURRENCY)
            );
        } catch (Exception $e) {
            return [];
        }
    }

    /**
     * Save the selected currency.
     *
     * @param int $selectedId The currency ID
     *
     * @throws Exception
     */
    public function saveCurrency(int $selectedId): void
    {
        $currencyTable = Database::get_main_table(
            self::TABLE_CURRENCY
        );

        Database::update(
            $currencyTable,
            ['status' => 0]
        );
        Database::update(
            $currencyTable,
            ['status' => 1],
            ['id = ?' => $selectedId]
        );
    }

    /**
     * Save the PayPal configuration params.
     *
     * @return int Rows affected. Otherwise, return false
     *
     * @throws Exception
     */
    public function savePaypalParams(array $params): int
    {
        return Database::update(
            Database::get_main_table(self::TABLE_PAYPAL),
            [
                'username' => $params['username'],
                'password' => $params['password'],
                'signature' => $params['signature'],
                'sandbox' => isset($params['sandbox']),
            ],
            ['id = ?' => 1]
        );
    }

    /**
     * Gets the stored PayPal params.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function getPaypalParams(): array
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_PAYPAL),
            ['id = ?' => 1],
            'first'
        );
    }

    /**
     * Gets the stored TPV Redsys params.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function getTpvRedsysParams(): array
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_TPV_REDSYS),
            ['id = ?' => 1],
            'first'
        );
    }

    /**
     * Save the tpv Redsys configuration params.
     *
     * @return int Rows affected. Otherwise, return false
     *
     * @throws Exception
     */
    public function saveTpvRedsysParams(array $params): int
    {
        return Database::update(
            Database::get_main_table(self::TABLE_TPV_REDSYS),
            [
                'merchantcode' => $params['merchantcode'],
                'terminal' => $params['terminal'],
                'currency' => $params['currency'],
                'kc' => $params['kc'],
                'url_redsys' => $params['url_redsys'],
                'url_redsys_sandbox' => $params['url_redsys_sandbox'],
                'sandbox' => isset($params['sandbox']),
            ],
            ['id = ?' => 1]
        );
    }

    /**
     * Save Stripe configuration params.
     *
     * @return int Rows affected. Otherwise, return false
     *
     * @throws Exception
     */
    public function saveStripeParameters(array $params): int
    {
        return Database::update(
            Database::get_main_table(self::TABLE_STRIPE),
            [
                'account_id' => $params['account_id'],
                'secret_key' => $params['secret_key'],
                'endpoint_secret' => $params['endpoint_secret'],
            ],
            ['id = ?' => 1]
        );
    }

    /**
     * Gets the stored Stripe params.
     *
     * @throws Exception
     */
    public function getStripeParams(): array
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_STRIPE),
            ['id = ?' => 1],
            'first'
        );
    }

    /**
     * Save BTCPay Server configuration params.
     *
     * Empty secret fields keep the currently stored value so administrators do
     * not need to re-enter credentials when changing only the URL or Store ID.
     */
    public function saveBtcPayParameters(array $params): int
    {
        $this->ensureBtcPayAccountTable();
        $current = $this->getBtcPayParams();

        $apiKey = trim((string) ($params['api_key'] ?? ''));
        $webhookSecret = trim((string) ($params['webhook_secret'] ?? ''));

        if ('' === $apiKey) {
            $apiKey = trim((string) ($current['api_key'] ?? ''));
        }

        if ('' === $webhookSecret) {
            $webhookSecret = trim((string) ($current['webhook_secret'] ?? ''));
        }

        return Database::update(
            Database::get_main_table(self::TABLE_BTCPAY),
            [
                'server_url' => rtrim(trim((string) ($params['server_url'] ?? '')), '/'),
                'store_id' => trim((string) ($params['store_id'] ?? '')),
                'api_key' => $apiKey,
                'webhook_secret' => $webhookSecret,
            ],
            ['id = ?' => 1]
        );
    }

    /**
     * Gets the stored BTCPay Server params.
     */
    public function getBtcPayParams(): array
    {
        if (!$this->hasPluginTable(self::TABLE_BTCPAY)) {
            return [
                'id' => 0,
                'server_url' => '',
                'store_id' => '',
                'api_key' => '',
                'webhook_secret' => '',
            ];
        }

        $params = Database::select(
            '*',
            Database::get_main_table(self::TABLE_BTCPAY),
            ['id = ?' => 1],
            'first'
        );

        return is_array($params) ? $params : [];
    }

    /**
     * Gets the stored Nano (XNO) params: the account that receives payments, the node URL the plugin reads
     * blocks from, and the rate in XNO per one unit of the platform currency.
     */
    public function getNanoParams(): array
    {
        if (!$this->hasPluginTable(self::TABLE_NANO)) {
            return ['id' => 0, 'account' => '', 'node_url' => '', 'xno_per_unit' => ''];
        }

        $params = Database::select(
            '*',
            Database::get_main_table(self::TABLE_NANO),
            ['id = ?' => 1],
            'first'
        );

        return is_array($params) ? $params : [];
    }

    /**
     * Save the Nano (XNO) params. Nothing here is secret: the plugin holds no key or seed, it only reads blocks.
     */
    public function saveNanoParameters(array $params): int
    {
        $this->ensureNanoTables();

        return Database::update(
            Database::get_main_table(self::TABLE_NANO),
            [
                'account' => trim((string) ($params['account'] ?? '')),
                'node_url' => rtrim(trim((string) ($params['node_url'] ?? '')), '/'),
                'xno_per_unit' => trim((string) ($params['xno_per_unit'] ?? '')),
            ],
            ['id = ?' => 1]
        );
    }

    /**
     * Claim a Nano send block for a sale before the sale is completed. False when the block already paid
     * another sale, or this sale was already paid by another block. The claim is a database row (block hash
     * primary key, sale id unique), so a replayed block is refused after a restart as well.
     */
    public function claimNanoBlock(string $blockHash, int $saleId): bool
    {
        require_once __DIR__.'/nano_claims.php';
        $this->ensureNanoTables();

        $pdo = Database::getManager()->getConnection()->getNativeConnection();
        if (!$pdo instanceof PDO) {
            return false;
        }

        $claims = new BuyCoursesNanoClaims($pdo, Database::get_main_table(self::TABLE_NANO_CLAIM));

        return $claims->claim($blockHash, $saleId);
    }

    private function ensureNanoTables(): void
    {
        $table = Database::get_main_table(self::TABLE_NANO);
        Database::query(
            "CREATE TABLE IF NOT EXISTS $table (
                id int unsigned NOT NULL AUTO_INCREMENT,
                account varchar(128) NOT NULL,
                node_url varchar(2048) NOT NULL,
                xno_per_unit varchar(64) NOT NULL,
                PRIMARY KEY (id)
            )"
        );

        $res = Database::query("SELECT id FROM $table LIMIT 1");
        if (0 === Database::num_rows($res)) {
            Database::insert($table, ['account' => '', 'node_url' => '', 'xno_per_unit' => '']);
        }

        $claimTable = Database::get_main_table(self::TABLE_NANO_CLAIM);
        Database::query(
            "CREATE TABLE IF NOT EXISTS $claimTable (
                block_hash char(64) NOT NULL,
                sale_id int unsigned NOT NULL,
                claimed_at int unsigned NOT NULL,
                PRIMARY KEY (block_hash),
                UNIQUE KEY sale_id (sale_id)
            )"
        );
    }

    private function ensureBtcPayAccountTable(): void
    {
        $table = Database::get_main_table(self::TABLE_BTCPAY);
        $connection = Database::getManager()->getConnection();

        $this->createTableIfMissing($this->newBtcPayTable());

        $existingId = $connection->createQueryBuilder()
            ->select('id')
            ->from($table)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false === $existingId) {
            Database::insert($table, [
                'server_url' => '',
                'store_id' => '',
                'api_key' => '',
                'webhook_secret' => '',
            ]);
        }
    }

    /**
     * Save transfer account information.
     *
     * @param array $params The transfer account
     *
     * @return int Rows affected. Otherwise, return false
     *
     * @throws Doctrine\DBAL\Exception
     */
    public function saveTransferAccount(array $params): int
    {
        return Database::insert(
            Database::get_main_table(self::TABLE_TRANSFER),
            [
                'name' => $params['tname'],
                'account' => $params['taccount'],
                'swift' => $params['tswift'],
            ]
        );
    }

    /**
     * Save email message information in transfer.
     *
     * @param array $params The transfer message
     *
     * @return int Rows affected. Otherwise, return false
     *
     * @throws Exception
     */
    public function saveTransferInfoEmail(array $params): int
    {
        return Database::update(
            Database::get_main_table(self::TABLE_GLOBAL_CONFIG),
            ['info_email_extra' => $params['tinfo_email_extra']],
            ['id = ?' => 1]
        );
    }

    /**
     * Gets message information for transfer email.
     *
     * @throws Exception
     */
    public function getTransferInfoExtra(): array
    {
        return Database::select(
            'info_email_extra AS tinfo_email_extra',
            Database::get_main_table(self::TABLE_GLOBAL_CONFIG),
            ['id = ?' => 1],
            'first'
        );
    }

    /**
     * Get a list of transfer accounts.
     *
     * @throws Exception
     */
    public function getTransferAccounts(): array
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_TRANSFER)
        );
    }

    /**
     * Remove a transfer account.
     *
     * @param int $id The transfer account ID
     *
     * @return int Rows affected. Otherwise, return false
     *
     * @throws Exception
     */
    public function deleteTransferAccount(int $id): int
    {
        return Database::delete(
            Database::get_main_table(self::TABLE_TRANSFER),
            ['id = ?' => $id]
        );
    }

    /**
     * Get registered item data.
     *
     * @param int $itemId The item ID
     */
    public function getItem(int $itemId): ?array
    {
        try {
            return Database::select(
                '*',
                Database::get_main_table(self::TABLE_ITEM),
                [
                    'where' => ['id = ?' => $itemId],
                ],
                'first'
            );
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Get the item data.
     *
     * @param int $productId The item ID
     * @param int $itemType  The item type
     *
     * @throws Exception
     */
    public function getItemByProduct(int $productId, int $itemType, ?array $coupon = null): ?array
    {
        $buyItemTable = Database::get_main_table(self::TABLE_ITEM);
        $buyCurrencyTable = Database::get_main_table(self::TABLE_CURRENCY);

        $fakeItemFrom = "
            $buyItemTable i
            INNER JOIN $buyCurrencyTable c
                ON i.currency_id = c.id
        ";

        $product = Database::select(
            ['i.*', 'c.iso_code'],
            $fakeItemFrom,
            [
                'where' => [
                    'i.product_id = ? AND i.product_type = ?' => [
                        $productId,
                        $itemType,
                    ],
                ],
            ],
            'first'
        );

        if (empty($product)) {
            return null;
        }

        $this->setPriceSettings($product, $this->getTaxCategoryForProductType($itemType), $coupon);

        return $product;
    }

    /**
     * Get registered item data.
     *
     * @param int $itemId      The product ID
     * @param int $productType The product type
     */
    public function getSubscriptionItem(int $itemId, int $productType): ?array
    {
        try {
            return Database::select(
                '*',
                Database::get_main_table(self::TABLE_SUBSCRIPTION),
                [
                    'where' => [
                        'product_id = ? AND product_type = ?' => [
                            $itemId,
                            $productType,
                        ],
                    ],
                ],
                'first'
            );
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Get the item data.
     *
     * @param int   $productId The item ID
     * @param int   $itemType  The item type
     * @param array $coupon    Array with at least 'discount_type' and 'discount_amount' elements
     *
     * @throws Exception
     */
    public function getSubscriptionItemByProduct(int $productId, int $itemType, ?array $coupon = null): ?array
    {
        $buySubscriptionItemTable = Database::get_main_table(self::TABLE_SUBSCRIPTION);
        $buyCurrencyTable = Database::get_main_table(self::TABLE_CURRENCY);

        $fakeItemFrom = "
            $buySubscriptionItemTable s
            INNER JOIN $buyCurrencyTable c
                ON s.currency_id = c.id
        ";

        $item = Database::select(
            ['s.*', 'c.iso_code'],
            $fakeItemFrom,
            [
                'where' => [
                    's.product_id = ? AND s.product_type = ?' => [
                        $productId,
                        $itemType,
                    ],
                ],
            ],
            'first'
        );

        if (empty($item)) {
            return null;
        }

        $this->setPriceSettings($item, $this->getTaxCategoryForProductType($itemType), $coupon);

        return $item;
    }

    /**
     * Get the item data.
     *
     * @param int $productId The item ID
     * @param int $itemType  The item type
     */
    public function getSubscriptionsItemsByProduct(int $productId, int $itemType): ?array
    {
        $buySubscriptionItemTable = Database::get_main_table(self::TABLE_SUBSCRIPTION);
        $buyCurrencyTable = Database::get_main_table(self::TABLE_CURRENCY);

        $fakeItemFrom = "
            $buySubscriptionItemTable s
            INNER JOIN $buyCurrencyTable c
                ON s.currency_id = c.id
        ";

        try {
            $items = Database::select(
                ['s.*', 'c.iso_code'],
                $fakeItemFrom,
                [
                    'where' => [
                        's.product_id = ? AND s.product_type = ?' => [
                            $productId,
                            $itemType,
                        ],
                    ],
                ]
            );
        } catch (Exception $e) {
            return [];
        }

        for ($i = 0; $i < count($items); $i++) {
            $this->setPriceSettings($items[$i], $this->getTaxCategoryForProductType($itemType));
        }

        if (empty($items)) {
            return null;
        }

        return $items;
    }

    /**
     * Get registered item data by duration.
     *
     * @param int $duration The subscription duration
     */
    public function getSubscriptionsItemsByDuration(int $duration): ?array
    {
        try {
            return Database::select(
                '*',
                Database::get_main_table(self::TABLE_SUBSCRIPTION),
                [
                    'where' => [
                        'duration = ?' => [$duration],
                    ],
                ]
            );
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Lists current user session details, including each session course detail.
     *
     * It can return the number of rows when $typeResult is 'count'.
     *
     * @param string|null $name            Optional. The name filter.
     * @param int         $min             Optional. The minimum price filter.
     * @param int         $max             Optional. The maximum price filter.
     * @param string      $typeResult      Optional. 'all', 'first' or 'count'.
     * @param int         $sessionCategory
     */
    public function getCatalogSessionList(int $start, int $end, ?string $name = null, int $min = 0, int $max = 0, string $typeResult = 'all', $sessionCategory = 0): array|int
    {
        $sessions = $this->filterSessionList($start, $end, $name, $min, $max, $typeResult, $sessionCategory);

        if ('count' === $typeResult) {
            return $sessions;
        }

        $sessionCatalog = [];
        // loop through all sessions
        foreach ($sessions as $session) {
            $sessionCourses = $session->getCourses();

            if (empty($sessionCourses)) {
                continue;
            }

            $item = $this->getItemByProduct(
                $session->getId(),
                self::PRODUCT_TYPE_SESSION
            );

            if (empty($item)) {
                continue;
            }

            $sessionData = $this->getSessionInfo($session->getId());
            $sessionData['coaches'] = $session->getGeneralCoaches()->map(fn (User $coach) => $coach->getFullName());
            $sessionData['enrolled'] = $this->getUserStatusForSession(
                api_get_user_id(),
                $session
            );
            $sessionData['courses'] = [];

            foreach ($sessionCourses as $sessionCourse) {
                $course = $sessionCourse->getCourse();

                $sessionCourseData = [
                    'title' => $course->getTitle(),
                    'coaches' => [],
                ];

                $userCourseSubscriptions = $session->getSessionRelCourseRelUsersByStatus(
                    $course,
                    Session::COURSE_COACH
                );

                foreach ($userCourseSubscriptions as $userCourseSubscription) {
                    $user = $userCourseSubscription->getUser();
                    $sessionCourseData['coaches'][] = $user->getFullName();
                }
                $sessionData['courses'][] = $sessionCourseData;
            }

            $sessionCatalog[] = $sessionData;
        }

        return $sessionCatalog;
    }

    /**
     * Lists current user course details.
     *
     * @param string $name Optional. The name filter
     * @param int    $min  Optional. The minimum price filter
     * @param int    $max  Optional. The maximum price filter
     */
    public function getCatalogCourseList(int $first, int $pageSize, ?string $name = null, int $min = 0, int $max = 0, string $typeResult = 'all'): array|int
    {
        $courses = $this->filterCourseList($first, $pageSize, $name, $min, $max, $typeResult);

        if ('count' === $typeResult) {
            return $courses;
        }

        if (empty($courses)) {
            return [];
        }

        $courseCatalog = [];
        foreach ($courses as $course) {
            $item = $this->getItemByProduct(
                $course->getId(),
                self::PRODUCT_TYPE_COURSE
            );

            if (empty($item)) {
                continue;
            }

            $courseItem = [
                'id' => $course->getId(),
                'title' => $course->getTitle(),
                'code' => $course->getCode(),
                'course_img' => null,
                'item' => $item,
                'teachers' => [],
                'enrolled' => $this->getUserStatusForCourse(api_get_user_id(), $course),
            ];

            foreach ($course->getTeachersSubscriptions() as $courseUser) {
                /** @var CourseRelUser $courseUser */
                $teacher = $courseUser->getUser();
                $courseItem['teachers'][] = $teacher->getFullName();
            }

            // Check images
            $imgUrl = $this->getCourseIllustrationUrl($course);
            if (!empty($imgUrl)) {
                $courseItem['course_img'] = $imgUrl;
            }
            $courseCatalog[] = $courseItem;
        }

        return $courseCatalog;
    }

    /**
     * Returns the course illustration URL or null if none.
     */
    private function getCourseIllustrationUrl(Course $course): ?string
    {
        $illustrationRepo = Container::getIllustrationRepository();

        $url = $illustrationRepo->getIllustrationUrl($course, 'course_picture_medium');

        if (empty($url)) {
            $url = $illustrationRepo->getIllustrationUrl($course, 'course_picture_original');
        }

        return $url ?: null;
    }

    /**
     * Lists current user subscription session details, including each session course details.
     *
     * It can return the number of rows when $typeResult is 'count'.
     *
     * @param int    $start           pagination start
     * @param int    $end             pagination end
     * @param string $name            Optional. The name filter.
     * @param string $typeResult      Optional. 'all', 'first' or 'count'.
     * @param int    $sessionCategory Optional. Session category id
     *
     * @return array|int
     */
    public function getCatalogSubscriptionSessionList(int $start, int $end, ?string $name = null, string $typeResult = 'all', int $sessionCategory = 0)
    {
        $sessions = $this->filterSubscriptionSessionList($start, $end, $name, $typeResult, $sessionCategory);

        if ('count' === $typeResult) {
            return $sessions;
        }

        $sessionCatalog = [];
        // loop through all sessions
        foreach ($sessions as $session) {
            $sessionCourses = $session->getCourses();

            if (empty($sessionCourses)) {
                continue;
            }

            $item = $this->getSubscriptionItemByProduct(
                $session->getId(),
                self::PRODUCT_TYPE_SESSION
            );

            if (empty($item)) {
                continue;
            }

            $sessionData = $this->getSubscriptionSessionInfo($session->getId());
            $sessionData['coaches'] = $session->getGeneralCoaches()->map(fn (User $coach) => $coach->getFullName());
            $sessionData['enrolled'] = $this->getUserStatusForSubscriptionSession(
                api_get_user_id(),
                $session
            );
            $sessionData['courses'] = [];

            foreach ($sessionCourses as $sessionCourse) {
                $course = $sessionCourse->getCourse();

                $sessionCourseData = [
                    'title' => $course->getTitle(),
                    'coaches' => [],
                ];

                $userCourseSubscriptions = $session->getSessionRelCourseRelUsersByStatus(
                    $course,
                    Session::COURSE_COACH
                );

                foreach ($userCourseSubscriptions as $userCourseSubscription) {
                    $user = $userCourseSubscription->getUser();
                    $sessionCourseData['coaches'][] = $user->getFullName();
                }
                $sessionData['courses'][] = $sessionCourseData;
            }

            $sessionCatalog[] = $sessionData;
        }

        return $sessionCatalog;
    }

    /**
     * Lists current user subscription course details.
     *
     * @param string $typeResult Optional. 'all', 'first' or 'count'.
     *
     * @return array|int
     */
    public function getCatalogSubscriptionCourseList(int $first, int $pageSize, ?string $name = null, string $typeResult = 'all')
    {
        $courses = $this->filterSubscriptionCourseList($first, $pageSize, $name, $typeResult);

        if ('count' === $typeResult) {
            return $courses;
        }

        if (empty($courses)) {
            return [];
        }

        $courseCatalog = [];
        foreach ($courses as $course) {
            $item = $this->getSubscriptionItemByProduct(
                $course->getId(),
                self::PRODUCT_TYPE_COURSE
            );

            if (empty($item)) {
                continue;
            }

            $courseItem = [
                'id' => $course->getId(),
                'title' => $course->getTitle(),
                'code' => $course->getCode(),
                'course_img' => null,
                'item' => $item,
                'teachers' => [],
                'enrolled' => $this->getUserStatusForSubscriptionCourse(api_get_user_id(), $course),
            ];

            foreach ($course->getTeachersSubscriptions() as $courseUser) {
                $teacher = $courseUser->getUser();
                $courseItem['teachers'][] = $teacher->getFullName();
            }

            // Check images
            $imgUrl = $this->getCourseIllustrationUrl($course);
            if (!empty($imgUrl)) {
                $courseItem['course_img'] = $imgUrl;
            }
            $courseCatalog[] = $courseItem;
        }

        return $courseCatalog;
    }

    public function getPriceWithCurrencyFromIsoCode(float|int|string $price, string $isoCode): string
    {
        $useSymbol = 'true' === $this->get('use_currency_symbol');
        $priceValue = (float) $price;
        $formattedPrice = api_number_format($priceValue, 2);

        $result = $isoCode.' '.$formattedPrice;

        if ($useSymbol) {
            $symbol = 'BRL' === $isoCode ? 'R$' : Currencies::getSymbol($isoCode);
            $result = $symbol.' '.$formattedPrice;
        }

        return $result;
    }

    /**
     * Get course info.
     *
     * @return array
     *
     * @throws NonUniqueResultException
     */
    public function getCourseInfo(int $courseId, ?array $coupon = null)
    {
        $entityManager = Database::getManager();
        $course = $entityManager->find(Course::class, $courseId);

        if (empty($course)) {
            return [];
        }

        $item = $this->getItemByProduct(
            $course->getId(),
            self::PRODUCT_TYPE_COURSE,
            $coupon
        );

        if (empty($item)) {
            return [];
        }

        /** @var CCourseDescription $courseDescription */
        $courseDescription = Container::getCourseDescriptionRepository()
            ->getResourcesByCourse($course)
            ->addOrderBy('resource.descriptionType', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        $globalParameters = $this->getGlobalParameters();
        $courseInfo = [
            'id' => $course->getId(),
            'title' => $course->getTitle(),
            'description' => $courseDescription?->getContent(),
            'code' => $course->getCode(),
            'visual_code' => $course->getVisualCode(),
            'teachers' => [],
            'item' => $item,
            'tax_name' => $globalParameters['tax_name'],
            'tax_enable' => $this->checkTaxEnabledInProduct(self::TAX_APPLIES_TO_ONLY_COURSE),
            'course_img' => null,
        ];

        foreach ($course->getTeachersSubscriptions() as $teachers) {
            $user = $teachers->getUser();
            $courseInfo['teachers'][] = [
                'id' => $user->getId(),
                'name' => $user->getFullName(),
            ];
        }

        $imgUrl = $this->getCourseIllustrationUrl($course);
        if (!empty($imgUrl)) {
            $courseInfo['course_img'] = $imgUrl;
        }

        return $courseInfo;
    }

    /**
     * Get session info.
     *
     * @return array
     */
    public function getSessionInfo(int $sessionId, ?array $coupon = null)
    {
        $entityManager = Database::getManager();
        $session = $entityManager->find(Session::class, $sessionId);

        if (empty($session)) {
            return [];
        }

        $item = $this->getItemByProduct(
            $session->getId(),
            self::PRODUCT_TYPE_SESSION,
            $coupon
        );

        if (empty($item)) {
            return [];
        }

        $sessionDates = SessionManager::parseSessionDates($session);

        $globalParameters = $this->getGlobalParameters();
        $sessionInfo = [
            'id' => $session->getId(),
            'title' => $session->getTitle(),
            'description' => $session->getDescription(),
            'dates' => $sessionDates,
            'courses' => [],
            'tax_name' => $globalParameters['tax_name'],
            'tax_enable' => $this->checkTaxEnabledInProduct(self::TAX_APPLIES_TO_ONLY_SESSION),
            'image' => null,
            'nbrCourses' => $session->getNbrCourses(),
            'nbrUsers' => $session->getNbrUsers(),
            'item' => $item,
            'duration' => $session->getDuration(),
        ];

        $imgUrl = $this->getSessionIllustrationUrl($session);
        if (!empty($imgUrl)) {
            $sessionInfo['image'] = $imgUrl;
        }

        $sessionCourses = $session->getCourses();
        foreach ($sessionCourses as $sessionCourse) {
            $course = $sessionCourse->getCourse();
            $sessionCourseData = [
                'title' => $course->getTitle(),
                'coaches' => [],
            ];

            $userCourseSubscriptions = $session->getSessionRelCourseRelUsersByStatus(
                $course,
                Session::COURSE_COACH
            );

            foreach ($userCourseSubscriptions as $userCourseSubscription) {
                $user = $userCourseSubscription->getUser();
                $coaches['id'] = $user->getId();
                $coaches['name'] = $user->getFullName();
                $sessionCourseData['coaches'][] = $coaches;
            }

            $sessionInfo['courses'][] = $sessionCourseData;
        }

        return $sessionInfo;
    }

    /**
     * Returns the session picture URL or null if none.
     */
    private function getSessionIllustrationUrl(Session $session): ?string
    {
        $assetRepo = Container::getAssetRepository();
        $asset = $session->getImage(); // Asset|null

        if (!$asset) {
            return null;
        }

        $url = $assetRepo->getAssetUrl($asset);

        return $url ?: null;
    }

    /**
     * Get course info.
     *
     * @throws NonUniqueResultException
     */
    public function getSubscriptionCourseInfo(int $courseId, ?array $coupon = null): array
    {
        $entityManager = Database::getManager();
        $course = $entityManager->find(Course::class, $courseId);

        if (empty($course)) {
            return [];
        }

        $item = $this->getSubscriptionItemByProduct(
            $course->getId(),
            self::PRODUCT_TYPE_COURSE,
            $coupon
        );

        if (empty($item)) {
            return [];
        }

        /** @var CCourseDescription|null $courseDescription */
        $courseDescription = Container::getCourseDescriptionRepository()
            ->getResourcesByCourse($course)
            ->addOrderBy('resource.descriptionType', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        $globalParameters = $this->getGlobalParameters();
        $courseInfo = [
            'id' => $course->getId(),
            'title' => $course->getTitle(),
            'description' => $courseDescription?->getContent(),
            'code' => $course->getCode(),
            'visual_code' => $course->getVisualCode(),
            'teachers' => [],
            'item' => $item,
            'tax_name' => $globalParameters['tax_name'],
            'tax_enable' => $this->checkTaxEnabledInProduct(self::TAX_APPLIES_TO_ONLY_COURSE),
            'course_img' => null,
        ];

        $courseTeachers = $course->getTeachersSubscriptions();

        foreach ($courseTeachers as $teachers) {
            $user = $teachers->getUser();
            $teacher['id'] = $user->getId();
            $teacher['name'] = $user->getFullName();
            $courseInfo['teachers'][] = $teacher;
        }

        $imgUrl = $this->getCourseIllustrationUrl($course);

        if (!empty($imgUrl)) {
            $courseInfo['course_img'] = $imgUrl;
        }

        return $courseInfo;
    }

    /**
     * Get session info.
     *
     * @param array $sessionId The session ID
     *
     * @return array
     */
    public function getSubscriptionSessionInfo(int $sessionId, ?array $coupon = null)
    {
        $entityManager = Database::getManager();
        $session = $entityManager->find(Session::class, $sessionId);

        if (empty($session)) {
            return [];
        }

        $item = $this->getSubscriptionItemByProduct(
            $session->getId(),
            self::PRODUCT_TYPE_SESSION,
            $coupon
        );

        if (empty($item)) {
            return [];
        }

        $sessionDates = SessionManager::parseSessionDates($session);

        $globalParameters = $this->getGlobalParameters();
        $sessionInfo = [
            'id' => $session->getId(),
            'title' => $session->getTitle(),
            'description' => $session->getDescription(),
            'dates' => $sessionDates,
            'courses' => [],
            'tax_name' => $globalParameters['tax_name'],
            'tax_enable' => $this->checkTaxEnabledInProduct(self::TAX_APPLIES_TO_ONLY_SESSION),
            'image' => null,
            'nbrCourses' => $session->getNbrCourses(),
            'nbrUsers' => $session->getNbrUsers(),
            'item' => $item,
            'duration' => $session->getDuration(),
        ];

        $imgUrl = $this->getSessionIllustrationUrl($session);
        if (!empty($imgUrl)) {
            $sessionInfo['image'] = $imgUrl;
        }

        $sessionCourses = $session->getCourses();
        foreach ($sessionCourses as $sessionCourse) {
            $course = $sessionCourse->getCourse();
            $sessionCourseData = [
                'title' => $course->getTitle(),
                'coaches' => [],
            ];

            $userCourseSubscriptions = $session->getSessionRelCourseRelUsersByStatus(
                $course,
                Session::COURSE_COACH
            );

            foreach ($userCourseSubscriptions as $userCourseSubscription) {
                $user = $userCourseSubscription->getUser();
                $coaches['id'] = $user->getId();
                $coaches['name'] = $user->getFullName();
                $sessionCourseData['coaches'][] = $coaches;
            }

            $sessionInfo['courses'][] = $sessionCourseData;
        }

        return $sessionInfo;
    }

    /**
     * Register a sale.
     *
     * @param int $itemId      The product ID
     * @param int $paymentType The payment type
     * @param int $couponId    The coupon ID
     */
    public function registerSale(int $itemId, int $paymentType, ?int $couponId = null, array $vatBuyerData = []): ?int
    {
        if (!in_array(
            $paymentType,
            [
                self::PAYMENT_TYPE_PAYPAL,
                self::PAYMENT_TYPE_TRANSFER,
                self::PAYMENT_TYPE_CULQI,
                self::PAYMENT_TYPE_TPV_REDSYS,
                self::PAYMENT_TYPE_STRIPE,
                self::PAYMENT_TYPE_TPV_CECABANK,
                self::PAYMENT_TYPE_BTCPAY,
                self::PAYMENT_TYPE_NANO,
            ]
        )
        ) {
            return null;
        }

        $entityManager = Database::getManager();
        $item = $this->getItem($itemId);

        if (empty($item)) {
            return null;
        }

        if (self::PAYMENT_TYPE_BTCPAY === $paymentType) {
            require_once __DIR__.'/btcpay_client.php';

            if ('true' !== $this->get('btcpay_enable') || !BuyCoursesBtcPayClient::isConfigured($this)) {
                return null;
            }
        }

        if (self::PAYMENT_TYPE_NANO === $paymentType) {
            require_once __DIR__.'/nano_client.php';

            if ('true' !== $this->get('nano_enable') || !BuyCoursesNanoClient::isConfigured($this)) {
                return null;
            }
        }

        $productName = '';
        if (self::PRODUCT_TYPE_COURSE == $item['product_type']) {
            $course = $entityManager->find(Course::class, $item['product_id']);

            if (empty($course)) {
                return null;
            }

            $productName = $course->getTitle();
        } elseif (self::PRODUCT_TYPE_SESSION == $item['product_type']) {
            $session = $entityManager->find(Session::class, $item['product_id']);

            if (empty($session)) {
                return null;
            }

            $productName = $session->getTitle();
        }

        $coupon = null;

        if (null != $couponId) {
            // The usage limit (delivered < times_applied) must also be enforced here, not only
            // on the GET preview page: this is the lookup that actually grants the discount.
            $coupon = $this->getCoupon($couponId, $item['product_type'], $item['product_id'], true);
        }

        $this->lastAppliedCouponId = null;
        $normalizedVatBuyerData = $this->normalizeVatBuyerData($vatBuyerData);
        $globalParameters = $this->getGlobalParameters();

        $couponDiscount = 0;
        $priceWithoutDiscount = 0;
        if (null != $coupon) {
            if (self::COUPON_DISCOUNT_TYPE_AMOUNT == $coupon['discount_type']) {
                $couponDiscount = $coupon['discount_amount'];
            } elseif (self::COUPON_DISCOUNT_TYPE_PERCENTAGE == $coupon['discount_type']) {
                $couponDiscount = ($item['price'] * $coupon['discount_amount']) / 100;
            }
            $couponDiscount = min($couponDiscount, (float) $item['price']);
            $priceWithoutDiscount = $item['price'];
        }
        $item['price'] -= $couponDiscount;

        // VAT resolution can call out to VIES/GeoIP: done here, before the transaction opens, so a slow
        // external service never holds a DB row lock.
        $vat = $this->resolveSaleVat(
            (float) $item['price'],
            null === $item['tax_perc'] ? null : (int) $item['tax_perc'],
            $this->getTaxCategoryForProductType((int) $item['product_type']),
            $normalizedVatBuyerData,
            $globalParameters
        );

        $connection = Database::getConnection();
        $connection->beginTransaction();

        try {
            // Claiming the coupon's usage slot (if any) must happen in the same transaction as, and
            // before, the sale it discounts: otherwise two near-simultaneous sales could both read the
            // coupon as still available and both get the discount before either claims the slot.
            if (!empty($coupon)) {
                $coupon = $this->claimCouponForSale($coupon);

                if (null === $coupon) {
                    // Lost the race for a single-use coupon between the earlier fetch and now. The
                    // price/VAT above already have the discount baked in, so the safer choice is to
                    // refuse this attempt rather than silently re-price the sale without a second
                    // (in-transaction) call to the external VAT/GeoIP services.
                    $connection->rollBack();

                    return null;
                }

                $this->lastAppliedCouponId = (int) $coupon['id'];
            }

            $values = array_merge([
                'reference' => $this->generateReference(
                    api_get_user_id(),
                    $item['product_type'],
                    $item['product_id']
                ),
                'currency_id' => $item['currency_id'],
                'date' => api_get_utc_datetime(),
                'user_id' => api_get_user_id(),
                'product_type' => $item['product_type'],
                'product_name' => $productName,
                'product_id' => $item['product_id'],
                'price' => $vat['price'],
                'price_without_tax' => $vat['price_without_tax'],
                'tax_perc' => $vat['tax_perc'],
                'tax_amount' => $vat['tax_amount'],
                'status' => self::SALE_STATUS_PENDING,
                'payment_type' => $paymentType,
                'price_without_discount' => $priceWithoutDiscount,
                'discount_amount' => $couponDiscount,
                'invoice' => 0,
            ], $this->buildSaleVatColumns($normalizedVatBuyerData, $vat));

            $saleId = Database::insert(self::TABLE_SALE, $values);

            if ($saleId) {
                $connection->commit();
            } else {
                $connection->rollBack();
                $this->lastAppliedCouponId = null;
            }
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->lastAppliedCouponId = null;

            throw $exception;
        }

        if ($saleId) {
            $this->saveVatBuyerDataInUserExtraFields(api_get_user_id(), $normalizedVatBuyerData);
        }

        return $saleId ?: null;
    }

    /**
     * Update the sale reference.
     *
     * @return bool
     */
    public function updateSaleReference(int $saleId, string $saleReference)
    {
        $saleTable = Database::get_main_table(self::TABLE_SALE);

        return Database::update(
            $saleTable,
            ['reference' => $saleReference],
            ['id = ?' => $saleId]
        );
    }

    /**
     * Get sale data by ID.
     *
     * @return array
     */
    public function getSale(int $saleId)
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_SALE),
            [
                'where' => ['id = ?' => (int) $saleId],
            ],
            'first'
        );
    }

    /**
     * Get sale data by reference.
     *
     * @return array
     */
    public function getSaleFromReference(string $reference)
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_SALE),
            [
                'where' => ['reference = ?' => $reference],
            ],
            'first'
        );
    }

    /**
     * Get data of sales.
     *
     * @param int $saleId    The sale id
     * @param int $isService Check if a service
     *
     * @return array The sale data
     */
    public function getDataSaleInvoice(int $saleId, int $isService)
    {
        if ($isService) {
            $sale = $this->getServiceSale($saleId);
            $sale['reference'] = $sale['reference'];
            $sale['product_name'] = $sale['service']['name'];
            $sale['payment_type'] = $sale['payment_type'];
            $sale['user_id'] = $sale['buyer']['id'];
            $sale['date'] = $sale['buy_date'];
        } else {
            $sale = $this->getSale($saleId);
        }

        return $sale;
    }

    /**
     * Get data of invoice.
     *
     * @param int $saleId    The sale id
     * @param int $isService Check if a service
     *
     * @return array The invoice data
     */
    public function getDataInvoice(int $saleId, int $isService)
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_INVOICE),
            [
                'where' => [
                    'sale_id = ? AND ' => (int) $saleId,
                    'is_service = ?' => (int) $isService,
                ],
            ],
            'first'
        );
    }

    /**
     * Get invoice numbering.
     *
     * @param int $saleId    The sale id
     * @param int $isService Check if a service
     *
     * @return string
     */
    public function getNumInvoice(int $saleId, int $isService)
    {
        $dataInvoice = $this->getDataInvoice($saleId, $isService);
        if (empty($dataInvoice)) {
            return '-';
        }

        return $dataInvoice['serie'].$dataInvoice['year'].'/'.$dataInvoice['num_invoice'];
    }

    /**
     * Get currency data by ID.
     *
     * @param int $currencyId The currency ID
     *
     * @return array
     */
    public function getCurrency(int $currencyId)
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_CURRENCY),
            [
                'where' => ['id = ?' => $currencyId],
            ],
            'first'
        );
    }

    /**
     * Complete sale process. Update sale status to completed.
     *
     * @param bool|null $newlyCompleted set to true only by the call that moved the sale to completed: replayed or
     *                                  concurrent notifications must not repeat what follows a completion
     *
     * @return bool
     */
    public function completeSale(int $saleId, ?bool &$newlyCompleted = null)
    {
        $newlyCompleted = false;

        return $this->withSaleLock('bc_sale_'.$saleId, function () use ($saleId, &$newlyCompleted): bool {
            return $this->completePendingSale($saleId, $newlyCompleted);
        });
    }

    private function completePendingSale(int $saleId, bool &$newlyCompleted): bool
    {
        $sale = $this->getSale($saleId);

        if (self::SALE_STATUS_COMPLETED == $sale['status']) {
            return true;
        }

        $saleIsCompleted = false;

        switch ($sale['product_type']) {
            case self::PRODUCT_TYPE_COURSE:
                $course = api_get_course_info_by_id($sale['product_id']);

                if (empty($course) || empty($course['real_id'])) {
                    return false;
                }

                $saleIsCompleted = CourseManager::subscribeUser(
                    (int) $sale['user_id'],
                    (int) $course['real_id']
                );

                break;

            case self::PRODUCT_TYPE_SESSION:
                SessionManager::subscribeUsersToSession(
                    $sale['product_id'],
                    [$sale['user_id']],
                    api_get_session_visibility($sale['product_id']),
                    false
                );

                $saleIsCompleted = true;

                break;
        }

        if ($saleIsCompleted) {
            $this->updateSaleStatus($sale['id'], self::SALE_STATUS_COMPLETED);
            $newlyCompleted = true;
            if ('true' === $this->get('invoicing_enable')) {
                $this->setInvoice($sale['id']);
            }
        }

        return $saleIsCompleted;
    }

    /**
     * Update sale status to canceled (pending sales only).
     *
     * @param int $saleId The sale ID
     */
    public function cancelSale(int $saleId): void
    {
        $this->withSaleLock('bc_sale_'.$saleId, function () use ($saleId): bool {
            $sale = $this->getSale($saleId);
            // Only a pending sale can be cancelled: a completed (paid) one keeps its status, whatever failure or
            // return page asks for the cancellation afterwards.
            if (empty($sale) || self::SALE_STATUS_PENDING !== (int) $sale['status']) {
                return false;
            }

            $this->updateSaleStatus($saleId, self::SALE_STATUS_CANCELED);

            return true;
        });
    }

    /**
     * Get payment types.
     */
    public function getPaymentTypes(bool $onlyActive = false, bool $includeBtcPay = false, bool $includeNano = false): array
    {
        $types = [
            self::PAYMENT_TYPE_PAYPAL => 'PayPal',
            self::PAYMENT_TYPE_TRANSFER => $this->get_lang('BankTransfer'),
            self::PAYMENT_TYPE_CULQI => 'Culqi',
            self::PAYMENT_TYPE_TPV_REDSYS => $this->get_lang('TpvPayment'),
            self::PAYMENT_TYPE_STRIPE => 'Stripe',
            self::PAYMENT_TYPE_TPV_CECABANK => $this->get_lang('TpvCecabank'),
            self::PAYMENT_TYPE_BTCPAY => 'BTCPay Server',
            self::PAYMENT_TYPE_NANO => 'Nano (XNO)',
        ];

        if (!$onlyActive) {
            return $types;
        }

        if ('true' !== $this->get('paypal_enable')) {
            unset($types[self::PAYMENT_TYPE_PAYPAL]);
        }

        if ('true' !== $this->get('transfer_enable')) {
            unset($types[self::PAYMENT_TYPE_TRANSFER]);
        }

        if ('true' !== $this->get('culqi_enable')) {
            unset($types[self::PAYMENT_TYPE_CULQI]);
        }

        if ('true' !== $this->get('tpv_redsys_enable')
            || !file_exists(api_get_path(SYS_PLUGIN_PATH).'buycourses/resources/apiRedsys.php')
        ) {
            unset($types[self::PAYMENT_TYPE_TPV_REDSYS]);
        }

        if ('true' !== $this->get('stripe_enable')) {
            unset($types[self::PAYMENT_TYPE_STRIPE]);
        }

        if ('true' !== $this->get('cecabank_enable')) {
            unset($types[self::PAYMENT_TYPE_TPV_CECABANK]);
        }

        if (!$includeBtcPay || 'true' !== $this->get('btcpay_enable')) {
            unset($types[self::PAYMENT_TYPE_BTCPAY]);
        } else {
            require_once __DIR__.'/btcpay_client.php';

            if (!BuyCoursesBtcPayClient::isConfigured($this)) {
                unset($types[self::PAYMENT_TYPE_BTCPAY]);
            }
        }

        if (!$includeNano || 'true' !== $this->get('nano_enable')) {
            unset($types[self::PAYMENT_TYPE_NANO]);
        } else {
            require_once __DIR__.'/nano_client.php';

            if (!BuyCoursesNanoClient::isConfigured($this)) {
                unset($types[self::PAYMENT_TYPE_NANO]);
            }
        }

        return $types;
    }

    /**
     * Register a invoice.
     *
     * @param int $saleId    The sale ID
     * @param int $isService The service type to filter (default : 0)
     */
    public function setInvoice(int $saleId, int $isService = 0): void
    {
        $invoiceTable = Database::get_main_table(self::TABLE_INVOICE);
        $year = date('Y');

        $globalParameters = $this->getGlobalParameters();
        $numInvoice = $globalParameters['next_number_invoice'];
        $serie = $globalParameters['invoice_series'];

        if (empty($numInvoice)) {
            $item = Database::select(
                ['MAX(num_invoice) AS num_invoice'],
                $invoiceTable,
                [
                    'where' => ['year = ?' => $year],
                ],
                'first'
            );

            $numInvoice = 1;
            if (false !== $item) {
                $numInvoice = (int) ($item['num_invoice'] + 1);
            }
        } else {
            Database::update(
                Database::get_main_table(self::TABLE_GLOBAL_CONFIG),
                ['next_number_invoice' => 0],
                ['id = ?' => 1]
            );
        }

        Database::insert(
            $invoiceTable,
            [
                'sale_id' => $saleId,
                'is_service' => $isService,
                'num_invoice' => $numInvoice,
                'year' => $year,
                'serie' => $serie,
                'date_invoice' => api_get_utc_datetime(),
            ]
        );

        // Record invoice in the sales table
        $table = Database::get_main_table(self::TABLE_SALE);
        if (!empty($isService)) {
            $table = Database::get_main_table(self::TABLE_SERVICES_SALE);
        }

        Database::update(
            $table,
            ['invoice' => 1],
            ['id = ?' => $saleId]
        );
    }

    /**
     * Get Tax's types.
     *
     * @return array
     */
    public function getTaxAppliesTo()
    {
        return [
            self::TAX_APPLIES_TO_ALL => $this->get_lang('AllCoursesSessionsAndServices'),
            self::TAX_APPLIES_TO_ONLY_COURSE => $this->get_lang('OnlyCourses'),
            self::TAX_APPLIES_TO_ONLY_SESSION => $this->get_lang('OnlySessions'),
            self::TAX_APPLIES_TO_ONLY_SERVICES => $this->get_lang('OnlyServices'),
        ];
    }

    /**
     * Get a list of sales by the status.
     *
     * @param int $status The status to filter
     *
     * @return array The sale list. Otherwise, return false
     */
    public function getSaleListByStatus(int $status = self::SALE_STATUS_PENDING)
    {
        $saleTable = Database::get_main_table(self::TABLE_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);

        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            [
                'where' => ['s.status = ?' => $status],
                'order' => 'id DESC',
            ]
        );
    }

    /**
     * Get the statuses for sales.
     *
     * @return array
     */
    public function getSaleStatuses()
    {
        return [
            self::SALE_STATUS_CANCELED => $this->get_lang('SaleStatusCanceled'),
            self::SALE_STATUS_PENDING => $this->get_lang('SaleStatusPending'),
            self::SALE_STATUS_COMPLETED => $this->get_lang('SaleStatusCompleted'),
        ];
    }

    /**
     * Get the statuses for Payouts.
     *
     * @return array
     */
    public function getPayoutStatuses()
    {
        return [
            self::PAYOUT_STATUS_CANCELED => $this->get_lang('PayoutStatusCanceled'),
            self::PAYOUT_STATUS_PENDING => $this->get_lang('PayoutStatusPending'),
            self::PAYOUT_STATUS_COMPLETED => $this->get_lang('PayoutStatusCompleted'),
        ];
    }

    /**
     * Get the list of product types.
     *
     * @return array
     */
    public function getProductTypes()
    {
        return [
            self::PRODUCT_TYPE_COURSE => get_lang('Course'),
            self::PRODUCT_TYPE_SESSION => get_lang('Session'),
        ];
    }

    /**
     * Get the list of service types.
     *
     * @return array
     */
    public function getServiceTypes()
    {
        return [
            self::SERVICE_TYPE_USER => get_lang('User'),
            self::SERVICE_TYPE_COURSE => get_lang('Course'),
            self::SERVICE_TYPE_SESSION => get_lang('Session'),
            self::SERVICE_TYPE_SUBSCRIPTION_PACKAGE => $this->get_lang('SubscriptionPackage'),
            self::SERVICE_TYPE_LP_FINAL_ITEM => get_lang('TemplateTitleCertificate'),
        ];
    }

    /**
     * Get the list of coupon status.
     *
     * @return array
     */
    public function getCouponStatuses()
    {
        return [
            self::COUPON_STATUS_ACTIVE => $this->get_lang('CouponActive'),
            self::COUPON_STATUS_DISABLE => $this->get_lang('CouponDisabled'),
        ];
    }

    /**
     * Get the list of coupon discount types.
     *
     * @return array
     */
    public function getCouponDiscountTypes()
    {
        return [
            self::COUPON_DISCOUNT_TYPE_PERCENTAGE => $this->get_lang('CouponPercentage'),
            self::COUPON_DISCOUNT_TYPE_AMOUNT => $this->get_lang('CouponAmount'),
        ];
    }

    /**
     * Generates a random text (used for order references).
     *
     * @param int  $length    Optional. Length of characters (defaults to 6)
     * @param bool $lowercase Optional. Include lowercase characters
     * @param bool $uppercase Optional. Include uppercase characters
     * @param bool $numbers   Optional. Include numbers
     */
    public static function randomText(
        int $length = 6,
        bool $lowercase = true,
        bool $uppercase = true,
        bool $numbers = true
    ): string {
        $salt = $lowercase ? 'abchefghknpqrstuvwxyz' : '';
        $salt .= $uppercase ? 'ACDEFHKNPRSTUVWXYZ' : '';
        $salt .= $numbers ? (strlen($salt) ? '2345679' : '0123456789') : '';

        if (0 == strlen($salt)) {
            return '';
        }

        $str = '';

        for ($i = 0; $i < $length; $i++) {
            $numbers = rand(0, strlen($salt) - 1);
            $str .= substr($salt, $numbers, 1);
        }

        return $str;
    }

    /**
     * Generates an order reference.
     *
     * @param int $userId      The user ID
     * @param int $productType The course/session type
     * @param int $productId   The course/session ID
     */
    public function generateReference(int $userId, int $productType, int $productId): string
    {
        return vsprintf(
            '%d-%d-%d-%s',
            [$userId, $productType, $productId, self::randomText()]
        );
    }

    /**
     * Get a list of sales by the user.
     *
     * @param string $term The search term
     *
     * @return array The sale list. Otherwise, return false
     */
    public function getSaleListByUser(string $term)
    {
        $term = trim($term);

        if (empty($term)) {
            return [];
        }

        $saleTable = Database::get_main_table(self::TABLE_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            [
                'where' => [
                    'u.username LIKE %?% OR ' => $term,
                    'u.lastname LIKE %?% OR ' => $term,
                    'u.firstname LIKE %?%' => $term,
                ],
                'order' => 'id DESC',
            ]
        );
    }

    /**
     * Get a list of sales by the user id.
     *
     * @param int $id The user id
     *
     * @return array The sale list. Otherwise, return false
     */
    public function getSaleListByUserId(int $id)
    {
        if (empty($id)) {
            return [];
        }

        $saleTable = Database::get_main_table(self::TABLE_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);

        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 's.*'],
            "$saleTable s $innerJoins",
            [
                'where' => [
                    'u.id = ? AND s.status = ?' => [(int) $id, self::SALE_STATUS_COMPLETED],
                ],
                'order' => 'id DESC',
            ]
        );
    }

    /**
     * Get a list of sales by date range.
     *
     * @return array The sale list. Otherwise, return false
     */
    public function getSaleListByDate(string $dateStart, string $dateEnd)
    {
        $dateStart = trim($dateStart);
        $dateEnd = trim($dateEnd);
        if (empty($dateStart)) {
            return [];
        }
        if (empty($dateEnd)) {
            return [];
        }
        $saleTable = Database::get_main_table(self::TABLE_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            [
                'where' => [
                    's.date BETWEEN ? AND ' => $dateStart,
                    ' ? ' => $dateEnd,
                ],
                'order' => 'id DESC',
            ]
        );
    }

    /**
     * Get a list of sales by the user Email.
     *
     * @param string $term The search term
     *
     * @return array The sale list. Otherwise, return false
     */
    public function getSaleListByEmail(string $term)
    {
        $term = trim($term);
        if (empty($term)) {
            return [];
        }
        $saleTable = Database::get_main_table(self::TABLE_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            [
                'where' => [
                    'u.email LIKE %?% ' => $term,
                ],
                'order' => 'id DESC',
            ]
        );
    }

    /**
     * Convert the course info to array with necessary course data for save item.
     *
     * @param array $defaultCurrency Optional. Currency data
     *
     * @return array
     */
    public function getCourseForConfiguration(Course $course, ?array $defaultCurrency = null)
    {
        $courseItem = [
            'item_id' => null,
            'course_id' => $course->getId(),
            'course_visual_code' => $course->getVisualCode(),
            'course_code' => $course->getCode(),
            'course_title' => $course->getTitle(),
            'course_directory' => $course->getDirectory(),
            'course_visibility' => $course->getVisibility(),
            'visible' => false,
            'currency' => empty($defaultCurrency) ? null : $defaultCurrency['iso_code'],
            'price' => 0.00,
            'tax_perc' => null,
        ];

        $item = $this->getItemByProduct($course->getId(), self::PRODUCT_TYPE_COURSE);

        if ($item) {
            $courseItem['item_id'] = $item['id'];
            $courseItem['visible'] = true;
            $courseItem['currency'] = $item['iso_code'];
            $courseItem['price'] = $item['price'];
            $courseItem['tax_perc'] = $item['tax_perc'];
        }

        return $courseItem;
    }

    /**
     * Convert the session info to array with necessary session data for save item.
     *
     * @param Session $session         The session data
     * @param array   $defaultCurrency Optional. Currency data
     *
     * @return array
     */
    public function getSessionForConfiguration(Session $session, ?array $defaultCurrency = null)
    {
        $buyItemTable = Database::get_main_table(self::TABLE_ITEM);
        $buyCurrencyTable = Database::get_main_table(self::TABLE_CURRENCY);

        $fakeItemFrom = "
            $buyItemTable i
            INNER JOIN $buyCurrencyTable c ON i.currency_id = c.id
        ";

        $sessionItem = [
            'item_id' => null,
            'session_id' => $session->getId(),
            'session_name' => $session->getTitle(),
            'session_visibility' => $session->getVisibility(),
            'session_display_start_date' => null,
            'session_display_end_date' => null,
            'visible' => false,
            'currency' => empty($defaultCurrency) ? null : $defaultCurrency['iso_code'],
            'price' => 0.00,
            'tax_perc' => null,
        ];

        $displayStartDate = $session->getDisplayStartDate();

        if (!empty($displayStartDate)) {
            $sessionItem['session_display_start_date'] = api_format_date(
                $session->getDisplayStartDate()->format('Y-m-d h:i:s')
            );
        }

        $displayEndDate = $session->getDisplayEndDate();

        if (!empty($displayEndDate)) {
            $sessionItem['session_display_end_date'] = api_format_date(
                $session->getDisplayEndDate()->format('Y-m-d h:i:s'),
                DATE_TIME_FORMAT_LONG_24H
            );
        }

        $item = Database::select(
            ['i.*', 'c.iso_code'],
            $fakeItemFrom,
            [
                'where' => [
                    'i.product_id = ? AND ' => $session->getId(),
                    'i.product_type = ?' => self::PRODUCT_TYPE_SESSION,
                ],
            ],
            'first'
        );

        if (!empty($item)) {
            $sessionItem['item_id'] = $item['id'];
            $sessionItem['visible'] = true;
            $sessionItem['currency'] = $item['iso_code'];
            $sessionItem['price'] = $item['price'];
            $sessionItem['tax_perc'] = $item['tax_perc'];
        }

        return $sessionItem;
    }

    /**
     * Get all beneficiaries for a item.
     *
     * @param int $itemId The item ID
     *
     * @return array The beneficiaries. Otherwise, return false
     */
    public function getItemBeneficiaries(int $itemId)
    {
        $beneficiaryTable = Database::get_main_table(self::TABLE_ITEM_BENEFICIARY);

        return Database::select(
            '*',
            $beneficiaryTable,
            [
                'where' => [
                    'item_id = ?' => $itemId,
                ],
            ]
        );
    }

    /**
     * Delete a item with its beneficiaries.
     *
     * @param int $itemId The item ID
     *
     * @return int The number of affected rows. Otherwise, return false
     */
    public function deleteItem(int $itemId)
    {
        $itemTable = Database::get_main_table(self::TABLE_ITEM);
        $affectedRows = Database::delete(
            $itemTable,
            ['id = ?' => $itemId]
        );

        if (!$affectedRows) {
            return false;
        }

        return $this->deleteItemBeneficiaries($itemId);
    }

    /**
     * Register a item.
     *
     * @param array $itemData The item data
     *
     * @return int The item ID. Otherwise, return false
     */
    public function registerItem(array $itemData)
    {
        $itemTable = Database::get_main_table(self::TABLE_ITEM);

        return Database::insert($itemTable, $itemData);
    }

    /**
     * Update the item data by product.
     *
     * @param array $itemData    The item data to be updated
     * @param int   $productId   The product ID
     * @param int   $productType The type of product
     *
     * @return int The number of affected rows. Otherwise, return false
     */
    public function updateItem(array $itemData, int $productId, int $productType)
    {
        $itemTable = Database::get_main_table(self::TABLE_ITEM);

        return Database::update(
            $itemTable,
            $itemData,
            [
                'product_id = ? AND ' => $productId,
                'product_type = ?' => $productType,
            ]
        );
    }

    /**
     * Remove all beneficiaries for a item.
     *
     * @param int $itemId The user ID
     *
     * @return int The number of affected rows. Otherwise, return false
     */
    public function deleteItemBeneficiaries(int $itemId)
    {
        $beneficiaryTable = Database::get_main_table(self::TABLE_ITEM_BENEFICIARY);

        return Database::delete(
            $beneficiaryTable,
            ['item_id = ?' => $itemId]
        );
    }

    /**
     * Register the beneficiaries users with the sale of item.
     *
     * @param int   $itemId  The item ID
     * @param array $userIds The beneficiary user ID and Teachers commissions if enabled
     */
    public function registerItemBeneficiaries(int $itemId, array $userIds): void
    {
        $beneficiaryTable = Database::get_main_table(self::TABLE_ITEM_BENEFICIARY);

        $this->deleteItemBeneficiaries($itemId);

        foreach ($userIds as $userId => $commissions) {
            Database::insert(
                $beneficiaryTable,
                [
                    'item_id' => $itemId,
                    'user_id' => (int) $userId,
                    'commissions' => (int) $commissions,
                ]
            );
        }
    }

    /**
     * Check if a course is valid for sale.
     *
     * @param Course $course The course
     *
     * @return bool
     */
    public function isValidCourse(Course $course)
    {
        $courses = $this->getCourses();

        foreach ($courses as $_c) {
            if ($_c->getCode() === $course->getCode()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gets the beneficiaries with commissions and current paypal accounts by sale.
     *
     * @param int $saleId The sale ID
     *
     * @return array
     */
    public function getBeneficiariesBySale(int $saleId)
    {
        $sale = $this->getSale($saleId);
        $item = $this->getItemByProduct($sale['product_id'], $sale['product_type']);

        return $this->getItemBeneficiaries($item['id']);
    }

    /**
     * gets all payouts.
     *
     * @param int $status   - default 0 - pending
     * @param int $payoutId - for get an individual payout if want all then false
     *
     * @return array
     */
    public function getPayouts(
        int $status = self::PAYOUT_STATUS_PENDING,
        int $payoutId = 0,
        int $userId = 0
    ) {
        $condition = $payoutId ? 'AND p.id = '.((int) $payoutId) : '';
        $condition2 = $userId ? ' AND p.user_id = '.((int) $userId) : '';
        $typeResult = $payoutId ? 'first' : 'all';

        $payoutsTable = Database::get_main_table(self::TABLE_PAYPAL_PAYOUTS);
        $saleTable = Database::get_main_table(self::TABLE_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $extraFieldTable = Database::get_main_table(TABLE_EXTRA_FIELD);
        $extraFieldValuesTable = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);

        $paypalExtraField = Database::select(
            '*',
            $extraFieldTable,
            [
                'where' => ['variable = ?' => 'paypal'],
            ],
            'first'
        );

        if (!$paypalExtraField) {
            return 'first' === $typeResult ? [] : [];
        }

        $paypalFieldId = (int) $paypalExtraField['id'];

        $innerJoins = "
        INNER JOIN $userTable u ON p.user_id = u.id
        INNER JOIN $saleTable s ON s.id = p.sale_id
        INNER JOIN $currencyTable c ON s.currency_id = c.id
        LEFT JOIN $extraFieldValuesTable efv ON p.user_id = efv.item_id
        AND efv.field_id = $paypalFieldId
    ";

        return Database::select(
            'p.*, u.firstname, u.lastname, efv.field_value as paypal_account, s.reference as sale_reference, s.price as item_price, c.iso_code',
            "$payoutsTable p $innerJoins",
            [
                'where' => ['p.status = ? '.$condition.' '.$condition2 => $status],
            ],
            $typeResult
        );
    }

    /**
     * Verify if the beneficiary have a paypal account.
     *
     * @return true if the user have a paypal account, false if not
     */
    public function verifyPaypalAccountByBeneficiary(int $userId)
    {
        $extraFieldTable = Database::get_main_table(TABLE_EXTRA_FIELD);
        $extraFieldValuesTable = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);

        $paypalExtraField = Database::select(
            '*',
            $extraFieldTable,
            [
                'where' => ['variable = ?' => 'paypal'],
            ],
            'first'
        );

        if (!$paypalExtraField) {
            return false;
        }

        $paypalFieldId = (int) $paypalExtraField['id'];

        $paypalAccount = Database::select(
            'field_value',
            $extraFieldValuesTable,
            [
                'where' => ['field_id = ? AND item_id = ?' => [$paypalFieldId, $userId]],
            ],
            'first'
        );

        if (!$paypalAccount) {
            return false;
        }

        if ('' === trim((string) $paypalAccount['field_value'])) {
            return false;
        }

        return true;
    }

    /**
     * Register the users payouts.
     *
     * @return array
     */
    public function storePayouts(int $saleId)
    {
        $payoutsTable = Database::get_main_table(self::TABLE_PAYPAL_PAYOUTS);
        $platformCommission = $this->getPlatformCommission();

        $sale = $this->getSale($saleId);
        $commission = (int) $platformCommission['commission'];
        $teachersCommission = number_format(
            ((float) $sale['price'] * $commission) / 100,
            2
        );

        $beneficiaries = $this->getBeneficiariesBySale($saleId);
        foreach ($beneficiaries as $beneficiary) {
            $beneficiaryCommission = (int) $beneficiary['commissions'];
            Database::insert(
                $payoutsTable,
                [
                    'date' => $sale['date'],
                    'payout_date' => api_get_utc_datetime(),
                    'sale_id' => $saleId,
                    'user_id' => $beneficiary['user_id'],
                    'commission' => number_format(
                        ((float) $teachersCommission * $beneficiaryCommission) / 100,
                        2
                    ),
                    'status' => self::PAYOUT_STATUS_PENDING,
                ]
            );
        }
    }

    /**
     * Register the users payouts.
     *
     * @param int $saleId The subscription sale ID
     *
     * @return array
     */
    public function storeSubscriptionPayouts(int $saleId)
    {
        $payoutsTable = Database::get_main_table(self::TABLE_PAYPAL_PAYOUTS);
        $platformCommission = $this->getPlatformCommission();

        $sale = $this->getSubscriptionSale($saleId);
        $commission = (int) $platformCommission['commission'];
        $teachersCommission = number_format(
            ((float) $sale['price'] * $commission) / 100,
            2
        );

        $beneficiaries = $this->getBeneficiariesBySale($saleId);
        foreach ($beneficiaries as $beneficiary) {
            $beneficiaryCommission = (int) $beneficiary['commissions'];
            Database::insert(
                $payoutsTable,
                [
                    'date' => $sale['date'],
                    'payout_date' => api_get_utc_datetime(),
                    'sale_id' => $saleId,
                    'user_id' => $beneficiary['user_id'],
                    'commission' => number_format(
                        ((float) $teachersCommission * $beneficiaryCommission) / 100,
                        2
                    ),
                    'status' => self::PAYOUT_STATUS_PENDING,
                ]
            );
        }
    }

    /**
     * Register the users payouts.
     *
     * @param int $payoutId The payout ID
     * @param int $status   The status to set (-1 to cancel, 0 to pending, 1 to completed)
     *
     * @return array
     */
    public function setStatusPayouts(int $payoutId, int $status)
    {
        $payoutsTable = Database::get_main_table(self::TABLE_PAYPAL_PAYOUTS);

        Database::update(
            $payoutsTable,
            ['status' => (int) $status],
            ['id = ?' => (int) $payoutId]
        );
    }

    /**
     * Gets the stored platform commission params.
     *
     * @return array
     */
    public function getPlatformCommission()
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_COMMISSION),
            ['id = ?' => 1],
            'first'
        );
    }

    /**
     * Update the platform commission.
     *
     * @param array $params platform commission
     *
     * @return int The number of affected rows. Otherwise, return false
     */
    public function updateCommission(array $params)
    {
        $commissionTable = Database::get_main_table(self::TABLE_COMMISSION);

        return Database::update(
            $commissionTable,
            ['commission' => (int) $params['commission']]
        );
    }

    /**
     * Register additional service.
     *
     * @param array $service params
     *
     * @return mixed response
     */
    public function storeService(array $service)
    {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);

        $service = $this->normalizeServicePayload($service);

        $return = Database::insert(
            $servicesTable,
            [
                'name' => $service['name'],
                'description' => $service['description'],
                'price' => $service['price'],
                'tax_perc' => $service['tax_perc'],
                'duration_days' => $service['duration_days'],
                'renewable' => $service['renewable'],
                'total_charges' => $service['total_charges'],
                'allow_trial' => $service['allow_trial'],
                'trial_period' => $service['trial_period'],
                'trial_frequency' => $service['trial_frequency'],
                'trial_total_charges' => $service['trial_total_charges'],
                'max_subscribers' => $service['max_subscribers'],
                'subscription_behavior_json' => $service['subscription_behavior_json'],
                'stripe_price_id' => $service['stripe_price_id'],
                'display_on_course_creation_page' => $service['display_on_course_creation_page'],
                'ai_course_features_json' => $service['ai_course_features_json'],
                'upsale_from_id' => $service['upsale_from_id'],
                'applies_to' => $service['applies_to'],
                'owner_id' => $service['owner_id'],
                'active' => $service['active'],
                'visibility' => $service['visibility'],
                'image' => '',
                'video_url' => $service['video_url'],
                'service_information' => $service['service_information'],
            ]
        );

        if ($return) {
            $this->saveServiceBenefitConfigurations((int) $return, $service);
        }

        if ($return && !empty($service['picture_crop_image_base_64']) && !empty($service['picture_crop_result'])) {
            $imageName = 'simg-'.$return.'.png';
            $this->saveServiceImageFromBase64($service['picture_crop_image_base_64'], $imageName);

            Database::update(
                $servicesTable,
                ['image' => $imageName],
                ['id = ?' => $return]
            );
        }

        return $return;
    }

    public function saveServiceBenefitConfigurations(int $serviceId, array $serviceData): void
    {
        if ($serviceId <= 0) {
            return;
        }

        $serviceRelTable = Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD);

        Database::delete($serviceRelTable, ['service_id = ?' => $serviceId]);

        $appliesTo = isset($serviceData['applies_to']) ? (int) $serviceData['applies_to'] : self::SERVICE_TYPE_NONE;
        if (self::SERVICE_TYPE_USER !== $appliesTo) {
            return;
        }

        foreach ($this->getAvailableBenefitExtraFields() as $definition) {
            $formField = $definition['form_field'];
            $grantedValue = isset($serviceData[$formField]) ? (int) $serviceData[$formField] : 0;

            if ($grantedValue <= 0) {
                continue;
            }

            Database::insert($serviceRelTable, [
                'service_id' => $serviceId,
                'extra_field_id' => (int) $definition['id'],
                'granted_value' => $grantedValue,
            ]);
        }
    }

    public function copyService(int $id)
    {
        if ($id <= 0) {
            return false;
        }

        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $service = Database::select(
            '*',
            $servicesTable,
            [
                'where' => ['id = ?' => $id],
            ],
            'first'
        );

        if (empty($service) || !is_array($service)) {
            return false;
        }

        $sourceName = trim((string) ($service['name'] ?? ''));
        if ('' === $sourceName) {
            $sourceName = $this->get_lang('Service');
        }

        $sourceImageName = (string) ($service['image'] ?? '');

        $copiedServiceId = Database::insert(
            $servicesTable,
            [
                'name' => $sourceName.' (copy)',
                'description' => (string) ($service['description'] ?? ''),
                'price' => isset($service['price']) ? (float) $service['price'] : 0.0,
                'tax_perc' => '' !== (string) ($service['tax_perc'] ?? '') ? (int) $service['tax_perc'] : null,
                'duration_days' => isset($service['duration_days']) ? (int) $service['duration_days'] : 0,
                'renewable' => !empty($service['renewable']) ? 1 : 0,
                'total_charges' => isset($service['total_charges']) ? (int) $service['total_charges'] : 0,
                'allow_trial' => !empty($service['allow_trial']) ? 1 : 0,
                'trial_period' => (string) ($service['trial_period'] ?? ''),
                'trial_frequency' => isset($service['trial_frequency']) ? (int) $service['trial_frequency'] : 0,
                'trial_total_charges' => isset($service['trial_total_charges']) ? (int) $service['trial_total_charges'] : 0,
                'max_subscribers' => isset($service['max_subscribers']) ? (int) $service['max_subscribers'] : 0,
                'subscription_behavior_json' => (string) ($service['subscription_behavior_json'] ?? ''),
                'stripe_price_id' => (string) ($service['stripe_price_id'] ?? ''),
                'display_on_course_creation_page' => !empty($service['display_on_course_creation_page']) ? 1 : 0,
                'ai_course_features_json' => (string) ($service['ai_course_features_json'] ?? ''),
                'upsale_from_id' => null,
                'applies_to' => isset($service['applies_to']) ? (int) $service['applies_to'] : self::SERVICE_TYPE_NONE,
                'owner_id' => isset($service['owner_id']) ? (int) $service['owner_id'] : api_get_user_id(),
                'active' => 0,
                'visibility' => !empty($service['visibility']) ? 1 : 0,
                'image' => '',
                'video_url' => (string) ($service['video_url'] ?? ''),
                'service_information' => (string) ($service['service_information'] ?? ''),
            ]
        );

        if (!$copiedServiceId) {
            return false;
        }

        $copiedImageName = 'simg-'.(int) $copiedServiceId.'.png';
        if ($this->copyServiceImage($sourceImageName, $copiedImageName)) {
            Database::update(
                $servicesTable,
                ['image' => $copiedImageName],
                ['id = ?' => (int) $copiedServiceId]
            );
        }

        $this->copyServiceBenefitConfigurations($id, (int) $copiedServiceId);

        return (int) $copiedServiceId;
    }

    private function copyServiceBenefitConfigurations(int $sourceServiceId, int $targetServiceId): void
    {
        if ($sourceServiceId <= 0 || $targetServiceId <= 0) {
            return;
        }

        if (!$this->hasPluginTable(self::TABLE_SERVICE_REL_EXTRA_FIELD)) {
            return;
        }

        $serviceRelTable = Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD);
        $rows = Database::select(
            '*',
            $serviceRelTable,
            [
                'where' => ['service_id = ?' => $sourceServiceId],
            ]
        );

        foreach ($rows as $row) {
            $extraFieldId = isset($row['extra_field_id']) ? (int) $row['extra_field_id'] : 0;
            $grantedValue = isset($row['granted_value']) ? (int) $row['granted_value'] : 0;

            if ($extraFieldId <= 0 || $grantedValue <= 0) {
                continue;
            }

            Database::insert($serviceRelTable, [
                'service_id' => $targetServiceId,
                'extra_field_id' => $extraFieldId,
                'granted_value' => $grantedValue,
            ]);
        }
    }

    private function copyServiceImage(string $sourceImageName, string $targetImageName): bool
    {
        if ('' === $sourceImageName || '' === $targetImageName) {
            return false;
        }

        if (!$this->serviceImageExists($sourceImageName)) {
            return false;
        }

        try {
            $pluginsFilesystem = Container::getPluginsFileSystem();
            $directory = $this->getServiceImagesDirectory();

            if (!$pluginsFilesystem->directoryExists($directory)) {
                $pluginsFilesystem->createDirectory($directory);
            }

            $content = $pluginsFilesystem->read($this->getServiceImageStoragePath($sourceImageName));
            $pluginsFilesystem->write($this->getServiceImageStoragePath($targetImageName), $content);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * update a service.
     *
     * @return mixed response
     */
    public function updateService(array $service, int $id)
    {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $existingService = Database::select(
            '*',
            $servicesTable,
            [
                'where' => ['id = ?' => $id],
            ],
            'first'
        );

        if (empty($existingService) || !is_array($existingService)) {
            return false;
        }

        $imageName = !empty($existingService['image'])
            ? (string) $existingService['image']
            : 'simg-'.$id.'.png';

        $service = $this->normalizeServicePayload($service, $existingService);
        $service['image'] = $imageName;

        if (!empty($service['picture_crop_image_base_64']) && !empty($service['picture_crop_result'])) {
            $this->saveServiceImageFromBase64($service['picture_crop_image_base_64'], $imageName);
        }

        $result = Database::update(
            $servicesTable,
            [
                'name' => $service['name'],
                'description' => $service['description'],
                'price' => $service['price'],
                'tax_perc' => $service['tax_perc'],
                'duration_days' => $service['duration_days'],
                'renewable' => $service['renewable'],
                'total_charges' => $service['total_charges'],
                'allow_trial' => $service['allow_trial'],
                'trial_period' => $service['trial_period'],
                'trial_frequency' => $service['trial_frequency'],
                'trial_total_charges' => $service['trial_total_charges'],
                'max_subscribers' => $service['max_subscribers'],
                'subscription_behavior_json' => $service['subscription_behavior_json'],
                'stripe_price_id' => $service['stripe_price_id'],
                'display_on_course_creation_page' => $service['display_on_course_creation_page'],
                'ai_course_features_json' => $service['ai_course_features_json'],
                'upsale_from_id' => $service['upsale_from_id'],
                'applies_to' => $service['applies_to'],
                'owner_id' => $service['owner_id'],
                'active' => $service['active'],
                'visibility' => $service['visibility'],
                'image' => $service['image'],
                'video_url' => $service['video_url'],
                'service_information' => $service['service_information'],
            ],
            ['id = ?' => $id]
        );

        $this->saveServiceBenefitConfigurations($id, $service);

        return $result;
    }

    private function normalizeServicePayload(array $service, ?array $existingService = null): array
    {
        $appliesTo = isset($service['applies_to']) ? (int) $service['applies_to'] : self::SERVICE_TYPE_NONE;
        $active = array_key_exists('active', $service)
            ? (!empty($service['active']) ? 1 : 0)
            : (int) ($existingService['active'] ?? 1);
        $visibility = !empty($service['visibility']) ? 1 : 0;

        $payload = [
            'name' => Security::remove_XSS(trim((string) ($service['name'] ?? ''))),
            'description' => (string) ($service['description'] ?? ''),
            'price' => isset($service['price']) ? (float) $service['price'] : 0.0,
            'tax_perc' => '' !== (string) ($service['tax_perc'] ?? '') ? (int) $service['tax_perc'] : null,
            'duration_days' => isset($service['duration_days']) ? (int) $service['duration_days'] : 0,
            'renewable' => !empty($service['renewable']) ? 1 : 0,
            'total_charges' => isset($service['total_charges']) ? max(0, (int) $service['total_charges']) : (int) ($existingService['total_charges'] ?? 0),
            'allow_trial' => !empty($service['allow_trial']) ? 1 : 0,
            'trial_period' => trim((string) ($service['trial_period'] ?? ($existingService['trial_period'] ?? ''))),
            'trial_frequency' => isset($service['trial_frequency']) ? max(0, (int) $service['trial_frequency']) : (int) ($existingService['trial_frequency'] ?? 0),
            'trial_total_charges' => isset($service['trial_total_charges']) ? max(0, (int) $service['trial_total_charges']) : (int) ($existingService['trial_total_charges'] ?? 0),
            'max_subscribers' => isset($service['max_subscribers']) ? max(0, (int) $service['max_subscribers']) : (int) ($existingService['max_subscribers'] ?? 0),
            'subscription_behavior_json' => trim((string) ($service['subscription_behavior_json'] ?? ($existingService['subscription_behavior_json'] ?? ''))),
            'stripe_price_id' => trim((string) ($service['stripe_price_id'] ?? ($existingService['stripe_price_id'] ?? ''))),
            'display_on_course_creation_page' => array_key_exists('display_on_course_creation_page', $service)
                ? (!empty($service['display_on_course_creation_page']) ? 1 : 0)
                : (int) ($existingService['display_on_course_creation_page'] ?? 0),
            'ai_course_features_json' => $this->buildAiCourseFeaturesJson(
                $this->getAiCourseFeaturesFromServiceData($service)
            ),
            'upsale_from_id' => isset($service['upsale_from_id']) && (int) $service['upsale_from_id'] > 0
                ? (int) $service['upsale_from_id']
                : null,
            'applies_to' => $appliesTo,
            'owner_id' => isset($service['owner_id']) ? (int) $service['owner_id'] : api_get_user_id(),
            'active' => $active,
            'visibility' => $visibility,
            'video_url' => trim((string) ($service['video_url'] ?? '')),
            'service_information' => (string) ($service['service_information'] ?? ''),
            'image' => $existingService['image'] ?? '',
            'picture_crop_image_base_64' => $service['picture_crop_image_base_64'] ?? '',
            'picture_crop_result' => $service['picture_crop_result'] ?? '',
        ];

        foreach ($this->getBenefitExtraFieldDefinitions() as $definition) {
            $field = $definition['form_field'];
            $payload[$field] = isset($service[$field]) ? max(0, (int) $service[$field]) : 0;
        }

        if (self::SERVICE_TYPE_USER !== $appliesTo) {
            foreach ($this->getBenefitExtraFieldDefinitions() as $definition) {
                $payload[$definition['form_field']] = 0;
            }

            $payload['ai_course_features_json'] = null;
        }

        return $payload;
    }

    /**
     * Remove a service.
     *
     * @param int $id The transfer account ID
     *
     * @return int Rows affected. Otherwise, return false
     */
    public function deleteService(int $id)
    {
        // The history of paid sales must survive: a service with a completed sale is refused (disable it instead).
        $completedSales = (int) Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(Database::get_main_table(self::TABLE_SERVICES_SALE))
            ->where('service_id = :serviceId')
            ->andWhere('status = :status')
            ->setParameter('serviceId', $id)
            ->setParameter('status', self::SERVICE_STATUS_COMPLETED)
            ->executeQuery()
            ->fetchOne()
        ;
        if ($completedSales > 0) {
            return false;
        }

        Database::delete(
            Database::get_main_table(self::TABLE_SERVICES_SALE),
            ['service_id = ?' => $id]
        );

        Database::delete(
            Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD),
            ['service_id = ?' => $id]
        );

        return Database::delete(
            Database::get_main_table(self::TABLE_SERVICES),
            ['id = ?' => $id]
        );
    }

    /**
     * @param array|null $coupon Array with at least 'discount_type' and 'discount_amount' elements
     */
    public function setPriceSettings(array &$product, int $productType, ?array $coupon = null): bool
    {
        if (empty($product)) {
            return false;
        }

        $product['price'] = isset($product['price']) ? (float) $product['price'] : 0.0;
        $product['tax_perc'] = isset($product['tax_perc']) && '' !== (string) $product['tax_perc']
            ? (int) $product['tax_perc']
            : null;
        $product['iso_code'] = isset($product['iso_code']) ? (string) $product['iso_code'] : '';

        $taxPerc = null;
        $product['has_coupon'] = null !== $coupon;

        $couponDiscount = 0.0;

        if (null !== $coupon) {
            $discountType = isset($coupon['discount_type']) ? (int) $coupon['discount_type'] : 0;
            $discountAmount = isset($coupon['discount_amount']) ? (float) $coupon['discount_amount'] : 0.0;

            if (self::COUPON_DISCOUNT_TYPE_AMOUNT === $discountType) {
                $couponDiscount = $discountAmount;
            } elseif (self::COUPON_DISCOUNT_TYPE_PERCENTAGE === $discountType) {
                $couponDiscount = ($product['price'] * $discountAmount) / 100;
            }

            $couponDiscount = min($couponDiscount, (float) $product['price']);
            $product['price_without_discount'] = (float) $product['price'];
        }

        $product['discount_amount'] = (float) $couponDiscount;
        $product['price'] = (float) $product['price'] - (float) $couponDiscount;

        $priceWithoutTax = (float) $product['price'];
        $product['total_price'] = (float) $product['price'];
        $product['tax_amount'] = 0.0;

        if ($this->checkTaxEnabledInProduct($productType)) {
            if (null === $product['tax_perc']) {
                $globalParameters = $this->getGlobalParameters();
                $taxPerc = isset($globalParameters['global_tax_perc'])
                    ? (int) $globalParameters['global_tax_perc']
                    : 0;
            } else {
                $taxPerc = (int) $product['tax_perc'];
            }

            $taxAmount = round($priceWithoutTax * $taxPerc / 100, 2);
            $product['tax_amount'] = (float) $taxAmount;
            $priceWithTax = $priceWithoutTax + $taxAmount;
            $product['total_price'] = (float) $priceWithTax;
        }

        $product['tax_perc_show'] = $taxPerc;

        $product['price_formatted'] = $this->getPriceWithCurrencyFromIsoCode(
            (float) $product['price'],
            $product['iso_code']
        );

        $product['tax_amount_formatted'] = api_number_format((float) $product['tax_amount'], 2);

        $product['total_price_formatted'] = $this->getPriceWithCurrencyFromIsoCode(
            (float) $product['total_price'],
            $product['iso_code']
        );

        if (null !== $coupon) {
            $product['discount_amount_formatted'] = $this->getPriceWithCurrencyFromIsoCode(
                (float) $product['discount_amount'],
                $product['iso_code']
            );

            $product['price_without_discount_formatted'] = $this->getPriceWithCurrencyFromIsoCode(
                (float) ($product['price_without_discount'] ?? 0),
                $product['iso_code']
            );
        }

        return true;
    }

    /**
     * @return array
     */
    public function getService(int $id, ?array $coupon = null)
    {
        if (empty($id)) {
            return [];
        }

        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $conditions = ['WHERE' => ['s.id = ?' => $id]];
        $showData = 'first';
        $innerJoins = "LEFT JOIN $userTable u ON s.owner_id = u.id";
        $currency = $this->getSelectedCurrency();
        $isoCode = $currency['iso_code'];
        $service = Database::select(
            "s.*, '$isoCode' as currency, u.firstname, u.lastname",
            "$servicesTable s $innerJoins",
            $conditions,
            $showData
        );

        if (empty($service)) {
            return [];
        }

        $service['iso_code'] = $isoCode;
        $globalParameters = $this->getGlobalParameters();

        $this->setPriceSettings($service, self::TAX_APPLIES_TO_ONLY_SERVICES, $coupon);

        $service['tax_name'] = $globalParameters['tax_name'];
        $service['tax_enable'] = $this->checkTaxEnabledInProduct(self::TAX_APPLIES_TO_ONLY_SERVICES);
        $service['owner_name'] = api_get_person_name($service['firstname'] ?? '', $service['lastname'] ?? '');
        $service['image'] = $this->getServiceImageUrl($service['image'] ?? null);
        $service['benefit_configurations'] = $this->getServiceBenefitConfigurations($id);

        return $service;
    }

    public function isServiceActive(array $service): bool
    {
        return 1 === (int) ($service['active'] ?? 1);
    }

    /**
     * List additional services.
     *
     * @return array
     */
    public function getAllServices()
    {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);

        $innerJoins = "INNER JOIN $userTable u ON s.owner_id = u.id";
        $return = Database::select(
            's.id',
            "$servicesTable s $innerJoins",
            [],
            'all'
        );

        $services = [];
        foreach ($return as $index => $service) {
            $services[$index] = $this->getService($service['id']);
        }

        return $services;
    }

    public function getServiceUpsaleOptions(int $excludeServiceId = 0): array
    {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $conditions = [
            'where' => [
                'applies_to = ?' => self::SERVICE_TYPE_USER,
            ],
            'ORDER' => 'name ASC, id ASC',
        ];

        $rows = Database::select('id, name', $servicesTable, $conditions);
        $options = [
            0 => get_lang('None'),
        ];

        foreach ($rows as $row) {
            $serviceId = (int) ($row['id'] ?? 0);
            if ($serviceId <= 0 || $serviceId === $excludeServiceId) {
                continue;
            }

            $options[$serviceId] = (string) ($row['name'] ?? '');
        }

        return $options;
    }

    public function getServiceUpsaleValidationError(array $serviceData, int $targetServiceId = 0): ?string
    {
        $sourceServiceId = isset($serviceData['upsale_from_id']) ? (int) $serviceData['upsale_from_id'] : 0;
        if ($sourceServiceId <= 0) {
            return null;
        }

        if ($targetServiceId > 0 && $sourceServiceId === $targetServiceId) {
            return $this->get_lang('UpsaleCannotReferenceSameService');
        }

        $sourceService = $this->getService($sourceServiceId);
        if (empty($sourceService)) {
            return $this->get_lang('UpsaleSourceServiceNotFound');
        }

        $targetAppliesTo = isset($serviceData['applies_to'])
            ? (int) $serviceData['applies_to']
            : self::SERVICE_TYPE_NONE;
        if (self::SERVICE_TYPE_USER !== $targetAppliesTo
            || self::SERVICE_TYPE_USER !== (int) ($sourceService['applies_to'] ?? self::SERVICE_TYPE_NONE)
        ) {
            return $this->get_lang('UpsaleOnlyForUserServices');
        }

        $targetPrice = isset($serviceData['price']) ? (float) $serviceData['price'] : 0.0;
        $sourcePrice = (float) ($sourceService['service_price'] ?? $sourceService['price_without_discount'] ?? $sourceService['price'] ?? 0.0);
        if ($targetPrice <= $sourcePrice) {
            return $this->get_lang('UpsaleTargetPriceMustBeHigher');
        }

        $sourceDuration = (int) ($sourceService['duration_days'] ?? 0);
        $targetDuration = isset($serviceData['duration_days']) ? (int) $serviceData['duration_days'] : 0;
        if ($targetDuration < $sourceDuration) {
            return $this->get_lang('UpsaleTargetDurationMustNotBeShorter');
        }

        $sourceRenewable = !empty($sourceService['renewable']);
        $targetRenewable = !empty($serviceData['renewable']);
        if (($sourceRenewable || $targetRenewable) && $sourceRenewable !== $targetRenewable) {
            return $this->get_lang('UpsaleRenewableModeMustMatch');
        }

        if ($targetServiceId > 0 && $this->wouldCreateServiceUpsaleCycle($targetServiceId, $sourceServiceId)) {
            return $this->get_lang('UpsaleCycleNotAllowed');
        }

        return null;
    }

    private function wouldCreateServiceUpsaleCycle(int $targetServiceId, int $sourceServiceId): bool
    {
        $visited = [];
        $currentServiceId = $sourceServiceId;

        while ($currentServiceId > 0 && !isset($visited[$currentServiceId])) {
            if ($currentServiceId === $targetServiceId) {
                return true;
            }

            $visited[$currentServiceId] = true;
            $service = $this->getService($currentServiceId);
            if (empty($service)) {
                return false;
            }

            $currentServiceId = (int) ($service['upsale_from_id'] ?? 0);
        }

        return false;
    }

    private function isServiceUpsaleAncestorOf(int $ancestorServiceId, int $descendantServiceId): bool
    {
        if ($ancestorServiceId <= 0 || $descendantServiceId <= 0 || $ancestorServiceId === $descendantServiceId) {
            return false;
        }

        $visited = [];
        $currentServiceId = $descendantServiceId;

        while ($currentServiceId > 0 && !isset($visited[$currentServiceId])) {
            $visited[$currentServiceId] = true;
            $service = $this->getService($currentServiceId);
            if (empty($service)) {
                return false;
            }

            $currentServiceId = (int) ($service['upsale_from_id'] ?? 0);
            if ($currentServiceId === $ancestorServiceId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the highest active user-service sale from each Upsale chain.
     *
     * When multiple generations in the same chain are active, only the most
     * advanced service is returned.
     */
    private function getHighestActiveUserServiceSales(int $buyerId): array
    {
        if ($buyerId <= 0) {
            return [];
        }

        $activeServiceSales = array_values(array_filter(
            $this->getActiveServicesForUser($buyerId),
            static function (array $activeServiceSale) use ($buyerId): bool {
                return self::SERVICE_TYPE_USER === (int) ($activeServiceSale['node_type'] ?? 0)
                    && $buyerId === (int) ($activeServiceSale['node_id'] ?? 0)
                    && (int) ($activeServiceSale['service_id'] ?? 0) > 0;
            }
        ));

        $highestActiveServiceSales = [];
        foreach ($activeServiceSales as $activeServiceSale) {
            $activeServiceId = (int) ($activeServiceSale['service_id'] ?? 0);
            $hasHigherActiveDescendant = false;

            foreach ($activeServiceSales as $otherActiveServiceSale) {
                $otherActiveServiceId = (int) ($otherActiveServiceSale['service_id'] ?? 0);
                if ($otherActiveServiceId <= 0 || $otherActiveServiceId === $activeServiceId) {
                    continue;
                }

                if ($this->isServiceUpsaleAncestorOf($activeServiceId, $otherActiveServiceId)) {
                    $hasHigherActiveDescendant = true;

                    break;
                }
            }

            if (!$hasHigherActiveDescendant) {
                $highestActiveServiceSales[] = $activeServiceSale;
            }
        }

        return $highestActiveServiceSales;
    }

    /**
     * Return the active service that blocks buying another service in the same Upsale lineage.
     *
     * A direct child of the active service is not blocked because it is the valid next Upgrade.
     */
    public function getServicePurchaseUpsaleChainBlock(int $serviceId, int $buyerId): ?array
    {
        if ($serviceId <= 0 || $buyerId <= 0) {
            return null;
        }

        $service = $this->getService($serviceId);
        if (empty($service) || self::SERVICE_TYPE_USER !== (int) ($service['applies_to'] ?? self::SERVICE_TYPE_NONE)) {
            return null;
        }

        foreach ($this->getHighestActiveUserServiceSales($buyerId) as $activeServiceSale) {
            $activeServiceId = (int) ($activeServiceSale['service_id'] ?? 0);
            if ($activeServiceId === $serviceId) {
                continue;
            }

            $candidateIsAncestor = $this->isServiceUpsaleAncestorOf($serviceId, $activeServiceId);
            $candidateIsDescendant = $this->isServiceUpsaleAncestorOf($activeServiceId, $serviceId);

            if (!$candidateIsAncestor && !$candidateIsDescendant) {
                continue;
            }

            $isDirectUpgrade = $candidateIsDescendant
                && $activeServiceId === (int) ($service['upsale_from_id'] ?? 0);
            if ($isDirectUpgrade) {
                continue;
            }

            return [
                'active_sale_id' => (int) ($activeServiceSale['id'] ?? 0),
                'active_service_id' => $activeServiceId,
                'active_service_name' => (string) (
                    $activeServiceSale['service']['name']
                    ?? $activeServiceSale['name']
                    ?? ''
                ),
                'relation' => $candidateIsAncestor ? 'ancestor' : 'indirect_descendant',
            ];
        }

        return null;
    }

    public function getCurrentUserServicePurchaseUpsaleChainBlock(int $serviceId): ?array
    {
        return $this->getServicePurchaseUpsaleChainBlock($serviceId, api_get_user_id());
    }

    public function formatServicePurchaseUpsaleChainBlockMessage(array $block): string
    {
        return sprintf(
            $this->get_lang('ServiceInActiveUpsaleChainCannotBePurchased'),
            (string) ($block['active_service_name'] ?? '')
        );
    }

    public function getCurrentUserServiceUpgradeOffer(int $targetServiceId, ?array $coupon = null): ?array
    {
        return $this->getServiceUpgradeOffer($targetServiceId, api_get_user_id(), $coupon);
    }

    public function getServiceUpgradeOffer(int $targetServiceId, int $buyerId, ?array $coupon = null): ?array
    {
        if ($targetServiceId <= 0 || $buyerId <= 0) {
            return null;
        }

        $targetService = $this->getService($targetServiceId, $coupon);
        if (empty($targetService) || !$this->isServiceActive($targetService)) {
            return null;
        }

        $sourceServiceId = (int) ($targetService['upsale_from_id'] ?? 0);
        if ($sourceServiceId <= 0) {
            return null;
        }

        $nodeType = (int) ($targetService['applies_to'] ?? 0);
        if (self::SERVICE_TYPE_USER !== $nodeType) {
            return null;
        }

        if ($this->hasBlockingActiveServiceSale($buyerId, $targetServiceId, $nodeType, $buyerId)) {
            return null;
        }

        $sourceSale = $this->getBestActiveServiceSaleForUpgrade(
            $buyerId,
            $sourceServiceId,
            $nodeType,
            $buyerId
        );
        if (null === $sourceSale) {
            return null;
        }

        $periodStart = strtotime((string) ($sourceSale['date_start'] ?? $sourceSale['buy_date'] ?? ''));
        $periodEnd = strtotime((string) ($sourceSale['date_end'] ?? ''));
        $now = time();

        if (false === $periodStart || false === $periodEnd || $periodEnd <= $now) {
            return null;
        }

        $periodStart = min($periodStart, $now);
        $periodSeconds = max(1, $periodEnd - $periodStart);
        $remainingSeconds = max(0, $periodEnd - $now);
        $remainingRatio = min(1.0, max(0.0, $remainingSeconds / $periodSeconds));

        $sourcePriceWithoutTax = $this->getServiceSaleCurrentPeriodPriceWithoutTax($sourceSale);
        $targetFullPriceWithoutTax = max(0.0, (float) ($targetService['price'] ?? 0));
        $isoCode = (string) ($targetService['iso_code'] ?? '');
        $sourceRecurringGateway = strtolower(trim((string) ($sourceSale['recurring_gateway'] ?? '')));
        $sourceRecurringProfileId = trim(
            (string) ($sourceSale['gateway_subscription_id'] ?? $sourceSale['recurring_profile_id'] ?? '')
        );
        $sourceRecurringEnabled = self::SERVICE_RECURRING_PAYMENT_ENABLED
            === (int) ($sourceSale['recurring_payment'] ?? self::SERVICE_RECURRING_PAYMENT_DISABLED)
            && '' !== $sourceRecurringProfileId;
        $sourceDateEnd = (string) ($sourceSale['date_end'] ?? '');
        $sourceDurationDays = (int) ($sourceSale['service']['duration_days'] ?? $sourceSale['duration_days'] ?? 0);
        $targetDurationDays = (int) ($targetService['duration_days'] ?? 0);
        $sourceCurrency = $this->getCurrency((int) ($sourceSale['currency_id'] ?? 0));
        $sourceCurrencyCode = strtoupper(trim((string) ($sourceCurrency['iso_code'] ?? '')));
        $unsupportedPayPalUpgrade = $sourceRecurringEnabled
            && 'paypal' === $sourceRecurringGateway
            && ($sourceDurationDays <= 0
                || $sourceDurationDays !== $targetDurationDays
                || '' === $sourceCurrencyCode
                || $sourceCurrencyCode !== strtoupper(trim($isoCode)));
        $sourceDateEndFormatted = '' !== $sourceDateEnd
            ? api_format_date(api_get_local_time($sourceDateEnd), DATE_TIME_FORMAT_LONG_24H)
            : '';

        $targetChargeBaseWithoutTax = $sourceRecurringEnabled
            ? round($targetFullPriceWithoutTax * $remainingRatio, 2)
            : $targetFullPriceWithoutTax;
        $creditAmount = round($sourcePriceWithoutTax * $remainingRatio, 2);
        $upgradePriceWithoutTax = round(
            max(0.0, $targetChargeBaseWithoutTax - $creditAmount),
            2
        );

        $requiredPaymentType = null;
        if ($sourceRecurringEnabled) {
            $requiredPaymentType = match ($sourceRecurringGateway) {
                'stripe' => self::PAYMENT_TYPE_STRIPE,
                'paypal' => self::PAYMENT_TYPE_PAYPAL,
                default => null,
            };
        }

        return [
            'source_sale_id' => (int) $sourceSale['id'],
            'source_service_id' => (int) ($sourceSale['service_id'] ?? 0),
            'source_service_name' => (string) ($sourceSale['service']['name'] ?? $sourceSale['name'] ?? ''),
            'source_date_end' => $sourceDateEnd,
            'source_date_end_formatted' => $sourceDateEndFormatted,
            'source_recurring_payment' => (int) ($sourceSale['recurring_payment'] ?? self::SERVICE_RECURRING_PAYMENT_DISABLED),
            'source_recurring_gateway' => $sourceRecurringGateway,
            'source_recurring_profile_id' => $sourceRecurringProfileId,
            'source_recurring_enabled' => $sourceRecurringEnabled,
            'required_payment_type' => $requiredPaymentType,
            'remaining_days' => max(1, (int) ceil($remainingSeconds / 86400)),
            'remaining_ratio' => $remainingRatio,
            'credit_amount' => $creditAmount,
            'credit_amount_formatted' => $this->getPriceWithCurrencyFromIsoCode($creditAmount, $isoCode),
            'target_full_price_without_tax' => $targetFullPriceWithoutTax,
            'target_full_price_without_tax_formatted' => $this->getPriceWithCurrencyFromIsoCode(
                $targetFullPriceWithoutTax,
                $isoCode
            ),
            'target_price_without_tax' => $targetChargeBaseWithoutTax,
            'target_price_without_tax_formatted' => $this->getPriceWithCurrencyFromIsoCode(
                $targetChargeBaseWithoutTax,
                $isoCode
            ),
            'upgrade_price_without_tax' => $upgradePriceWithoutTax,
            'upgrade_price_without_tax_formatted' => $this->getPriceWithCurrencyFromIsoCode(
                $upgradePriceWithoutTax,
                $isoCode
            ),
            'block_reason' => $unsupportedPayPalUpgrade ? 'PayPalUpgradeRequiresSameBillingSchedule' : null,
            'purchasable' => $upgradePriceWithoutTax > 0
                && (!$sourceRecurringEnabled || null !== $requiredPaymentType)
                && !$unsupportedPayPalUpgrade,
        ];
    }

    private function getBestActiveServiceSaleForUpgrade(
        int $buyerId,
        int $serviceId,
        int $nodeType,
        int $nodeId
    ): ?array {
        $sales = $this->getServiceSales($buyerId, self::SERVICE_STATUS_COMPLETED, $nodeType, $nodeId);
        $bestSale = null;
        $bestDateEnd = 0;

        foreach ($sales as $sale) {
            if ((int) ($sale['service_id'] ?? 0) !== $serviceId) {
                continue;
            }

            if (!empty($sale['upgraded_to_sale_id'])) {
                continue;
            }

            if (!$this->isServiceSaleBlockingForRepurchase($sale)) {
                continue;
            }

            $dateEnd = strtotime((string) ($sale['date_end'] ?? '')) ?: 0;
            if ($dateEnd > $bestDateEnd) {
                $bestDateEnd = $dateEnd;
                $bestSale = $sale;
            }
        }

        return is_array($bestSale) ? $bestSale : null;
    }

    private function getServiceSaleCurrentPeriodPriceWithoutTax(array $serviceSale): float
    {
        $priceWithoutTax = null !== ($serviceSale['price_without_tax'] ?? null)
            ? (float) $serviceSale['price_without_tax']
            : max(
                0.0,
                (float) ($serviceSale['price'] ?? 0) - (float) ($serviceSale['tax_amount'] ?? 0)
            );

        if (empty($serviceSale['upgrade_from_sale_id'])) {
            return max(0.0, $priceWithoutTax);
        }

        $recurringAmount = (float) ($serviceSale['recurring_amount'] ?? 0);
        if ($recurringAmount > 0) {
            $taxPerc = null !== ($serviceSale['tax_perc'] ?? null)
                ? max(0.0, (float) $serviceSale['tax_perc'])
                : 0.0;

            return $taxPerc > 0
                ? max(0.0, round($recurringAmount / (1 + ($taxPerc / 100)), 2))
                : max(0.0, $recurringAmount);
        }

        return max(
            0.0,
            $priceWithoutTax + (float) ($serviceSale['upgrade_credit_amount'] ?? 0)
        );
    }

    public function applyServiceUpgradeOfferToPricing(array &$service, ?array $upgradeOffer): void
    {
        if (null === $upgradeOffer) {
            return;
        }

        $isoCode = (string) ($service['iso_code'] ?? '');
        $upgradePriceWithoutTax = max(0.0, (float) ($upgradeOffer['upgrade_price_without_tax'] ?? 0));
        $taxPerc = null !== ($service['tax_perc_show'] ?? null)
            ? (float) $service['tax_perc_show']
            : 0.0;
        $upgradeTaxAmount = !empty($service['tax_enable'])
            ? round($upgradePriceWithoutTax * $taxPerc / 100, 2)
            : 0.0;
        $upgradeTotalPrice = $upgradePriceWithoutTax + $upgradeTaxAmount;

        $service['upgrade_offer'] = $upgradeOffer;
        $service['upgrade_price_without_tax'] = $upgradePriceWithoutTax;
        $service['upgrade_price_without_tax_formatted'] = $this->getPriceWithCurrencyFromIsoCode(
            $upgradePriceWithoutTax,
            $isoCode
        );
        $service['upgrade_tax_amount'] = $upgradeTaxAmount;
        $service['upgrade_tax_amount_formatted'] = $this->getPriceWithCurrencyFromIsoCode(
            $upgradeTaxAmount,
            $isoCode
        );
        $service['upgrade_total_price'] = $upgradeTotalPrice;
        $service['upgrade_total_price_formatted'] = $this->getPriceWithCurrencyFromIsoCode(
            $upgradeTotalPrice,
            $isoCode
        );
    }

    public function getLastServiceSaleError(): string
    {
        return $this->lastServiceSaleError;
    }

    /**
     * List additional services.
     *
     * @return array|int
     */
    public function getServices(int $start, int $end, string $typeResult = 'all')
    {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);

        $conditions = ['limit' => "$start, $end"];
        $innerJoins = "INNER JOIN $userTable u ON s.owner_id = u.id";
        $return = Database::select(
            's.id',
            "$servicesTable s $innerJoins",
            $conditions,
            $typeResult
        );

        if ('count' === $typeResult) {
            return $return;
        }

        $services = [];
        foreach ($return as $index => $service) {
            $services[$index] = $this->getService($service['id']);
        }

        return $services;
    }

    /**
     * Get the statuses for sales.
     *
     * @return array
     */
    public function getServiceSaleStatuses()
    {
        return [
            self::SERVICE_STATUS_CANCELLED => $this->get_lang('SaleStatusCancelled'),
            self::SERVICE_STATUS_PENDING => $this->get_lang('SaleStatusPending'),
            self::SERVICE_STATUS_COMPLETED => $this->get_lang('SaleStatusCompleted'),
        ];
    }

    private function isServiceSaleBlockingForRepurchase(array $serviceSale): bool
    {
        $status = (int) ($serviceSale['status'] ?? self::SERVICE_STATUS_CANCELLED);

        if (!in_array(
            $status,
            [self::SERVICE_STATUS_PENDING, self::SERVICE_STATUS_COMPLETED],
            true
        )) {
            return false;
        }

        $dateEnd = (string) ($serviceSale['date_end'] ?? '');
        if ('' === $dateEnd || strtotime($dateEnd) >= time()) {
            return true;
        }

        if (self::SERVICE_STATUS_COMPLETED !== $status) {
            return false;
        }

        $recurringPayment = (int) ($serviceSale['recurring_payment'] ?? self::SERVICE_RECURRING_PAYMENT_DISABLED);
        $recurringProfileId = trim((string) ($serviceSale['recurring_profile_id'] ?? ''));
        $gatewaySubscriptionId = trim((string) ($serviceSale['gateway_subscription_id'] ?? ''));
        $cancelledAt = trim((string) ($serviceSale['cancelled_at'] ?? ''));
        $hasRecurringReference = '' !== $recurringProfileId || '' !== $gatewaySubscriptionId;

        return '' === $cancelledAt
            && self::SERVICE_RECURRING_PAYMENT_CANCELLED !== $recurringPayment
            && $hasRecurringReference;
    }

    private function hasBlockingActiveServiceSale(
        int $buyerId,
        int $serviceId,
        int $nodeType,
        int $nodeId
    ): bool {
        if ($buyerId <= 0 || $serviceId <= 0 || $nodeType <= 0 || $nodeId <= 0) {
            return false;
        }

        $serviceSales = $this->getServiceSales($buyerId, self::SERVICE_STATUS_COMPLETED, $nodeType, $nodeId);

        foreach ($serviceSales as $serviceSale) {
            if ((int) ($serviceSale['service_id'] ?? 0) !== $serviceId) {
                continue;
            }

            if ($this->isServiceSaleBlockingForRepurchase($serviceSale)) {
                return true;
            }
        }

        return false;
    }

    private function hasPendingServiceSale(
        int $buyerId,
        int $serviceId,
        int $nodeType,
        int $nodeId
    ): bool {
        if ($buyerId <= 0 || $serviceId <= 0 || $nodeType <= 0 || $nodeId <= 0) {
            return false;
        }

        $serviceSales = $this->getServiceSales($buyerId, self::SERVICE_STATUS_PENDING, $nodeType, $nodeId);

        foreach ($serviceSales as $serviceSale) {
            if ((int) ($serviceSale['service_id'] ?? 0) !== $serviceId) {
                continue;
            }

            $dateEnd = (string) ($serviceSale['date_end'] ?? '');
            if ('' !== $dateEnd && strtotime($dateEnd) < time()) {
                $recurringPayment = (int) ($serviceSale['recurring_payment'] ?? self::SERVICE_RECURRING_PAYMENT_DISABLED);
                $hasRecurringReference = '' !== trim((string) ($serviceSale['recurring_profile_id'] ?? ''))
                    || '' !== trim((string) ($serviceSale['gateway_subscription_id'] ?? ''));
                $cancelledAt = trim((string) ($serviceSale['cancelled_at'] ?? ''));

                if (!$hasRecurringReference
                    || self::SERVICE_RECURRING_PAYMENT_CANCELLED === $recurringPayment
                    || '' !== $cancelledAt
                ) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    private function getPendingServiceUpgradeSale(
        int $buyerId,
        int $targetServiceId,
        int $sourceServiceSaleId,
        int $nodeType,
        int $nodeId
    ): array {
        if ($buyerId <= 0
            || $targetServiceId <= 0
            || $sourceServiceSaleId <= 0
            || $nodeType <= 0
            || $nodeId <= 0
        ) {
            return [];
        }

        $pendingSale = Database::select(
            'MAX(id) AS id',
            Database::get_main_table(self::TABLE_SERVICES_SALE),
            [
                'WHERE' => [
                    'buyer_id = ? AND service_id = ? AND upgrade_from_sale_id = ? AND node_type = ? AND node_id = ? AND status = ?' => [
                        $buyerId,
                        $targetServiceId,
                        $sourceServiceSaleId,
                        $nodeType,
                        $nodeId,
                        self::SERVICE_STATUS_PENDING,
                    ],
                ],
            ],
            'first'
        );

        if (empty($pendingSale['id'])) {
            return [];
        }

        $serviceSale = $this->getServiceSale((int) $pendingSale['id']);
        if (empty($serviceSale)) {
            return [];
        }

        $dateEnd = trim((string) ($serviceSale['date_end'] ?? ''));
        if ('' !== $dateEnd && strtotime($dateEnd) < time()) {
            return [];
        }

        return $serviceSale;
    }

    public function wasLastServiceSaleReused(): bool
    {
        return $this->lastServiceSaleWasReused;
    }

    /**
     * The coupon id actually applied by the last registerSale(), registerServiceSale() or
     * registerSubscriptionSale() call. Callers must use this (not the coupon id they submitted) to
     * decide whether to record a coupon-sale association: a submitted coupon is not necessarily the
     * one applied, if its usage limit was reached by a concurrent sale in the meantime.
     */
    public function getLastAppliedCouponId(): ?int
    {
        return $this->lastAppliedCouponId;
    }

    /**
     * List services sales.
     *
     * @param int    $buyerId    buyer id
     * @param int    $status     status
     * @param int    $nodeType   The node Type ( User = 1 , Course = 2 , Session = 3 )
     * @param int    $nodeId     the nodeId
     * @param int    $first      Pagination offset
     * @param int    $pageSize   Pagination page size. 0 means no pagination
     * @param string $typeResult Optional. 'all' or 'count'
     *
     * @return array|int The sale list, or the total row count when $typeResult is 'count'
     */
    public function getServiceSales(
        int $buyerId = 0,
        int $status = 0,
        int $nodeType = 0,
        int $nodeId = 0,
        int $first = 0,
        int $pageSize = 0,
        string $typeResult = 'all'
    ): array|int {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $servicesSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);

        $defaultOrder = 'id DESC';
        $whereParts = [];
        $whereValues = [];

        if ($buyerId > 0) {
            $whereParts[] = 'ss.buyer_id = ?';
            $whereValues[] = $buyerId;
        }

        if (func_num_args() >= 2) {
            $whereParts[] = 'ss.status = ?';
            $whereValues[] = $status;
        }

        if ($nodeType > 0 && $nodeId > 0) {
            $whereParts[] = 'ss.node_type = ?';
            $whereValues[] = $nodeType;
            $whereParts[] = 'ss.node_id = ?';
            $whereValues[] = $nodeId;
        }

        $conditions = [];

        if (!empty($whereParts)) {
            $conditions['WHERE'] = [
                implode(' AND ', $whereParts) => $whereValues,
            ];
        }

        $conditions['ORDER'] = $defaultOrder;

        if ($pageSize > 0) {
            $conditions['LIMIT'] = "$first, $pageSize";
        }

        $innerJoins = "INNER JOIN $servicesTable s ON ss.service_id = s.id";

        if ('count' === $typeResult) {
            $countConditions = $conditions;
            unset($countConditions['ORDER']);

            return Database::select(
                'DISTINCT ss.id',
                "$servicesSaleTable ss $innerJoins",
                $countConditions,
                'count'
            );
        }

        $return = Database::select(
            'DISTINCT ss.id',
            "$servicesSaleTable ss $innerJoins",
            $conditions
        );

        $list = [];
        foreach ($return as $service) {
            $list[] = $this->getServiceSale((int) $service['id']);
        }

        return $list;
    }

    /**
     * @param int $id service sale id
     *
     * @return array
     */
    public function getServiceSale(int $id)
    {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $servicesSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);

        if (empty($id)) {
            return [];
        }

        $conditions = ['WHERE' => ['ss.id = ?' => $id]];
        $innerJoins = "INNER JOIN $servicesTable s ON ss.service_id = s.id ";

        $servicesSale = Database::select(
            'ss.*, s.name, s.description, s.price as service_price, s.duration_days, s.renewable, s.total_charges, s.allow_trial, s.trial_period, s.trial_frequency, s.trial_total_charges, s.max_subscribers, s.subscription_behavior_json, s.stripe_price_id, s.upsale_from_id, s.applies_to, s.owner_id, s.active, s.visibility, s.image',
            "$servicesSaleTable ss $innerJoins",
            $conditions,
            'first'
        );

        if (empty($servicesSale)) {
            return [];
        }

        $currency = $this->getCurrency((int) ($servicesSale['currency_id'] ?? 0));
        if (empty($currency) || empty($currency['iso_code'])) {
            $currency = $this->getSelectedCurrency();
        }
        $isoCode = (string) ($currency['iso_code'] ?? '');

        $owner = api_get_user_info($servicesSale['owner_id']);
        $buyer = api_get_user_info($servicesSale['buyer_id']);

        $servicesSale['service']['id'] = $servicesSale['service_id'];
        $servicesSale['service']['name'] = $servicesSale['name'];
        $servicesSale['service']['description'] = $servicesSale['description'];
        $servicesSale['service']['price'] = $servicesSale['service_price'];
        $servicesSale['service']['currency'] = $isoCode;

        $servicesSale['service']['total_price'] = $this->getPriceWithCurrencyFromIsoCode(
            (float) $servicesSale['price'],
            $isoCode
        );

        $servicesSale['service']['duration_days'] = $servicesSale['duration_days'];
        $servicesSale['service']['renewable'] = (int) ($servicesSale['renewable'] ?? 0);
        $servicesSale['service']['total_charges'] = (int) ($servicesSale['total_charges'] ?? 0);
        $servicesSale['service']['allow_trial'] = (int) ($servicesSale['allow_trial'] ?? 0);
        $servicesSale['service']['trial_period'] = $servicesSale['trial_period'] ?? '';
        $servicesSale['service']['trial_frequency'] = (int) ($servicesSale['trial_frequency'] ?? 0);
        $servicesSale['service']['trial_total_charges'] = (int) ($servicesSale['trial_total_charges'] ?? 0);
        $servicesSale['service']['max_subscribers'] = (int) ($servicesSale['max_subscribers'] ?? 0);
        $servicesSale['service']['subscription_behavior_json'] = $servicesSale['subscription_behavior_json'] ?? '';
        $servicesSale['service']['stripe_price_id'] = $servicesSale['stripe_price_id'] ?? '';
        $servicesSale['service']['upsale_from_id'] = isset($servicesSale['upsale_from_id']) ? (int) $servicesSale['upsale_from_id'] : null;
        $servicesSale['service']['applies_to'] = $servicesSale['applies_to'];
        $servicesSale['service']['owner']['id'] = $servicesSale['owner_id'];
        $servicesSale['service']['owner']['name'] = api_get_person_name($owner['firstname'], $owner['lastname']);
        $servicesSale['service']['active'] = (int) ($servicesSale['active'] ?? 1);
        $servicesSale['service']['visibility'] = $servicesSale['visibility'];
        $servicesSale['service']['image'] = $this->getServiceImageUrl($servicesSale['image'] ?? null);
        $servicesSale['service']['date_start'] = $servicesSale['date_start'];
        $servicesSale['service']['date_end'] = $servicesSale['date_end'];
        $servicesSale['item'] = $this->getService($servicesSale['service_id']);
        $servicesSale['buyer']['id'] = $buyer['user_id'];
        $servicesSale['buyer']['name'] = api_get_person_name($buyer['firstname'], $buyer['lastname']);
        $servicesSale['buyer']['username'] = $buyer['username'];
        $servicesSale['buyer']['email'] = $buyer['email'];

        return $servicesSale;
    }

    /**
     * Build the price/tax summary for a service sale confirmation screen from the
     * VAT already resolved for this buyer (resolveSaleVat(), stored on the sale
     * itself), instead of recomputing it from the service's flat/global tax
     * settings, which know nothing about the buyer's declared country.
     */
    public function buildServiceSaleVatSummary(array $serviceSale): array
    {
        $isoCode = (string) ($serviceSale['service']['currency'] ?? '');
        $totalPrice = (float) ($serviceSale['price'] ?? 0);
        $priceWithoutTax = null !== ($serviceSale['price_without_tax'] ?? null)
            ? (float) $serviceSale['price_without_tax']
            : $totalPrice;
        $taxPerc = $serviceSale['tax_perc'] ?? null;
        $taxAmount = (float) ($serviceSale['tax_amount'] ?? 0);
        $discountAmount = (float) ($serviceSale['discount_amount'] ?? 0);
        $upgradeCreditAmount = (float) ($serviceSale['upgrade_credit_amount'] ?? 0);
        $recurringAmount = (float) ($serviceSale['recurring_amount'] ?? 0);
        $upgradeFromSaleId = (int) ($serviceSale['upgrade_from_sale_id'] ?? 0);
        $globalParameters = $this->getGlobalParameters();

        $sourceSale = $upgradeFromSaleId > 0 ? $this->getServiceSale($upgradeFromSaleId) : [];
        $targetPriceWithoutTax = $priceWithoutTax + $upgradeCreditAmount;

        return [
            'price_formatted' => $this->getPriceWithCurrencyFromIsoCode($priceWithoutTax, $isoCode),
            'tax_enable' => null !== $taxPerc,
            'tax_name' => (string) ($globalParameters['tax_name'] ?? ''),
            'tax_perc_show' => $taxPerc,
            'tax_amount_formatted' => $this->getPriceWithCurrencyFromIsoCode($taxAmount, $isoCode),
            'total_price_formatted' => $this->getPriceWithCurrencyFromIsoCode($totalPrice, $isoCode),
            'has_coupon' => $discountAmount > 0,
            'discount_amount_formatted' => $discountAmount > 0
                ? $this->getPriceWithCurrencyFromIsoCode($discountAmount, $isoCode)
                : null,
            'is_upgrade' => $upgradeFromSaleId > 0,
            'upgrade_source_service_name' => (string) ($sourceSale['service']['name'] ?? ''),
            'upgrade_credit_amount_formatted' => $upgradeCreditAmount > 0
                ? $this->getPriceWithCurrencyFromIsoCode($upgradeCreditAmount, $isoCode)
                : null,
            'upgrade_target_price_formatted' => $upgradeFromSaleId > 0
                ? $this->getPriceWithCurrencyFromIsoCode($targetPriceWithoutTax, $isoCode)
                : null,
            'recurring_amount_formatted' => $recurringAmount > 0
                ? $this->getPriceWithCurrencyFromIsoCode($recurringAmount, $isoCode)
                : null,
        ];
    }

    public function updateServiceSaleGatewayData(int $serviceSaleId, array $gatewayData): bool
    {
        if ($serviceSaleId <= 0) {
            return false;
        }

        $allowedFields = [
            'recurring_gateway',
            'gateway_customer_id',
            'gateway_checkout_session_id',
            'gateway_subscription_id',
            'gateway_last_event_id',
            'gateway_transaction_id',
            'recurring_profile_id',
            'recurring_payment',
            'next_charge_date',
            'cancelled_at',
            'date_end',
            'date_start',
            'status',
        ];

        $values = [];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $gatewayData)) {
                $values[$field] = $gatewayData[$field];
            }
        }

        if ([] === $values) {
            return false;
        }

        return false !== Database::update(
            Database::get_main_table(self::TABLE_SERVICES_SALE),
            $values,
            ['id = ?' => $serviceSaleId]
        );
    }

    public function getServiceSaleFromGatewayCheckoutSessionId(string $checkoutSessionId): array
    {
        $checkoutSessionId = trim($checkoutSessionId);
        if ('' === $checkoutSessionId) {
            return [];
        }

        $result = Database::select(
            '*',
            Database::get_main_table(self::TABLE_SERVICES_SALE),
            [
                'where' => [
                    'gateway_checkout_session_id = ?' => $checkoutSessionId,
                ],
            ],
            'first'
        );

        return is_array($result) ? $result : [];
    }

    public function getServiceSaleFromGatewaySubscriptionId(string $subscriptionId): array
    {
        $subscriptionId = trim($subscriptionId);
        if ('' === $subscriptionId) {
            return [];
        }

        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);
        $result = Database::select(
            '*',
            $serviceSaleTable,
            [
                'where' => [
                    'gateway_subscription_id = ?' => $subscriptionId,
                ],
            ],
            'first'
        );

        if (is_array($result) && !empty($result)) {
            return $result;
        }

        $result = Database::select(
            '*',
            $serviceSaleTable,
            [
                'where' => [
                    'recurring_profile_id = ?' => $subscriptionId,
                ],
            ],
            'first'
        );

        if (is_array($result) && !empty($result)) {
            return $result;
        }

        if (!$this->hasPluginTable(self::TABLE_AUDIT)) {
            return [];
        }

        $auditEntry = Database::select(
            'object_id',
            Database::get_main_table(self::TABLE_AUDIT),
            [
                'where' => [
                    'object_type = ? AND data_json LIKE ?' => [
                        self::AUDIT_OBJECT_SERVICE_SALE,
                        '%"subscription_id":"'.$subscriptionId.'"%',
                    ],
                ],
                'order' => 'id DESC',
            ],
            'first'
        );

        $serviceSaleId = (int) ($auditEntry['object_id'] ?? 0);
        if ($serviceSaleId <= 0) {
            return [];
        }

        $serviceSale = $this->getServiceSale($serviceSaleId);
        if (empty($serviceSale)) {
            return [];
        }

        $this->updateServiceSaleGatewayData($serviceSaleId, [
            'recurring_gateway' => 'stripe',
            'gateway_subscription_id' => $subscriptionId,
            'recurring_profile_id' => $subscriptionId,
        ]);

        return $this->getServiceSale($serviceSaleId);
    }

    public function wasGatewayEventProcessed(int $serviceSaleId, string $eventId): bool
    {
        if ($serviceSaleId <= 0 || '' === trim($eventId)) {
            return false;
        }

        $value = Database::select(
            'id',
            Database::get_main_table(self::TABLE_SERVICES_SALE),
            [
                'where' => [
                    'id = ? AND gateway_last_event_id = ?' => [$serviceSaleId, $eventId],
                ],
            ],
            'first'
        );

        return !empty($value);
    }

    public function markGatewayEventProcessed(int $serviceSaleId, string $eventId): bool
    {
        if ($serviceSaleId <= 0 || '' === trim($eventId)) {
            return false;
        }

        return false !== Database::update(
            Database::get_main_table(self::TABLE_SERVICES_SALE),
            ['gateway_last_event_id' => $eventId],
            ['id = ?' => $serviceSaleId]
        );
    }

    public function completeStripeRecurringServiceSale(int $serviceSaleId, ?string $subscriptionId = null, ?string $customerId = null, ?string $nextChargeDate = null): bool
    {
        if ($serviceSaleId <= 0) {
            return false;
        }

        $currentServiceSale = $this->getServiceSale($serviceSaleId);
        if (empty($currentServiceSale)) {
            return false;
        }

        $existingSubscriptionId = trim((string) (
            $currentServiceSale['gateway_subscription_id']
            ?? $currentServiceSale['recurring_profile_id']
            ?? ''
        ));
        $normalizedSubscriptionId = trim((string) $subscriptionId);
        $renewalWasAlreadyEnabled = self::SERVICE_RECURRING_PAYMENT_ENABLED
            === (int) ($currentServiceSale['recurring_payment'] ?? self::SERVICE_RECURRING_PAYMENT_DISABLED)
            && ('' === $normalizedSubscriptionId || $normalizedSubscriptionId === $existingSubscriptionId);

        $metadata = [
            'recurring_gateway' => 'stripe',
            'recurring_payment' => self::SERVICE_RECURRING_PAYMENT_ENABLED,
        ];

        if (null !== $subscriptionId && '' !== trim($subscriptionId)) {
            $metadata['gateway_subscription_id'] = $subscriptionId;
            $metadata['recurring_profile_id'] = $subscriptionId;
        }

        if (null !== $customerId && '' !== trim($customerId)) {
            $metadata['gateway_customer_id'] = $customerId;
        }

        if (null !== $nextChargeDate && '' !== trim($nextChargeDate)) {
            $metadata['next_charge_date'] = $nextChargeDate;
        }

        if (!$this->updateServiceSaleGatewayData($serviceSaleId, $metadata)) {
            return false;
        }

        if (!$renewalWasAlreadyEnabled) {
            $this->recordAudit(
                self::AUDIT_ACTION_RENEWAL_ENABLED,
                self::AUDIT_OBJECT_SERVICE_SALE,
                $serviceSaleId,
                [
                    'gateway' => 'stripe',
                    'subscription_id' => $subscriptionId,
                    'next_charge_date' => $nextChargeDate,
                ],
                null,
                self::AUDIT_SOURCE_GATEWAY
            );
        }

        return $this->completeServiceSale(
            $serviceSaleId,
            self::AUDIT_SOURCE_GATEWAY,
            null,
            [
                'gateway' => 'stripe',
                'subscription_id' => $subscriptionId,
            ]
        );
    }

    /**
     * Return a user-facing recurring payment status label.
     */
    public function getRecurringPaymentStatusLabel(int $status): string
    {
        return match ($status) {
            self::SERVICE_RECURRING_PAYMENT_ENABLED => $this->get_lang('RecurringPaymentEnabled'),
            self::SERVICE_RECURRING_PAYMENT_SUSPENDED => $this->get_lang('RecurringPaymentSuspended'),
            self::SERVICE_RECURRING_PAYMENT_CANCELLED => $this->get_lang('RecurringPaymentCancelled'),
            default => $this->get_lang('RecurringPaymentDisabled'),
        };
    }

    /**
     * Update service sale status to cancelled.
     */
    public function cancelServiceSale(
        int $serviceSaleId,
        string $auditSource = '',
        ?int $subjectUserId = null,
        array $auditData = []
    ): bool {
        $serviceSale = $this->getServiceSale($serviceSaleId);

        if (empty($serviceSale)) {
            return false;
        }

        $previousStatus = (int) ($serviceSale['status'] ?? self::SERVICE_STATUS_PENDING);
        if (self::SERVICE_STATUS_CANCELLED === $previousStatus) {
            return true;
        }

        // A completed (paid) sale is not cancelled by a status flip: its benefits would stay granted.
        if (self::SERVICE_STATUS_COMPLETED === $previousStatus) {
            return false;
        }

        if (!$this->updateServiceSaleStatus($serviceSaleId, self::SERVICE_STATUS_CANCELLED)) {
            return false;
        }

        $this->recordAudit(
            self::AUDIT_ACTION_SERVICE_SALE_CANCELLED,
            self::AUDIT_OBJECT_SERVICE_SALE,
            $serviceSaleId,
            array_merge(
                [
                    'service_id' => (int) ($serviceSale['service_id'] ?? 0),
                    'previous_status' => $previousStatus,
                    'new_status' => self::SERVICE_STATUS_CANCELLED,
                ],
                $auditData
            ),
            $subjectUserId,
            $auditSource
        );

        return true;
    }

    /**
     * Complete service sale process. Update service sale status to completed.
     */
    public function completeServiceSale(
        int $serviceSaleId,
        string $auditSource = '',
        ?int $subjectUserId = null,
        array $auditData = []
    ): bool {
        return $this->withSaleLock(
            'bc_service_sale_'.$serviceSaleId,
            function () use ($serviceSaleId, $auditSource, $subjectUserId, $auditData): bool {
                return $this->completeLockedServiceSale($serviceSaleId, $auditSource, $subjectUserId, $auditData);
            }
        );
    }

    private function completeLockedServiceSale(
        int $serviceSaleId,
        string $auditSource,
        ?int $subjectUserId,
        array $auditData
    ): bool {
        $this->lastServiceSaleError = '';
        $serviceSale = $this->getServiceSale($serviceSaleId);

        if (empty($serviceSale)) {
            $this->lastServiceSaleError = $this->get_lang('ServiceSaleNotFound');

            return false;
        }

        $previousStatus = (int) ($serviceSale['status'] ?? self::SERVICE_STATUS_PENDING);
        $isUpgrade = (int) ($serviceSale['upgrade_from_sale_id'] ?? 0) > 0;
        $upgradeAlreadyCompleted = !empty($serviceSale['upgrade_completed_at']);

        if (self::SERVICE_STATUS_COMPLETED === $previousStatus
            && (!$isUpgrade || $upgradeAlreadyCompleted)
        ) {
            return true;
        }

        if ($isUpgrade) {
            if (!$this->finalizeServiceUpgrade($serviceSaleId, $serviceSale)) {
                return false;
            }
        } elseif (!$this->updateServiceSaleStatus($serviceSaleId, self::SERVICE_STATUS_COMPLETED)) {
            return false;
        }

        if ('true' === $this->get('invoicing_enable')) {
            $this->setInvoice($serviceSaleId, 1);
        }

        $this->applyServiceBenefitsFromSale($serviceSaleId);

        if ($isUpgrade) {
            $buyerId = (int) ($serviceSale['buyer']['id'] ?? $serviceSale['buyer_id'] ?? 0);
            $sourceSaleId = (int) ($serviceSale['upgrade_from_sale_id'] ?? 0);
            $this->refreshAllBenefitPayloadsFromSales($buyerId);

            $upgradeAuditData = array_merge(
                [
                    'source_sale_id' => $sourceSaleId,
                    'source_service_id' => (int) ($serviceSale['service']['upsale_from_id'] ?? 0),
                    'target_service_id' => (int) ($serviceSale['service_id'] ?? 0),
                    'upgrade_credit_amount' => (float) ($serviceSale['upgrade_credit_amount'] ?? 0),
                ],
                $auditData
            );

            $this->recordAudit(
                self::AUDIT_ACTION_SERVICE_UPGRADE_COMPLETED,
                self::AUDIT_OBJECT_SERVICE_SALE,
                $serviceSaleId,
                $upgradeAuditData,
                $subjectUserId,
                $auditSource
            );

            if ($sourceSaleId > 0) {
                $this->recordAudit(
                    self::AUDIT_ACTION_SERVICE_REPLACED_BY_UPGRADE,
                    self::AUDIT_OBJECT_SERVICE_SALE,
                    $sourceSaleId,
                    [
                        'target_sale_id' => $serviceSaleId,
                        'target_service_id' => (int) ($serviceSale['service_id'] ?? 0),
                    ],
                    $subjectUserId,
                    $auditSource
                );
            }
        } else {
            $this->recordAudit(
                self::AUDIT_ACTION_SERVICE_SALE_COMPLETED,
                self::AUDIT_OBJECT_SERVICE_SALE,
                $serviceSaleId,
                array_merge(
                    [
                        'service_id' => (int) ($serviceSale['service_id'] ?? 0),
                        'payment_type' => (int) ($serviceSale['payment_type'] ?? 0),
                        'previous_status' => $previousStatus,
                        'new_status' => self::SERVICE_STATUS_COMPLETED,
                    ],
                    $auditData
                ),
                $subjectUserId,
                $auditSource
            );
        }

        return true;
    }

    private function finalizeServiceUpgrade(int $newServiceSaleId, array $newServiceSale): bool
    {
        $sourceServiceSaleId = (int) ($newServiceSale['upgrade_from_sale_id'] ?? 0);
        if ($sourceServiceSaleId <= 0) {
            return true;
        }

        $sourceServiceSale = $this->getServiceSale($sourceServiceSaleId);
        if (empty($sourceServiceSale)) {
            $this->lastServiceSaleError = $this->get_lang('UpgradeSourceNoLongerAvailable');

            return false;
        }

        $newBuyerId = (int) ($newServiceSale['buyer']['id'] ?? $newServiceSale['buyer_id'] ?? 0);
        $sourceBuyerId = (int) ($sourceServiceSale['buyer']['id'] ?? $sourceServiceSale['buyer_id'] ?? 0);
        $sourceServiceId = (int) ($sourceServiceSale['service_id'] ?? $sourceServiceSale['service']['id'] ?? 0);
        $targetServiceId = (int) ($newServiceSale['service_id'] ?? $newServiceSale['service']['id'] ?? 0);
        $targetSourceServiceId = (int) ($newServiceSale['service']['upsale_from_id'] ?? 0);
        $alreadyUpgradedTo = (int) ($sourceServiceSale['upgraded_to_sale_id'] ?? 0);

        if ($newBuyerId <= 0
            || $newBuyerId !== $sourceBuyerId
            || $sourceServiceId <= 0
            || $sourceServiceId !== $targetSourceServiceId
            || $targetServiceId <= 0
            || ($alreadyUpgradedTo > 0 && $alreadyUpgradedTo !== $newServiceSaleId)
        ) {
            $this->lastServiceSaleError = $this->get_lang('UpgradeSourceNoLongerAvailable');

            return false;
        }

        if ($alreadyUpgradedTo === $newServiceSaleId && !empty($newServiceSale['upgrade_completed_at'])) {
            return true;
        }

        if (self::SERVICE_STATUS_COMPLETED !== (int) ($sourceServiceSale['status'] ?? self::SERVICE_STATUS_PENDING)
            || strtotime((string) ($sourceServiceSale['date_end'] ?? '')) < time()
        ) {
            $this->lastServiceSaleError = $this->get_lang('UpgradeSourceNoLongerAvailable');

            return false;
        }

        $recurringTransition = $this->transitionRecurringProfileForUpgrade(
            $sourceServiceSale,
            $newServiceSale
        );

        if (false === $recurringTransition) {
            $this->lastServiceSaleError = $this->get_lang('UpgradeRecurringTransitionFailed');

            return false;
        }

        $now = api_get_utc_datetime();
        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);
        $connection = Database::getManager()->getConnection();

        try {
            $connection->beginTransaction();

            $newServiceSaleForMigration = array_merge($newServiceSale, $recurringTransition);

            if (!$this->migrateSubscriptionCoursesForUpgrade(
                $sourceServiceSale,
                $newServiceSaleForMigration,
                $now
            )) {
                throw new RuntimeException('Could not migrate BuyCourses course subscriptions.');
            }

            $newSaleValues = [
                'status' => self::SERVICE_STATUS_COMPLETED,
                'upgrade_completed_at' => $now,
            ];

            foreach ($recurringTransition as $field => $value) {
                $newSaleValues[$field] = $value;
            }

            if (false === Database::update(
                $serviceSaleTable,
                $newSaleValues,
                ['id = ?' => $newServiceSaleId]
            )) {
                throw new RuntimeException('Could not complete the upgraded service sale.');
            }

            $sourceSaleValues = [
                'status' => self::SERVICE_STATUS_CANCELLED,
                'date_end' => $now,
                'cancelled_at' => $now,
                'upgraded_to_sale_id' => $newServiceSaleId,
            ];

            if ([] !== $recurringTransition) {
                $sourceSaleValues['recurring_payment'] = self::SERVICE_RECURRING_PAYMENT_CANCELLED;
                $sourceSaleValues['recurring_profile_id'] = null;
                $sourceSaleValues['gateway_subscription_id'] = null;
                $sourceSaleValues['next_charge_date'] = null;
            }

            if (false === Database::update(
                $serviceSaleTable,
                $sourceSaleValues,
                ['id = ?' => $sourceServiceSaleId]
            )) {
                throw new RuntimeException('Could not close the previous service sale.');
            }

            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->getTransactionNestingLevel() > 0) {
                $connection->rollBack();
            }

            error_log(
                '[BuyCourses][Upgrade] Upgrade completion failed. new_sale_id='.
                $newServiceSaleId.
                ' source_sale_id='.
                $sourceServiceSaleId.
                ' error='.
                $exception->getMessage()
            );
            $this->lastServiceSaleError = $this->get_lang('UpgradeCouldNotBeCompleted');

            return false;
        }

        return true;
    }

    private function transitionRecurringProfileForUpgrade(array $sourceServiceSale, array $newServiceSale): array|false
    {
        $profileId = trim((string) (
            $sourceServiceSale['gateway_subscription_id']
            ?? $sourceServiceSale['recurring_profile_id']
            ?? ''
        ));
        $isRecurring = self::SERVICE_RECURRING_PAYMENT_ENABLED
            === (int) ($sourceServiceSale['recurring_payment'] ?? self::SERVICE_RECURRING_PAYMENT_DISABLED)
            && '' !== $profileId;

        if (!$isRecurring) {
            return [];
        }

        $gateway = strtolower(trim((string) ($sourceServiceSale['recurring_gateway'] ?? '')));

        try {
            return match ($gateway) {
                'stripe' => $this->transitionStripeRecurringProfileForUpgrade(
                    $profileId,
                    $sourceServiceSale,
                    $newServiceSale
                ),
                'paypal' => $this->transitionPayPalRecurringProfileForUpgrade(
                    $profileId,
                    $sourceServiceSale,
                    $newServiceSale
                ),
                default => false,
            };
        } catch (Throwable $exception) {
            error_log(
                '[BuyCourses][Upgrade] Recurring profile transition failed. gateway='.
                $gateway.
                ' source_sale_id='.
                (int) ($sourceServiceSale['id'] ?? 0).
                ' error='.
                $exception->getMessage()
            );

            return false;
        }
    }

    private function transitionStripeRecurringProfileForUpgrade(
        string $subscriptionId,
        array $sourceServiceSale,
        array $newServiceSale
    ): array|false {
        $stripeParams = $this->getStripeParams();
        $secretKey = trim((string) ($stripeParams['secret_key'] ?? ''));
        $targetService = $newServiceSale['service'] ?? [];
        $recurringAmount = (float) ($newServiceSale['recurring_amount'] ?? 0);
        $currency = $this->getCurrency((int) ($newServiceSale['currency_id'] ?? 0));
        $currencyCode = strtolower(trim((string) ($currency['iso_code'] ?? '')));

        if ('' === $secretKey || $recurringAmount <= 0 || '' === $currencyCode) {
            return false;
        }

        Stripe::setApiKey($secretKey);
        Stripe::setAppInfo('ChamiloBuyCoursesPlugin');

        $subscription = Subscription::retrieve($subscriptionId);
        $subscriptionItem = $subscription->items->data[0] ?? null;
        if (null === $subscriptionItem || empty($subscriptionItem->id)) {
            return false;
        }

        $priceId = trim((string) ($targetService['stripe_price_id'] ?? ''));
        if ('' === $priceId) {
            $product = Product::create([
                'name' => (string) ($targetService['name'] ?? 'BuyCourses service'),
                'metadata' => [
                    'source' => 'BuyCourses',
                    'service_id' => (string) ($newServiceSale['service_id'] ?? 0),
                ],
            ]);
            $interval = $this->getStripeRecurringInterval((int) ($targetService['duration_days'] ?? 0));
            $price = Price::create([
                'unit_amount' => (int) round($recurringAmount * 100),
                'currency' => $currencyCode,
                'product' => (string) $product->id,
                'recurring' => $interval,
                'metadata' => [
                    'source' => 'BuyCourses',
                    'service_id' => (string) ($newServiceSale['service_id'] ?? 0),
                ],
            ]);
            $priceId = (string) $price->id;
        }

        $subscription = Subscription::update($subscriptionId, [
            'items' => [[
                'id' => (string) $subscriptionItem->id,
                'price' => $priceId,
            ]],
            'proration_behavior' => 'none',
            'metadata' => [
                'source' => 'BuyCourses',
                'sale_type' => 'service',
                'service_sale_id' => (string) ($newServiceSale['id'] ?? 0),
                'service_id' => (string) ($newServiceSale['service_id'] ?? 0),
                'buyer_id' => (string) ($newServiceSale['buyer']['id'] ?? $newServiceSale['buyer_id'] ?? 0),
            ],
        ]);

        $nextChargeDate = !empty($subscription->current_period_end)
            ? gmdate('Y-m-d H:i:s', (int) $subscription->current_period_end)
            : (string) ($sourceServiceSale['date_end'] ?? '');

        return [
            'recurring_gateway' => 'stripe',
            'recurring_payment' => self::SERVICE_RECURRING_PAYMENT_ENABLED,
            'recurring_profile_id' => $subscriptionId,
            'gateway_subscription_id' => $subscriptionId,
            'gateway_customer_id' => (string) ($subscription->customer ?? $sourceServiceSale['gateway_customer_id'] ?? ''),
            'next_charge_date' => $nextChargeDate,
            'date_end' => $nextChargeDate,
        ];
    }

    private function transitionPayPalRecurringProfileForUpgrade(
        string $profileId,
        array $sourceServiceSale,
        array $newServiceSale
    ): array|false {
        $paypalParams = $this->getPaypalParams();
        $paypalUsername = trim((string) ($paypalParams['username'] ?? ''));
        $paypalPassword = trim((string) ($paypalParams['password'] ?? ''));
        $paypalSignature = trim((string) ($paypalParams['signature'] ?? ''));
        $isSandbox = 1 === (int) ($paypalParams['sandbox'] ?? 0);
        $recurringAmount = (float) ($newServiceSale['recurring_amount'] ?? 0);
        $currency = $this->getCurrency((int) ($newServiceSale['currency_id'] ?? 0));
        $currencyCode = strtoupper(trim((string) ($currency['iso_code'] ?? '')));

        $sourceDuration = (int) ($sourceServiceSale['service']['duration_days'] ?? $sourceServiceSale['duration_days'] ?? 0);
        $targetDuration = (int) ($newServiceSale['service']['duration_days'] ?? 0);
        $sourceCurrency = $this->getCurrency((int) ($sourceServiceSale['currency_id'] ?? 0));
        $sourceCurrencyCode = strtoupper(trim((string) ($sourceCurrency['iso_code'] ?? '')));

        if ('' === $paypalUsername
            || '' === $paypalPassword
            || '' === $paypalSignature
            || $recurringAmount <= 0
            || '' === $currencyCode
            || $sourceDuration <= 0
            || $sourceDuration !== $targetDuration
            || '' === $sourceCurrencyCode
            || $sourceCurrencyCode !== $currencyCode
        ) {
            return false;
        }

        require_once __DIR__.'/paypalfunctions.php';

        global $API_Endpoint, $API_UserName, $API_Password, $API_Signature;
        $API_UserName = $paypalUsername;
        $API_Password = $paypalPassword;
        $API_Signature = $paypalSignature;
        $API_Endpoint = $isSandbox
            ? 'https://api-3t.sandbox.paypal.com/nvp'
            : 'https://api-3t.paypal.com/nvp';

        $response = UpdateRecurringPaymentsProfile(
            $profileId,
            $recurringAmount,
            $currencyCode,
            (string) ($newServiceSale['service']['name'] ?? 'BuyCourses service')
        );
        $ack = strtoupper((string) ($response['ACK'] ?? ''));

        if (!in_array($ack, ['SUCCESS', 'SUCCESSWITHWARNING'], true)) {
            error_log(
                '[BuyCourses][Upgrade] PayPal recurring profile update failed. profile_id='.
                $profileId.
                ' code='.
                (string) ($response['L_ERRORCODE0'] ?? 'unknown').
                ' message='.
                (string) ($response['L_LONGMESSAGE0'] ?? 'unknown')
            );

            return false;
        }

        $nextChargeDate = (string) ($sourceServiceSale['date_end'] ?? '');

        return [
            'recurring_gateway' => 'paypal',
            'recurring_payment' => self::SERVICE_RECURRING_PAYMENT_ENABLED,
            'recurring_profile_id' => $profileId,
            'gateway_subscription_id' => $profileId,
            'next_charge_date' => $nextChargeDate,
            'date_end' => $nextChargeDate,
        ];
    }

    private function getStripeRecurringInterval(int $durationDays): array
    {
        $durationDays = max(1, $durationDays);

        if ($durationDays >= 360) {
            return [
                'interval' => 'year',
                'interval_count' => max(1, (int) round($durationDays / 365)),
            ];
        }

        if ($durationDays >= 28) {
            return [
                'interval' => 'month',
                'interval_count' => max(1, (int) round($durationDays / 30)),
            ];
        }

        if ($durationDays >= 7) {
            return [
                'interval' => 'week',
                'interval_count' => max(1, (int) round($durationDays / 7)),
            ];
        }

        return [
            'interval' => 'day',
            'interval_count' => $durationDays,
        ];
    }

    private function migrateSubscriptionCoursesForUpgrade(
        array $sourceServiceSale,
        array $newServiceSale,
        string $upgradedAt
    ): bool {
        if (!$this->hasSubscriptionCourseInfrastructure()) {
            return true;
        }

        $sourceServiceSaleId = (int) ($sourceServiceSale['id'] ?? 0);
        $newServiceSaleId = (int) ($newServiceSale['id'] ?? 0);
        $newServiceId = (int) ($newServiceSale['service_id'] ?? $newServiceSale['service']['id'] ?? 0);
        if ($sourceServiceSaleId <= 0 || $newServiceSaleId <= 0 || $newServiceId <= 0) {
            return false;
        }

        $table = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);
        $rows = Database::select(
            '*',
            $table,
            [
                'where' => [
                    'service_sale_id = ?' => $sourceServiceSaleId,
                ],
            ]
        );
        $benefits = $this->getServiceCourseCreationBenefitValues($newServiceId);
        $aiFeatures = $this->normalizeAiCourseFeatures($benefits['aiFeatures'] ?? []);

        foreach ($rows as $row) {
            $rowId = (int) ($row['id'] ?? 0);
            $courseId = (int) ($row['course_id'] ?? 0);
            if ($rowId <= 0 || $courseId <= 0) {
                continue;
            }

            $context = json_decode((string) ($row['context_json'] ?? ''), true);
            if (!is_array($context)) {
                $context = [];
            }

            $context = array_merge($context, [
                'service_sale_id' => $newServiceSaleId,
                'service_id' => $newServiceId,
                'service_name' => (string) ($newServiceSale['service']['name'] ?? ''),
                'date_start' => (string) ($newServiceSale['date_start'] ?? ''),
                'date_end' => (string) ($newServiceSale['date_end'] ?? ''),
                'recurring_profile_id' => (string) (
                    $newServiceSale['recurring_profile_id']
                    ?? $sourceServiceSale['recurring_profile_id']
                    ?? ''
                ),
                'max_courses_with_benefits' => max(0, (int) ($benefits['maxCourses'] ?? 0)),
                'hosting_limit' => max(0, (int) ($benefits['hostingLimit'] ?? 0)),
                'document_quota_mb' => max(0, (int) ($benefits['documentQuotaMb'] ?? 0)),
                'ai_features' => $aiFeatures,
                'status' => 'active',
                'upgraded_from_service_sale_id' => $sourceServiceSaleId,
                'upgraded_at' => $upgradedAt,
            ]);

            if (false === Database::update(
                $table,
                [
                    'service_sale_id' => $newServiceSaleId,
                    'service_id' => $newServiceId,
                    'status' => 'active',
                    'context_json' => json_encode(
                        $context,
                        \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES
                    ),
                    'updated_at' => $upgradedAt,
                    'last_action' => 'upgraded',
                ],
                ['id = ?' => $rowId]
            )) {
                return false;
            }

            $this->applyAiCourseFeatureSettingsToCourse($courseId, $aiFeatures);
        }

        return true;
    }

    /**
     * Lists current service details.
     *
     * @param mixed $appliesTo
     *
     * @return array|int
     */
    public function getCatalogServiceList(
        int $start,
        int $end,
        ?string $name = null,
        int $min = 0,
        int $max = 0,
        $appliesTo = '',
        string $typeResult = 'all',
        ?string $billingCycle = null
    ) {
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $qb->from($servicesTable, 's')
            ->innerJoin('s', $userTable, 'u', 's.owner_id = u.id')
            ->where('s.active = 1')
            ->andWhere('s.visibility <> 0')
        ;

        if (!empty($name)) {
            $qb->andWhere('s.name LIKE :name')->setParameter('name', '%'.$name.'%');
        }

        if ($min > 0) {
            $qb->andWhere('s.price >= :min')->setParameter('min', (int) $min);
        }

        if ($max > 0) {
            $qb->andWhere('s.price <= :max')->setParameter('max', (int) $max);
        }

        if ('' !== (string) $appliesTo) {
            $qb->andWhere('s.applies_to = :appliesTo')->setParameter('appliesTo', (int) $appliesTo);
        }

        if ('monthly' === $billingCycle) {
            $qb->andWhere('s.duration_days > 0')->andWhere('s.duration_days <= 31');
        } elseif ('yearly' === $billingCycle) {
            $qb->andWhere('s.duration_days >= 365');
        }

        if ('count' === $typeResult) {
            $total = $qb->select('COUNT(*) AS total')->executeQuery()->fetchAssociative();

            return (int) ($total['total'] ?? 0);
        }

        $start = max(0, $start);
        $end = max(1, $end);
        $rows = $qb->select('s.id')
            ->orderBy('s.id', 'ASC')
            ->setFirstResult($start)
            ->setMaxResults($end)
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        $services = [];
        foreach ($rows as $service) {
            $serviceId = (int) ($service['id'] ?? 0);
            if ($serviceId <= 0) {
                continue;
            }

            $services[] = $this->getService($serviceId);
        }

        return $services;
    }

    public function canCurrentUserBuyUserServices(): bool
    {
        return api_is_platform_admin() || api_is_teacher();
    }

    public function canCurrentUserBuyService(array $service): bool
    {
        if (!$this->isServiceActive($service)) {
            return false;
        }

        $appliesTo = (int) ($service['applies_to'] ?? 0);

        if (self::SERVICE_TYPE_USER === $appliesTo) {
            return $this->canCurrentUserBuyUserServices();
        }

        return true;
    }

    public function hasBlockingUserServiceSaleForCurrentBuyer(int $serviceId): bool
    {
        $userId = api_get_user_id();
        if ($userId <= 0 || $serviceId <= 0) {
            return false;
        }

        $service = $this->getService($serviceId);
        if (empty($service)) {
            return false;
        }

        $nodeType = (int) ($service['applies_to'] ?? 0);

        if (self::SERVICE_TYPE_USER !== $nodeType) {
            return false;
        }

        return $this->hasBlockingActiveServiceSale(
            $userId,
            $serviceId,
            $nodeType,
            $userId
        );
    }

    public function hasPendingUserServiceSaleForCurrentBuyer(int $serviceId): bool
    {
        $userId = api_get_user_id();
        if ($userId <= 0 || $serviceId <= 0) {
            return false;
        }

        $service = $this->getService($serviceId);
        if (empty($service)) {
            return false;
        }

        $nodeType = (int) ($service['applies_to'] ?? 0);

        if (self::SERVICE_TYPE_USER !== $nodeType) {
            return false;
        }

        return $this->hasPendingServiceSale(
            $userId,
            $serviceId,
            $nodeType,
            $userId
        );
    }

    /**
     * Return country options used in the VAT buyer declaration form.
     * The first phase keeps the list static and avoids external dependencies.
     */
    public function getVatCountryOptions(): array
    {
        return [
            '' => get_lang('Select'),
            'AT' => 'Austria',
            'BE' => 'Belgium',
            'BG' => 'Bulgaria',
            'CY' => 'Cyprus',
            'CZ' => 'Czech Republic',
            'DE' => 'Germany',
            'DK' => 'Denmark',
            'EE' => 'Estonia',
            'ES' => 'Spain',
            'FI' => 'Finland',
            'FR' => 'France',
            'GR' => 'Greece',
            'HR' => 'Croatia',
            'HU' => 'Hungary',
            'IE' => 'Ireland',
            'IT' => 'Italy',
            'LT' => 'Lithuania',
            'LU' => 'Luxembourg',
            'LV' => 'Latvia',
            'MT' => 'Malta',
            'NL' => 'Netherlands',
            'PL' => 'Poland',
            'PT' => 'Portugal',
            'RO' => 'Romania',
            'SE' => 'Sweden',
            'SI' => 'Slovenia',
            'SK' => 'Slovakia',
            'GB' => 'United Kingdom',
            'NO' => 'Norway',
            'CH' => 'Switzerland',
            'US' => 'United States',
            'CA' => 'Canada',
            'PE' => 'Peru',
            'MX' => 'Mexico',
            'BR' => 'Brazil',
            'AR' => 'Argentina',
            'CL' => 'Chile',
            'CO' => 'Colombia',
            'EC' => 'Ecuador',
            'BO' => 'Bolivia',
            'UY' => 'Uruguay',
            'PY' => 'Paraguay',
            'VE' => 'Venezuela',
        ];
    }

    /**
     * Return the EU country codes used for the first VAT decision phase.
     */
    private function getEuVatCountryCodes(): array
    {
        return [
            'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
            'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
            'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
        ];
    }

    /**
     * Normalize country aliases used by EU VAT systems.
     */
    private function normalizeVatCountryCode(string $countryCode): string
    {
        $countryCode = strtoupper(trim($countryCode));

        if ('GR' === $countryCode) {
            return 'EL';
        }

        return substr($countryCode, 0, 2);
    }

    /**
     * Check whether the country is part of the EU VAT area for this first phase.
     */
    private function isEuVatCountry(string $countryCode): bool
    {
        return in_array(
            $this->normalizeVatCountryCode($countryCode),
            $this->getEuVatCountryCodes(),
            true
        );
    }

    /**
     * Return static standard VAT rates for the first implementation phase.
     *
     * This intentionally avoids external dependencies. Later phases can replace
     * this with a configurable table or a cached official source.
     */
    public function getEuStandardVatRates(): array
    {
        return [
            'AT' => 20.00,
            'BE' => 21.00,
            'BG' => 20.00,
            'CY' => 19.00,
            'CZ' => 21.00,
            'DE' => 19.00,
            'DK' => 25.00,
            'EE' => 22.00,
            'EL' => 24.00,
            'ES' => 21.00,
            'FI' => 25.50,
            'FR' => 20.00,
            'HR' => 25.00,
            'HU' => 27.00,
            'IE' => 23.00,
            'IT' => 22.00,
            'LT' => 21.00,
            'LU' => 17.00,
            'LV' => 21.00,
            'MT' => 18.00,
            'NL' => 21.00,
            'PL' => 23.00,
            'PT' => 23.00,
            'RO' => 19.00,
            'SE' => 25.00,
            'SI' => 22.00,
            'SK' => 23.00,
        ];
    }

    /**
     * Return the standard VAT rate for a country, if it is known.
     */
    public function getStandardVatRateForCountry(string $countryCode): ?float
    {
        $countryCode = $this->normalizeVatCountryCode($countryCode);
        $rates = $this->getEuStandardVatRates();

        return array_key_exists($countryCode, $rates) ? (float) $rates[$countryCode] : null;
    }

    /**
     * Return country and local VAT number parts for the VIES REST API.
     */
    private function splitVatNumberForVies(string $buyerCountry, string $vatNumber): array
    {
        $country = $this->normalizeVatCountryCode($buyerCountry);
        $vatNumber = strtoupper(preg_replace('/[^A-Z0-9]/', '', $vatNumber));

        if (strlen($vatNumber) >= 2) {
            $prefix = $this->normalizeVatCountryCode(substr($vatNumber, 0, 2));
            if ($prefix === $country) {
                $vatNumber = substr($vatNumber, 2);
            }
        }

        return [$country, $vatNumber];
    }

    /**
     * Fetch a VIES REST API response using cURL when available, with a stream fallback.
     * Apache/FPM environments can fail on one transport while CLI succeeds, so keep both.
     *
     * @return array{0: string, 1: string}
     */
    private function fetchViesApiResponse(string $url): array
    {
        $errors = [];

        if (function_exists('curl_init')) {
            $ch = curl_init($url);

            if (false !== $ch) {
                curl_setopt_array($ch, [
                    \CURLOPT_RETURNTRANSFER => true,
                    \CURLOPT_FOLLOWLOCATION => false,
                    \CURLOPT_CONNECTTIMEOUT => 5,
                    \CURLOPT_TIMEOUT => 15,
                    \CURLOPT_HTTPHEADER => [
                        'Accept: application/json',
                        'User-Agent: Chamilo-BuyCourses/1.0',
                    ],
                ]);

                $response = curl_exec($ch);
                $curlError = curl_error($ch);
                $httpCode = (int) curl_getinfo($ch, \CURLINFO_HTTP_CODE);
                curl_close($ch);

                if (is_string($response) && '' !== trim($response) && $httpCode >= 200 && $httpCode < 300) {
                    return [$response, ''];
                }

                if ('' !== $curlError) {
                    $errors[] = 'cURL: '.$curlError;
                } elseif ($httpCode > 0) {
                    $errors[] = 'cURL HTTP status: '.$httpCode;
                } else {
                    $errors[] = 'cURL returned an empty response.';
                }
            } else {
                $errors[] = 'cURL initialization failed.';
            }
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 15,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\nUser-Agent: Chamilo-BuyCourses/1.0\r\n",
            ],
        ]);

        $previousError = error_get_last();
        $response = @file_get_contents($url, false, $context);
        $lastError = error_get_last();

        if (is_string($response) && '' !== trim($response)) {
            return [$response, ''];
        }

        if (is_array($lastError) && $lastError !== $previousError && !empty($lastError['message'])) {
            $errors[] = 'stream: '.$lastError['message'];
        } else {
            $errors[] = 'stream returned an empty response.';
        }

        return ['', implode(' | ', array_filter($errors))];
    }

    /**
     * Some VIES userError values mean temporary unavailability, not an invalid VAT number.
     */
    private function isTemporaryViesError(string $userError): bool
    {
        $userError = strtoupper(trim($userError));

        return in_array($userError, [
            'GLOBAL_MAX_CONCURRENT_REQ',
            'MS_MAX_CONCURRENT_REQ',
            'SERVICE_UNAVAILABLE',
            'MS_UNAVAILABLE',
            'TIMEOUT',
            'SERVER_BUSY',
        ], true);
    }

    /**
     * Validate an EU business VAT number through the VIES REST API.
     * If VIES is unavailable, the sale keeps charging VAT instead of applying reverse charge.
     */
    public function validateBuyerVatNumberWithVies(array $buyerData): array
    {
        $normalized = $this->normalizeVatBuyerData($buyerData);
        $buyerCountry = $this->normalizeVatCountryCode($normalized['buyer_country']);
        $buyerVatNumber = (string) $normalized['buyer_vat_number'];

        $result = [
            'status' => 'not_applicable',
            'valid' => null,
            'checked_at' => api_get_utc_datetime(),
            'country_code' => $buyerCountry,
            'vat_number' => $buyerVatNumber,
            'business_name' => '',
            'business_address' => '',
            'error' => '',
        ];

        if ('business' !== $normalized['buyer_type'] || '' === $buyerVatNumber || !$this->isEuVatCountry($buyerCountry)) {
            return $result;
        }

        [$viesCountry, $viesNumber] = $this->splitVatNumberForVies($buyerCountry, $buyerVatNumber);
        if ('' === $viesCountry || '' === $viesNumber) {
            return array_merge($result, [
                'status' => 'invalid',
                'valid' => false,
                'error' => 'Missing country or VAT number for VIES validation.',
            ]);
        }

        $url = sprintf(
            'https://ec.europa.eu/taxation_customs/vies/rest-api/ms/%s/vat/%s',
            rawurlencode($viesCountry),
            rawurlencode($viesNumber)
        );

        [$json, $fetchError] = $this->fetchViesApiResponse($url);
        if ('' === trim($json)) {
            return array_merge($result, [
                'status' => 'unavailable',
                'valid' => null,
                'country_code' => $viesCountry,
                'vat_number' => $viesNumber,
                'error' => '' !== $fetchError
                    ? 'VIES service did not return a response. '.$fetchError
                    : 'VIES service did not return a response.',
            ]);
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return array_merge($result, [
                'status' => 'unavailable',
                'valid' => null,
                'country_code' => $viesCountry,
                'vat_number' => $viesNumber,
                'error' => 'VIES service returned an invalid JSON response.',
            ]);
        }

        $valid = null;
        foreach (['isValid', 'valid'] as $key) {
            if (array_key_exists($key, $decoded)) {
                $valid = filter_var($decoded[$key], \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE);

                break;
            }
        }

        if (null === $valid) {
            $userError = (string) ($decoded['userError'] ?? $decoded['error'] ?? '');
            $temporaryError = '' !== $userError && $this->isTemporaryViesError($userError);

            return array_merge($result, [
                'status' => $temporaryError || '' === $userError ? 'unavailable' : 'invalid',
                'valid' => $temporaryError ? null : false,
                'country_code' => $viesCountry,
                'vat_number' => $viesNumber,
                'error' => '' !== $userError ? $userError : 'VIES response did not contain a validation flag.',
            ]);
        }

        $businessName = trim((string) ($decoded['name'] ?? $decoded['traderName'] ?? ''));
        $businessAddress = trim((string) ($decoded['address'] ?? $decoded['traderAddress'] ?? ''));

        return array_merge($result, [
            'status' => $valid ? 'valid' : 'invalid',
            'valid' => $valid,
            'country_code' => $viesCountry,
            'vat_number' => $viesNumber,
            'business_name' => $businessName,
            'business_address' => $businessAddress,
            'error' => $valid ? '' : (string) ($decoded['userError'] ?? ''),
        ]);
    }

    /**
     * Determine the first VAT treatment decision from buyer declaration and seller configuration.
     *
     * This phase does not validate VAT numbers through VIES yet. If a buyer declares
     * a VAT number, the sale is marked as pending VIES validation and VAT is still
     * charged using the buyer country rate until a later phase validates reverse charge.
     */
    public function determineVatTreatment(array $buyerData, ?array $sellerParameters = null): array
    {
        $normalizedBuyer = $this->normalizeVatBuyerData($buyerData);
        $seller = $sellerParameters ?? $this->getGlobalParameters();

        $sellerCountry = $this->normalizeVatCountryCode((string) ($seller['seller_country'] ?? ''));
        $buyerCountry = $this->normalizeVatCountryCode((string) ($normalizedBuyer['buyer_country'] ?? ''));
        $sellerVatRegistered = !empty($seller['seller_vat_registered']);
        $buyerIsBusiness = 'business' === ($normalizedBuyer['buyer_type'] ?? 'individual');
        $buyerVatNumber = trim((string) ($normalizedBuyer['buyer_vat_number'] ?? ''));
        $buyerVatValid = $normalizedBuyer['buyer_vat_valid'] ?? null;
        $viesResult = $normalizedBuyer['vies_result'] ?? null;
        $viesStatus = '' !== $buyerVatNumber
            ? (is_array($viesResult) ? (string) ($viesResult['status'] ?? 'pending_validation') : 'pending_validation')
            : 'not_applicable';

        $result = [
            'vat_rate' => null,
            'treatment' => 'pending_vat_calculation',
            'charge_vat' => false,
            'use_oss' => false,
            'invoice_note' => '',
            'seller_country' => $sellerCountry,
            'buyer_country' => $buyerCountry,
            'vies_status' => $viesStatus,
            'vies_result' => $viesResult,
        ];

        if ('' === $sellerCountry || '' === $buyerCountry) {
            return array_merge($result, [
                'treatment' => 'missing_vat_country_information',
                'invoice_note' => 'VAT could not be calculated because seller or buyer country is missing.',
            ]);
        }

        $isSellerInEu = $this->isEuVatCountry($sellerCountry);
        $isBuyerInEu = $this->isEuVatCountry($buyerCountry);
        $buyerVatRate = $this->getStandardVatRateForCountry($buyerCountry);
        $hasValidEuBusinessVat = $buyerIsBusiness
            && '' !== $buyerVatNumber
            && true === $buyerVatValid
            && $isBuyerInEu;

        if (!$isSellerInEu) {
            if (!$isBuyerInEu) {
                return array_merge($result, [
                    'vat_rate' => 0.00,
                    'treatment' => 'non_eu_to_non_eu_no_eu_vat',
                    'charge_vat' => false,
                    'invoice_note' => 'No EU VAT applicable.',
                ]);
            }

            if ($hasValidEuBusinessVat) {
                return array_merge($result, [
                    'vat_rate' => 0.00,
                    'treatment' => 'non_eu_to_eu_b2b_reverse_charge',
                    'charge_vat' => false,
                    'use_oss' => false,
                    'invoice_note' => 'Reverse charge. Buyer accounts for VAT.',
                ]);
            }

            if ($buyerIsBusiness && '' !== $buyerVatNumber) {
                return array_merge($result, [
                    'vat_rate' => $buyerVatRate,
                    'treatment' => 'non_eu_to_eu_business_vies_not_validated',
                    'charge_vat' => null !== $buyerVatRate,
                    'use_oss' => true,
                    'invoice_note' => 'VAT number was not validated through VIES. Destination VAT applied.',
                ]);
            }

            return array_merge($result, [
                'vat_rate' => $buyerVatRate,
                'treatment' => 'non_eu_to_eu_b2c_destination_vat',
                'charge_vat' => null !== $buyerVatRate,
                'use_oss' => true,
                'invoice_note' => 'Destination VAT applies for EU buyer.',
            ]);
        }

        if (!$sellerVatRegistered) {
            if (!$isBuyerInEu) {
                return array_merge($result, [
                    'vat_rate' => 0.00,
                    'treatment' => 'eu_non_registered_seller_to_non_eu_export',
                    'charge_vat' => false,
                    'invoice_note' => 'VAT exempt export by non-registered seller.',
                ]);
            }

            return array_merge($result, [
                'vat_rate' => 0.00,
                'treatment' => 'eu_seller_not_vat_registered_vat_exempt',
                'charge_vat' => false,
                'invoice_note' => 'Seller is not VAT registered. VAT is not charged in this first phase.',
            ]);
        }

        if (!$isBuyerInEu) {
            return array_merge($result, [
                'vat_rate' => 0.00,
                'treatment' => 'eu_registered_seller_to_non_eu_export',
                'charge_vat' => false,
                'invoice_note' => 'VAT exempt export.',
            ]);
        }

        if ($hasValidEuBusinessVat) {
            return array_merge($result, [
                'vat_rate' => 0.00,
                'treatment' => 'eu_b2b_reverse_charge',
                'charge_vat' => false,
                'use_oss' => false,
                'invoice_note' => 'Reverse charge. Buyer accounts for VAT.',
            ]);
        }

        if ($buyerIsBusiness && '' !== $buyerVatNumber) {
            return array_merge($result, [
                'vat_rate' => $buyerVatRate,
                'treatment' => 'eu_b2b_vies_not_validated_destination_vat',
                'charge_vat' => null !== $buyerVatRate,
                'use_oss' => true,
                'invoice_note' => 'VAT number was not validated through VIES. Destination VAT applied.',
            ]);
        }

        return array_merge($result, [
            'vat_rate' => $buyerVatRate,
            'treatment' => 'eu_b2c_destination_vat',
            'charge_vat' => null !== $buyerVatRate,
            'use_oss' => true,
            'invoice_note' => 'Destination VAT applies for EU buyer.',
        ]);
    }

    /**
     * Normalize VAT buyer data captured before redirecting to the payment gateway.
     */
    public function normalizeVatBuyerData(array $data): array
    {
        $country = strtoupper(trim((string) ($data['buyer_country'] ?? '')));
        $postcode = trim((string) ($data['buyer_postcode'] ?? ''));
        $buyerType = trim((string) ($data['buyer_type'] ?? 'individual'));

        if (!in_array($buyerType, ['individual', 'business'], true)) {
            $buyerType = 'individual';
        }

        $vatNumber = strtoupper(preg_replace('/\s+/', '', (string) ($data['buyer_vat_number'] ?? '')));
        $businessName = trim((string) ($data['buyer_business_name'] ?? ''));
        $businessAddress = trim((string) ($data['buyer_business_address'] ?? ''));

        $buyerVatValid = null;
        if (array_key_exists('buyer_vat_valid', $data) && null !== $data['buyer_vat_valid'] && '' !== $data['buyer_vat_valid']) {
            $buyerVatValid = (bool) $data['buyer_vat_valid'];
        }

        return [
            'buyer_country' => substr($country, 0, 2),
            'buyer_postcode' => substr($postcode, 0, 32),
            'buyer_type' => $buyerType,
            'buyer_vat_number' => substr($vatNumber, 0, 64),
            'buyer_vat_valid' => $buyerVatValid,
            'buyer_business_name' => substr($businessName, 0, 255),
            'buyer_business_address' => $businessAddress,
            'vies_result' => is_array($data['vies_result'] ?? null) ? $data['vies_result'] : null,
        ];
    }

    /**
     * Validate the required VAT buyer declaration fields.
     */
    public function validateVatBuyerData(array $data): array
    {
        $errors = [];
        $normalized = $this->normalizeVatBuyerData($data);
        $countryOptions = $this->getVatCountryOptions();

        if ('' === $normalized['buyer_country'] || !isset($countryOptions[$normalized['buyer_country']])) {
            $errors[] = $this->get_lang('BuyerCountryRequired');
        }

        if ('' === $normalized['buyer_postcode']) {
            $errors[] = $this->get_lang('BuyerPostcodeRequired');
        }

        if ('business' === $normalized['buyer_type'] && '' !== $normalized['buyer_vat_number'] && strlen($normalized['buyer_vat_number']) < 4) {
            $errors[] = $this->get_lang('BuyerVatNumberInvalidFormat');
        }

        return $errors;
    }

    /**
     * Return the best available client IP for VAT evidence.
     */
    public function getBuyerIpForVatEvidence(): string
    {
        $candidates = [];

        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $candidates[] = (string) $_SERVER['HTTP_CF_CONNECTING_IP'];
        }

        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            foreach (explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']) as $forwardedIp) {
                $candidates[] = trim($forwardedIp);
            }
        }

        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $candidates[] = (string) $_SERVER['REMOTE_ADDR'];
        }

        foreach ($candidates as $candidate) {
            if (filter_var($candidate, \FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Returns true when an IP address is not useful for country evidence.
     */
    private function isPrivateOrLocalIpAddress(string $ipAddress): bool
    {
        if ('' === trim($ipAddress) || !filter_var($ipAddress, \FILTER_VALIDATE_IP)) {
            return true;
        }

        return false === filter_var(
            $ipAddress,
            \FILTER_VALIDATE_IP,
            \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE
        );
    }

    /**
     * Resolve the buyer IP country for VAT evidence.
     *
     * The GeoIP check is intentionally optional. When it is not configured, the sale
     * still stores the buyer IP and the declared country/postcode as evidence.
     */
    public function resolveBuyerIpCountryForVatEvidence(string $ipAddress, string $declaredCountry = ''): array
    {
        $ipAddress = trim($ipAddress);
        $declaredCountry = $this->normalizeVatCountryCode($declaredCountry);
        $settings = $this->getGlobalParameters();
        $provider = strtolower(trim((string) ($settings['vat_geoip_provider'] ?? 'none')));

        $result = [
            'provider' => '' !== $provider ? $provider : 'none',
            'status' => 'not_configured',
            'country_code' => null,
            'declared_country' => $declaredCountry,
            'checked_at' => api_get_utc_datetime(),
            'error' => '',
        ];

        if ('' === $ipAddress || !filter_var($ipAddress, \FILTER_VALIDATE_IP)) {
            return array_merge($result, [
                'status' => 'missing_ip',
                'error' => 'Buyer IP address is missing or invalid.',
            ]);
        }

        if ($this->isPrivateOrLocalIpAddress($ipAddress)) {
            return array_merge($result, [
                'status' => 'private_or_local_ip',
                'error' => 'Private, reserved or local IP address cannot be resolved with GeoIP.',
            ]);
        }

        if ('none' === $provider || '' === $provider) {
            return $result;
        }

        if ('maxmind_web_service' !== $provider) {
            return array_merge($result, [
                'status' => 'unavailable',
                'error' => 'Unsupported GeoIP provider configured.',
            ]);
        }

        $accountId = trim((string) ($settings['vat_maxmind_account_id'] ?? ''));
        $licenseKey = trim((string) ($settings['vat_maxmind_license_key'] ?? ''));

        if ('' === $accountId || '' === $licenseKey) {
            return array_merge($result, [
                'status' => 'not_configured',
                'error' => 'MaxMind account ID or license key is missing.',
            ]);
        }

        $url = 'https://geoip.maxmind.com/geoip/v2.1/country/'.rawurlencode($ipAddress);
        $json = '';
        $error = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if (false !== $ch) {
                curl_setopt_array($ch, [
                    \CURLOPT_RETURNTRANSFER => true,
                    \CURLOPT_TIMEOUT => 10,
                    \CURLOPT_USERPWD => $accountId.':'.$licenseKey,
                    \CURLOPT_HTTPHEADER => ['Accept: application/json'],
                ]);
                $response = curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, \CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                curl_close($ch);

                if (is_string($response) && '' !== trim($response) && $httpCode >= 200 && $httpCode < 300) {
                    $json = $response;
                } else {
                    $error = '' !== $curlError ? $curlError : 'MaxMind returned HTTP '.$httpCode.'.';
                }
            }
        }

        if ('' === $json) {
            return array_merge($result, [
                'status' => 'unavailable',
                'error' => '' !== $error ? $error : 'MaxMind GeoIP service did not return a response.',
            ]);
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return array_merge($result, [
                'status' => 'unavailable',
                'error' => 'MaxMind GeoIP service returned invalid JSON.',
            ]);
        }

        $countryCode = strtoupper((string) ($decoded['country']['iso_code'] ?? $decoded['registered_country']['iso_code'] ?? ''));
        if ('' === $countryCode) {
            return array_merge($result, [
                'status' => 'unavailable',
                'error' => 'MaxMind GeoIP response did not include a country code.',
            ]);
        }

        $status = 'resolved';
        if ('' !== $declaredCountry) {
            $status = $declaredCountry === $countryCode ? 'match' : 'mismatch';
        }

        return array_merge($result, [
            'status' => $status,
            'country_code' => $countryCode,
            'error' => '',
        ]);
    }

    /**
     * Build the first VAT evidence snapshot. VIES and optional GeoIP evidence are recorded when available.
     */
    public function buildVatEvidenceSnapshot(array $buyerData, ?array $vatTreatment = null): array
    {
        $normalized = $this->normalizeVatBuyerData($buyerData);
        $seller = $this->getGlobalParameters();
        $buyerIp = $this->getBuyerIpForVatEvidence();
        $vatTreatment = $vatTreatment ?? $this->determineVatTreatment($normalized, $seller);
        $geoIp = $this->resolveBuyerIpCountryForVatEvidence($buyerIp, $normalized['buyer_country']);
        $ipCountry = $geoIp['country_code'] ?? null;

        return [
            'version' => 1,
            'recorded_at' => api_get_utc_datetime(),
            'seller' => [
                'name' => (string) ($seller['seller_name'] ?? ''),
                'address' => (string) ($seller['seller_address'] ?? ''),
                'country' => strtoupper((string) ($seller['seller_country'] ?? '')),
                'postcode' => (string) ($seller['seller_postcode'] ?? ''),
                'vat_number' => (string) ($seller['seller_vat_number'] ?? ''),
                'vat_registered' => !empty($seller['seller_vat_registered']),
                'annual_eu_tbe_turnover' => (float) ($seller['seller_annual_eu_tbe_turnover'] ?? 0),
                'email' => (string) ($seller['seller_email'] ?? ''),
            ],
            'buyer' => [
                'declared_country' => $normalized['buyer_country'],
                'postcode' => $normalized['buyer_postcode'],
                'type' => $normalized['buyer_type'],
                'vat_number' => $normalized['buyer_vat_number'],
                'business_name' => $normalized['buyer_business_name'],
                'business_address' => $normalized['buyer_business_address'],
                'ip' => $buyerIp,
                'ip_country' => $ipCountry,
            ],
            'checks' => [
                'country_postcode' => 'declared',
                'geoip' => $geoIp['status'] ?? 'not_configured',
                'vies' => $vatTreatment['vies_status'] ?? ('business' === $normalized['buyer_type'] && '' !== $normalized['buyer_vat_number'] ? 'pending_validation' : 'not_applicable'),
            ],
            'geoip' => $geoIp,
            'vies' => is_array($vatTreatment['vies_result'] ?? null) ? $vatTreatment['vies_result'] : null,
            'vat' => [
                'treatment' => $vatTreatment['treatment'] ?? 'pending_vat_calculation',
                'rate' => $vatTreatment['vat_rate'] ?? null,
                'charge_vat' => $vatTreatment['charge_vat'] ?? null,
                'use_oss' => $vatTreatment['use_oss'] ?? false,
                'invoice_note' => $vatTreatment['invoice_note'] ?? '',
            ],
        ];
    }

    /**
     * Save buyer business data in user extra fields so it can be reused later.
     */
    public function saveVatBuyerDataInUserExtraFields(int $userId, array $buyerData): void
    {
        $userId = (int) $userId;

        if ($userId <= 0) {
            return;
        }

        $normalized = $this->normalizeVatBuyerData($buyerData);
        $fieldMap = [
            self::EXTRA_FIELD_COMPANY => $normalized['buyer_business_name'],
            self::EXTRA_FIELD_VAT => $normalized['buyer_vat_number'],
            self::EXTRA_FIELD_ADDRESS => $normalized['buyer_business_address'],
        ];

        foreach ($fieldMap as $variable => $value) {
            if ('' === trim((string) $value)) {
                continue;
            }

            $fieldInfo = $this->getUserExtraFieldInfo($variable);
            if (empty($fieldInfo['id'])) {
                $fieldId = $this->ensureUserExtraField($variable, $this->get_lang('VATBuyerInformation'));
            } else {
                $fieldId = (int) $fieldInfo['id'];
            }

            $this->saveUserExtraFieldTextValue($userId, $fieldId, (string) $value);
        }
    }

    /**
     * Save a text value in a user extra field.
     */
    private function saveUserExtraFieldTextValue(int $userId, int $extraFieldId, string $value): void
    {
        $userId = (int) $userId;
        $extraFieldId = (int) $extraFieldId;

        if ($userId <= 0 || $extraFieldId <= 0) {
            return;
        }

        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $valueColumn = $this->getExtraFieldValueColumn();

        if ($this->hasExtraFieldValueRow($table, $extraFieldId, $userId)) {
            $updateData = [
                $valueColumn => $value,
            ];

            if (in_array('updated_at', $this->getExtraFieldValueTimestampColumns(), true)) {
                $updateData['updated_at'] = api_get_utc_datetime();
            }

            Database::update(
                $table,
                $updateData,
                [
                    'field_id = ? AND item_id = ?' => [$extraFieldId, $userId],
                ]
            );

            return;
        }

        $insertData = [
            'field_id' => $extraFieldId,
            'item_id' => $userId,
            $valueColumn => $value,
        ];

        $timestampColumns = $this->getExtraFieldValueTimestampColumns();
        if (!empty($timestampColumns)) {
            $now = api_get_utc_datetime();

            if (in_array('created_at', $timestampColumns, true)) {
                $insertData['created_at'] = $now;
            }

            if (in_array('updated_at', $timestampColumns, true)) {
                $insertData['updated_at'] = $now;
            }
        }

        Database::insert($table, $insertData);
    }

    /**
     * Register a Service sale.
     *
     * @return int|bool
     *
     * @throws Doctrine\DBAL\Exception
     */
    /**
     * Resolve the tax/VAT to apply to a sale.
     *
     * When the buyer declares a country and postcode, the per-country EU VAT rules
     * (destination VAT, B2B reverse charge, exports, OSS) computed by determineVatTreatment()
     * are applied. Otherwise it falls back to the flat global/product rate, gated by the
     * plugin tax settings for the given tax category.
     *
     * $normalizedBuyer is passed by reference because the VIES lookup enriches it with the
     * validation result and any business name/address returned by VIES.
     *
     * @param float    $netPrice         Price after discount, before tax
     * @param int|null $productTaxPerc   Product-level tax rate (null means "use global")
     * @param int      $taxCategory      One of the TAX_APPLIES_TO_* constants for this product
     * @param array    $normalizedBuyer  Buyer data already passed through normalizeVatBuyerData()
     * @param array    $globalParameters Plugin global parameters (seller/tax configuration)
     *
     * @return array{price: float, price_without_tax: float|null, tax_perc: float|null, tax_amount: float, vat_treatment: array, vat_evidence: array, buyer_ip: string, buyer_ip_country: string}
     */
    private function resolveSaleVat(
        float $netPrice,
        ?int $productTaxPerc,
        int $taxCategory,
        array &$normalizedBuyer,
        array $globalParameters
    ): array {
        $precision = 2;
        $taxEnable = 'true' === $this->get('tax_enable');
        $taxAppliesTo = (int) $globalParameters['tax_applies_to'];

        $price = $netPrice;
        $priceWithoutTax = null;
        $taxPerc = null;
        $taxAmount = 0;

        $hasVatBuyerDeclaration = '' !== $normalizedBuyer['buyer_country']
            && '' !== $normalizedBuyer['buyer_postcode'];

        $viesResult = $this->validateBuyerVatNumberWithVies($normalizedBuyer);
        if (in_array($viesResult['status'], ['valid', 'invalid', 'unavailable'], true)) {
            $normalizedBuyer['buyer_vat_valid'] = $viesResult['valid'];
            $normalizedBuyer['vies_result'] = $viesResult;

            if (true === $viesResult['valid']) {
                if ('' !== trim((string) ($viesResult['business_name'] ?? ''))) {
                    $normalizedBuyer['buyer_business_name'] = substr((string) $viesResult['business_name'], 0, 255);
                }

                if ('' !== trim((string) ($viesResult['business_address'] ?? ''))) {
                    $normalizedBuyer['buyer_business_address'] = (string) $viesResult['business_address'];
                }
            }
        }

        $vatTreatment = $this->determineVatTreatment($normalizedBuyer, $globalParameters);

        if ($hasVatBuyerDeclaration) {
            $priceWithoutTax = $netPrice;
            $taxPerc = !empty($vatTreatment['charge_vat']) && null !== $vatTreatment['vat_rate']
                ? (float) $vatTreatment['vat_rate']
                : 0.00;
            $taxAmount = round($priceWithoutTax * $taxPerc / 100, $precision);
            $price = $priceWithoutTax + $taxAmount;
        } elseif ($taxEnable
            && (self::TAX_APPLIES_TO_ALL == $taxAppliesTo || $taxCategory == $taxAppliesTo)
        ) {
            $priceWithoutTax = $netPrice;
            $globalTaxPerc = $globalParameters['global_tax_perc'];
            $taxPerc = null === $productTaxPerc ? $globalTaxPerc : $productTaxPerc;
            $taxAmount = round($priceWithoutTax * $taxPerc / 100, $precision);
            $price = $priceWithoutTax + $taxAmount;
        }

        $vatEvidence = $this->buildVatEvidenceSnapshot($normalizedBuyer, $vatTreatment);

        return [
            'price' => $price,
            'price_without_tax' => $priceWithoutTax,
            'tax_perc' => $taxPerc,
            'tax_amount' => $taxAmount,
            'vat_treatment' => $vatTreatment,
            'vat_evidence' => $vatEvidence,
            'buyer_ip' => (string) ($vatEvidence['buyer']['ip'] ?? ''),
            'buyer_ip_country' => (string) ($vatEvidence['buyer']['ip_country'] ?? ''),
        ];
    }

    /**
     * Build the persisted VAT/buyer columns shared by all sale tables.
     *
     * @param array $normalizedBuyer Buyer data enriched by resolveSaleVat()
     * @param array $vat             Result array returned by resolveSaleVat()
     */
    private function buildSaleVatColumns(array $normalizedBuyer, array $vat): array
    {
        return [
            'buyer_country' => $normalizedBuyer['buyer_country'] ?: null,
            'buyer_postcode' => $normalizedBuyer['buyer_postcode'] ?: null,
            'buyer_ip' => '' !== $vat['buyer_ip'] ? $vat['buyer_ip'] : null,
            'buyer_ip_country' => '' !== $vat['buyer_ip_country'] ? $vat['buyer_ip_country'] : null,
            'buyer_vat_number' => $normalizedBuyer['buyer_vat_number'] ?: null,
            'buyer_vat_valid' => null === $normalizedBuyer['buyer_vat_valid']
                ? null
                : (int) (bool) $normalizedBuyer['buyer_vat_valid'],
            'buyer_business_name' => $normalizedBuyer['buyer_business_name'] ?: null,
            'buyer_business_address' => $normalizedBuyer['buyer_business_address'] ?: null,
            'vat_treatment' => $vat['vat_treatment']['treatment'] ?? 'pending_vat_calculation',
            'vat_rate' => $vat['vat_treatment']['vat_rate'] ?? null,
            'vat_evidence_json' => json_encode($vat['vat_evidence'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        ];
    }

    public function registerServiceSale(int $serviceId, int $paymentType, int $infoSelect, ?int $couponId = null, array $vatBuyerData = []): bool|int
    {
        $this->lastServiceSaleError = '';
        $this->lastServiceSaleWasReused = false;
        $this->lastAppliedCouponId = null;

        if (!in_array(
            $paymentType,
            [self::PAYMENT_TYPE_PAYPAL, self::PAYMENT_TYPE_TRANSFER, self::PAYMENT_TYPE_CULQI, self::PAYMENT_TYPE_STRIPE]
        )) {
            $this->lastServiceSaleError = $this->get_lang('InvalidPaymentMethod');

            return false;
        }

        $userId = api_get_user_id();
        $service = $this->getService($serviceId);

        if (empty($service)) {
            $this->lastServiceSaleError = $this->get_lang('ServiceNotFound');

            return false;
        }

        if (!$this->isServiceActive($service)) {
            $this->lastServiceSaleError = $this->get_lang('ServiceInactiveForPurchase');

            return false;
        }

        $nodeType = (int) ($service['applies_to'] ?? 0);
        $nodeId = (int) $infoSelect;

        $purchaseUpsaleChainBlock = $this->getServicePurchaseUpsaleChainBlock($serviceId, $userId);
        if (null !== $purchaseUpsaleChainBlock) {
            $this->lastServiceSaleError = $this->formatServicePurchaseUpsaleChainBlockMessage(
                $purchaseUpsaleChainBlock
            );

            return false;
        }

        if ($this->hasBlockingActiveServiceSale($userId, $serviceId, $nodeType, $nodeId)) {
            $this->lastServiceSaleError = get_lang('Active service');

            return false;
        }

        if ($this->hasPendingServiceSale($userId, $serviceId, $nodeType, $nodeId)) {
            $this->lastServiceSaleError = $this->get_lang('PendingServicePurchaseAlreadyExists');

            return false;
        }

        $coupon = null;
        if (null !== $couponId) {
            // The usage limit (delivered < times_applied) must also be enforced here, not only
            // on the GET preview page: this is the lookup that actually grants the discount.
            $coupon = $this->getCouponService($couponId, $serviceId, true);
        }

        $basePrice = max(0.0, (float) ($service['price'] ?? 0));
        $couponDiscount = 0.0;
        $priceWithoutDiscount = 0.0;

        if (null !== $coupon) {
            if (self::COUPON_DISCOUNT_TYPE_AMOUNT === (int) ($coupon['discount_type'] ?? 0)) {
                $couponDiscount = (float) ($coupon['discount_amount'] ?? 0);
            } elseif (self::COUPON_DISCOUNT_TYPE_PERCENTAGE === (int) ($coupon['discount_type'] ?? 0)) {
                $couponDiscount = ($basePrice * (float) ($coupon['discount_amount'] ?? 0)) / 100;
            }

            $couponDiscount = min($basePrice, max(0.0, round($couponDiscount, 2)));
            $priceWithoutDiscount = $basePrice;
        }

        $couponTimesApplied = null !== $coupon ? max(0, (int) ($coupon['times_applied'] ?? 0)) : 0;
        $limitedRecurringCoupon = !empty($service['renewable']) && $couponTimesApplied > 0;
        $recurringPriceWithoutTax = $limitedRecurringCoupon
            ? round($basePrice, 2)
            : round(max(0.0, $basePrice - $couponDiscount), 2);
        $upgradeOffer = $this->getServiceUpgradeOffer($serviceId, $userId, $coupon);
        $upgradeCreditAmount = 0.0;
        $upgradeFromSaleId = null;

        if (null !== $upgradeOffer) {
            if (empty($upgradeOffer['purchasable'])) {
                $this->lastServiceSaleError = $this->get_lang(
                    (string) ($upgradeOffer['block_reason'] ?? 'UpgradePriceMustBePositive')
                );

                return false;
            }

            $requiredPaymentType = isset($upgradeOffer['required_payment_type'])
                ? (int) $upgradeOffer['required_payment_type']
                : 0;

            if ($requiredPaymentType > 0 && $requiredPaymentType !== $paymentType) {
                $this->lastServiceSaleError = $this->get_lang('UpgradeMustUseExistingPaymentGateway');

                return false;
            }

            $upgradeCreditAmount = max(0.0, (float) ($upgradeOffer['credit_amount'] ?? 0));
            $upgradeFromSaleId = (int) ($upgradeOffer['source_sale_id'] ?? 0);

            $pendingUpgradeSale = $this->getPendingServiceUpgradeSale(
                $userId,
                $serviceId,
                $upgradeFromSaleId,
                $nodeType,
                $nodeId
            );

            if (!empty($pendingUpgradeSale['id'])) {
                $this->lastServiceSaleWasReused = true;

                return (int) $pendingUpgradeSale['id'];
            }
        }

        $firstChargePriceWithoutTax = null !== $upgradeOffer
            ? round(max(0.0, (float) ($upgradeOffer['upgrade_price_without_tax'] ?? 0)), 2)
            : round(max(0.0, $basePrice - $couponDiscount), 2);

        if ($firstChargePriceWithoutTax <= 0) {
            $this->lastServiceSaleError = $this->get_lang('UpgradePriceMustBePositive');

            return false;
        }

        $currency = $this->getSelectedCurrency();
        $globalParameters = $this->getGlobalParameters();
        $normalizedVatBuyerData = $this->normalizeVatBuyerData($vatBuyerData);

        $firstChargeVat = $this->resolveSaleVat(
            $firstChargePriceWithoutTax,
            null === $service['tax_perc'] ? null : (int) $service['tax_perc'],
            self::TAX_APPLIES_TO_ONLY_SERVICES,
            $normalizedVatBuyerData,
            $globalParameters
        );
        $recurringVat = $this->resolveSaleVat(
            $recurringPriceWithoutTax,
            null === $service['tax_perc'] ? null : (int) $service['tax_perc'],
            self::TAX_APPLIES_TO_ONLY_SERVICES,
            $normalizedVatBuyerData,
            $globalParameters
        );

        $now = api_get_utc_datetime();
        $dateEnd = date_format(
            date_add(
                date_create($now),
                date_interval_create_from_date_string($service['duration_days'].' days')
            ),
            'Y-m-d H:i:s'
        );

        if (null !== $upgradeOffer
            && !empty($upgradeOffer['source_recurring_enabled'])
            && !empty($upgradeOffer['source_date_end'])
        ) {
            $dateEnd = (string) $upgradeOffer['source_date_end'];
        }

        $connection = Database::getConnection();
        $connection->beginTransaction();

        try {
            if (!empty($coupon)) {
                // Claiming the coupon's usage slot must happen in the same transaction as, and right
                // before, the sale insert: otherwise two near-simultaneous sales could both read the
                // coupon as still available and both get the discount before either claims the slot.
                $coupon = $this->claimCouponForSale($coupon);

                if (null === $coupon) {
                    // Lost the race for a single-use coupon between the earlier fetch and now. The
                    // price above already has its discount baked in, so the safer choice is to refuse
                    // this attempt (matching an invalid coupon) rather than silently re-price the sale.
                    $connection->rollBack();
                    $this->lastServiceSaleError = $this->get_lang('CouponNotValid');

                    return false;
                }

                $this->lastAppliedCouponId = (int) $coupon['id'];
            }

            $values = array_merge([
                'service_id' => $serviceId,
                'reference' => $this->generateReference(
                    $userId,
                    $service['applies_to'],
                    $infoSelect
                ),
                'currency_id' => $currency['id'],
                'price' => $firstChargeVat['price'],
                'price_without_tax' => $firstChargeVat['price_without_tax'],
                'tax_perc' => $firstChargeVat['tax_perc'],
                'tax_amount' => $firstChargeVat['tax_amount'],
                'node_type' => $nodeType,
                'node_id' => $nodeId,
                'buyer_id' => $userId,
                'buy_date' => $now,
                'date_start' => $now,
                'date_end' => $dateEnd,
                'status' => self::SERVICE_STATUS_PENDING,
                'payment_type' => $paymentType,
                'price_without_discount' => $priceWithoutDiscount,
                'discount_amount' => $couponDiscount,
                'upgrade_from_sale_id' => $upgradeFromSaleId,
                'upgrade_credit_amount' => $upgradeCreditAmount > 0 ? $upgradeCreditAmount : null,
                'recurring_amount' => !empty($service['renewable']) ? $recurringVat['price'] : null,
                'invoice' => 0,
            ], $this->buildSaleVatColumns($normalizedVatBuyerData, $firstChargeVat));

            $serviceSaleId = Database::insert(self::TABLE_SERVICES_SALE, $values);

            if ($serviceSaleId) {
                $connection->commit();
            } else {
                $connection->rollBack();
                $this->lastAppliedCouponId = null;
            }
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->lastAppliedCouponId = null;

            throw $exception;
        }

        if ($serviceSaleId) {
            $this->saveVatBuyerDataInUserExtraFields($userId, $normalizedVatBuyerData);
            $this->recordAudit(
                self::AUDIT_ACTION_SERVICE_SALE_CREATED,
                self::AUDIT_OBJECT_SERVICE_SALE,
                (int) $serviceSaleId,
                [
                    'service_id' => $serviceId,
                    'payment_type' => $paymentType,
                    'status' => self::SERVICE_STATUS_PENDING,
                    'upgrade_from_sale_id' => $upgradeFromSaleId,
                ],
                $userId,
                self::AUDIT_SOURCE_USER
            );
        }

        return $serviceSaleId;
    }

    /**
     * Save Culqi configuration params.
     *
     * @return int Rows affected. Otherwise, return false
     */
    public function saveCulqiParameters(array $params)
    {
        return Database::update(
            Database::get_main_table(self::TABLE_CULQI),
            [
                'commerce_code' => $params['commerce_code'],
                'api_key' => $params['api_key'],
                'integration' => $params['integration'],
            ],
            ['id = ?' => 1]
        );
    }

    /**
     * Gets the stored Culqi params.
     *
     * @return array
     */
    public function getCulqiParams()
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_CULQI),
            ['id = ?' => 1],
            'first'
        );
    }

    /**
     * Save Cecabank configuration params.
     *
     * @return array
     */
    public function saveCecabankParameters(array $params)
    {
        return Database::update(
            Database::get_main_table(self::TABLE_TPV_CECABANK),
            [
                'crypto_key' => $params['crypto_key'],
                'merchant_id' => $params['merchart_id'],
                'acquirer_bin' => $params['acquirer_bin'],
                'terminal_id' => $params['terminal_id'],
                'cypher' => $params['cypher'],
                'exponent' => $params['exponent'],
                'supported_payment' => $params['supported_payment'],
                'url' => $params['url'],
            ],
            ['id = ?' => 1]
        );
    }

    /**
     * Gets the stored Cecabank params.
     *
     * @return array
     */
    public function getCecabankParams()
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_TPV_CECABANK),
            ['id = ?' => 1],
            'first'
        );
    }

    /**
     * Save Global Parameters.
     *
     * @return int Rows affected. Otherwise, return false
     */
    public function saveGlobalParameters(array $params)
    {
        $table = Database::get_main_table(self::TABLE_GLOBAL_CONFIG);
        $defaultParams = $this->getGlobalParameters();
        $sqlParams = [
            'terms_and_conditions' => $params['terms_and_conditions'] ?? $defaultParams['terms_and_conditions'],
            'sale_email' => $params['sale_email'] ?? $defaultParams['sale_email'],
            'info_email_extra' => $defaultParams['info_email_extra'],
            'global_tax_perc' => isset($params['global_tax_perc']) ? (int) $params['global_tax_perc'] : (int) $defaultParams['global_tax_perc'],
            'tax_applies_to' => isset($params['tax_applies_to']) ? (int) $params['tax_applies_to'] : (int) $defaultParams['tax_applies_to'],
            'tax_name' => $params['tax_name'] ?? $defaultParams['tax_name'],
            'seller_name' => $params['seller_name'] ?? $defaultParams['seller_name'],
            'seller_id' => $params['seller_id'] ?? $defaultParams['seller_id'],
            'seller_address' => $params['seller_address'] ?? $defaultParams['seller_address'],
            'seller_country' => strtoupper(trim((string) ($params['seller_country'] ?? $defaultParams['seller_country']))),
            'seller_postcode' => trim((string) ($params['seller_postcode'] ?? $defaultParams['seller_postcode'])),
            'seller_vat_number' => trim((string) ($params['seller_vat_number'] ?? $defaultParams['seller_vat_number'])),
            'seller_vat_registered' => !empty($params['seller_vat_registered']) ? 1 : 0,
            'seller_annual_eu_tbe_turnover' => isset($params['seller_annual_eu_tbe_turnover'])
                ? (float) $params['seller_annual_eu_tbe_turnover']
                : (float) $defaultParams['seller_annual_eu_tbe_turnover'],
            'vat_geoip_provider' => in_array($params['vat_geoip_provider'] ?? $defaultParams['vat_geoip_provider'], ['none', 'maxmind_web_service'], true)
                ? ($params['vat_geoip_provider'] ?? $defaultParams['vat_geoip_provider'])
                : 'none',
            'vat_maxmind_account_id' => trim((string) ($params['vat_maxmind_account_id'] ?? $defaultParams['vat_maxmind_account_id'])),
            'vat_maxmind_license_key' => trim((string) ($params['vat_maxmind_license_key'] ?? $defaultParams['vat_maxmind_license_key'])),
            'seller_email' => $params['seller_email'] ?? $defaultParams['seller_email'],
            'next_number_invoice' => isset($params['next_number_invoice']) ? (int) $params['next_number_invoice'] : (int) $defaultParams['next_number_invoice'],
            'invoice_series' => $params['invoice_series'] ?? $defaultParams['invoice_series'],
        ];

        return Database::update($table, $sqlParams, ['id = ?' => 1]);
    }

    /**
     * get Global Parameters.
     *
     * @return array
     */
    public function getGlobalParameters()
    {
        $table = Database::get_main_table(self::TABLE_GLOBAL_CONFIG);
        $defaults = [
            'id' => 1,
            'terms_and_conditions' => '',
            'global_tax_perc' => 0,
            'tax_applies_to' => 0,
            'tax_name' => '',
            'seller_name' => '',
            'seller_id' => '',
            'seller_address' => '',
            'seller_country' => '',
            'seller_postcode' => '',
            'seller_vat_number' => '',
            'seller_vat_registered' => 0,
            'seller_annual_eu_tbe_turnover' => 0.00,
            'vat_geoip_provider' => 'none',
            'vat_maxmind_account_id' => '',
            'vat_maxmind_license_key' => '',
            'seller_email' => '',
            'next_number_invoice' => 0,
            'invoice_series' => '',
            'sale_email' => '',
            'info_email_extra' => '',
        ];

        $globalParameters = Database::select(
            '*',
            $table,
            ['id = ?' => 1],
            'first'
        );

        if (empty($globalParameters)) {
            Database::insert($table, $defaults);

            return $defaults;
        }

        return array_merge($defaults, $globalParameters);
    }

    /**
     * @return bool
     */
    public function checkTaxEnabledInProduct(int $productType)
    {
        if (empty('true' === $this->get('tax_enable'))) {
            return false;
        }

        $globalParameters = $this->getGlobalParameters();
        $taxAppliesTo = $globalParameters['tax_applies_to'];
        if (self::TAX_APPLIES_TO_ALL == $taxAppliesTo) {
            return true;
        }

        if ($taxAppliesTo == $productType) {
            return true;
        }

        return false;
    }

    /**
     * Map a product type to the matching "tax applies to" category, so the displayed
     * price uses the same tax rule as the sale. Services are always services; everything
     * else is a course unless it is explicitly a session.
     */
    public function getTaxCategoryForProductType(int $productType): int
    {
        return match ($productType) {
            self::PRODUCT_TYPE_SESSION => self::TAX_APPLIES_TO_ONLY_SESSION,
            self::PRODUCT_TYPE_SERVICE => self::TAX_APPLIES_TO_ONLY_SERVICES,
            default => self::TAX_APPLIES_TO_ONLY_COURSE,
        };
    }

    /**
     * Get the path.
     */
    public function getPath(string $var): string
    {
        $pluginPath = api_get_path(WEB_PLUGIN_PATH).'buycourses/';
        $paths = [
            'SERVICE_IMAGES' => $pluginPath.'uploads/services/images/',
            'SRC' => $pluginPath.'src/',
            'VIEW' => $pluginPath.'view/',
            'UPLOADS' => $pluginPath.'uploads/',
            'LANGUAGES' => $pluginPath.'lang/',
            'RESOURCES' => $pluginPath.'resources/',
            'RESOURCES_IMG' => $pluginPath.'resources/img/',
            'RESOURCES_CSS' => $pluginPath.'resources/css/',
            'RESOURCES_JS' => $pluginPath.'resources/js/',
        ];

        return $paths[$var];
    }

    public function getServiceImageUrl(?string $imageName): ?string
    {
        if (empty($imageName) || !$this->serviceImageExists($imageName)) {
            return null;
        }

        return api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/service_image.php?f='.rawurlencode($imageName);
    }

    private function saveServiceImageFromBase64(string $base64Image, string $imageName): void
    {
        $img = str_replace('data:image/png;base64,', '', $base64Image);
        $img = str_replace(' ', '+', $img);
        $data = base64_decode($img);

        if (false === $data) {
            return;
        }

        $pluginsFilesystem = Container::getPluginsFileSystem();
        $directory = $this->getServiceImagesDirectory();

        if (!$pluginsFilesystem->directoryExists($directory)) {
            $pluginsFilesystem->createDirectory($directory);
        }

        $pluginsFilesystem->write($this->getServiceImageStoragePath($imageName), $data);
    }

    private function serviceImageExists(string $imageName): bool
    {
        return Container::getPluginsFileSystem()->fileExists($this->getServiceImageStoragePath($imageName));
    }

    private function getServiceImageStoragePath(string $imageName): string
    {
        return $this->getServiceImagesDirectory().'/'.$imageName;
    }

    private function getServiceImagesDirectory(): string
    {
        return 'BuyCourses/services/images';
    }

    public function getBuyCoursePluginPrice(Session $session): array
    {
        // start buycourse validation
        // display the course price and buy button if the buycourses plugin is enabled and this course is configured
        $isThisCourseInSale = $this->buyCoursesForGridCatalogValidator($session->getId(), self::PRODUCT_TYPE_SESSION);
        $return = [];

        if ($isThisCourseInSale) {
            // set the Price label
            $return['html'] = $isThisCourseInSale['html'];
            // set the Buy button instead of register.
            if ($isThisCourseInSale['verificator']) {
                $return['buy_button'] = $this->returnBuyCourseButton($session->getId(), self::PRODUCT_TYPE_SESSION);
            }
        }

        // end buycourse validation
        return $return;
    }

    /**
     * Register a coupon sale.
     *
     * @param int $saleId   The sale ID
     * @param int $couponId The coupon ID
     */
    public function registerCouponSale(int $saleId, int $couponId): bool
    {
        $sale = $this->getSale($saleId);

        if (empty($sale)) {
            return false;
        }

        $values = [
            'coupon_id' => $couponId,
            'sale_id' => $saleId,
        ];

        return Database::insert(self::TABLE_COUPON_SALE, $values) > 0;
    }

    /**
     * Register a coupon service sale.
     *
     * @param int $saleId   The sale ID
     * @param int $couponId The coupon ID
     */
    public function registerCouponServiceSale(int $saleId, int $couponId): bool
    {
        $sale = $this->getServiceSale($saleId);

        if (empty($sale)) {
            return false;
        }

        $values = [
            'coupon_id' => $couponId,
            'service_sale_id' => $saleId,
            'applied_count' => 1,
        ];

        return Database::insert(self::TABLE_COUPON_SERVICE_SALE, $values) > 0;
    }

    /**
     * Register a coupon sale.
     *
     * @param int $saleId   The sale ID
     * @param int $couponId The coupon ID
     */
    public function registerCouponSubscriptionSale(int $saleId, int $couponId): bool
    {
        $sale = $this->getSubscriptionSale($saleId);

        if (empty($sale)) {
            return false;
        }

        $values = [
            'coupon_id' => (int) $couponId,
            'sale_id' => (int) $saleId,
        ];

        return Database::insert(self::TABLE_COUPON_SUBSCRIPTION_SALE, $values) > 0;
    }

    /**
     * Add a new coupon.
     */
    public function addNewCoupon(array $coupon): bool
    {
        $couponId = $this->registerCoupon($coupon);

        if ($couponId) {
            if (isset($coupon['courses'])) {
                foreach ($coupon['courses'] as $course) {
                    $this->registerCouponItem($couponId, self::PRODUCT_TYPE_COURSE, (int) $course);
                }
            }

            if (isset($coupon['sessions'])) {
                foreach ($coupon['sessions'] as $session) {
                    $this->registerCouponItem($couponId, self::PRODUCT_TYPE_SESSION, (int) $session);
                }
            }

            if (isset($coupon['services'])) {
                foreach ($coupon['services'] as $service) {
                    $this->registerCouponService($couponId, $service);
                }
            }

            return true;
        }

        Display::addFlash(
            Display::return_message(
                $this->get_lang('CouponErrorInsert'),
                'error',
                false
            )
        );

        return false;
    }

    /**
     * Add a new coupon.
     *
     * @return bool
     */
    public function updateCouponData(array $coupon)
    {
        $this->updateCoupon($coupon);
        $this->deleteCouponItemsByCoupon(self::PRODUCT_TYPE_COURSE, $coupon['id']);
        $this->deleteCouponItemsByCoupon(self::PRODUCT_TYPE_SESSION, $coupon['id']);
        $this->deleteCouponServicesByCoupon($coupon['id']);

        if (isset($coupon['courses'])) {
            foreach ($coupon['courses'] as $course) {
                $this->registerCouponItem($coupon['id'], self::PRODUCT_TYPE_COURSE, $course);
            }
        }

        if (isset($coupon['sessions'])) {
            foreach ($coupon['sessions'] as $session) {
                $this->registerCouponItem($coupon['id'], self::PRODUCT_TYPE_SESSION, $session);
            }
        }

        if (isset($coupon['services'])) {
            foreach ($coupon['services'] as $service) {
                $this->registerCouponService($coupon['id'], $service);
            }
        }

        return true;
    }

    /**
     * Atomically increments the coupon's "delivered" counter, refusing to go past its usage
     * limit (times_applied, 0 = unlimited). The check-then-increment happens in a single
     * conditional UPDATE so two near-simultaneous purchases of the same single-use coupon
     * cannot both succeed: whichever request's UPDATE commits first wins the last slot, and
     * the other one's WHERE clause no longer matches.
     *
     * @return bool Whether the counter was actually incremented (false if the coupon had
     *              already reached its usage limit by the time this ran)
     */
    public function updateCouponDelivered(int $couponId): bool
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);

        $affected = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->update($couponTable)
            ->set('delivered', 'delivered + 1')
            ->where('id = :couponId')
            ->andWhere('times_applied = 0 OR delivered < times_applied')
            ->setParameter('couponId', $couponId)
            ->executeStatement()
        ;

        return $affected > 0;
    }

    /**
     * Claims this coupon's usage slot as part of registering a sale, right before the discount it
     * grants is computed. Must run inside the same transaction as the sale insert: if the slot is
     * claimed but the sale itself then fails to insert, the whole transaction is rolled back so the
     * slot is not left consumed by a sale that was never actually created.
     *
     * @param array<string, mixed>|null $coupon
     *
     * @return array<string, mixed>|null The coupon if its slot was claimed (or it needed none), or
     *                                    null if its usage limit was reached by a concurrent sale
     */
    private function claimCouponForSale(?array $coupon): ?array
    {
        // getCoupon()/getCouponService() return [] (not null) when nothing matches: both mean "no
        // coupon to claim" and must be treated alike, or an empty-array result would be mistaken for
        // a real coupon whose id (0, missing from the array) can never be claimed.
        if (empty($coupon)) {
            return null;
        }

        return $this->updateCouponDelivered((int) $coupon['id']) ? $coupon : null;
    }

    /**
     * Get coupon info.
     *
     * @param int $couponId The coupon ID
     *
     * @return array The coupon data
     */
    public function getCouponInfo(int $couponId)
    {
        $coupon = $this->getDataCoupon($couponId);

        $couponRelCourses = $this->getItemsCoupons($couponId, self::PRODUCT_TYPE_COURSE);
        $couponRelSessions = $this->getItemsCoupons($couponId, self::PRODUCT_TYPE_SESSION);
        $couponRelServices = $this->getServicesCoupons($couponId);

        $coupon['courses'] = $couponRelCourses;
        $coupon['sessions'] = $couponRelSessions;
        $coupon['services'] = $couponRelServices;

        return $coupon;
    }

    /**
     * Get a list of coupons.
     *
     * @param int $status The coupons activation status
     *
     * @return array Coupons data
     */
    public function getCouponsListByStatus(int $status)
    {
        return $this->getDataCoupons($status);
    }

    /**
     * Get the coupon data.
     *
     * @param bool $checkUsageLimit Refuse a coupon whose usage cap (times_applied, 0 = unlimited) is reached. Only
     *                              the checks made before a sale is registered use it: the confirmation pages look
     *                              the coupon up again after "delivered" was increased by that very sale.
     *
     * @return array The coupon data
     */
    public function getCoupon(int $couponId, int $productType, int $productId, bool $checkUsageLimit = false)
    {
        return $this->rejectRestrictedCouponForCurrentUser(
            $this->getDataCoupon($couponId, $productType, $productId, $checkUsageLimit)
        );
    }

    /**
     * Get data of the coupon code.
     *
     * @param string $couponCode  The coupon code
     * @param int    $productId   The product ID
     * @param int    $productType The product type
     *
     * @return array The coupon data
     */
    public function getCouponByCode(string $couponCode, ?int $productType = null, ?int $productId = null)
    {
        $coupon = $this->getDataCouponByCode($couponCode, $productType, $productId);
        if (null === $productType || null === $productId) {
            return is_array($coupon) ? $coupon : [];
        }

        return $this->rejectRestrictedCouponForCurrentUser($coupon);
    }

    /**
     * Get data of the coupon code for a service.
     *
     * @param int $couponId  The coupon ID
     * @param int $serviceId The product ID
     *
     * @return array The coupon data
     */
    public function getCouponService(int $couponId, int $serviceId, bool $checkUsageLimit = false)
    {
        return $this->rejectRestrictedCouponForCurrentUser(
            $this->getDataCouponService($couponId, $serviceId, $checkUsageLimit)
        );
    }

    /**
     * Get data of the coupon code for a service.
     *
     * @param string $couponCode The coupon code code
     * @param int    $serviceId  The product id
     *
     * @return array The coupon data
     */
    public function getCouponServiceByCode(string $couponCode, int $serviceId)
    {
        return $this->rejectRestrictedCouponForCurrentUser(
            $this->getDataCouponServiceByCode($couponCode, $serviceId)
        );
    }

    public function getServiceSaleCouponUsage(int $serviceSaleId): array
    {
        if ($serviceSaleId <= 0) {
            return [];
        }

        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $couponServiceSaleTable = Database::get_main_table(self::TABLE_COUPON_SERVICE_SALE);

        $couponFrom = "
            $couponTable c
            INNER JOIN $couponServiceSaleTable cs
                ON c.id = cs.coupon_id
        ";

        $coupon = Database::select(
            [
                'c.*',
                'cs.id AS coupon_service_sale_id',
                'cs.applied_count',
            ],
            $couponFrom,
            [
                'where' => [
                    'cs.service_sale_id = ? ' => $serviceSaleId,
                ],
            ],
            'first'
        );

        return is_array($coupon) ? $coupon : [];
    }

    public function incrementServiceSaleCouponAppliedCount(int $serviceSaleId): int
    {
        $coupon = $this->getServiceSaleCouponUsage($serviceSaleId);
        $couponServiceSaleId = (int) ($coupon['coupon_service_sale_id'] ?? 0);

        if ($couponServiceSaleId <= 0) {
            return 0;
        }

        $appliedCount = max(0, (int) ($coupon['applied_count'] ?? 0)) + 1;

        Database::update(
            self::TABLE_COUPON_SERVICE_SALE,
            [
                'applied_count' => $appliedCount,
            ],
            ['id = ?' => $couponServiceSaleId]
        );

        return $appliedCount;
    }

    /**
     * Get the coupon code of a item sale.
     *
     * @param int $saleId The sale ID
     *
     * @return string The coupon code
     */
    public function getSaleCouponCode(int $saleId)
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $couponSaleTable = Database::get_main_table(self::TABLE_COUPON_SALE);

        $couponFrom = "
            $couponTable c
            INNER JOIN $couponSaleTable s
                on c.id = s.coupon_id
        ";

        $couponCode = Database::select(
            ['c.code'],
            $couponFrom,
            [
                'where' => [
                    's.sale_id = ? ' => $saleId,
                ],
            ],
            'first'
        );

        if (!is_array($couponCode) || empty($couponCode['code'])) {
            return '';
        }

        return (string) $couponCode['code'];
    }

    /**
     * Get the coupon code of a service sale.
     *
     * @param int $serviceSaleId The service sale ID
     *
     * @return string The coupon code
     */
    public function getServiceSaleCouponCode(int $serviceSaleId)
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $couponServiceSaleTable = Database::get_main_table(self::TABLE_COUPON_SERVICE_SALE);

        $couponFrom = "
            $couponTable c
            INNER JOIN $couponServiceSaleTable s
                on c.id = s.coupon_id
        ";

        $couponCode = Database::select(
            ['c.code'],
            $couponFrom,
            [
                'where' => [
                    's.service_sale_id = ? ' => $serviceSaleId,
                ],
            ],
            'first'
        );

        if (!is_array($couponCode) || empty($couponCode['code'])) {
            return '';
        }

        return (string) $couponCode['code'];
    }

    /**
     * Price as an integer number of cents (the unit the gateways use), rounded so that float products such as
     * 19.99 * 100 = 1998.9999999999998 give 1999.
     *
     * @param float|int|string $price
     */
    public static function priceToCents($price): int
    {
        return (int) round((float) $price * 100);
    }

    /**
     * True when the amount a gateway returned (in cents, as a string of digits) is exactly the price of the sale.
     * A valid gateway signature only proves the gateway charged that amount, not that it is what the sale costs.
     * Integer comparison on purpose, never float equality; free sales never match (nothing is charged for them).
     *
     * @param float|int|string|null $gatewayCents
     */
    public static function gatewayAmountMatchesSale($gatewayCents, array $sale): bool
    {
        if (!is_string($gatewayCents) && !is_int($gatewayCents)) {
            return false;
        }

        $gatewayCents = trim((string) $gatewayCents);
        if ('' === $gatewayCents || !ctype_digit($gatewayCents)) {
            return false;
        }

        $saleCents = self::priceToCents($sale['price'] ?? 0);

        return $saleCents > 0 && (int) $gatewayCents === $saleCents;
    }

    /**
     * @return array
     */
    public function getCecabankSignature(string $saleReference, float $price)
    {
        $urlOk = api_get_path(WEB_PLUGIN_PATH).'buycourses/src/cecabank_success.php';
        $urlKo = api_get_path(WEB_PLUGIN_PATH).'buycourses/src/cecabank_cancel.php';

        $cecabankParams = $this->getCecabankParams();
        $signature = $cecabankParams['crypto_key']
            .$cecabankParams['merchant_id']
            .$cecabankParams['acquirer_bin']
            .$cecabankParams['terminal_id']
            .$saleReference
            .$price * 100
            .'978'
            .$cecabankParams['exponent']
            .$cecabankParams['cypher']
            .$urlOk
            .$urlKo;

        $sha256 = hash('sha256', $signature);

        return strtolower($sha256);
    }

    /**
     * Register a subscription sale.
     *
     * @param int $productId   The product ID
     * @param int $productType The product type
     * @param int $paymentType The payment type
     * @param int $duration    The subscription duration
     * @param int $couponId    The coupon ID
     *
     * @return int
     */
    public function registerSubscriptionSale(
        int $productId,
        int $productType,
        int $paymentType,
        int $duration,
        ?int $couponId = null,
        array $vatBuyerData = []
    ) {
        if (!in_array(
            $paymentType,
            [
                self::PAYMENT_TYPE_PAYPAL,
                self::PAYMENT_TYPE_TRANSFER,
                self::PAYMENT_TYPE_CULQI,
                self::PAYMENT_TYPE_TPV_REDSYS,
                self::PAYMENT_TYPE_STRIPE,
                self::PAYMENT_TYPE_TPV_CECABANK,
            ]
        )
        ) {
            return false;
        }

        $entityManager = Database::getManager();
        // Price and duration are tied together per subscription tier: looking the row up by
        // product_id/product_type alone (ignoring duration) let a buyer pay a short tier's price while
        // $duration (client-supplied) granted a different, longer tier's subscription length. The row
        // must match all three, exactly like getSubscription()/getDataSubscription() already do.
        $item = $this->getDataSubscription($productType, $productId, $duration);

        if (empty($item)) {
            return false;
        }

        $productName = '';
        if (self::PRODUCT_TYPE_COURSE == $item['product_type']) {
            $course = $entityManager->find(Course::class, $item['product_id']);

            if (empty($course)) {
                return false;
            }

            $productName = $course->getTitle();
        } elseif (self::PRODUCT_TYPE_SESSION == $item['product_type']) {
            $session = $entityManager->find(Session::class, $item['product_id']);

            if (empty($session)) {
                return false;
            }

            $productName = $session->getTitle();
        }

        $coupon = null;

        if (null != $couponId) {
            // The usage limit (delivered < times_applied) must also be enforced here, not only
            // on the GET preview page: this is the lookup that actually grants the discount.
            $coupon = $this->getCoupon($couponId, $item['product_type'], $item['product_id'], true);
        }

        $this->lastAppliedCouponId = null;
        $normalizedVatBuyerData = $this->normalizeVatBuyerData($vatBuyerData);
        $globalParameters = $this->getGlobalParameters();

        $couponDiscount = 0;
        $priceWithoutDiscount = 0;
        if (null != $coupon) {
            if (self::COUPON_DISCOUNT_TYPE_AMOUNT == $coupon['discount_type']) {
                $couponDiscount = $coupon['discount_amount'];
            } elseif (self::COUPON_DISCOUNT_TYPE_PERCENTAGE == $coupon['discount_type']) {
                $couponDiscount = ($item['price'] * $coupon['discount_amount']) / 100;
            }
            $couponDiscount = min($couponDiscount, (float) $item['price']);
            $priceWithoutDiscount = $item['price'];
        }
        $item['price'] -= $couponDiscount;

        // VAT resolution can call out to VIES/GeoIP: done here, before the transaction opens, so a slow
        // external service never holds a DB row lock.
        $vat = $this->resolveSaleVat(
            (float) $item['price'],
            null === $item['tax_perc'] ? null : (int) $item['tax_perc'],
            $this->getTaxCategoryForProductType((int) $item['product_type']),
            $normalizedVatBuyerData,
            $globalParameters
        );

        // UTC like the sale date (api_get_utc_datetime): never depends on the PHP/server timezone.
        // The row's own duration, never the raw $duration parameter directly: it is only used
        // above to select the row, and this keeps the two from ever being able to drift apart.
        $subscriptionEnd = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+'.((int) $item['duration']).' days')
            ->format('Y-m-d H:i:s')
        ;

        $connection = Database::getConnection();
        $connection->beginTransaction();

        try {
            // Claiming the coupon's usage slot (if any) must happen in the same transaction as, and
            // before, the sale it discounts: otherwise two near-simultaneous sales could both read the
            // coupon as still available and both get the discount before either claims the slot.
            if (!empty($coupon)) {
                $coupon = $this->claimCouponForSale($coupon);

                if (null === $coupon) {
                    // Lost the race for a single-use coupon between the earlier fetch and now. The
                    // price/VAT above already have the discount baked in, so the safer choice is to
                    // refuse this attempt rather than silently re-price the sale without a second
                    // (in-transaction) call to the external VAT/GeoIP services.
                    $connection->rollBack();

                    return false;
                }

                $this->lastAppliedCouponId = (int) $coupon['id'];
            }

            $values = array_merge([
                'reference' => $this->generateReference(
                    api_get_user_id(),
                    $item['product_type'],
                    $item['product_id']
                ),
                'currency_id' => $item['currency_id'],
                'date' => api_get_utc_datetime(),
                'user_id' => api_get_user_id(),
                'product_type' => $item['product_type'],
                'product_name' => $productName,
                'product_id' => $item['product_id'],
                'price' => $vat['price'],
                'price_without_tax' => $vat['price_without_tax'],
                'tax_perc' => $vat['tax_perc'],
                'tax_amount' => $vat['tax_amount'],
                'status' => self::SALE_STATUS_PENDING,
                'payment_type' => $paymentType,
                'price_without_discount' => $priceWithoutDiscount,
                'discount_amount' => $couponDiscount,
                'invoice' => 0,
                'subscription_end' => $subscriptionEnd,
                'expired' => 0,
            ], $this->buildSaleVatColumns($normalizedVatBuyerData, $vat));

            $subscriptionSaleId = Database::insert(self::TABLE_SUBSCRIPTION_SALE, $values);

            if ($subscriptionSaleId) {
                $connection->commit();
            } else {
                $connection->rollBack();
                $this->lastAppliedCouponId = null;
            }
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->lastAppliedCouponId = null;

            throw $exception;
        }

        if ($subscriptionSaleId) {
            $this->saveVatBuyerDataInUserExtraFields(api_get_user_id(), $normalizedVatBuyerData);
        }

        return $subscriptionSaleId;
    }

    /**
     * Add a new subscription.
     */
    public function addNewSubscription(array $subscription): bool
    {
        $result = false;

        if (empty($subscription['frequencies']) || !is_array($subscription['frequencies'])) {
            Display::addFlash(
                Display::return_message(
                    $this->get_lang('FrequenciesNotSetError'),
                    'error',
                    false
                )
            );

            return false;
        }

        foreach ($subscription['frequencies'] as $frequency) {
            $duration = isset($frequency['duration']) ? (int) $frequency['duration'] : 0;
            $price = isset($frequency['price']) ? (float) $frequency['price'] : 0.0;

            if ($duration <= 0 || $price <= 0) {
                Display::addFlash(
                    Display::return_message(
                        $this->get_lang('FrequenciesNotSetError'),
                        'error',
                        false
                    )
                );

                return false;
            }

            $subscriptionDb = $this->getDataSubscription(
                (int) $subscription['product_type'],
                (int) $subscription['product_id'],
                $duration
            );

            if (!empty($subscriptionDb)) {
                Display::addFlash(
                    Display::return_message(
                        $this->get_lang('SubscriptionAlreadyExists').' ('.$duration.')',
                        'error',
                        false
                    )
                );

                return false;
            }

            $subscriptionId = $this->registerSubscription(
                $subscription,
                [
                    'duration' => $duration,
                    'price' => $price,
                ]
            );

            if ($subscriptionId) {
                $result = true;
            } else {
                Display::addFlash(
                    Display::return_message(
                        $this->get_lang('SubscriptionErrorInsert'),
                        'error',
                        false
                    )
                );

                return false;
            }
        }

        return $result;
    }

    /**
     * Delete a subscription.
     *
     * @return int
     */
    public function deleteSubscription(int $productType, int $productId, int $duration)
    {
        return Database::delete(
            Database::get_main_table(self::TABLE_SUBSCRIPTION),
            [
                'product_type = ? AND ' => (int) $productType,
                'product_id = ? AND ' => (int) $productId,
                'duration = ? ' => (int) $duration,
            ]
        );
    }

    /**
     * Get a list of subscriptions by product ID and type.
     *
     * @param string $productId   The product ID
     * @param int    $productType The product type
     *
     * @return array Subscriptions data
     */
    public function getSubscriptions($productType, $productId)
    {
        return $this->getDataSubscriptions($productType, $productId);
    }

    /**
     * Get data of the subscription.
     *
     * @return array The subscription data
     */
    public function getSubscription(int $productType, int $productId, int $duration, ?array $coupon = null): array
    {
        $subscription = $this->getDataSubscription($productType, $productId, $duration);

        if (empty($subscription)) {
            return [];
        }

        $currency = $this->getSelectedCurrency();

        if (empty($currency) || empty($currency['iso_code'])) {
            return $subscription;
        }

        $subscription['iso_code'] = $currency['iso_code'];

        $this->setPriceSettings($subscription, $this->getTaxCategoryForProductType($productType), $coupon);

        return $subscription;
    }

    /**
     * Get subscription sale data by ID.
     *
     * @param int $saleId The sale ID
     *
     * @return array
     */
    public function getSubscriptionSale(int $saleId)
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE),
            [
                'where' => ['id = ?' => $saleId],
            ],
            'first'
        );
    }

    /**
     * Complete subscription sale process. Update sale status to completed.
     *
     * @param int $saleId The subscription sale ID
     *
     * @param bool|null $newlyCompleted set to true only by the call that moved the sale to completed: replayed or
     *                                  concurrent notifications must not repeat what follows a completion
     *
     * @return bool
     */
    public function completeSubscriptionSale(int $saleId, ?bool &$newlyCompleted = null)
    {
        $newlyCompleted = false;

        return $this->withSaleLock('bc_subscription_sale_'.$saleId, function () use ($saleId, &$newlyCompleted): bool {
            return $this->completePendingSubscriptionSale($saleId, $newlyCompleted);
        });
    }

    private function completePendingSubscriptionSale(int $saleId, bool &$newlyCompleted): bool
    {
        $sale = $this->getSubscriptionSale($saleId);

        if (self::SALE_STATUS_COMPLETED == $sale['status']) {
            return true;
        }

        $saleIsCompleted = false;

        switch ($sale['product_type']) {
            case self::PRODUCT_TYPE_COURSE:
                $course = api_get_course_info_by_id($sale['product_id']);

                if (empty($course) || empty($course['real_id'])) {
                    return false;
                }

                $saleIsCompleted = CourseManager::subscribeUser(
                    (int) $sale['user_id'],
                    (int) $course['real_id']
                );

                break;

            case self::PRODUCT_TYPE_SESSION:
                SessionManager::subscribeUsersToSession(
                    $sale['product_id'],
                    [$sale['user_id']],
                    api_get_session_visibility($sale['product_id']),
                    false
                );

                $saleIsCompleted = true;

                break;
        }

        if ($saleIsCompleted) {
            $this->updateSubscriptionSaleStatus($sale['id'], self::SALE_STATUS_COMPLETED);
            $newlyCompleted = true;
            if ('true' === $this->get('invoicing_enable')) {
                $this->setInvoice($sale['id']);
            }
        }

        return $saleIsCompleted;
    }

    /**
     * Update subscription sale status to canceled.
     *
     * @param int $saleId The subscription sale ID
     */
    public function cancelSubscriptionSale(int $saleId): void
    {
        $this->withSaleLock('bc_subscription_sale_'.$saleId, function () use ($saleId): bool {
            $sale = $this->getSubscriptionSale($saleId);
            // Only a pending sale can be cancelled, see cancelSale().
            if (empty($sale) || self::SALE_STATUS_PENDING !== (int) $sale['status']) {
                return false;
            }

            $this->updateSubscriptionSaleStatus($saleId, self::SALE_STATUS_CANCELED);

            return true;
        });
    }

    /**
     * Get a list of subscription sales by the status.
     *
     * @param int    $status     The status to filter
     * @param int    $first      Pagination offset
     * @param int    $pageSize   Pagination page size. 0 means no pagination
     * @param string $typeResult Optional. 'all' or 'count'
     *
     * @return array|int The sale list, or the total row count when $typeResult is 'count'
     */
    public function getSubscriptionSaleListByStatus(
        int $status = self::SALE_STATUS_PENDING,
        int $first = 0,
        int $pageSize = 0,
        string $typeResult = 'all'
    ) {
        $saleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);

        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        $conditions = [
            'where' => ['s.status = ?' => $status],
            'order' => 'id DESC',
        ];

        if ($pageSize > 0) {
            $conditions['limit'] = "$first, $pageSize";
        }

        if ('count' === $typeResult) {
            unset($conditions['order']);
        }

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            $conditions,
            $typeResult
        );
    }

    /**
     * Get the list statuses for subscriptions sales.
     *
     * @return array
     *
     * @throws Exception
     */
    public function getSubscriptionSaleListReport(?string $dateStart = null, ?string $dateEnd = null)
    {
        $saleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";
        $list = Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            [
                'order' => 'id DESC',
            ]
        );
        $listExportTemp = [];
        $listExport = [];
        $textStatus = null;
        $paymentTypes = $this->getPaymentTypes();
        $productTypes = $this->getProductTypes();
        foreach ($list as $item) {
            $statusSaleOrder = $item['status'];

            switch ($statusSaleOrder) {
                case 0:
                    $textStatus = $this->get_lang('SaleStatusPending');

                    break;

                case 1:
                    $textStatus = $this->get_lang('SaleStatusCompleted');

                    break;

                case -1:
                    $textStatus = $this->get_lang('SaleStatusCanceled');

                    break;
            }
            $dateFilter = new DateTime($item['date']);
            $listExportTemp[] = [
                'id' => $item['id'],
                'reference' => $item['reference'],
                'status' => $textStatus,
                'status_filter' => $item['status'],
                'date' => $dateFilter->format('Y-m-d'),
                'order_time' => $dateFilter->format('H:i:s'),
                'price' => $item['iso_code'].' '.$item['price'],
                'product_type' => $productTypes[$item['product_type']],
                'product_name' => $item['product_name'],
                'payment_type' => $paymentTypes[$item['payment_type']],
                'complete_user_name' => api_get_person_name($item['firstname'], $item['lastname']),
                'email' => $item['email'],
            ];
        }
        $listExport[] = [
            get_lang('Number'),
            $this->get_lang('OrderStatus'),
            $this->get_lang('OrderDate'),
            $this->get_lang('OrderTime'),
            $this->get_lang('PaymentMethod'),
            $this->get_lang('SalePrice'),
            $this->get_lang('ProductType'),
            $this->get_lang('ProductName'),
            $this->get_lang('UserName'),
            get_lang('Email'),
        ];
        // Validation Export
        $dateStart = strtotime($dateStart);
        $dateEnd = strtotime($dateEnd);
        foreach ($listExportTemp as $item) {
            $dateFilter = strtotime($item['date']);
            if (($dateFilter >= $dateStart) && ($dateFilter <= $dateEnd)) {
                $listExport[] = [
                    'id' => $item['id'],
                    'status' => $item['status'],
                    'date' => $item['date'],
                    'order_time' => $item['order_time'],
                    'payment_type' => $item['payment_type'],
                    'price' => $item['price'],
                    'product_type' => $item['product_type'],
                    'product_name' => $item['product_name'],
                    'complete_user_name' => $item['complete_user_name'],
                    'email' => $item['email'],
                ];
            }
        }

        return $listExport;
    }

    /**
     * Get a list of subscription sales by the user.
     *
     * @param string $term       The search term
     * @param int    $first      Pagination offset
     * @param int    $pageSize   Pagination page size. 0 means no pagination
     * @param string $typeResult Optional. 'all' or 'count'
     *
     * @return array|int The sale list, or the total row count when $typeResult is 'count'
     */
    public function getSubscriptionSaleListByUser(
        string $term,
        int $first = 0,
        int $pageSize = 0,
        string $typeResult = 'all'
    ) {
        $term = trim($term);

        if (empty($term)) {
            return 'count' === $typeResult ? 0 : [];
        }

        $saleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        $conditions = [
            'where' => [
                'u.username LIKE %?% OR ' => $term,
                'u.lastname LIKE %?% OR ' => $term,
                'u.firstname LIKE %?%' => $term,
            ],
            'order' => 'id DESC',
        ];

        if ($pageSize > 0) {
            $conditions['limit'] = "$first, $pageSize";
        }

        if ('count' === $typeResult) {
            unset($conditions['order']);
        }

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            $conditions,
            $typeResult
        );
    }

    /**
     * Get a list of subscription sales by date range.
     *
     * @param int    $first      Pagination offset
     * @param int    $pageSize   Pagination page size. 0 means no pagination
     * @param string $typeResult Optional. 'all' or 'count'
     *
     * @return array|int The sale list, or the total row count when $typeResult is 'count'
     */
    public function getSubscriptionSaleListByDate(
        string $dateStart,
        string $dateEnd,
        int $first = 0,
        int $pageSize = 0,
        string $typeResult = 'all'
    ) {
        $dateStart = trim($dateStart);
        $dateEnd = trim($dateEnd);
        if (empty($dateStart)) {
            return 'count' === $typeResult ? 0 : [];
        }
        if (empty($dateEnd)) {
            return 'count' === $typeResult ? 0 : [];
        }
        $saleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        $conditions = [
            'where' => [
                's.date BETWEEN ? AND ' => $dateStart,
                ' ? ' => $dateEnd,
            ],
            'order' => 'id DESC',
        ];

        if ($pageSize > 0) {
            $conditions['limit'] = "$first, $pageSize";
        }

        if ('count' === $typeResult) {
            unset($conditions['order']);
        }

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            $conditions,
            $typeResult
        );
    }

    /**
     * Get a list of subscription sales by the user Email.
     *
     * @param string $term       The search term
     * @param int    $first      Pagination offset
     * @param int    $pageSize   Pagination page size. 0 means no pagination
     * @param string $typeResult Optional. 'all' or 'count'
     *
     * @return array|int The sale list, or the total row count when $typeResult is 'count'
     */
    public function getSubscriptionSaleListByEmail(
        string $term,
        int $first = 0,
        int $pageSize = 0,
        string $typeResult = 'all'
    ) {
        $term = trim($term);
        if (empty($term)) {
            return 'count' === $typeResult ? 0 : [];
        }
        $saleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);
        $currencyTable = Database::get_main_table(self::TABLE_CURRENCY);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $innerJoins = "
            INNER JOIN $currencyTable c ON s.currency_id = c.id
            INNER JOIN $userTable u ON s.user_id = u.id
        ";

        $conditions = [
            'where' => [
                'u.email LIKE %?% ' => $term,
            ],
            'order' => 'id DESC',
        ];

        if ($pageSize > 0) {
            $conditions['limit'] = "$first, $pageSize";
        }

        if ('count' === $typeResult) {
            unset($conditions['order']);
        }

        return Database::select(
            ['c.iso_code', 'u.firstname', 'u.lastname', 'u.email', 's.*'],
            "$saleTable s $innerJoins",
            $conditions,
            $typeResult
        );
    }

    /**
     * Get the list of frequencies discount types.
     *
     * @return array
     */
    public function getFrequencies()
    {
        $data = Database::select(
            '*',
            Database::get_main_table(self::TABLE_SUBSCRIPTION_PERIOD),
            []
        );

        $frequenciesList = $this->getFrequenciesList();
        $frequencies = [];

        foreach ($data as $key => $items) {
            $frequencies[$items['duration']] = $items['name'];
        }

        return $frequencies;
    }

    /**
     * Get the list of frequencies discount types.
     *
     * @return array
     */
    public function getFrequenciesList()
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_SUBSCRIPTION_PERIOD),
            []
        );
    }

    /**
     * Get the a frequency.
     *
     * @param int $duration The duration of the frequency value
     *
     * @return array
     */
    public function selectFrequency(int $duration)
    {
        return Database::select(
            '*',
            Database::get_main_table(self::TABLE_SUBSCRIPTION_PERIOD),
            [
                'where' => [
                    'duration = ?' => [
                        (int) $duration,
                    ],
                ],
            ],
            'first'
        );
    }

    /**
     * Add a new subscription frequency.
     *
     * @return array
     */
    public function addFrequency(int $duration, string $name)
    {
        $values = [
            'duration' => $duration,
            'name' => $name,
        ];

        return Database::insert(self::TABLE_SUBSCRIPTION_PERIOD, $values);
    }

    /**
     * Update a subscription frequency.
     *
     * @return array
     */
    public function updateFrequency(int $duration, string $name)
    {
        $periodTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_PERIOD);

        return Database::update(
            $periodTable,
            ['name' => $name],
            ['duration = ?' => $duration]
        );
    }

    /**
     * Delete a subscription frequency.
     *
     * @return array
     */
    public function deleteFrequency(int $duration)
    {
        return Database::delete(
            Database::get_main_table(self::TABLE_SUBSCRIPTION_PERIOD),
            [
                'duration = ?' => $duration,
            ]
        );
    }

    /**
     * @return string
     */
    public function getSubscriptionSuccessMessage(array $saleInfo)
    {
        switch ($saleInfo['product_type']) {
            case self::PRODUCT_TYPE_COURSE:
                $courseInfo = api_get_course_info_by_id($saleInfo['product_id']);
                $url = api_get_course_url($courseInfo['code']);

                break;

            case self::PRODUCT_TYPE_SESSION:
                $sessionId = (int) $saleInfo['product_id'];
                $url = api_get_path(WEB_PATH).'sessions/'.$sessionId;

                break;

            default:
                $url = '#';
        }

        return Display::return_message(
            sprintf(
                $this->get_lang('SubscriptionToCourseXSuccessful'),
                $url,
                $saleInfo['product_name']
            ),
            'success',
            false
        );
    }

    /**
     * @return string
     */
    public static function returnPagination(
        string $baseUrl,
        int $currentPage,
        int $pagesCount,
        int $totalItems,
        array $extraQueryParams = []
    ) {
        $queryParams = Container::getRequest()->query->all();

        unset($queryParams['page']);

        $url = $baseUrl.'?'.http_build_query(
            array_merge($queryParams, $extraQueryParams)
        );

        return Display::getPagination($url, $currentPage, $pagesCount, $totalItems);
    }

    /**
     * Returns the javascript to set the sales report table for courses.
     */
    public static function getSalesReportScript(array $sales = [], bool $invoicingEnable = false)
    {
        $cols = "
    '".preg_replace("/'/", "\\'", get_lang('Select'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('OrderReference', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('OrderStatus', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('OrderDate', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('PaymentMethod', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('Price', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('CouponDiscount', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('Coupon', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('ProductType', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_plugin_lang('Name', 'BuyCoursesPlugin'))."',
    '".preg_replace("/'/", "\\'", get_lang('UserName'))."',
    '".preg_replace("/'/", "\\'", get_lang('Email'))."',";
        $model = "
        {name:'message_sale_id', index:'message_sale_id', width:60, sortable:false, align:'center', formatter: function(value) {
            var id = Number(value);
            if (!Number.isSafeInteger(id) || id <= 0) {
                return '';
            }
            return '<input type=\"checkbox\" class=\"buycourses-sale-choice\" name=\"sale_choice\" value=\"' + id + '\" aria-label=\"' + ".json_encode(htmlspecialchars(get_lang('Select'), \ENT_QUOTES, 'UTF-8'), \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT)." + '\">';
        }},
        {name:'reference', index:'reference', width:155, sorttype:'string'},
        {name:'status', index:'status', width:135, sorttype:'string'},
        {name:'date', index:'date', width:145, sorttype:'date'},
        {name:'payment_type', index:'payment_type', width:145, sorttype:'string'},
        {name:'total_price', index:'total_price', width:120, sorttype:'string'},
        {name:'coupon_discount', index:'coupon_discount', width:100, sorttype:'string'},
        {name:'coupon', index:'coupon', width:95, sorttype:'string'},
        {name:'product_type', index:'product_type', width:105, sorttype:'string'},
        {name:'product_name', index:'product_name', width:220, sorttype:'string'},
        {name:'complete_user_name', index:'complete_user_name', width:170, sorttype:'string'},
        {name:'email', index:'email', width:225, sorttype:'string'}, ";
        if ($invoicingEnable) {
            $model .= "{name:'invoice', index:'invoice', width:110, sorttype:'string', formatter: function(value) { return value || ''; }},";
            $cols .= "'".get_plugin_lang('Invoice', 'BuyCoursesPlugin')."',";
        }
        $cols .= "'".get_lang('Options')."',";
        $model .= "
        {name:'options', index:'options', width:125, sortable:false, formatter: function(value) { return value || ''; }},";
        $data = '';
        foreach ($sales as $item) {
            $option = '';
            if (!isset($item['complete_user_name'])) {
                $item['complete_user_name'] = api_get_person_name($item['firstname'], $item['lastname']);
            }
            if (1 == $item['invoice']) {
                if ($invoicingEnable) {
                    $item['invoice'] = "<a href='".api_get_path(WEB_PLUGIN_PATH).'buycourses/src/invoice.php?invoice='.$item['id'].'&is_service=0'
                        ."' title='".get_plugin_lang('InvoiceView', 'BuyCoursesPlugin')."'>".
                        Display::return_icon('default.png', get_plugin_lang('InvoiceView', 'BuyCoursesPlugin'), [], ICON_SIZE_MEDIUM).
                        '<br/>'.$item['num_invoice'].
                        '</a>';
                }
            } else {
                $item['invoice'] = null;
            }
            if (self::SALE_STATUS_CANCELED == $item['status']) {
                $item['status'] = get_plugin_lang('SaleStatusCanceled', 'BuyCoursesPlugin');
            } elseif (self::SALE_STATUS_PENDING == $item['status']) {
                $item['status'] = get_plugin_lang('SaleStatusPending', 'BuyCoursesPlugin');
                $option = "<div class='btn-group btn-group-xs' role='group'>".
                    "<a title='".get_plugin_lang('SubscribeUser', 'BuyCoursesPlugin')."'".
                    " href='".api_get_self().'?order='.$item['id'].'&action=confirm&buycourses_admin_sec_token='.Security::get_existing_token('buycourses_admin')."'".
                    " class='btn btn-default'>".
                    Display::return_icon('user_subscribe_session.png', get_plugin_lang('SubscribeUser', 'BuyCoursesPlugin'), [], ICON_SIZE_SMALL)
                    .'</a>'.
                    "<a title='".get_plugin_lang('DeleteOrder', 'BuyCoursesPlugin')."'".
                    " href='".api_get_self().'?order='.$item['id'].'&action=cancel&buycourses_admin_sec_token='.Security::get_existing_token('buycourses_admin')."'".
                    " class='btn btn-default'>".
                    Display::return_icon('delete.png', get_plugin_lang('DeleteOrder', 'BuyCoursesPlugin'), [], ICON_SIZE_SMALL)
                    .'</a>'.
                    '</div>';
            } elseif (self::SALE_STATUS_COMPLETED == $item['status']) {
                $item['status'] = get_plugin_lang('SaleStatusCompleted', 'BuyCoursesPlugin');
            }
            $item['message_sale_id'] = (int) $item['id'];
            $item['options'] = $option;
            $item['date'] = api_get_local_time($item['date']);
            $data .= json_encode($item, \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT).',';
        }

        return "
<script>
    $(function () {
        $('#table_report').jqGrid({
            height: 'auto',
            autowidth: true,
            shrinkToFit: false,
            guiStyle: 'bootstrap4',
            autoencode: true,
            loadonce: true,
            rowNum:10,
            rowList: [10, 25, 50, 100],
            pager: 'tblGridPager',
            datatype: 'local',
            viewrecords: true,
            gridview: true,
            colNames:[ $cols ],
            colModel:[ $model ],
            caption: '".get_plugin_lang('SalesReport', 'BuyCoursesPlugin')."'
        });
        var mydata = [ $data ];
        for (var i = 0; i < mydata.length; i++) {
            $('#table_report').jqGrid('addRowData', i + 1, mydata[i]);
        }
        $('#table_report').trigger('reloadGrid', [{page: 1}]);

        function resizeSalesGrid() {
            var width = $('#gh2626-sales-grid').innerWidth();
            if (width > 0) {
                $('#table_report').jqGrid('setGridWidth', width, false);
            }
        }

        resizeSalesGrid();
        $(window).on('resize.gh2626SalesGrid', resizeSalesGrid);
    });
</script>";
    }

    /**
     * Filter the registered courses for show in the plugin catalog.
     */
    public function getCourses(int $first, int $maxResults): QueryBuilder
    {
        $em = Database::getManager();
        $urlId = api_get_current_access_url_id();

        $qb = $em->createQueryBuilder();
        $qb2 = $em->createQueryBuilder();
        $qb3 = $em->createQueryBuilder();

        return $qb
            ->select('c')
            ->from(Course::class, 'c')
            ->where(
                $qb->expr()->notIn(
                    'c',
                    $qb2
                        ->select('course2')
                        ->from(SessionRelCourse::class, 'sc')
                        ->innerJoin('sc.course', 'course2')
                        ->innerJoin(
                            AccessUrlRelSession::class,
                            'us',
                            Join::WITH,
                            'us.session = sc.session'
                        )->where(
                            $qb->expr()->eq('us.url ', $urlId)
                        )
                        ->getDQL()
                )
            )->andWhere(
                $qb->expr()->in(
                    'c',
                    $qb3
                        ->select('course3')
                        ->from(AccessUrlRelCourse::class, 'uc')
                        ->innerJoin('uc.course', 'course3')
                        ->where(
                            $qb3->expr()->eq('uc.url ', $urlId)
                        )
                        ->getDQL()
                )
            )
            ->setFirstResult($first)
            ->setMaxResults($maxResults)
        ;
    }

    /**
     * Get the user status for the session.
     *
     * @param int     $userId  The user ID
     * @param Session $session The session
     *
     * @return string
     */
    private function getUserStatusForSession(int $userId, Session $session)
    {
        if (empty($userId)) {
            return 'NO';
        }

        $entityManager = Database::getManager();
        $scuRepo = $entityManager->getRepository(SessionRelCourseRelUser::class);

        $buySaleTable = Database::get_main_table(self::TABLE_SALE);

        // Check if user bought the course
        $sale = Database::select(
            'COUNT(1) as qty',
            $buySaleTable,
            [
                'where' => [
                    'user_id = ? AND product_type = ? AND product_id = ? AND status = ?' => [
                        $userId,
                        self::PRODUCT_TYPE_SESSION,
                        $session->getId(),
                        self::SALE_STATUS_PENDING,
                    ],
                ],
            ],
            'first'
        );

        if ($sale['qty'] > 0) {
            return 'TMP';
        }

        // Check if user is already subscribe to session
        $userSubscription = $scuRepo->findBy([
            'session' => $session,
            'user' => $userId,
        ]);

        if (!empty($userSubscription)) {
            return 'YES';
        }

        return 'NO';
    }

    /**
     * Get the user status for the course.
     *
     * @param int    $userId The user Id
     * @param Course $course The course
     *
     * @return string
     */
    private function getUserStatusForCourse(int $userId, Course $course)
    {
        if (empty($userId)) {
            return 'NO';
        }

        $entityManager = Database::getManager();
        $cuRepo = $entityManager->getRepository(CourseRelUser::class);
        $buySaleTable = Database::get_main_table(self::TABLE_SALE);

        // Check if user bought the course
        $sale = Database::select(
            'COUNT(1) as qty',
            $buySaleTable,
            [
                'where' => [
                    'user_id = ? AND product_type = ? AND product_id = ? AND status = ?' => [
                        $userId,
                        self::PRODUCT_TYPE_COURSE,
                        $course->getId(),
                        self::SALE_STATUS_PENDING,
                    ],
                ],
            ],
            'first'
        );

        if ($sale['qty'] > 0) {
            return 'TMP';
        }

        // Check if user is already subscribe to course
        $userSubscription = $cuRepo->findBy([
            'course' => $course,
            'user' => $userId,
        ]);

        if (!empty($userSubscription)) {
            return 'YES';
        }

        return 'NO';
    }

    /**
     * Runs $callback while holding a named database lock, so two requests cannot process one sale at the same time.
     * Returns false without running it when the lock cannot be taken.
     */
    private function withSaleLock(string $lockName, callable $callback): bool
    {
        $connection = Database::getManager()->getConnection();
        if (!NamedLock::acquire($connection, $lockName, 10)) {
            return false;
        }

        try {
            return $callback();
        } finally {
            NamedLock::release($connection, $lockName);
        }
    }

    /**
     * Update the sale status.
     *
     * @param int $saleId    The sale ID
     * @param int $newStatus The new status
     *
     * @return bool
     */
    private function updateSaleStatus(int $saleId, int $newStatus = self::SALE_STATUS_PENDING)
    {
        $saleTable = Database::get_main_table(self::TABLE_SALE);

        return Database::update(
            $saleTable,
            ['status' => (int) $newStatus],
            ['id = ?' => (int) $saleId]
        );
    }

    /**
     * Search filtered sessions by title and price range.
     *
     * @return array<int, Session>|int
     */
    private function filterSessionList(
        int $start,
        int $end,
        ?string $name = null,
        int $min = 0,
        int $max = 0,
        string $typeResult = 'all',
        int $sessionCategory = 0
    ): array|int {
        $itemTable = Database::get_main_table(self::TABLE_ITEM);
        $sessionTable = Database::get_main_table(TABLE_MAIN_SESSION);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $qb->from($sessionTable, 's')
            ->innerJoin('s', $itemTable, 'i', 's.id = i.product_id')
            ->where('i.product_type = :productType')
            ->setParameter('productType', self::PRODUCT_TYPE_SESSION)
        ;

        if (!empty($name)) {
            $qb->andWhere('s.title LIKE :name')->setParameter('name', '%'.$name.'%');
        }

        if ($min > 0) {
            $qb->andWhere('i.price >= :min')->setParameter('min', (int) $min);
        }

        if ($max > 0) {
            $qb->andWhere('i.price <= :max')->setParameter('max', (int) $max);
        }

        if ($sessionCategory > 0) {
            $qb->andWhere('s.session_category_id = :category')->setParameter('category', (int) $sessionCategory);
        }

        if ('count' === $typeResult) {
            $countRow = $qb->select('COUNT(DISTINCT s.id) AS count')->executeQuery()->fetchAssociative();

            return (int) ($countRow['count'] ?? 0);
        }

        $rows = $qb->select('DISTINCT s.id')
            ->orderBy('s.title', 'ASC')
            ->setFirstResult((int) $start)
            ->setMaxResults((int) $end)
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        $entityManager = Database::getManager();
        $sessions = [];

        foreach ($rows as $row) {
            $sessionId = isset($row['id']) ? (int) $row['id'] : 0;

            if ($sessionId <= 0) {
                continue;
            }

            $session = $entityManager->find(Session::class, $sessionId);

            if ($session instanceof Session) {
                $sessions[] = $session;
            }
        }

        return $sessions;
    }

    /**
     * Search filtered courses by name, and range of price.
     *
     * @param string $name Optional. The name filter
     * @param int    $min  Optional. The minimun price filter
     * @param int    $max  Optional. The maximum price filter
     *
     * @return array<int, Course>|int
     */
    private function filterCourseList(
        int $start,
        int $end,
        ?string $name = null,
        int $min = 0,
        int $max = 0,
        string $typeResult = 'all'
    ): array|int {
        $itemTable = Database::get_main_table(self::TABLE_ITEM);
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $urlTable = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);

        $urlId = api_get_current_access_url_id();

        $min = (float) $min;
        $max = (float) $max;

        $whereConditions = [
            'i.product_type = ? ' => self::PRODUCT_TYPE_COURSE,
        ];

        if (!empty($name)) {
            $whereConditions['AND c.title LIKE %?%'] = $name;
        }

        if (!empty($min)) {
            $whereConditions['AND i.price >= ?'] = $min;
        }

        if (!empty($max)) {
            $whereConditions['AND i.price <= ?'] = $max;
        }

        $whereConditions['AND url.access_url_id = ?'] = $urlId;

        $courseIds = Database::select(
            'c.id',
            "$courseTable c
            INNER JOIN $itemTable i
            ON c.id = i.product_id
            INNER JOIN $urlTable url
            ON c.id = url.c_id
            ",
            ['where' => $whereConditions, 'limit' => "$start, $end"],
            $typeResult
        );

        if ('count' === $typeResult) {
            return $courseIds;
        }

        if (!$courseIds) {
            return [];
        }

        $courses = [];
        foreach ($courseIds as $courseId) {
            $courses[] = Database::getManager()->find(
                Course::class,
                $courseId['id']
            );
        }

        return $courses;
    }

    /**
     * Search filtered subscription sessions by name and optional category.
     *
     * @param string|null $name            Optional. The name filter.
     * @param int         $sessionCategory Optional. Session category id.
     *
     * @return array<int, Session>|int
     */
    private function filterSubscriptionSessionList(
        int $start,
        int $end,
        ?string $name = null,
        string $typeResult = 'all',
        int $sessionCategory = 0
    ): array|int {
        $subscriptionTable = Database::get_main_table(self::TABLE_SUBSCRIPTION);
        $sessionTable = Database::get_main_table(TABLE_MAIN_SESSION);

        $innerJoin = "$subscriptionTable st ON s.id = st.product_id";
        $whereConditions = [
            'st.product_type = ? ' => self::PRODUCT_TYPE_SESSION,
        ];

        if (!empty($name)) {
            $whereConditions['AND s.title LIKE %?%'] = $name;
        }

        if (0 !== $sessionCategory) {
            $whereConditions['AND s.session_category_id = ?'] = $sessionCategory;
        }

        $sessionRows = Database::select(
            'DISTINCT s.id',
            "$sessionTable s INNER JOIN $innerJoin",
            ['where' => $whereConditions, 'limit' => "$start, $end"],
            $typeResult
        );

        if ('count' === $typeResult) {
            return $sessionRows;
        }

        if (!$sessionRows) {
            return [];
        }

        $entityManager = Database::getManager();
        $sessions = [];

        foreach ($sessionRows as $sessionRow) {
            $sessionId = 0;

            if (is_array($sessionRow)) {
                $sessionId = isset($sessionRow['id'])
                    ? (int) $sessionRow['id']
                    : (isset($sessionRow[0]) ? (int) $sessionRow[0] : 0);
            } else {
                $sessionId = (int) $sessionRow;
            }

            if ($sessionId <= 0) {
                continue;
            }

            $session = $entityManager->find(Session::class, $sessionId);

            if ($session) {
                $sessions[] = $session;
            }
        }

        return $sessions;
    }

    /**
     * Search filtered subscription courses by name.
     *
     * @param string $name Optional. The name filter.
     *
     * @return array<int, Course>|int
     */
    private function filterSubscriptionCourseList(
        int $start,
        int $end,
        ?string $name = null,
        string $typeResult = 'all'
    ): array|int {
        $subscriptionTable = Database::get_main_table(self::TABLE_SUBSCRIPTION);
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $urlTable = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);

        $urlId = api_get_current_access_url_id();

        $whereConditions = [
            'st.product_type = ? ' => self::PRODUCT_TYPE_COURSE,
        ];

        if (!empty($name)) {
            $whereConditions['AND c.title LIKE %?%'] = $name;
        }

        $whereConditions['AND url.access_url_id = ?'] = $urlId;

        $courseRows = Database::select(
            'DISTINCT c.id',
            "$courseTable c
        INNER JOIN $subscriptionTable st
            ON c.id = st.product_id
        INNER JOIN $urlTable url
            ON c.id = url.c_id",
            ['where' => $whereConditions, 'limit' => "$start, $end"],
            $typeResult
        );

        if ('count' === $typeResult) {
            return $courseRows;
        }

        if (!$courseRows) {
            return [];
        }

        $entityManager = Database::getManager();
        $courses = [];

        foreach ($courseRows as $courseRow) {
            $courseId = 0;

            if (is_array($courseRow)) {
                $courseId = isset($courseRow['id'])
                    ? (int) $courseRow['id']
                    : (isset($courseRow[0]) ? (int) $courseRow[0] : 0);
            } else {
                $courseId = (int) $courseRow;
            }

            if ($courseId <= 0) {
                continue;
            }

            $course = $entityManager->find(Course::class, $courseId);

            if ($course) {
                $courses[] = $course;
            }
        }

        return $courses;
    }

    /**
     * Update the service sale status.
     *
     * @param int $serviceSaleId The service sale ID
     * @param int $newStatus     The new status
     */
    private function updateServiceSaleStatus(
        int $serviceSaleId,
        int $newStatus = self::SERVICE_STATUS_PENDING
    ): bool {
        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);

        return false !== Database::update(
            $serviceSaleTable,
            ['status' => $newStatus],
            ['id = ?' => $serviceSaleId]
        );
    }

    /**
     * Get the items (courses or sessions) of a coupon.
     *
     * @return array The item data
     */
    private function getItemsCoupons(int $couponId, int $productType): array
    {
        $couponItemTable = Database::get_main_table(self::TABLE_COUPON_ITEM);

        // Deleted courses keep their row: leave them out like a course that no longer exists.
        $deletedCourseCondition = '';
        if (self::PRODUCT_TYPE_COURSE == $productType) {
            $itemTable = Database::get_main_table(TABLE_MAIN_COURSE);
            $select = ['ci.product_id as id', 'it.title'];
            $deletedCourseCondition = ' and it.deleted_at IS NULL';
        } elseif (self::PRODUCT_TYPE_SESSION == $productType) {
            $itemTable = Database::get_main_table(TABLE_MAIN_SESSION);
            $select = ['ci.product_id as id', 'it.title'];
        }

        $couponFrom = "
            $couponItemTable ci
            INNER JOIN $itemTable it
                on it.id = ci.product_id and ci.product_type = $productType$deletedCourseCondition
        ";

        return Database::select(
            $select,
            $couponFrom,
            [
                'where' => [
                    'ci.coupon_id = ? ' => $couponId,
                ],
            ]
        );
    }

    /**
     * Get the services of a coupon.
     *
     * @param int $couponId The coupon ID
     *
     * @return array The service data
     */
    private function getServicesCoupons(int $couponId): array
    {
        $couponServiceTable = Database::get_main_table(self::TABLE_COUPON_SERVICE);
        $serviceTable = Database::get_main_table(self::TABLE_SERVICES);

        $couponFrom = "
            $couponServiceTable cs
            INNER JOIN $serviceTable s
                on s.id = cs.service_id
        ";

        return Database::select(
            ['cs.service_id as id', 's.name'],
            $couponFrom,
            [
                'where' => [
                    'cs.coupon_id = ? ' => $couponId,
                ],
            ]
        );
    }

    /**
     * Get an array of coupons filtered by their status.
     *
     * @param int $status The coupon activation status
     *
     * @return array Coupons data
     */
    private function getDataCoupons(?int $status = null): array
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);

        if (null !== $status) {
            return Database::select(
                ['*'],
                $couponTable,
                [
                    'where' => [
                        ' active = ? ' => (int) $status,
                    ],
                    'order' => 'id DESC',
                ]
            );
        }

        return Database::select(
            ['*'],
            $couponTable,
            [
                'order' => 'id DESC',
            ]
        );
    }

    /**
     * First of the coupons (rows of Database::select() in "all" mode) that still has deliveries left: a coupon
     * applied "0" times has no limit. Done here and not in the SQL because "delivered" is a text column and the
     * number conversion of a text is database-specific.
     *
     * @param array<int, array<string, mixed>> $coupons
     *
     * @return array The coupon, or an empty array
     */
    private static function firstCouponWithinUsageLimit(array $coupons, bool $checkUsageLimit): array
    {
        foreach ($coupons as $coupon) {
            if (!$checkUsageLimit
                || 0 === (int) $coupon['times_applied']
                || (int) $coupon['delivered'] < (int) $coupon['times_applied']
            ) {
                return $coupon;
            }
        }

        return [];
    }

    /**
     * Get data of a coupon for a product (course or service) by the coupon ID.
     *
     * @param int $couponId    The coupon code code
     * @param int $productType The product type
     * @param int $productId   The product ID
     *
     * @return array The coupon data
     */
    private function getDataCoupon(int $couponId, ?int $productType = null, ?int $productId = null, bool $checkUsageLimit = false): array
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);

        if (null == $productType || null == $productId) {
            return Database::select(
                ['*'],
                $couponTable,
                [
                    'where' => [
                        'id = ? ' => $couponId,
                    ],
                ],
                'first'
            );
        }

        $couponItemTable = Database::get_main_table(self::TABLE_COUPON_ITEM);
        $dtmNow = api_get_utc_datetime();

        $couponFrom = "
            $couponTable c
            INNER JOIN $couponItemTable ci
                on ci.coupon_id = c.id
        ";


        $coupons = Database::select(
            ['c.*'],
            $couponFrom,
            [
                'where' => [
                    'c.id = ? AND ' => $couponId,
                    'c.valid_start <= ? AND ' => $dtmNow,
                    'c.valid_end >= ? AND ' => $dtmNow,
                    'c.active = ? AND ' => 1,
                    'ci.product_type = ? AND ' => $productType,
                    'ci.product_id = ?' => $productId,
                ],
            ],
            'all'
        );

        return self::firstCouponWithinUsageLimit($coupons, $checkUsageLimit);
    }

    /**
     * Get data of a coupon for a product (course or service) by the coupon code.
     *
     * @param string $couponCode  The coupon code code
     * @param int    $productType The product type
     * @param int    $productId   The product ID
     *
     * @return array The coupon data
     */
    private function getDataCouponByCode(string $couponCode, ?int $productType = null, ?int $productId = null)
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $couponItemTable = Database::get_main_table(self::TABLE_COUPON_ITEM);
        $dtmNow = api_get_utc_datetime();

        if (null == $productType || null == $productId) {
            return Database::select(
                ['*'],
                $couponTable,
                [
                    'where' => [
                        'code = ? ' => $couponCode,
                    ],
                ],
                'first'
            );
        }

        $couponFrom = "
            $couponTable c
            INNER JOIN $couponItemTable ci
                on ci.coupon_id = c.id
        ";


        $coupons = Database::select(
            ['c.*'],
            $couponFrom,
            [
                'where' => [
                    'c.code = ? AND ' => $couponCode,
                    'c.valid_start <= ? AND ' => $dtmNow,
                    'c.valid_end >= ? AND ' => $dtmNow,
                    'c.active = ? AND ' => 1,
                    'ci.product_type = ? AND ' => $productType,
                    'ci.product_id = ?' => $productId,
                ],
            ],
            'all'
        );

        return self::firstCouponWithinUsageLimit($coupons, true);
    }

    /**
     * Get data of a coupon for a service by the coupon ID.
     *
     * @param int $couponId  The coupon ID
     * @param int $serviceId The service ID
     *
     * @return array The coupon data
     */
    private function getDataCouponService(int $couponId, int $serviceId, bool $checkUsageLimit = false): array
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $couponServiceTable = Database::get_main_table(self::TABLE_COUPON_SERVICE);
        $dtmNow = api_get_utc_datetime();

        $couponFrom = "
            $couponTable c
            INNER JOIN $couponServiceTable cs
                on cs.coupon_id = c.id
        ";


        $coupons = Database::select(
            ['c.*'],
            $couponFrom,
            [
                'where' => [
                    'c.id = ? AND ' => $couponId,
                    'c.valid_start <= ? AND ' => $dtmNow,
                    'c.valid_end >= ? AND ' => $dtmNow,
                    'c.active = ? AND ' => 1,
                    'cs.service_id = ?' => $serviceId,
                ],
            ],
            'all'
        );

        return self::firstCouponWithinUsageLimit($coupons, $checkUsageLimit);
    }

    /**
     * Get data of coupon for a service by the coupon code.
     *
     * @param string $couponCode The coupon code
     * @param int    $serviceId  The service ID
     *
     * @return array The coupon data
     */
    private function getDataCouponServiceByCode(string $couponCode, int $serviceId): array
    {
        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $couponServiceTable = Database::get_main_table(self::TABLE_COUPON_SERVICE);
        $dtmNow = api_get_utc_datetime();

        $couponFrom = "
            $couponTable c
            INNER JOIN $couponServiceTable cs
                on cs.coupon_id = c.id
        ";


        $coupons = Database::select(
            ['c.*'],
            $couponFrom,
            [
                'where' => [
                    'c.code = ? AND ' => $couponCode,
                    'c.valid_start <= ? AND ' => $dtmNow,
                    'c.valid_end >= ? AND ' => $dtmNow,
                    'c.active = ? AND ' => 1,
                    'cs.service_id = ?' => $serviceId,
                ],
            ],
            'all'
        );

        return self::firstCouponWithinUsageLimit($coupons, true);
    }

    /**
     * Update a coupon.
     */
    private function updateCoupon(array $coupon): void
    {
        $couponExist = $this->getCouponByCode($coupon['code']);
        if (!$couponExist) {
            Display::addFlash(
                Display::return_message(
                    $this->get_lang('CouponNoExists'),
                    'error',
                    false
                )
            );

            return;
        }

        $values = [
            'valid_start' => $coupon['valid_start'],
            'valid_end' => $coupon['valid_end'],
            'times_applied' => max(0, (int) ($coupon['times_applied'] ?? 0)),
            'active' => $coupon['active'],
        ];

        Database::update(
            self::TABLE_COUPON,
            $values,
            ['id = ?' => $coupon['id']]
        );
    }

    /**
     * Register a coupon.
     */
    private function registerCoupon(array $coupon): int
    {
        $couponExist = $this->getCouponByCode($coupon['code']);
        if ($couponExist) {
            Display::addFlash(
                Display::return_message(
                    $this->get_lang('CouponCodeUsed'),
                    'error',
                    false
                )
            );

            return 0;
        }

        $values = [
            'code' => (string) $coupon['code'],
            'discount_type' => (int) $coupon['discount_type'],
            'discount_amount' => $coupon['discount_amount'],
            'times_applied' => max(0, (int) ($coupon['times_applied'] ?? 0)),
            'valid_start' => $coupon['valid_start'],
            'valid_end' => $coupon['valid_end'],
            'delivered' => 0,
            'active' => $coupon['active'],
        ];

        return Database::insert(self::TABLE_COUPON, $values);
    }

    /**
     * Register a coupon item.
     *
     * @param int $couponId    The coupon ID
     * @param int $productType The product type
     * @param int $productId   The product ID
     */
    private function registerCouponItem(int $couponId, int $productType, int $productId): void
    {
        $coupon = $this->getDataCoupon($couponId);
        if (empty($coupon)) {
            Display::addFlash(
                Display::return_message(
                    $this->get_lang('CouponNoExists'),
                    'error',
                    false
                )
            );

            return;
        }

        $values = [
            'coupon_id' => $couponId,
            'product_type' => $productType,
            'product_id' => $productId,
        ];

        Database::insert(self::TABLE_COUPON_ITEM, $values);
    }

    /**
     * Remove all coupon items for a product type and coupon ID.
     *
     * @param int $productType The product type
     * @param int $couponId    The coupon ID
     */
    private function deleteCouponItemsByCoupon(int $productType, int $couponId): void
    {
        Database::delete(
            Database::get_main_table(self::TABLE_COUPON_ITEM),
            [
                'product_type = ? AND ' => $productType,
                'coupon_id = ?' => $couponId,
            ]
        );
    }

    /**
     * Register a coupon service.
     *
     * @param int $couponId  The coupon ID
     * @param int $serviceId The service ID
     */
    private function registerCouponService(int $couponId, int $serviceId): void
    {
        $coupon = $this->getDataCoupon($couponId);
        if (empty($coupon)) {
            Display::addFlash(
                Display::return_message(
                    $this->get_lang('CouponNoExists'),
                    'error',
                    false
                )
            );

            return;
        }

        $values = [
            'coupon_id' => $couponId,
            'service_id' => $serviceId,
        ];

        Database::insert(self::TABLE_COUPON_SERVICE, $values);
    }

    /**
     * Remove all coupon services for a product type and coupon ID.
     */
    private function deleteCouponServicesByCoupon(int $couponId): void
    {
        Database::delete(
            Database::get_main_table(self::TABLE_COUPON_SERVICE),
            [
                'coupon_id = ?' => (int) $couponId,
            ]
        );
    }

    /**
     * Get an array of subscriptions.
     *
     * @return array Subscriptions data
     */
    private function getDataSubscriptions(int $productType, int $productId): array
    {
        $subscriptionTable = Database::get_main_table(self::TABLE_SUBSCRIPTION);

        return Database::select(
            ['*'],
            $subscriptionTable,
            [
                'where' => [
                    'product_type = ? AND ' => (int) $productType,
                    'product_id = ?  ' => (int) $productId,
                ],
                'order' => 'duration ASC',
            ]
        );
    }

    /**
     * Get data of a subscription for a product (course or service) by the subscription ID.
     *
     * @param int $productType The product type
     * @param int $productId   The product ID
     * @param int $duration    The duration (in seconds)
     *
     * @return array The subscription data
     */
    private function getDataSubscription(int $productType, int $productId, int $duration): array
    {
        $subscriptionTable = Database::get_main_table(self::TABLE_SUBSCRIPTION);

        return Database::select(
            ['*'],
            $subscriptionTable,
            [
                'where' => [
                    'product_type = ? AND ' => $productType,
                    'product_id = ? AND ' => $productId,
                    'duration = ? ' => $duration,
                ],
            ],
            'first'
        );
    }

    /**
     * Update a subscription.
     */
    public function updateSubscription(int $productType, int $productId, int $taxPerc): bool
    {
        $values = [
            'tax_perc' => $taxPerc,
        ];

        return Database::update(
            self::TABLE_SUBSCRIPTION,
            $values,
            [
                'product_type = ? AND ' => $productType,
                'product_id = ?' => $productId,
            ]
        ) > 0;
    }

    /**
     * Register a subscription.
     */
    private function registerSubscription(array $subscription, array $frequency): bool
    {
        $values = [
            'product_type' => (int) $subscription['product_type'],
            'product_id' => (int) $subscription['product_id'],
            'duration' => (int) $frequency['duration'],
            'currency_id' => (int) $subscription['currency_id'],
            'tax_perc' => null !== $subscription['tax_perc'] ? (int) $subscription['tax_perc'] : null,
            'price' => (float) $frequency['price'],
        ];

        $result = Database::insert(
            Database::get_main_table(self::TABLE_SUBSCRIPTION),
            $values
        );

        return false !== $result;
    }

    /**
     * Update the subscription sale status.
     *
     * @param int $saleId    The sale ID
     * @param int $newStatus The new status
     */
    private function updateSubscriptionSaleStatus(int $saleId, int $newStatus = self::SALE_STATUS_PENDING): void
    {
        $saleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);

        Database::update(
            $saleTable,
            ['status' => $newStatus],
            ['id = ?' => $saleId]
        );
    }

    /**
     * Get the user status for the subscription session.
     *
     * @param int     $userId  The user ID
     * @param Session $session The session
     */
    private function getUserStatusForSubscriptionSession(int $userId, Session $session): string
    {
        if (empty($userId)) {
            return 'NO';
        }

        $scuRepo = Database::getManager()->getRepository(SessionRelCourseRelUser::class);

        $buySaleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);

        // Check if user bought the course
        $sale = Database::select(
            'COUNT(1) as qty',
            $buySaleTable,
            [
                'where' => [
                    'user_id = ? AND product_type = ? AND product_id = ? AND status = ? AND (expired is NULL OR expired <> ?)' => [
                        $userId,
                        self::PRODUCT_TYPE_SESSION,
                        $session->getId(),
                        self::SALE_STATUS_PENDING,
                        1,
                    ],
                ],
            ],
            'first'
        );

        if ($sale['qty'] > 0) {
            return 'TMP';
        }

        // Check if user is already subscribed to session
        $userSubscription = $scuRepo->findBy([
            'session' => $session,
            'user' => $userId,
        ]);

        if (!empty($userSubscription)) {
            return 'YES';
        }

        return 'NO';
    }

    /**
     * Get the user status for the subscription course.
     *
     * @param int    $userId The user Id
     * @param Course $course The course
     */
    private function getUserStatusForSubscriptionCourse(int $userId, Course $course): string
    {
        if (empty($userId)) {
            return 'NO';
        }

        $cuRepo = Database::getManager()->getRepository(CourseRelUser::class);
        $buySaleTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_SALE);

        // Check if user bought the course
        $sale = Database::select(
            'COUNT(1) as qty',
            $buySaleTable,
            [
                'where' => [
                    'user_id = ? AND product_type = ? AND product_id = ? AND status = ? AND (expired is NULL OR expired <> ?)' => [
                        $userId,
                        self::PRODUCT_TYPE_COURSE,
                        $course->getId(),
                        self::SALE_STATUS_PENDING,
                        1,
                    ],
                ],
            ],
            'first'
        );

        if ($sale['qty'] > 0) {
            return 'TMP';
        }

        // Check if a user is already subscribed to course
        $userSubscription = $cuRepo->findBy([
            'course' => $course,
            'user' => $userId,
        ]);

        if (!empty($userSubscription)) {
            return 'YES';
        }

        return 'NO';
    }

    private function hasExtraFieldValueRow(string $table, int $extraFieldId, int $userId): bool
    {
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $id = $qb->select('id')
            ->from($table)
            ->where('field_id = :fieldId')
            ->andWhere('item_id = :userId')
            ->setMaxResults(1)
            ->setParameter('fieldId', $extraFieldId)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchOne()
        ;

        return false !== $id;
    }

    /**
     * Return the value column used by extra_field_values in the current schema.
     */
    private function getExtraFieldValueColumn(): string
    {
        static $column = null;

        if (null !== $column) {
            return $column;
        }

        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $columnNames = array_keys(Database::getManager()->getConnection()->createSchemaManager()->introspectTable($table)->getColumns());

        foreach ($columnNames as $fieldName) {
            if ('field_value' === $fieldName) {
                $column = 'field_value';

                return $column;
            }

            if ('value' === $fieldName) {
                $column = 'value';

                return $column;
            }
        }

        throw new RuntimeException('No supported value column found in extra_field_values.');
    }

    /**
     * Return timestamp columns available on extra_field_values.
     * Some Chamilo 2 installations enforce NOT NULL created_at/updated_at.
     *
     * @return string[]
     */
    private function getExtraFieldValueTimestampColumns(): array
    {
        static $columns = null;

        if (null !== $columns) {
            return $columns;
        }

        $columns = [];
        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $columnNames = array_keys(Database::getManager()->getConnection()->createSchemaManager()->introspectTable($table)->getColumns());

        foreach ($columnNames as $fieldName) {
            if (in_array($fieldName, ['created_at', 'updated_at'], true)) {
                $columns[] = $fieldName;
            }
        }

        return $columns;
    }

    /**
     * Save a JSON payload in a user extra field value.
     */
    public function saveUserExtraFieldJsonValue(int $userId, int $extraFieldId, array $payload): void
    {
        $userId = (int) $userId;
        $extraFieldId = (int) $extraFieldId;

        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $valueColumn = $this->getExtraFieldValueColumn();
        $jsonValue = json_encode($payload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        if ($this->hasExtraFieldValueRow($table, $extraFieldId, $userId)) {
            $updateData = [
                $valueColumn => $jsonValue,
            ];

            if (in_array('updated_at', $this->getExtraFieldValueTimestampColumns(), true)) {
                $updateData['updated_at'] = api_get_utc_datetime();
            }

            Database::update(
                $table,
                $updateData,
                [
                    'field_id = ? AND item_id = ?' => [$extraFieldId, $userId],
                ]
            );

            return;
        }

        $insertData = [
            'field_id' => $extraFieldId,
            'item_id' => $userId,
            $valueColumn => $jsonValue,
        ];

        $timestampColumns = $this->getExtraFieldValueTimestampColumns();
        if (!empty($timestampColumns)) {
            $now = api_get_utc_datetime();

            if (in_array('created_at', $timestampColumns, true)) {
                $insertData['created_at'] = $now;
            }

            if (in_array('updated_at', $timestampColumns, true)) {
                $insertData['updated_at'] = $now;
            }
        }

        Database::insert($table, $insertData);
    }

    /**
     * Build the JSON payload for a granted benefit relation.
     */
    public function buildBenefitPayloadFromRelation(array $relation, string $expiry): ?array
    {
        $variable = (string) ($relation['variable'] ?? '');
        $grantedValue = (int) ($relation['granted_value'] ?? 0);

        if ($grantedValue <= 0 || '' === $variable) {
            return null;
        }

        switch ($variable) {
            case 'buycourses_max_courses':
                return [
                    'limit' => $grantedValue,
                    'expiry' => $expiry,
                ];

            case 'buycourses_hosting_limit':
                return [
                    'limit' => $grantedValue,
                    'expiry' => $expiry,
                ];

            case 'buycourses_document_quota':
                return [
                    'quota_mb' => $grantedValue,
                    'expiry' => $expiry,
                ];

            default:
                return null;
        }
    }

    /**
     * Return a decoded payload by extra field variable.
     */
    public function getUserBenefitPayloadByVariable(int $userId, string $variable): ?array
    {
        $userId = (int) $userId;

        $extraFieldTable = Database::get_main_table(TABLE_EXTRA_FIELD);
        $valueTable = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $valueColumn = $this->getExtraFieldValueColumn();

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $row = $qb->select('efv.'.$valueColumn.' AS benefit_value')
            ->from($extraFieldTable, 'ef')
            ->innerJoin('ef', $valueTable, 'efv', 'efv.field_id = ef.id')
            ->where('ef.variable = :variable')
            ->andWhere('efv.item_id = :userId')
            ->setMaxResults(1)
            ->setParameter('variable', $variable)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchAssociative()
        ;

        if (false === $row) {
            return null;
        }

        $decoded = json_decode((string) ($row['benefit_value'] ?? ''), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Check whether a stored benefit payload is expired.
     */
    public function isBenefitPayloadExpired(?array $payload): bool
    {
        if (empty($payload) || empty($payload['expiry'])) {
            return true;
        }

        try {
            $expiry = new DateTimeImmutable((string) $payload['expiry']);
            $now = new DateTimeImmutable('now');

            return $expiry < $now;
        } catch (Throwable $exception) {
            return true;
        }
    }

    /**
     * Return active max courses limit for a user.
     */
    public function getActiveMaxCoursesLimit(int $userId): ?int
    {
        $payload = $this->getUserBenefitPayloadByVariable($userId, 'buycourses_max_courses');

        if ($this->isBenefitPayloadExpired($payload)) {
            return null;
        }

        return isset($payload['limit']) ? (int) $payload['limit'] : null;
    }

    /**
     * Return active hosting limit for a user.
     */
    public function getActiveHostingLimit(int $userId): ?int
    {
        $payload = $this->getUserBenefitPayloadByVariable($userId, 'buycourses_hosting_limit');

        if ($this->isBenefitPayloadExpired($payload)) {
            return null;
        }

        return isset($payload['limit']) ? (int) $payload['limit'] : null;
    }

    /**
     * Return active document quota in MB for a user.
     */
    public function getActiveDocumentQuotaMb(int $userId): ?int
    {
        $payload = $this->getUserBenefitPayloadByVariable($userId, 'buycourses_document_quota');

        if ($this->isBenefitPayloadExpired($payload)) {
            return null;
        }

        return isset($payload['quota_mb']) ? (int) $payload['quota_mb'] : null;
    }

    /**
     * Count managed courses for a user.
     */
    public function countManagedCoursesByUser(int $userId): int
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return 0;
        }

        $table = Database::get_main_table(TABLE_MAIN_COURSE_USER);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $row = $qb->select('COUNT(DISTINCT c_id) AS total')
            ->from($table)
            ->where('user_id = :userId')
            ->andWhere('status = :status')
            ->andWhere('(relation_type IS NULL OR relation_type <> :hrm)')
            ->setParameter('userId', $userId)
            ->setParameter('status', COURSEMANAGER)
            ->setParameter('hrm', COURSE_RELATION_TYPE_HRM)
            ->executeQuery()
            ->fetchAssociative()
        ;

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Count managed courses that are not linked to a BuyCourses service.
     */
    public function countStandardManagedCoursesByUser(int $userId): int
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return 0;
        }

        if (!$this->hasSubscriptionCourseInfrastructure()) {
            return $this->countManagedCoursesByUser($userId);
        }

        $courseUserTable = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $subscriptionCourseTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $row = $qb->select('COUNT(DISTINCT cru.c_id) AS total')
            ->from($courseUserTable, 'cru')
            ->leftJoin('cru', $subscriptionCourseTable, 'sc', "sc.course_id = cru.c_id AND sc.status <> 'deleted' AND sc.deleted_at IS NULL")
            ->where('cru.user_id = :userId')
            ->andWhere('cru.status = :status')
            ->andWhere('(cru.relation_type IS NULL OR cru.relation_type <> :hrm)')
            ->andWhere('sc.id IS NULL')
            ->setParameter('userId', $userId)
            ->setParameter('status', COURSEMANAGER)
            ->setParameter('hrm', COURSE_RELATION_TYPE_HRM)
            ->executeQuery()
            ->fetchAssociative()
        ;

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Return service labels for paid courses managed by the current user.
     *
     * @param int[] $courseIds
     *
     * @return array<int, array{serviceName: string}>
     */
    public function getManagedCourseServiceLabelsForUser(int $userId, array $courseIds): array
    {
        $userId = (int) $userId;
        $courseIds = array_values(array_unique(array_filter(
            array_map('intval', $courseIds),
            static fn (int $courseId): bool => $courseId > 0
        )));

        if ($userId <= 0 || empty($courseIds) || !$this->hasSubscriptionCourseInfrastructure()) {
            return [];
        }

        $courseIds = array_slice($courseIds, 0, 100);
        $subscriptionCourseTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $courseUserTable = Database::get_main_table(TABLE_MAIN_COURSE_USER);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $rows = $qb->select('sc.course_id', 's.name AS service_name')
            ->from($subscriptionCourseTable, 'sc')
            ->innerJoin('sc', $servicesTable, 's', 's.id = sc.service_id')
            ->innerJoin('sc', $courseTable, 'c', 'c.id = sc.course_id')
            ->innerJoin(
                'sc',
                $courseUserTable,
                'cru',
                'cru.c_id = sc.course_id AND cru.user_id = :userId AND cru.status = :status'
                .' AND (cru.relation_type IS NULL OR cru.relation_type <> :hrm)'
            )
            ->where('sc.course_id IN (:courseIds)')
            ->andWhere("sc.status <> 'deleted'")
            ->andWhere('sc.deleted_at IS NULL')
            ->orderBy('sc.course_id', 'ASC')
            ->setParameter('userId', $userId)
            ->setParameter('status', COURSEMANAGER)
            ->setParameter('hrm', COURSE_RELATION_TYPE_HRM)
            ->setParameter('courseIds', $courseIds, ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        $labels = [];
        foreach ($rows as $row) {
            $courseId = (int) ($row['course_id'] ?? 0);
            $serviceName = trim((string) ($row['service_name'] ?? ''));

            if ($courseId <= 0 || '' === $serviceName) {
                continue;
            }

            $labels[$courseId] = [
                'serviceName' => $serviceName,
            ];
        }

        return $labels;
    }

    /**
     * Return the effective max courses limit for a user.
     * Active service benefit wins over the global setting.
     * Zero means unlimited.
     */
    public function getEffectiveMaxCoursesLimitForUser(int $userId): int
    {
        $userId = (int) $userId;

        if ($this->isPlatformAdminUser($userId)) {
            return 0;
        }

        $serviceLimit = $this->getActiveMaxCoursesLimit($userId);
        $globalLimit = (int) api_get_setting('platform.max_courses_per_user');

        if (null !== $serviceLimit && $serviceLimit > 0 && $globalLimit > 0) {
            return max($globalLimit, $serviceLimit);
        }

        if (null !== $serviceLimit && $serviceLimit > 0) {
            return $serviceLimit;
        }

        return max(0, $globalLimit);
    }

    /**
     * Return a detailed status for course creation capability.
     */
    public function getCourseCreationCapabilityStatus(int $userId): array
    {
        $userId = (int) $userId;

        if ($this->isPlatformAdminUser($userId)) {
            return [
                'canCreate' => true,
                'currentCount' => 0,
                'effectiveLimit' => 0,
                'serviceLimit' => null,
                'globalLimit' => 0,
                'limitSource' => 'admin',
                'message' => '',
            ];
        }

        $currentCount = $this->countManagedCoursesByUser($userId);
        $serviceLimit = $this->getActiveMaxCoursesLimit($userId);
        $globalLimit = (int) api_get_setting('platform.max_courses_per_user');
        $effectiveLimit = $this->getEffectiveMaxCoursesLimitForUser($userId);

        $source = 'unlimited';
        if (null !== $serviceLimit && $serviceLimit > 0) {
            $source = 'service';
        } elseif ($globalLimit > 0) {
            $source = 'global';
        }

        $canCreate = $effectiveLimit <= 0 || $currentCount < $effectiveLimit;

        $message = '';
        if (!$canCreate) {
            if ($effectiveLimit <= 0) {
                $message = 'You cannot create more courses at this time.';
            } elseif ('service' === $source) {
                $message = sprintf(
                    'You already manage %d courses and your active service allows up to %d. To create another course, you need a higher service limit or reduce your current active courses.',
                    $currentCount,
                    $effectiveLimit
                );
            } else {
                $message = sprintf(
                    'You already manage %d courses and the platform currently allows up to %d for your account. You cannot create more courses right now.',
                    $currentCount,
                    $effectiveLimit
                );
            }
        }

        return [
            'canCreate' => $canCreate,
            'currentCount' => $currentCount,
            'effectiveLimit' => $effectiveLimit,
            'serviceLimit' => $serviceLimit,
            'globalLimit' => $globalLimit,
            'limitSource' => $source,
            'message' => $message,
        ];
    }

    /**
     * Build course creation options exposed to the modern course creation page.
     */
    public function getCourseCreationOptionsForUser(int $userId): array
    {
        $userId = (int) $userId;
        $standardOption = $this->getStandardCourseCreationOptionForUser($userId);
        $serviceOptions = $this->getDisplayedServiceCourseCreationOptionsForUser($userId);

        $hasAvailableService = false;
        foreach ($serviceOptions as $serviceOption) {
            if (!empty($serviceOption['available'])) {
                $hasAvailableService = true;

                break;
            }
        }

        return [
            'canCreate' => !empty($standardOption['available']) || $hasAvailableService,
            'hasServiceOptions' => !empty($serviceOptions),
            'standard' => $standardOption,
            'services' => $serviceOptions,
        ];
    }

    /**
     * Return the standard platform limits shown as the first course creation option.
     */
    public function getStandardCourseCreationOptionForUser(int $userId): array
    {
        $userId = (int) $userId;
        $currentCount = $this->countStandardManagedCoursesByUser($userId);
        $globalMaxCourses = max(0, (int) api_get_setting('platform.max_courses_per_user'));
        $hostingLimit = max(0, (int) api_get_setting('platform.hosting_limit_users_per_course'));
        $documentQuotaMb = max(0, (int) api_get_setting('document.default_document_quotum'));
        $activeServiceLimit = $this->getActiveMaxCoursesLimit($userId);
        $effectiveMaxCourses = null !== $activeServiceLimit && $activeServiceLimit > 0
            ? $activeServiceLimit
            : $globalMaxCourses;
        $available = $effectiveMaxCourses <= 0 || $currentCount < $effectiveMaxCourses;

        return [
            'type' => 'standard',
            'id' => null,
            'label' => $this->get_lang('StandardCourseOption'),
            'description' => $this->get_lang('StandardCourseOptionDescription'),
            'available' => $available,
            'disabledReason' => $available ? null : 'platform_limit_reached',
            'currentCourses' => $currentCount,
            'maxCourses' => $effectiveMaxCourses,
            'hostingLimit' => $hostingLimit,
            'documentQuotaMb' => $documentQuotaMb,
            'buyUrl' => null,
            'serviceId' => null,
            'serviceSaleId' => null,
        ];
    }

    /**
     * Return service options configured to appear on the course creation page.
     */
    public function getDisplayedServiceCourseCreationOptionsForUser(int $userId): array
    {
        $userId = (int) $userId;
        if ($userId <= 0 || 'true' !== $this->get('include_services') || !$this->hasCourseCreationServiceInfrastructure()) {
            return [];
        }

        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $serviceIds = Database::select(
            'id',
            $servicesTable,
            [
                'where' => [
                    'display_on_course_creation_page = ? AND applies_to = ? AND visibility = ?' => [
                        1,
                        self::SERVICE_TYPE_USER,
                        1,
                    ],
                ],
                'ORDER' => 'id ASC',
            ]
        );

        $preferredActiveServiceIds = [];
        foreach ($this->getHighestActiveUserServiceSales($userId) as $preferredActiveServiceSale) {
            $preferredServiceId = (int) ($preferredActiveServiceSale['service_id'] ?? 0);
            if ($preferredServiceId > 0) {
                $preferredActiveServiceIds[$preferredServiceId] = true;
            }
        }

        $options = [];
        foreach ($serviceIds as $serviceRow) {
            $serviceId = (int) ($serviceRow['id'] ?? 0);
            if ($serviceId <= 0) {
                continue;
            }

            $service = $this->getService($serviceId);
            if (empty($service)) {
                continue;
            }

            $benefits = $this->getServiceCourseCreationBenefitValues($serviceId);
            $activeSale = $this->getBestActiveServiceSaleForCourseCreation($userId, $serviceId, $benefits['maxCourses']);
            if (!$this->isServiceActive($service) && null === $activeSale) {
                continue;
            }
            $usedCourses = null !== $activeSale
                ? $this->countCoursesLinkedToServiceSale((int) $activeSale['id'])
                : 0;

            $hasActiveSale = null !== $activeSale;
            $purchaseUpsaleChainBlock = !$hasActiveSale
                ? $this->getServicePurchaseUpsaleChainBlock($serviceId, $userId)
                : null;
            $upgradeOffer = !$hasActiveSale && null === $purchaseUpsaleChainBlock
                ? $this->getServiceUpgradeOffer($serviceId, $userId)
                : null;
            $availableByLimit = $benefits['maxCourses'] <= 0 || $usedCourses < $benefits['maxCourses'];
            $available = $hasActiveSale && $availableByLimit;

            $disabledReason = null;
            if (!$hasActiveSale && null === $purchaseUpsaleChainBlock) {
                $disabledReason = 'service_not_purchased';
            } elseif (!$availableByLimit) {
                $disabledReason = 'service_course_limit_reached';
            }

            $options[] = [
                'type' => 'service',
                'id' => $serviceId,
                'label' => (string) ($service['name'] ?? ''),
                'description' => $this->filterServiceMultilingualHtml((string) ($service['description'] ?? '')),
                'available' => $available,
                'disabledReason' => $disabledReason,
                'serviceId' => $serviceId,
                'serviceSaleId' => null !== $activeSale ? (int) $activeSale['id'] : null,
                'preferredForCourseCreation' => $hasActiveSale && isset($preferredActiveServiceIds[$serviceId]),
                'currentCourses' => $usedCourses,
                'usedCourses' => $usedCourses,
                'maxCourses' => $benefits['maxCourses'],
                'hostingLimit' => $benefits['hostingLimit'],
                'documentQuotaMb' => $benefits['documentQuotaMb'],
                'aiFeatures' => $benefits['aiFeatures'],
                'aiFeatureSummary' => $this->getAiCourseFeatureSummary($benefits['aiFeatures']),
                'price' => $service['price_label'] ?? ($service['price_with_tax'] ?? ($service['price'] ?? null)),
                'currency' => $service['iso_code'] ?? null,
                'isUpgrade' => null !== $upgradeOffer,
                'purchaseBlockedByActiveUpsaleChain' => null !== $purchaseUpsaleChainBlock,
                'buyLabel' => $this->get_lang(null !== $upgradeOffer ? 'Upgrade' : 'Buy'),
                'upgradeFromServiceName' => null !== $upgradeOffer
                    ? (string) ($upgradeOffer['source_service_name'] ?? '')
                    : null,
                'upgradePrice' => null !== $upgradeOffer
                    ? (string) ($upgradeOffer['upgrade_price_without_tax_formatted'] ?? '')
                    : null,
                'buyUrl' => null !== $purchaseUpsaleChainBlock
                    || (null !== $upgradeOffer && empty($upgradeOffer['purchasable']))
                    ? null
                    : api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/service_process.php?i='.$serviceId.'&t='.self::SERVICE_TYPE_USER,
                'informationUrl' => api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/service_information.php?service_id='.$serviceId,
                'informationLabel' => get_lang('More information'),
            ];
        }

        return $options;
    }

    /**
     * Check whether an active visible course-creation service increases a numeric benefit.
     */
    public function hasActiveDisplayedCourseCreationServiceBenefit(string $variable, int $greaterThan = 0): bool
    {
        if ('true' !== $this->get('include_services') || !$this->hasCourseCreationServiceInfrastructure()) {
            return false;
        }

        $availableFields = $this->getAvailableBenefitExtraFields();
        $extraFieldId = (int) ($availableFields[$variable]['id'] ?? 0);
        if ($extraFieldId <= 0) {
            return false;
        }

        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $serviceRelTable = Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD);
        $greaterThan = max(0, $greaterThan);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $found = $qb->select('1')
            ->from($servicesTable, 's')
            ->innerJoin('s', $serviceRelTable, 'rel', 'rel.service_id = s.id')
            ->where('s.display_on_course_creation_page = 1')
            ->andWhere('s.applies_to = :appliesTo')
            ->andWhere('s.visibility = 1')
            ->andWhere('s.active = 1')
            ->andWhere('rel.extra_field_id = :extraFieldId')
            ->andWhere('rel.granted_value > :greaterThan')
            ->setMaxResults(1)
            ->setParameter('appliesTo', self::SERVICE_TYPE_USER)
            ->setParameter('extraFieldId', $extraFieldId)
            ->setParameter('greaterThan', $greaterThan)
            ->executeQuery()
            ->fetchOne()
        ;

        return false !== $found;
    }

    /**
     * Check whether an active visible course-creation service includes an AI course feature.
     */
    public function hasActiveDisplayedCourseCreationServiceAiFeature(string $feature): bool
    {
        $features = $this->normalizeAiCourseFeatures([$feature]);
        if (empty($features)
            || 'true' !== $this->get('include_services')
            || !$this->hasCourseCreationServiceInfrastructure()) {
            return false;
        }

        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $rows = $qb->select('ai_course_features_json')
            ->from($servicesTable)
            ->where('display_on_course_creation_page = 1')
            ->andWhere('applies_to = :appliesTo')
            ->andWhere('visibility = 1')
            ->andWhere('active = 1')
            ->orderBy('id', 'ASC')
            ->setParameter('appliesTo', self::SERVICE_TYPE_USER)
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        $feature = $features[0];
        foreach ($rows as $row) {
            $serviceFeatures = $this->normalizeAiCourseFeatures($row['ai_course_features_json'] ?? []);
            if (in_array($feature, $serviceFeatures, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a user already owns an active service including an AI course feature.
     */
    public function userHasActiveAiCourseFeatureService(int $userId, string $feature): bool
    {
        $userId = (int) $userId;
        $features = $this->normalizeAiCourseFeatures([$feature]);
        if ($userId <= 0 || empty($features)) {
            return false;
        }

        $feature = $features[0];
        foreach ($this->getHighestActiveUserServiceSales($userId) as $serviceSale) {
            $serviceId = (int) ($serviceSale['service_id'] ?? 0);
            if ($serviceId <= 0) {
                continue;
            }

            $service = $this->getService($serviceId);
            if (empty($service)) {
                continue;
            }

            $serviceFeatures = $this->normalizeAiCourseFeatures($service['ai_course_features_json'] ?? []);
            if (in_array($feature, $serviceFeatures, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return benefit values configured for a service and useful on course creation.
     */
    public function getServiceCourseCreationBenefitValues(int $serviceId): array
    {
        $configurations = $this->getServiceBenefitConfigurations($serviceId);

        $service = $this->getService($serviceId);

        return [
            'maxCourses' => (int) ($configurations[self::EXTRA_FIELD_MAX_COURSES]['granted_value'] ?? 0),
            'hostingLimit' => (int) ($configurations[self::EXTRA_FIELD_HOSTING_LIMIT]['granted_value'] ?? 0),
            'documentQuotaMb' => (int) ($configurations[self::EXTRA_FIELD_DOCUMENT_QUOTA]['granted_value'] ?? 0),
            'aiFeatures' => !empty($service) && is_array($service)
                ? $this->normalizeAiCourseFeatures($service['ai_course_features_json'] ?? [])
                : [],
        ];
    }

    /**
     * Validate that a selected service sale can be used to create a course with BuyCourses benefits.
     */
    public function getCourseCreationServiceSaleSelectionStatus(int $userId, int $serviceSaleId): array
    {
        $userId = (int) $userId;
        $serviceSaleId = (int) $serviceSaleId;

        if ($userId <= 0 || $serviceSaleId <= 0) {
            return [
                'valid' => false,
                'message' => $this->get_lang('InvalidCourseCreationServiceSelection'),
                'reason' => 'invalid_selection',
                'sale' => null,
            ];
        }

        if ('true' !== $this->get('include_services')) {
            return [
                'valid' => false,
                'message' => $this->get_lang('BuyCoursesServicesDisabled'),
                'reason' => 'services_disabled',
                'sale' => null,
            ];
        }

        if (!$this->hasCourseCreationServiceInfrastructure()) {
            return [
                'valid' => false,
                'message' => $this->get_lang('SelectedServiceUnavailableForCourseCreation'),
                'reason' => 'service_infrastructure_unavailable',
                'sale' => null,
            ];
        }

        $salesTable = Database::get_main_table(self::TABLE_SERVICES_SALE);
        $servicesTable = Database::get_main_table(self::TABLE_SERVICES);
        $now = api_get_utc_datetime();

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $sale = $qb->select(
            'ss.*',
            's.name AS service_name',
            's.display_on_course_creation_page',
            's.applies_to',
            's.visibility',
            's.renewable'
        )
            ->from($salesTable, 'ss')
            ->innerJoin('ss', $servicesTable, 's', 's.id = ss.service_id')
            ->where('ss.id = :serviceSaleId')
            ->andWhere('ss.buyer_id = :userId')
            ->andWhere('ss.status = :status')
            ->andWhere('ss.date_end >= :now')
            ->andWhere('s.display_on_course_creation_page = 1')
            ->andWhere('s.applies_to = :appliesTo')
            ->andWhere('s.visibility = 1')
            ->setMaxResults(1)
            ->setParameter('serviceSaleId', $serviceSaleId)
            ->setParameter('userId', $userId)
            ->setParameter('status', self::SERVICE_STATUS_COMPLETED)
            ->setParameter('now', $now)
            ->setParameter('appliesTo', self::SERVICE_TYPE_USER)
            ->executeQuery()
            ->fetchAssociative()
        ;
        if (!is_array($sale)) {
            return [
                'valid' => false,
                'message' => $this->get_lang('SelectedServiceUnavailableForCourseCreation'),
                'reason' => 'service_sale_unavailable',
                'sale' => null,
            ];
        }

        $benefits = $this->getServiceCourseCreationBenefitValues((int) $sale['service_id']);
        $usedCourses = $this->countCoursesLinkedToServiceSale($serviceSaleId);
        $maxCourses = max(0, (int) ($benefits['maxCourses'] ?? 0));

        $sale['max_courses_with_benefits'] = max(0, (int) ($benefits['maxCourses'] ?? 0));
        $sale['hosting_limit'] = max(0, (int) ($benefits['hostingLimit'] ?? 0));
        $sale['document_quota_mb'] = max(0, (int) ($benefits['documentQuotaMb'] ?? 0));
        $sale['ai_features'] = $this->normalizeAiCourseFeatures($benefits['aiFeatures'] ?? []);

        if ($maxCourses > 0 && $usedCourses >= $maxCourses) {
            return [
                'valid' => false,
                'message' => sprintf(
                    $this->get_lang('SelectedServiceCourseLimitReached'),
                    $maxCourses
                ),
                'reason' => 'service_course_limit_reached',
                'sale' => $sale,
            ];
        }

        return [
            'valid' => true,
            'message' => '',
            'reason' => null,
            'sale' => $sale,
            'benefits' => $benefits,
            'usedCourses' => $usedCourses,
            'maxCourses' => $maxCourses,
        ];
    }

    /**
     * Return the active service sale with more remaining course slots for the requested service.
     */
    public function getBestActiveServiceSaleForCourseCreation(int $userId, int $serviceId, int $maxCourses = 0): ?array
    {
        $userId = (int) $userId;
        $serviceId = (int) $serviceId;
        $maxCourses = max(0, (int) $maxCourses);

        if ($userId <= 0 || $serviceId <= 0 || !$this->hasCourseCreationServiceInfrastructure()) {
            return null;
        }

        $servicesSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $rows = $qb->select('*')
            ->from($servicesSaleTable)
            ->where('buyer_id = :userId')
            ->andWhere('service_id = :serviceId')
            ->andWhere('status = :status')
            ->andWhere('date_end >= :now')
            ->orderBy('date_end', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setParameter('userId', $userId)
            ->setParameter('serviceId', $serviceId)
            ->setParameter('status', self::SERVICE_STATUS_COMPLETED)
            ->setParameter('now', api_get_utc_datetime())
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        $bestSale = null;
        $bestRemaining = -1;
        foreach ($rows as $row) {
            $usedCourses = $this->countCoursesLinkedToServiceSale((int) $row['id']);
            $remaining = $maxCourses <= 0 ? \PHP_INT_MAX : max(0, $maxCourses - $usedCourses);

            if ($remaining > $bestRemaining) {
                $bestRemaining = $remaining;
                $bestSale = $row;
            }
        }

        return is_array($bestSale) ? $bestSale : null;
    }

    /**
     * Count courses already linked to a service sale.
     */
    public function countCoursesLinkedToServiceSale(int $serviceSaleId): int
    {
        $serviceSaleId = (int) $serviceSaleId;
        if ($serviceSaleId <= 0 || !$this->hasSubscriptionCourseInfrastructure()) {
            return 0;
        }

        $subscriptionCourseTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $row = $qb->select('COUNT(DISTINCT sc.course_id) AS total')
            ->from($subscriptionCourseTable, 'sc')
            ->innerJoin('sc', $courseTable, 'c', 'c.id = sc.course_id AND c.deleted_at IS NULL')
            ->where('sc.service_sale_id = :serviceSaleId')
            ->andWhere("sc.status <> 'deleted'")
            ->andWhere('sc.deleted_at IS NULL')
            ->setParameter('serviceSaleId', $serviceSaleId)
            ->executeQuery()
            ->fetchAssociative()
        ;

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Move courses from an expired service sale to another currently active sale
     * of the same service, while respecting the per-sale course allowance.
     *
     * This prevents a course from being closed only because one duplicate/older
     * subscription expired while another paid sale of the same service can still
     * cover it. Courses that exceed the replacement sales' capacity stay linked
     * to the expired sale and are handled by the normal expiry process.
     */
    public function reassignExpiredSubscriptionCoursesToActiveServiceSales(
        int $expiredServiceSaleId,
        bool $dryRun = false
    ): array {
        $expiredServiceSaleId = (int) $expiredServiceSaleId;
        if ($expiredServiceSaleId <= 0 || !$this->hasSubscriptionCourseInfrastructure()) {
            return ['found' => 0, 'reassigned' => 0, 'remaining' => 0, 'errors' => 0, 'reassigned_subscription_course_ids' => []];
        }

        $subscriptionCourseTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);
        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);
        $serviceRelExtraFieldTable = Database::get_main_table(self::TABLE_SERVICE_REL_EXTRA_FIELD);
        $extraFieldTable = Database::get_main_table(TABLE_EXTRA_FIELD);
        $now = api_get_utc_datetime();
        $connection = Container::getEntityManager()->getConnection();

        // Keep the recurring cron independent from UI/session language. getServiceSale()
        // enriches the sale with translated benefit labels, which can fail in CLI when
        // no user language is present. Only buyer/service IDs are needed here.
        $sourceSale = $connection->createQueryBuilder()
            ->select('buyer_id', 'service_id')
            ->from($serviceSaleTable)
            ->where('id = :expiredServiceSaleId')
            ->setMaxResults(1)
            ->setParameter('expiredServiceSaleId', $expiredServiceSaleId)
            ->executeQuery()
            ->fetchAssociative() ?: [];
        $buyerId = (int) ($sourceSale['buyer_id'] ?? 0);
        $serviceId = (int) ($sourceSale['service_id'] ?? 0);
        if ($buyerId <= 0 || $serviceId <= 0) {
            return ['found' => 0, 'reassigned' => 0, 'remaining' => 0, 'errors' => 1, 'reassigned_subscription_course_ids' => []];
        }

        $courseRows = Database::select(
            'id, course_id, context_json',
            $subscriptionCourseTable,
            [
                'where' => [
                    "service_sale_id = ? AND status = 'active' AND deleted_at IS NULL" => $expiredServiceSaleId,
                ],
                'order' => 'id ASC',
            ]
        );
        $found = count($courseRows);
        if (0 === $found) {
            return ['found' => 0, 'reassigned' => 0, 'remaining' => 0, 'errors' => 0, 'reassigned_subscription_course_ids' => []];
        }

        $replacementSales = [];
        $replacementRows = $connection->createQueryBuilder()
            ->select('id', 'date_start', 'date_end', 'recurring_profile_id', 'gateway_subscription_id')
            ->from($serviceSaleTable)
            ->where('buyer_id = :buyerId')
            ->andWhere('service_id = :serviceId')
            ->andWhere('status = :status')
            ->andWhere('id <> :expiredServiceSaleId')
            ->andWhere('(date_start IS NULL OR date_start <= :now)')
            ->andWhere('date_end IS NOT NULL')
            ->andWhere('date_end >= :now')
            ->orderBy('date_end', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setParameter('buyerId', $buyerId)
            ->setParameter('serviceId', $serviceId)
            ->setParameter('status', self::SERVICE_STATUS_COMPLETED)
            ->setParameter('expiredServiceSaleId', $expiredServiceSaleId)
            ->setParameter('now', $now)
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        foreach ($replacementRows as $row) {
            $replacementSaleId = (int) ($row['id'] ?? 0);
            if ($replacementSaleId <= 0) {
                continue;
            }

            $row['used_courses'] = $this->countCoursesLinkedToServiceSale($replacementSaleId);
            $replacementSales[] = $row;
        }

        if (empty($replacementSales)) {
            return ['found' => $found, 'reassigned' => 0, 'remaining' => $found, 'errors' => 0, 'reassigned_subscription_course_ids' => []];
        }

        // Read only the numeric course allowance required by this cron. Avoid
        // getServiceCourseCreationBenefitValues(), which also resolves translated
        // labels and other UI-facing service data. Zero means unlimited.
        $maxCourses = 0;
        $benefitRow = $connection->createQueryBuilder()
            ->select('rel.granted_value')
            ->from($serviceRelExtraFieldTable, 'rel')
            ->innerJoin('rel', $extraFieldTable, 'ef', 'ef.id = rel.extra_field_id')
            ->where('rel.service_id = :serviceId')
            ->andWhere('ef.variable = :variable')
            ->andWhere('ef.item_type = :itemType')
            ->setMaxResults(1)
            ->setParameter('serviceId', $serviceId)
            ->setParameter('variable', self::EXTRA_FIELD_MAX_COURSES)
            ->setParameter('itemType', ExtraField::USER_FIELD_TYPE)
            ->executeQuery()
            ->fetchAssociative()
        ;
        if (false !== $benefitRow) {
            $maxCourses = max(0, (int) ($benefitRow['granted_value'] ?? 0));
        }

        $reassigned = 0;
        $errors = 0;
        $reassignedSubscriptionCourseIds = [];
        $reassignedAt = api_get_utc_datetime();

        foreach ($courseRows as $courseRow) {
            $selectedIndex = null;
            $bestRemaining = -1;

            foreach ($replacementSales as $index => $replacementSale) {
                $usedCourses = max(0, (int) ($replacementSale['used_courses'] ?? 0));
                $remainingSlots = $maxCourses <= 0 ? \PHP_INT_MAX : max(0, $maxCourses - $usedCourses);
                if ($remainingSlots <= 0) {
                    continue;
                }

                if ($remainingSlots > $bestRemaining) {
                    $bestRemaining = $remainingSlots;
                    $selectedIndex = $index;
                }
            }

            if (null === $selectedIndex) {
                break;
            }

            $replacementSale = $replacementSales[$selectedIndex];
            $replacementSaleId = (int) ($replacementSale['id'] ?? 0);
            $rowId = (int) ($courseRow['id'] ?? 0);
            if ($replacementSaleId <= 0 || $rowId <= 0) {
                ++$errors;

                continue;
            }

            if (!$dryRun) {
                $context = json_decode((string) ($courseRow['context_json'] ?? ''), true);
                if (!is_array($context)) {
                    $context = [];
                }

                $context = array_merge($context, [
                    'service_sale_id' => $replacementSaleId,
                    'service_id' => $serviceId,
                    'date_start' => (string) ($replacementSale['date_start'] ?? ''),
                    'date_end' => (string) ($replacementSale['date_end'] ?? ''),
                    'recurring_profile_id' => (string) (
                        $replacementSale['gateway_subscription_id']
                        ?? $replacementSale['recurring_profile_id']
                        ?? ''
                    ),
                    'status' => 'active',
                    'reassigned_from_service_sale_id' => $expiredServiceSaleId,
                    'reassigned_at' => $reassignedAt,
                    'last_action' => 'reassigned',
                ]);

                if (false === Database::update(
                    $subscriptionCourseTable,
                    [
                        'service_sale_id' => $replacementSaleId,
                        'service_id' => $serviceId,
                        'status' => 'active',
                        'context_json' => json_encode($context, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                        'updated_at' => $reassignedAt,
                        'last_action' => 'reassigned',
                    ],
                    ['id = ?' => $rowId]
                )) {
                    ++$errors;

                    continue;
                }
            }

            $replacementSales[$selectedIndex]['used_courses'] = max(
                0,
                (int) ($replacementSales[$selectedIndex]['used_courses'] ?? 0)
            ) + 1;
            $reassignedSubscriptionCourseIds[] = $rowId;
            ++$reassigned;
        }

        return [
            'found' => $found,
            'reassigned' => $reassigned,
            'remaining' => max(0, $found - $reassigned),
            'errors' => $errors,
            'reassigned_subscription_course_ids' => $reassignedSubscriptionCourseIds,
        ];
    }

    public function applyAiCourseFeatureSettingsToCourse(int $courseId, array $enabledFeatures): void
    {
        $courseId = (int) $courseId;
        if ($courseId <= 0) {
            return;
        }

        $enabledFeatures = $this->normalizeAiCourseFeatures($enabledFeatures);
        $table = Database::get_course_table(TABLE_COURSE_SETTING);
        $em = Container::getEntityManager();

        foreach (array_keys($this->getAiCourseFeatureDefinitions()) as $feature) {
            $value = in_array($feature, $enabledFeatures, true) ? 'true' : 'false';

            $existing = $em->createQueryBuilder()
                ->select('cs.iid')
                ->from(CCourseSetting::class, 'cs')
                ->where('cs.cId = :courseId')
                ->andWhere('cs.variable = :variable')
                ->setMaxResults(1)
                ->setParameter('courseId', $courseId)
                ->setParameter('variable', $feature)
                ->getQuery()
                ->getArrayResult()
            ;

            if (!empty($existing)) {
                Database::update(
                    $table,
                    [
                        'value' => $value,
                        'category' => 'ai_helpers',
                    ],
                    [
                        'c_id = ? AND variable = ?' => [$courseId, $feature],
                    ]
                );

                continue;
            }

            $em->getConnection()->createQueryBuilder()
                ->insert($table)
                ->values([
                    'c_id' => ':courseId',
                    'title' => ':title',
                    'variable' => ':variable',
                    'value' => ':value',
                    'category' => ':category',
                ])
                ->setParameter('courseId', $courseId)
                ->setParameter('title', '')
                ->setParameter('variable', $feature)
                ->setParameter('value', $value)
                ->setParameter('category', 'ai_helpers')
                ->executeStatement()
            ;
        }
    }

    /**
     * Return all course manager IDs for a course.
     */
    public function getCourseManagerIdsForCourse(int $courseId): array
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0) {
            return [];
        }

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(cru.user) AS userId')
            ->from(CourseRelUser::class, 'cru')
            ->where('IDENTITY(cru.course) = :courseId')
            ->andWhere('cru.status = :status')
            ->andWhere('cru.relationType <> :hrm')
            ->orderBy('IDENTITY(cru.user)', 'ASC')
            ->setParameter('courseId', $courseId)
            ->setParameter('status', COURSEMANAGER)
            ->setParameter('hrm', COURSE_RELATION_TYPE_HRM)
            ->getQuery()
            ->getArrayResult()
        ;

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['userId'];
        }

        return $ids;
    }

    /**
     * Check whether a course is linked to a currently active paid service.
     *
     * Cancellation of the next renewal does not disable the current paid period: the
     * relation remains active until the sale end date.
     */
    public function hasActiveSubscriptionCourse(int $courseId): bool
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0 || !$this->hasSubscriptionCourseInfrastructure()) {
            return false;
        }

        $subscriptionCourseTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);
        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $found = $qb->select('1')
            ->from($subscriptionCourseTable, 'sc')
            ->innerJoin('sc', $serviceSaleTable, 'ss', 'ss.id = sc.service_sale_id')
            ->where('sc.course_id = :courseId')
            ->andWhere("sc.status = 'active'")
            ->andWhere('sc.deleted_at IS NULL')
            ->andWhere('ss.status = :status')
            ->andWhere('(ss.date_start IS NULL OR ss.date_start <= :now)')
            ->andWhere('ss.date_end IS NOT NULL')
            ->andWhere('ss.date_end >= :now')
            ->setMaxResults(1)
            ->setParameter('courseId', $courseId)
            ->setParameter('status', self::SERVICE_STATUS_COMPLETED)
            ->setParameter('now', api_get_utc_datetime())
            ->executeQuery()
            ->fetchOne()
        ;

        return false !== $found;
    }

    public function hasActiveAiCourseFeature(int $courseId, string $feature): bool
    {
        $courseId = (int) $courseId;
        $features = $this->normalizeAiCourseFeatures([$feature]);

        if ($courseId <= 0 || empty($features) || !$this->hasSubscriptionCourseInfrastructure()) {
            return false;
        }

        $feature = $features[0];
        $subscriptionCourseTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);
        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);
        $serviceTable = Database::get_main_table(self::TABLE_SERVICES);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $rows = $qb->select('sc.context_json', 's.ai_course_features_json')
            ->from($subscriptionCourseTable, 'sc')
            ->innerJoin('sc', $serviceSaleTable, 'ss', 'ss.id = sc.service_sale_id')
            ->innerJoin('sc', $serviceTable, 's', 's.id = sc.service_id')
            ->where('sc.course_id = :courseId')
            ->andWhere("sc.status = 'active'")
            ->andWhere('sc.deleted_at IS NULL')
            ->andWhere('ss.status = :status')
            ->andWhere('(ss.date_start IS NULL OR ss.date_start <= :now)')
            ->andWhere('ss.date_end IS NOT NULL')
            ->andWhere('ss.date_end >= :now')
            ->orderBy('ss.date_end', 'DESC')
            ->addOrderBy('sc.id', 'DESC')
            ->setParameter('courseId', $courseId)
            ->setParameter('status', self::SERVICE_STATUS_COMPLETED)
            ->setParameter('now', api_get_utc_datetime())
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        foreach ($rows as $row) {
            $context = json_decode((string) ($row['context_json'] ?? ''), true);
            $hasStoredFeatures = is_array($context) && array_key_exists('ai_features', $context);
            $activeFeatures = $hasStoredFeatures
                ? $this->normalizeAiCourseFeatures($context['ai_features'])
                : $this->normalizeAiCourseFeatures($row['ai_course_features_json'] ?? []);

            if (in_array($feature, $activeFeatures, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the active BuyCourses hosting limit configured for a course created with a selected service.
     */
    public function getActiveSubscriptionCourseHostingLimit(int $courseId): ?int
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0 || !$this->hasSubscriptionCourseInfrastructure()) {
            return null;
        }

        $subscriptionCourseTable = Database::get_main_table(self::TABLE_SUBSCRIPTION_COURSE);
        $serviceSaleTable = Database::get_main_table(self::TABLE_SERVICES_SALE);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $row = $qb->select('sc.context_json')
            ->from($subscriptionCourseTable, 'sc')
            ->innerJoin('sc', $serviceSaleTable, 'ss', 'ss.id = sc.service_sale_id')
            ->where('sc.course_id = :courseId')
            ->andWhere("sc.status = 'active'")
            ->andWhere('ss.status = :status')
            ->andWhere('ss.date_end IS NOT NULL')
            ->andWhere('ss.date_end >= :now')
            ->orderBy('ss.date_end', 'DESC')
            ->addOrderBy('sc.id', 'DESC')
            ->setMaxResults(1)
            ->setParameter('courseId', $courseId)
            ->setParameter('status', self::SERVICE_STATUS_COMPLETED)
            ->setParameter('now', api_get_utc_datetime())
            ->executeQuery()
            ->fetchAssociative()
        ;
        if (false === $row) {
            return null;
        }

        $context = json_decode((string) ($row['context_json'] ?? ''), true);

        if (!is_array($context)) {
            return null;
        }

        $limit = (int) ($context['hosting_limit'] ?? 0);

        return $limit > 0 ? $limit : null;
    }

    /**
     * Count enrolled students for the BuyCourses hosting limit.
     * Teachers are not counted. Direct course users and session-course users are both counted once.
     */
    public function countStudentsForCourseHostingLimit(int $courseId): int
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0) {
            return 0;
        }

        $em = Container::getEntityManager();

        // DQL has no UNION: the two lists of user ids are merged here.
        $direct = $em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(cru.user) AS userId')
            ->from(CourseRelUser::class, 'cru')
            ->where('IDENTITY(cru.course) = :courseId')
            ->andWhere('cru.status = :status')
            ->andWhere('cru.relationType <> :hrm')
            ->setParameter('courseId', $courseId)
            ->setParameter('status', STUDENT)
            ->setParameter('hrm', COURSE_RELATION_TYPE_HRM)
            ->getQuery()
            ->getArrayResult()
        ;
        $inSessions = $em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(srcru.user) AS userId')
            ->from(SessionRelCourseRelUser::class, 'srcru')
            ->where('IDENTITY(srcru.course) = :courseId')
            ->andWhere('srcru.status = :status')
            ->setParameter('courseId', $courseId)
            ->setParameter('status', STUDENT)
            ->getQuery()
            ->getArrayResult()
        ;

        return count(array_unique(array_map('intval', array_merge(
            array_column($direct, 'userId'),
            array_column($inSessions, 'userId')
        ))));
    }

    /**
     * Check whether subscribing the given users would exceed the effective users-per-course
     * limit for this course (an active BuyCourses hosting-limit subscription if any, otherwise
     * the platform-wide "Global limit of users per course" setting).
     *
     * @param int[] $userIds
     */
    public function wouldCourseUserSubscriptionExceedHostingLimit(int $courseId, array $userIds): bool
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0) {
            return false;
        }

        $limit = $this->getEffectiveUsersPerCourseLimitForCourse($courseId);

        if ($limit <= 0) {
            return false;
        }

        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        $userIds = array_values(array_filter(
            $userIds,
            static fn (int $userId): bool => $userId > 0
        ));

        if (empty($userIds)) {
            return false;
        }

        $em = Container::getEntityManager();

        // DQL has no UNION: the two lists of user ids are merged here.
        $direct = $em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(cru.user) AS userId')
            ->from(CourseRelUser::class, 'cru')
            ->where('IDENTITY(cru.course) = :courseId')
            ->andWhere('cru.relationType <> :hrm')
            ->andWhere('IDENTITY(cru.user) IN (:userIds)')
            ->setParameter('courseId', $courseId)
            ->setParameter('hrm', COURSE_RELATION_TYPE_HRM)
            ->setParameter('userIds', $userIds)
            ->getQuery()
            ->getArrayResult()
        ;
        $inSessions = $em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(srcru.user) AS userId')
            ->from(SessionRelCourseRelUser::class, 'srcru')
            ->where('IDENTITY(srcru.course) = :courseId')
            ->andWhere('IDENTITY(srcru.user) IN (:userIds)')
            ->setParameter('courseId', $courseId)
            ->setParameter('userIds', $userIds)
            ->getQuery()
            ->getArrayResult()
        ;
        $already = count(array_unique(array_map('intval', array_merge(
            array_column($direct, 'userId'),
            array_column($inSessions, 'userId')
        ))));
        $newCount = count($userIds) - $already;

        if ($newCount <= 0) {
            return false;
        }

        $current = $this->countStudentsForCourseHostingLimit($courseId);

        return ($current + $newCount) > $limit;
    }

    /**
     * Return the effective users-per-course limit for a course.
     * A BuyCourses service explicitly linked to this course wins over the global fallback.
     * A teacher's user-level service benefit must not extend to unrelated courses.
     * Zero means unlimited.
     */
    public function getEffectiveUsersPerCourseLimitForCourse(int $courseId): int
    {
        $courseSpecificLimit = $this->getActiveSubscriptionCourseHostingLimit($courseId);
        if (null !== $courseSpecificLimit) {
            return max(0, $courseSpecificLimit);
        }

        return max(0, (int) api_get_setting('platform.hosting_limit_users_per_course'));
    }

    /**
     * Build the user-facing message for course hosting limit.
     */
    public function getUsersPerCourseLimitMessage(int $courseId): string
    {
        $limit = $this->getEffectiveUsersPerCourseLimitForCourse($courseId);

        if ($limit <= 0) {
            return get_lang('This operation cannot be completed because the course limit is not available.');
        }

        return sprintf(
            get_lang('This operation would exceed the limit of %d users allowed for this course.'),
            $limit
        );
    }

    /**
     * Return the effective document quota in MB for a course.
     * Highest active service quota among course managers wins over fallback/global quota.
     * Zero means unlimited.
     */
    public function getEffectiveDocumentQuotaMbForCourse(int $courseId, ?int $fallbackQuotaMb = null): int
    {
        $limit = max(0, (int) ($fallbackQuotaMb ?? api_get_setting('document.default_document_quotum')));

        $managerIds = $this->getCourseManagerIdsForCourse($courseId);

        foreach ($managerIds as $managerId) {
            $serviceQuota = $this->getActiveDocumentQuotaMb($managerId);

            if (null !== $serviceQuota && $serviceQuota > $limit) {
                $limit = $serviceQuota;
            }
        }

        return $limit;
    }

    /**
     * Check whether a user is frozen in a course.
     */
    public function isFrozenEnrollment(int $courseId, int $userId): bool
    {
        $courseId = (int) $courseId;
        $userId = (int) $userId;

        if ($courseId <= 0 || $userId <= 0 || !$this->hasFrozenEnrollmentInfrastructure()) {
            return false;
        }

        $table = Database::get_main_table(self::TABLE_FROZEN_ENROLLMENT);

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder();
        $id = $qb->select('id')
            ->from($table)
            ->where('course_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setMaxResults(1)
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchOne()
        ;

        return false !== $id;
    }

    /**
     * Remove all frozen enrollments for a course.
     */
    public function clearFrozenEnrollmentsForCourse(int $courseId): void
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0 || !$this->hasFrozenEnrollmentInfrastructure()) {
            return;
        }

        $table = Database::get_main_table(self::TABLE_FROZEN_ENROLLMENT);
        Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->delete($table)
            ->where('course_id = :courseId')
            ->setParameter('courseId', $courseId)
            ->executeStatement();
    }

    private function isPlatformAdminUser(int $userId): bool
    {
        return $userId > 0
            && function_exists('api_is_platform_admin_by_id')
            && api_is_platform_admin_by_id($userId);
    }
    public function getPurchaseReminderHelper(): BuyCoursesPurchaseReminderHelper
    {
        return Container::$container->get(BuyCoursesPurchaseReminderHelper::class);
    }

    public function performActionsAfterConfigure()
    {
        if (true === $this->get('purchase_reminders_enable') || 'true' === $this->get('purchase_reminders_enable')) {
            $this->ensurePurchaseReminderInfrastructure();
            $this->getPurchaseReminderHelper()->rememberActivationTimestamp();
        }

        return $this;
    }

    public function getSettingsForm()
    {
        $form = parent::getSettingsForm();
        if ($this->getPurchaseReminderHelper()->cronIsStale()) {
            $form->addHtml(
                Display::return_message(
                    sprintf(
                        $this->get_lang('PurchaseRemindersCronMissing'),
                        'php bin/console buycourses:send-purchase-reminders'
                    ),
                    'warning',
                    false
                )
            );
        }

        return $form;
    }

    public function ensurePurchaseReminderInfrastructure(): void
    {
        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_REMINDER),
            [
                'id' => self::autoIncrementColumn(),
                'days_after' => self::unsignedIntColumn(),
                'subject' => self::longTextColumn(),
                'body' => self::longTextColumn(),
                'discount_type' => self::unsignedIntColumn(['notnull' => false]),
                'discount_amount' => self::decimalColumn(10, 2, ['notnull' => false]),
                'discount_valid_days' => self::unsignedIntColumn(['notnull' => false]),
                'active' => [Types::BOOLEAN, ['default' => true]],
                'created_at' => [Types::DATETIME_MUTABLE, []],
                'updated_at' => [Types::DATETIME_MUTABLE, []],
            ],
            ['id'],
            ['idx_buycourses_reminder_days' => ['days_after'], 'idx_buycourses_reminder_active' => ['active']]
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_REMINDER_ITEM),
            [
                'id' => self::autoIncrementColumn(),
                'reminder_id' => self::unsignedIntColumn(),
                'product_type' => self::unsignedIntColumn(),
                'product_id' => self::unsignedIntColumn(),
            ],
            ['id'],
            ['idx_buycourses_reminder_item_product' => ['product_type', 'product_id']],
            ['uniq_buycourses_reminder_item' => ['reminder_id', 'product_type', 'product_id']]
        ));

        $this->createTableIfMissing($this->newPluginTable(
            Database::get_main_table(self::TABLE_REMINDER_SENT),
            [
                'id' => self::autoIncrementColumn(),
                'reminder_id' => self::unsignedIntColumn(),
                'sale_kind' => self::stringColumn(16),
                'sale_id' => self::unsignedIntColumn(),
                'coupon_id' => self::unsignedIntColumn(['notnull' => false]),
                'sent_at' => [Types::DATETIME_MUTABLE, []],
            ],
            ['id'],
            ['idx_buycourses_reminder_sent_sale' => ['sale_kind', 'sale_id']],
            ['uniq_buycourses_reminder_sent' => ['reminder_id', 'sale_kind', 'sale_id']]
        ));

        $couponTable = Database::get_main_table(self::TABLE_COUPON);
        $this->addMissingColumns($couponTable, [
            'restricted_user_id' => self::unsignedIntColumn(['notnull' => false]),
            'restricted_sale_kind' => self::stringColumn(16, ['notnull' => false]),
            'restricted_sale_id' => self::unsignedIntColumn(['notnull' => false]),
        ]);

        $schemaManager = $this->getSchemaManager();
        $current = $schemaManager->introspectTable($couponTable);
        if (!$current->hasIndex('idx_buycourses_coupon_restricted_sale')) {
            $desired = clone $current;
            $desired->addIndex(['restricted_sale_kind', 'restricted_sale_id'], 'idx_buycourses_coupon_restricted_sale');
            PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $schemaManager->createComparator()->compareTables($current, $desired));
        }

        $this->addMissingColumns(Database::get_main_table(self::TABLE_GLOBAL_CONFIG), [
            'purchase_reminders_enabled_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
            'purchase_reminders_last_run_at' => [Types::DATETIME_MUTABLE, ['notnull' => false]],
        ]);
    }

    /**
     * A reminder coupon can only be used by the buyer it was issued to.
     */
    public function couponIsAllowedForCurrentUser(array $coupon): bool
    {
        $restrictedUserId = (int) ($coupon['restricted_user_id'] ?? 0);
        if ($restrictedUserId <= 0) {
            return true;
        }

        $currentUserId = (int) api_get_user_id();

        return $currentUserId > 0 && $currentUserId === $restrictedUserId;
    }

    /**
     * @param mixed $coupon
     */
    private function rejectRestrictedCouponForCurrentUser($coupon): array
    {
        if (!is_array($coupon) || empty($coupon)) {
            return [];
        }

        if ($this->couponIsAllowedForCurrentUser($coupon)) {
            return $coupon;
        }

        return [];
    }

}
