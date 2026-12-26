<?php

declare(strict_types=1);

/* For license terms, see /license.txt */

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/*
 * Plugin database installation script. Can only be executed if included
 * inside another script loading global.inc.php.
 *
 * Check if script can be called.
 */
if (!function_exists('api_get_path')) {
    exit('This script must be loaded through the Chamilo plugin installer sequence');
}

if (!function_exists('buycourses_plugin_table')) {
    /**
     * Return the full table name including the platform prefix when available.
     */
    function buycourses_plugin_table(string $table): string
    {
        return Database::get_main_table($table);
    }

    /**
     * Check whether the given table already contains at least one row.
     */
    function buycourses_plugin_table_has_rows(string $table): bool
    {
        return false !== Database::getConnection()->createQueryBuilder()
            ->select('1')
            ->from($table)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
    }
}

$entityManager = Database::getManager();
$pluginSchema = new Schema();
$connection = $entityManager->getConnection();
$platform = $connection->getDatabasePlatform();
$sm = $connection->createSchemaManager();

// Create tables
if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_PAYPAL))) {
    $paypalTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_PAYPAL));
    $paypalTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $paypalTable->addColumn('username', Types::STRING);
    $paypalTable->addColumn('password', Types::STRING);
    $paypalTable->addColumn('signature', Types::STRING);
    $paypalTable->addColumn('sandbox', Types::BOOLEAN);
    $paypalTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_TRANSFER))) {
    $transferTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_TRANSFER));
    $transferTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $transferTable->addColumn('name', Types::STRING);
    $transferTable->addColumn('account', Types::STRING);
    $transferTable->addColumn('swift', Types::STRING);
    $transferTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_TPV_REDSYS))) {
    $tpvRedsysTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_TPV_REDSYS));
    $tpvRedsysTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $tpvRedsysTable->addColumn('merchantcode', Types::STRING);
    $tpvRedsysTable->addColumn('terminal', Types::STRING);
    $tpvRedsysTable->addColumn('currency', Types::STRING);
    $tpvRedsysTable->addColumn('kc', Types::STRING);
    $tpvRedsysTable->addColumn('url_redsys', Types::STRING);
    $tpvRedsysTable->addColumn('url_redsys_sandbox', Types::STRING);
    $tpvRedsysTable->addColumn('sandbox', Types::BOOLEAN);
    $tpvRedsysTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_CURRENCY))) {
    $currencyTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_CURRENCY));
    $currencyTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $currencyTable->addColumn(
        'country_code',
        Types::STRING,
        ['length' => 2]
    );
    $currencyTable->addColumn(
        'country_name',
        Types::STRING,
        ['length' => 255]
    );
    $currencyTable->addColumn(
        'iso_code',
        Types::STRING,
        ['length' => 4]
    );
    $currencyTable->addColumn('status', Types::BOOLEAN);
    $currencyTable->addUniqueIndex(['country_code']);
    $currencyTable->addIndex(['iso_code']);
    $currencyTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_ITEM))) {
    $itemTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_ITEM));
    $itemTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $itemTable->addColumn('product_type', Types::INTEGER);
    $itemTable->addColumn(
        'product_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $itemTable->addColumn(
        'price',
        Types::DECIMAL,
        ['scale' => 2]
    );
    $itemTable->addColumn(
        'currency_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $itemTable->addColumn(
        'tax_perc',
        Types::INTEGER,
        ['unsigned' => true, 'notnull' => false]
    );
    $itemTable->setPrimaryKey(['id']);
    $itemTable->addForeignKeyConstraint(
        buycourses_plugin_table(BuyCoursesPlugin::TABLE_CURRENCY),
        ['currency_id'],
        ['id'],
        ['onDelete' => 'CASCADE']
    );
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_ITEM_BENEFICIARY))) {
    $itemBeneficiary = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_ITEM_BENEFICIARY));
    $itemBeneficiary->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $itemBeneficiary->addColumn(
        'item_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $itemBeneficiary->addColumn(
        'user_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $itemBeneficiary->addColumn(
        'commissions',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $itemBeneficiary->setPrimaryKey(['id']);
    $itemBeneficiary->addForeignKeyConstraint(
        buycourses_plugin_table(BuyCoursesPlugin::TABLE_ITEM),
        ['item_id'],
        ['id'],
        ['onDelete' => 'CASCADE']
    );
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COMMISSION))) {
    $commissions = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COMMISSION));
    $commissions->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $commissions->addColumn(
        'commission',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $commissions->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_PAYPAL_PAYOUTS))) {
    $saleCommissions = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_PAYPAL_PAYOUTS));
    $saleCommissions->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $saleCommissions->addColumn('date', Types::DATETIME_MUTABLE);
    $saleCommissions->addColumn('payout_date', Types::DATETIME_MUTABLE);
    $saleCommissions->addColumn(
        'sale_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $saleCommissions->addColumn(
        'user_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $saleCommissions->addColumn(
        'commission',
        Types::DECIMAL,
        ['scale' => 2]
    );
    $saleCommissions->addColumn(
        'status',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $saleCommissions->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SALE))) {
    $saleTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SALE));
    $saleTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $saleTable->addColumn('reference', Types::STRING);
    $saleTable->addColumn('date', Types::DATETIME_MUTABLE);
    $saleTable->addColumn(
        'user_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $saleTable->addColumn('product_type', Types::INTEGER);
    $saleTable->addColumn('product_name', Types::STRING);
    $saleTable->addColumn(
        'product_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $saleTable->addColumn(
        'price',
        Types::DECIMAL,
        ['scale' => 2]
    );
    $saleTable->addColumn(
        'price_without_tax',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $saleTable->addColumn(
        'tax_perc',
        Types::INTEGER,
        ['unsigned' => true, 'notnull' => false]
    );
    $saleTable->addColumn(
        'tax_amount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $saleTable->addColumn(
        'currency_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $saleTable->addColumn('status', Types::INTEGER);
    $saleTable->addColumn('payment_type', Types::INTEGER);
    $saleTable->addColumn('invoice', Types::INTEGER, ['default' => 0]);
    $saleTable->addColumn(
        'price_without_discount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $saleTable->addColumn(
        'discount_amount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $saleTable->setPrimaryKey(['id']);
    $saleTable->addForeignKeyConstraint(
        buycourses_plugin_table(BuyCoursesPlugin::TABLE_CURRENCY),
        ['currency_id'],
        ['id'],
        ['onDelete' => 'CASCADE']
    );
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SERVICES))) {
    $servicesTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SERVICES));
    $servicesTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $servicesTable->addColumn('name', Types::STRING);
    $servicesTable->addColumn('description', Types::TEXT);
    $servicesTable->addColumn(
        'price',
        Types::DECIMAL,
        ['scale' => 2]
    );
    $servicesTable->addColumn('duration_days', Types::INTEGER);
    $servicesTable->addColumn('renewable', Types::BOOLEAN, ['default' => false]);
    $servicesTable->addColumn('total_charges', Types::INTEGER, ['default' => 0]);
    $servicesTable->addColumn('allow_trial', Types::BOOLEAN, ['default' => false]);
    $servicesTable->addColumn('trial_period', Types::STRING, ['length' => 32, 'notnull' => false]);
    $servicesTable->addColumn('trial_frequency', Types::INTEGER, ['default' => 0]);
    $servicesTable->addColumn('trial_total_charges', Types::INTEGER, ['default' => 0]);
    $servicesTable->addColumn('max_subscribers', Types::INTEGER, ['default' => 0]);
    $servicesTable->addColumn('subscription_behavior_json', Types::TEXT, ['notnull' => false]);
    $servicesTable->addColumn('stripe_price_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesTable->addColumn('display_on_course_creation_page', Types::BOOLEAN, ['default' => false]);
    $servicesTable->addColumn('ai_course_features_json', Types::TEXT, ['notnull' => false]);
    $servicesTable->addColumn('upsale_from_id', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
    $servicesTable->addColumn('applies_to', Types::INTEGER);
    $servicesTable->addColumn('owner_id', Types::INTEGER);
    $servicesTable->addColumn('active', Types::BOOLEAN, ['default' => true]);
    $servicesTable->addColumn('visibility', Types::INTEGER);
    $servicesTable->addColumn('video_url', Types::STRING);
    $servicesTable->addColumn('image', Types::STRING);
    $servicesTable->addColumn('service_information', Types::TEXT);
    $servicesTable->addColumn('tax_perc', Types::INTEGER);
    $servicesTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SERVICES_SALE))) {
    $servicesNodeTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SERVICES_SALE));
    $servicesNodeTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $servicesNodeTable->addColumn(
        'service_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $servicesNodeTable->addColumn('reference', Types::STRING);
    $servicesNodeTable->addColumn('currency_id', Types::INTEGER);
    $servicesNodeTable->addColumn(
        'price',
        Types::DECIMAL,
        ['scale' => 2]
    );
    $servicesNodeTable->addColumn(
        'price_without_tax',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $servicesNodeTable->addColumn(
        'tax_perc',
        Types::INTEGER,
        ['unsigned' => true, 'notnull' => false]
    );
    $servicesNodeTable->addColumn(
        'tax_amount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $servicesNodeTable->addColumn('node_type', Types::INTEGER);
    $servicesNodeTable->addColumn('node_id', Types::INTEGER);
    $servicesNodeTable->addColumn('buyer_id', Types::INTEGER);
    $servicesNodeTable->addColumn('buy_date', Types::DATETIME_MUTABLE);
    $servicesNodeTable->addColumn(
        'date_start',
        Types::DATETIME_MUTABLE,
        ['notnull' => false]
    );
    $servicesNodeTable->addColumn(
        'date_end',
        Types::DATETIME_MUTABLE
    );
    $servicesNodeTable->addColumn('status', Types::INTEGER);
    $servicesNodeTable->addColumn('trial', Types::BOOLEAN, ['default' => false]);
    $servicesNodeTable->addColumn('payment_type', Types::INTEGER);
    $servicesNodeTable->addColumn('recurring_payment', Types::INTEGER, ['default' => 0]);
    $servicesNodeTable->addColumn('recurring_profile_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('next_charge_date', Types::DATETIME_MUTABLE, ['notnull' => false]);
    $servicesNodeTable->addColumn('cancelled_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
    $servicesNodeTable->addColumn('recurring_gateway', Types::STRING, ['length' => 50, 'notnull' => false]);
    $servicesNodeTable->addColumn('gateway_customer_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('gateway_checkout_session_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('gateway_subscription_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('gateway_last_event_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('gateway_transaction_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('buyer_country', Types::STRING, ['length' => 2, 'notnull' => false]);
    $servicesNodeTable->addColumn('buyer_postcode', Types::STRING, ['length' => 32, 'notnull' => false]);
    $servicesNodeTable->addColumn('buyer_ip', Types::STRING, ['length' => 45, 'notnull' => false]);
    $servicesNodeTable->addColumn('buyer_ip_country', Types::STRING, ['length' => 2, 'notnull' => false]);
    $servicesNodeTable->addColumn('buyer_vat_number', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('buyer_vat_valid', Types::BOOLEAN, ['notnull' => false]);
    $servicesNodeTable->addColumn('buyer_business_name', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('buyer_business_address', Types::TEXT, ['notnull' => false]);
    $servicesNodeTable->addColumn('vat_treatment', Types::STRING, ['length' => 255, 'notnull' => false]);
    $servicesNodeTable->addColumn('vat_rate', Types::DECIMAL, ['precision' => 5, 'scale' => 2, 'notnull' => false]);
    $servicesNodeTable->addColumn('vat_evidence_json', Types::TEXT, ['notnull' => false]);
    $servicesNodeTable->addColumn('invoice', Types::INTEGER, ['default' => 0]);
    $servicesNodeTable->addColumn(
        'price_without_discount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $servicesNodeTable->addColumn(
        'discount_amount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $servicesNodeTable->addColumn('upgrade_from_sale_id', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
    $servicesNodeTable->addColumn(
        'upgrade_credit_amount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $servicesNodeTable->addColumn(
        'recurring_amount',
        Types::DECIMAL,
        ['scale' => 2, 'notnull' => false]
    );
    $servicesNodeTable->addColumn('upgraded_to_sale_id', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
    $servicesNodeTable->addColumn('upgrade_completed_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
    $servicesNodeTable->setPrimaryKey(['id']);
    $servicesNodeTable->addForeignKeyConstraint(
        buycourses_plugin_table(BuyCoursesPlugin::TABLE_SERVICES),
        ['service_id'],
        ['id'],
        ['onDelete' => 'CASCADE']
    );
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_AUDIT))) {
    $auditTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_AUDIT));
    $auditTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $auditTable->addColumn('subject_user_id', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
    $auditTable->addColumn('action', Types::STRING, ['length' => 64]);
    $auditTable->addColumn('object_type', Types::STRING, ['length' => 64]);
    $auditTable->addColumn('object_id', Types::INTEGER, ['unsigned' => true]);
    $auditTable->addColumn('source', Types::STRING, ['length' => 32]);
    $auditTable->addColumn('created_at', Types::DATETIME_MUTABLE);
    $auditTable->addColumn('ip_address', Types::STRING, ['length' => 45, 'notnull' => false]);
    $auditTable->addColumn('data_json', Types::TEXT, ['notnull' => false]);
    $auditTable->setPrimaryKey(['id']);
    $auditTable->addIndex(['subject_user_id'], 'idx_buycourses_audit_subject');
    $auditTable->addIndex(['action'], 'idx_buycourses_audit_action');
    $auditTable->addIndex(['object_type', 'object_id'], 'idx_buycourses_audit_object');
    $auditTable->addIndex(['created_at'], 'idx_buycourses_audit_created_at');
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_CULQI))) {
    $culqiTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_CULQI));
    $culqiTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $culqiTable->addColumn('commerce_code', Types::STRING);
    $culqiTable->addColumn('api_key', Types::STRING);
    $culqiTable->addColumn('integration', Types::INTEGER);
    $culqiTable->setPrimaryKey(['id']);
}

$globalConfigNeedsInfoEmailExtra = false;

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_GLOBAL_CONFIG))) {
    $globalTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_GLOBAL_CONFIG));
    $globalTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $globalTable->addColumn('terms_and_conditions', Types::TEXT);
    $globalTable->addColumn('global_tax_perc', Types::INTEGER);
    $globalTable->addColumn('tax_applies_to', Types::INTEGER);
    $globalTable->addColumn('tax_name', Types::STRING);
    $globalTable->addColumn('seller_name', Types::STRING);
    $globalTable->addColumn('seller_id', Types::STRING);
    $globalTable->addColumn('seller_address', Types::STRING);
    $globalTable->addColumn('seller_country', Types::STRING, ['length' => 2, 'notnull' => false]);
    $globalTable->addColumn('seller_postcode', Types::STRING, ['length' => 32, 'notnull' => false]);
    $globalTable->addColumn('seller_vat_number', Types::STRING, ['length' => 255, 'notnull' => false]);
    $globalTable->addColumn('seller_vat_registered', Types::BOOLEAN, ['default' => false]);
    $globalTable->addColumn('seller_annual_eu_tbe_turnover', Types::DECIMAL, ['precision' => 12, 'scale' => 2, 'default' => '0.00']);
    $globalTable->addColumn('vat_geoip_provider', Types::STRING, ['length' => 32, 'default' => 'none']);
    $globalTable->addColumn('vat_maxmind_account_id', Types::STRING, ['length' => 255, 'notnull' => false]);
    $globalTable->addColumn('vat_maxmind_license_key', Types::STRING, ['length' => 255, 'notnull' => false]);
    $globalTable->addColumn('seller_email', Types::STRING);
    $globalTable->addColumn('next_number_invoice', Types::INTEGER);
    $globalTable->addColumn('invoice_series', Types::STRING);
    $globalTable->addColumn('sale_email', Types::STRING);
    $globalTable->addColumn('info_email_extra', Types::TEXT);
    $globalTable->setPrimaryKey(['id']);
} else {
    $globalTable = $sm->introspectTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_GLOBAL_CONFIG));
    $globalConfigNeedsInfoEmailExtra = !$globalTable->hasColumn('info_email_extra');
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_INVOICE))) {
    $invoiceTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_INVOICE));
    $invoiceTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $invoiceTable->addColumn('sale_id', Types::INTEGER);
    $invoiceTable->addColumn('is_service', Types::INTEGER);
    $invoiceTable->addColumn(
        'num_invoice',
        Types::INTEGER,
        ['unsigned' => true, 'notnull' => false]
    );
    $invoiceTable->addColumn(
        'year',
        Types::INTEGER,
        ['unsigned' => true, 'notnull' => false]
    );
    $invoiceTable->addColumn('serie', Types::STRING);
    $invoiceTable->addColumn('date_invoice', Types::DATETIME_MUTABLE);
    $invoiceTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON))) {
    $couponTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON));
    $couponTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $couponTable->addColumn('code', Types::STRING);
    $couponTable->addColumn('discount_type', Types::INTEGER);
    $couponTable->addColumn('discount_amount', Types::DECIMAL, ['precision' => 10, 'scale' => 2]);
    $couponTable->addColumn('valid_start', Types::DATETIME_MUTABLE);
    $couponTable->addColumn('valid_end', Types::DATETIME_MUTABLE);
    $couponTable->addColumn('delivered', Types::INTEGER);
    $couponTable->addColumn('times_applied', Types::INTEGER, ['default' => 0]);
    $couponTable->addColumn('active', Types::BOOLEAN);
    $couponTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_ITEM))) {
    $couponItemTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_ITEM));
    $couponItemTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $couponItemTable->addColumn('coupon_id', Types::INTEGER);
    $couponItemTable->addColumn('product_type', Types::INTEGER);
    $couponItemTable->addColumn('product_id', Types::INTEGER);
    $couponItemTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SERVICE))) {
    $couponService = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SERVICE));
    $couponService->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $couponService->addColumn('coupon_id', Types::INTEGER);
    $couponService->addColumn('service_id', Types::INTEGER);
    $couponService->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SUBSCRIPTION))) {
    $subscriptionTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SUBSCRIPTION));
    $subscriptionTable->addColumn(
        'product_type',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $subscriptionTable->addColumn(
        'product_id',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $subscriptionTable->addColumn(
        'duration',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $subscriptionTable->addColumn('currency_id', Types::INTEGER);
    $subscriptionTable->addColumn('price', Types::DECIMAL, ['precision' => 10, 'scale' => 2]);
    $subscriptionTable->addColumn('tax_perc', Types::INTEGER);
    $subscriptionTable->setPrimaryKey(['product_type', 'product_id', 'duration']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SUBSCRIPTION_SALE))) {
    $subscriptionSaleTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SUBSCRIPTION_SALE));
    $subscriptionSaleTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $subscriptionSaleTable->addColumn('currency_id', Types::INTEGER);
    $subscriptionSaleTable->addColumn('reference', Types::STRING);
    $subscriptionSaleTable->addColumn('date', Types::DATETIME_MUTABLE);
    $subscriptionSaleTable->addColumn('user_id', Types::INTEGER);
    $subscriptionSaleTable->addColumn('product_type', Types::INTEGER);
    $subscriptionSaleTable->addColumn('product_name', Types::STRING);
    $subscriptionSaleTable->addColumn('product_id', Types::INTEGER);
    $subscriptionSaleTable->addColumn('price', Types::DECIMAL, ['precision' => 10, 'scale' => 2]);
    $subscriptionSaleTable->addColumn('price_without_tax', Types::DECIMAL, ['precision' => 10, 'scale' => 2, 'notnull' => false]);
    $subscriptionSaleTable->addColumn('tax_perc', Types::INTEGER, ['notnull' => false]);
    $subscriptionSaleTable->addColumn('tax_amount', Types::DECIMAL, ['precision' => 10, 'scale' => 2, 'notnull' => false]);
    $subscriptionSaleTable->addColumn('status', Types::INTEGER);
    $subscriptionSaleTable->addColumn('payment_type', Types::INTEGER);
    $subscriptionSaleTable->addColumn('invoice', Types::INTEGER, ['default' => 0]);
    $subscriptionSaleTable->addColumn('price_without_discount', Types::DECIMAL, ['precision' => 10, 'scale' => 2]);
    $subscriptionSaleTable->addColumn('discount_amount', Types::DECIMAL, ['precision' => 10, 'scale' => 2]);
    $subscriptionSaleTable->addColumn('subscription_end', Types::DATETIME_MUTABLE);
    $subscriptionSaleTable->addColumn('expired', Types::BOOLEAN, ['default' => 0]);
    $subscriptionSaleTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SUBSCRIPTION_PERIOD))) {
    $subscriptionPeriodTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_SUBSCRIPTION_PERIOD));
    $subscriptionPeriodTable->addColumn(
        'duration',
        Types::INTEGER,
        ['unsigned' => true]
    );
    $subscriptionPeriodTable->addColumn('name', Types::STRING);
    $subscriptionPeriodTable->setPrimaryKey(['duration']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SALE))) {
    $couponSaleTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SALE));
    $couponSaleTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $couponSaleTable->addColumn('coupon_id', Types::INTEGER);
    $couponSaleTable->addColumn('sale_id', Types::INTEGER);
    $couponSaleTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SERVICE_SALE))) {
    $couponSaleTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SERVICE_SALE));
    $couponSaleTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $couponSaleTable->addColumn('coupon_id', Types::INTEGER);
    $couponSaleTable->addColumn('service_sale_id', Types::INTEGER);
    $couponSaleTable->addColumn('applied_count', Types::INTEGER, ['default' => 1]);
    $couponSaleTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_STRIPE))) {
    $stripeTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_STRIPE));
    $stripeTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $stripeTable->addColumn('account_id', Types::STRING);
    $stripeTable->addColumn('secret_key', Types::STRING);
    $stripeTable->addColumn('endpoint_secret', Types::STRING);
    $stripeTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_BTCPAY))) {
    $btcpayTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_BTCPAY));
    $btcpayTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $btcpayTable->addColumn('server_url', Types::STRING, ['length' => 2048]);
    $btcpayTable->addColumn('store_id', Types::STRING, ['length' => 255]);
    $btcpayTable->addColumn('api_key', Types::STRING, ['length' => 512]);
    $btcpayTable->addColumn('webhook_secret', Types::STRING, ['length' => 255]);
    $btcpayTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_NANO))) {
    $nanoTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_NANO));
    $nanoTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $nanoTable->addColumn('account', Types::STRING, ['length' => 128]);
    $nanoTable->addColumn('node_url', Types::STRING, ['length' => 2048]);
    $nanoTable->addColumn('xno_per_unit', Types::STRING, ['length' => 64]);
    $nanoTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_NANO_CLAIM))) {
    // One row per Nano send block that completed a sale: a block pays one sale, a sale is paid by one block.
    $nanoClaimTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_NANO_CLAIM));
    $nanoClaimTable->addColumn('block_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
    $nanoClaimTable->addColumn('sale_id', Types::INTEGER, ['unsigned' => true]);
    $nanoClaimTable->addColumn('claimed_at', Types::INTEGER, ['unsigned' => true]);
    $nanoClaimTable->setPrimaryKey(['block_hash']);
    $nanoClaimTable->addUniqueIndex(['sale_id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_TPV_CECABANK))) {
    $tpvCecabankTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_TPV_CECABANK));
    $tpvCecabankTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $tpvCecabankTable->addColumn('crypto_key', Types::STRING);
    $tpvCecabankTable->addColumn('merchant_id', Types::STRING);
    $tpvCecabankTable->addColumn('acquirer_bin', Types::STRING);
    $tpvCecabankTable->addColumn('terminal_id', Types::STRING);
    $tpvCecabankTable->addColumn('cypher', Types::STRING);
    $tpvCecabankTable->addColumn('exponent', Types::STRING);
    $tpvCecabankTable->addColumn('supported_payment', Types::STRING);
    $tpvCecabankTable->addColumn('url', Types::TEXT);
    $tpvCecabankTable->setPrimaryKey(['id']);
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SUBSCRIPTION_SALE))) {
    $couponSubscriptionSaleTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_COUPON_SUBSCRIPTION_SALE));
    $couponSubscriptionSaleTable->addColumn(
        'id',
        Types::INTEGER,
        ['autoincrement' => true, 'unsigned' => true]
    );
    $couponSubscriptionSaleTable->addColumn('coupon_id', Types::INTEGER);
    $couponSubscriptionSaleTable->addColumn('sale_id', Types::INTEGER);
    $couponSubscriptionSaleTable->setPrimaryKey(['id']);
}


$serviceRelTableName = buycourses_plugin_table(BuyCoursesPlugin::TABLE_SERVICE_REL_EXTRA_FIELD);
if (false === $sm->tablesExist($serviceRelTableName)) {
    $serviceRelTable = $pluginSchema->createTable($serviceRelTableName);
    $serviceRelTable->addColumn('service_id', Types::INTEGER, ['unsigned' => true]);
    $serviceRelTable->addColumn('extra_field_id', Types::INTEGER, ['unsigned' => true]);
    $serviceRelTable->addColumn('granted_value', Types::INTEGER, ['unsigned' => true, 'default' => 0]);
    $serviceRelTable->setPrimaryKey(['service_id', 'extra_field_id']);
    $serviceRelTable->addIndex(['extra_field_id'], 'idx_bc_service_extra_field');
}

$frozenEnrollmentTableName = buycourses_plugin_table(BuyCoursesPlugin::TABLE_FROZEN_ENROLLMENT);
if (false === $sm->tablesExist($frozenEnrollmentTableName)) {
    $frozenEnrollmentTable = $pluginSchema->createTable($frozenEnrollmentTableName);
    $frozenEnrollmentTable->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'unsigned' => true]);
    $frozenEnrollmentTable->addColumn('course_id', Types::INTEGER, ['unsigned' => true]);
    $frozenEnrollmentTable->addColumn('user_id', Types::INTEGER, ['unsigned' => true]);
    $frozenEnrollmentTable->addColumn('frozen_since', Types::DATETIME_MUTABLE);
    $frozenEnrollmentTable->setPrimaryKey(['id']);
    $frozenEnrollmentTable->addUniqueIndex(['course_id', 'user_id'], 'uniq_bc_frozen_course_user');
    $frozenEnrollmentTable->addIndex(['course_id'], 'idx_bc_frozen_course');
    $frozenEnrollmentTable->addIndex(['user_id'], 'idx_bc_frozen_user');
}

$subscriptionCourseTableName = buycourses_plugin_table(BuyCoursesPlugin::TABLE_SUBSCRIPTION_COURSE);
if (false === $sm->tablesExist($subscriptionCourseTableName)) {
    $subscriptionCourseTable = $pluginSchema->createTable($subscriptionCourseTableName);
    $subscriptionCourseTable->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'unsigned' => true]);
    $subscriptionCourseTable->addColumn('service_sale_id', Types::INTEGER, ['unsigned' => true]);
    $subscriptionCourseTable->addColumn('service_id', Types::INTEGER, ['unsigned' => true]);
    $subscriptionCourseTable->addColumn('course_id', Types::INTEGER, ['unsigned' => true]);
    $subscriptionCourseTable->addColumn('user_id', Types::INTEGER, ['unsigned' => true]);
    $subscriptionCourseTable->addColumn('status', Types::STRING, ['length' => 32, 'default' => 'active']);
    $subscriptionCourseTable->addColumn('context_json', Types::TEXT, ['notnull' => false]);
    $subscriptionCourseTable->addColumn('created_at', Types::DATETIME_MUTABLE);
    $subscriptionCourseTable->addColumn('updated_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
    $subscriptionCourseTable->addColumn('closed_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
    $subscriptionCourseTable->addColumn('hidden_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
    $subscriptionCourseTable->addColumn('deleted_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
    $subscriptionCourseTable->addColumn('last_action', Types::STRING, ['length' => 32, 'notnull' => false]);
    $subscriptionCourseTable->setPrimaryKey(['id']);
    $subscriptionCourseTable->addUniqueIndex(['course_id'], 'uniq_buycourses_subscription_course_course');
    $subscriptionCourseTable->addIndex(['service_sale_id'], 'idx_buycourses_subscription_course_sale');
    $subscriptionCourseTable->addIndex(['user_id'], 'idx_buycourses_subscription_course_user');
    $subscriptionCourseTable->addIndex(['status'], 'idx_buycourses_subscription_course_status');
}


if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_REMINDER))) {
    $reminderTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_REMINDER));
    $reminderTable->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'unsigned' => true]);
    $reminderTable->addColumn('days_after', Types::INTEGER, ['unsigned' => true]);
    $reminderTable->addColumn('subject', Types::TEXT);
    $reminderTable->addColumn('body', Types::TEXT);
    $reminderTable->addColumn('discount_type', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
    $reminderTable->addColumn('discount_amount', Types::DECIMAL, ['precision' => 10, 'scale' => 2, 'notnull' => false]);
    $reminderTable->addColumn('discount_valid_days', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
    $reminderTable->addColumn('active', Types::BOOLEAN, ['default' => true]);
    $reminderTable->addColumn('created_at', Types::DATETIME_MUTABLE);
    $reminderTable->addColumn('updated_at', Types::DATETIME_MUTABLE);
    $reminderTable->setPrimaryKey(['id']);
    $reminderTable->addIndex(['days_after'], 'idx_buycourses_reminder_days');
    $reminderTable->addIndex(['active'], 'idx_buycourses_reminder_active');
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_REMINDER_ITEM))) {
    $reminderItemTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_REMINDER_ITEM));
    $reminderItemTable->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'unsigned' => true]);
    $reminderItemTable->addColumn('reminder_id', Types::INTEGER, ['unsigned' => true]);
    $reminderItemTable->addColumn('product_type', Types::INTEGER, ['unsigned' => true]);
    $reminderItemTable->addColumn('product_id', Types::INTEGER, ['unsigned' => true]);
    $reminderItemTable->setPrimaryKey(['id']);
    $reminderItemTable->addUniqueIndex(['reminder_id', 'product_type', 'product_id'], 'uniq_buycourses_reminder_item');
    $reminderItemTable->addIndex(['product_type', 'product_id'], 'idx_buycourses_reminder_item_product');
}

if (false === $sm->tablesExist(buycourses_plugin_table(BuyCoursesPlugin::TABLE_REMINDER_SENT))) {
    $reminderSentTable = $pluginSchema->createTable(buycourses_plugin_table(BuyCoursesPlugin::TABLE_REMINDER_SENT));
    $reminderSentTable->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'unsigned' => true]);
    $reminderSentTable->addColumn('reminder_id', Types::INTEGER, ['unsigned' => true]);
    $reminderSentTable->addColumn('sale_kind', Types::STRING, ['length' => 16]);
    $reminderSentTable->addColumn('sale_id', Types::INTEGER, ['unsigned' => true]);
    $reminderSentTable->addColumn('coupon_id', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
    $reminderSentTable->addColumn('sent_at', Types::DATETIME_MUTABLE);
    $reminderSentTable->setPrimaryKey(['id']);
    $reminderSentTable->addUniqueIndex(['reminder_id', 'sale_kind', 'sale_id'], 'uniq_buycourses_reminder_sent');
    $reminderSentTable->addIndex(['sale_kind', 'sale_id'], 'idx_buycourses_reminder_sent_sale');
}

// DBAL creates a table in utf8 (utf8mb3) when no character set is given: name the one the platform uses everywhere else.
foreach ($pluginSchema->getTables() as $pluginTable) {
    $pluginTable->addOption('engine', 'InnoDB');
    $pluginTable->addOption('charset', 'utf8mb4');
    $pluginTable->addOption('collation', 'utf8mb4_unicode_ci');
}

$queries = \Chamilo\CoreBundle\Helpers\PluginSchemaHelper::toSql($connection, $pluginSchema);

foreach ($queries as $query) {
    $connection->executeStatement($query);
}

if ($globalConfigNeedsInfoEmailExtra) {
    $globalTableName = Database::get_main_table(BuyCoursesPlugin::TABLE_GLOBAL_CONFIG);
    $currentGlobalTable = $sm->introspectTable($globalTableName);
    $newGlobalTable = clone $currentGlobalTable;
    $newGlobalTable->addColumn('info_email_extra', Types::TEXT, ['length' => 65535, 'notnull' => false]);
    \Chamilo\CoreBundle\Helpers\PluginSchemaHelper::alterTable($connection, $sm->createComparator()->compareTables($currentGlobalTable, $newGlobalTable));
}

// Insert data
$paypalTable = Database::get_main_table(BuyCoursesPlugin::TABLE_PAYPAL);
$currencyTable = Database::get_main_table(BuyCoursesPlugin::TABLE_CURRENCY);
$itemTable = Database::get_main_table(BuyCoursesPlugin::TABLE_ITEM);
$saleTable = Database::get_main_table(BuyCoursesPlugin::TABLE_SALE);
$commissionTable = Database::get_main_table(BuyCoursesPlugin::TABLE_COMMISSION);
$extraFieldTable = Database::get_main_table(TABLE_EXTRA_FIELD);
$culqiTable = Database::get_main_table(BuyCoursesPlugin::TABLE_CULQI);
$globalTable = Database::get_main_table(BuyCoursesPlugin::TABLE_GLOBAL_CONFIG);
$tpvRedsysTable = Database::get_main_table(BuyCoursesPlugin::TABLE_TPV_REDSYS);
$stripeTable = Database::get_main_table(BuyCoursesPlugin::TABLE_STRIPE);
$btcpayTable = Database::get_main_table(BuyCoursesPlugin::TABLE_BTCPAY);
$nanoTable = Database::get_main_table(BuyCoursesPlugin::TABLE_NANO);

$paypalExtraField = Database::select(
    '*',
    $extraFieldTable,
    [
        'where' => ['variable = ?' => 'paypal'],
    ],
    'first'
);

if (!$paypalExtraField) {
    Database::insert(
        $extraFieldTable,
        [
            'item_type' => 1,
            'value_type' => 1,
            'variable' => 'paypal',
            'display_text' => 'Paypal',
            'default_value' => '',
            'field_order' => 0,
            'visible_to_self' => 1,
            'changeable' => 1,
            'filter' => 0,
            'created_at' => api_get_utc_datetime(),
        ]
    );
}

if (!buycourses_plugin_table_has_rows($paypalTable)) {
    Database::insert(
        $paypalTable,
        [
            'username' => '',
            'password' => '',
            'signature' => '',
            'sandbox' => true,
        ]
    );
}

if (!buycourses_plugin_table_has_rows($tpvRedsysTable)) {
    Database::insert(
        $tpvRedsysTable,
        [
            'merchantcode' => '',
            'terminal' => '',
            'currency' => '',
            'kc' => '',
            'url_redsys' => 'https://sis.redsys.es/sis/realizarPago',
            'url_redsys_sandbox' => 'https://sis-t.redsys.es:25443/sis/realizarPago',
            'sandbox' => 1,
        ]
    );
}

if (!buycourses_plugin_table_has_rows($culqiTable)) {
    Database::insert(
        $culqiTable,
        [
            'commerce_code' => '',
            'api_key' => '',
            'integration' => 1,
        ]
    );
}

if (!buycourses_plugin_table_has_rows($commissionTable)) {
    Database::insert(
        $commissionTable,
        [
            'commission' => 0,
        ]
    );
}

if (!buycourses_plugin_table_has_rows($stripeTable)) {
    Database::insert(
        $stripeTable,
        [
            'account_id' => '',
            'secret_key' => '',
            'endpoint_secret' => '',
        ]
    );
}

if (!buycourses_plugin_table_has_rows($btcpayTable)) {
    Database::insert(
        $btcpayTable,
        [
            'server_url' => '',
            'store_id' => '',
            'api_key' => '',
            'webhook_secret' => '',
        ]
    );
}

if (!buycourses_plugin_table_has_rows($nanoTable)) {
    Database::insert(
        $nanoTable,
        [
            'account' => '',
            'node_url' => '',
            'xno_per_unit' => '',
        ]
    );
}

$currencies = [
    ['AD', 'Andorra', 'EUR', 'AND', 0],
    ['AE', 'United Arab Emirates', 'AED', 'ARE', 0],
    ['AF', 'Afghanistan', 'AFN', 'AFG', 0],
    ['AG', 'Antigua and Barbuda', 'XCD', 'ATG', 0],
    ['AI', 'Anguilla', 'XCD', 'AIA', 0],
    ['AL', 'Albania', 'ALL', 'ALB', 0],
    ['AM', 'Armenia', 'AMD', 'ARM', 0],
    ['AO', 'Angola', 'AOA', 'AGO', 0],
    ['AR', 'Argentina', 'ARS', 'ARG', 0],
    ['AS', 'American Samoa', 'USD', 'ASM', 0],
    ['AT', 'Austria', 'EUR', 'AUT', 0],
    ['AU', 'Australia', 'AUD', 'AUS', 0],
    ['AW', 'Aruba', 'AWG', 'ABW', 0],
    ['AX', '&Aring;land', 'EUR', 'ALA', 0],
    ['AZ', 'Azerbaijan', 'AZN', 'AZE', 0],
    ['BA', 'Bosnia and Herzegovina', 'BAM', 'BIH', 0],
    ['BB', 'Barbados', 'BBD', 'BRB', 0],
    ['BD', 'Bangladesh', 'BDT', 'BGD', 0],
    ['BE', 'Belgium', 'EUR', 'BEL', 1],
    ['BF', 'Burkina Faso', 'XOF', 'BFA', 0],
    ['BG', 'Bulgaria', 'BGN', 'BGR', 0],
    ['BH', 'Bahrain', 'BHD', 'BHR', 0],
    ['BI', 'Burundi', 'BIF', 'BDI', 0],
    ['BJ', 'Benin', 'XOF', 'BEN', 0],
    ['BL', 'Saint Barth&eacute;lemy', 'EUR', 'BLM', 0],
    ['BM', 'Bermuda', 'BMD', 'BMU', 0],
    ['BN', 'Brunei', 'BND', 'BRN', 0],
    ['BO', 'Bolivia', 'BOB', 'BOL', 0],
    ['BQ', 'Bonaire', 'USD', 'BES', 0],
    ['BR', 'Brazil', 'BRL', 'BRA', 0],
    ['BS', 'Bahamas', 'BSD', 'BHS', 0],
    ['BT', 'Bhutan', 'BTN', 'BTN', 0],
    ['BV', 'Bouvet Island', 'NOK', 'BVT', 0],
    ['BW', 'Botswana', 'BWP', 'BWA', 0],
    ['BY', 'Belarus', 'BYR', 'BLR', 0],
    ['BZ', 'Belize', 'BZD', 'BLZ', 0],
    ['CA', 'Canada', 'CAD', 'CAN', 0],
    ['CC', 'Cocos [Keeling] Islands', 'AUD', 'CCK', 0],
    ['CD', 'Congo', 'CDF', 'COD', 0],
    ['CF', 'Central African Republic', 'XAF', 'CAF', 0],
    ['CG', 'Republic of the Congo', 'XAF', 'COG', 0],
    ['CH', 'Switzerland', 'CHF', 'CHE', 0],
    ['CI', 'Ivory Coast', 'XOF', 'CIV', 0],
    ['CK', 'Cook Islands', 'NZD', 'COK', 0],
    ['CL', 'Chile', 'CLP', 'CHL', 0],
    ['CM', 'Cameroon', 'XAF', 'CMR', 0],
    ['CN', 'China', 'CNY', 'CHN', 0],
    ['CO', 'Colombia', 'COP', 'COL', 0],
    ['CR', 'Costa Rica', 'CRC', 'CRI', 0],
    ['CU', 'Cuba', 'CUP', 'CUB', 0],
    ['CV', 'Cape Verde', 'CVE', 'CPV', 0],
    ['CW', 'Curacao', 'ANG', 'CUW', 0],
    ['CX', 'Christmas Island', 'AUD', 'CXR', 0],
    ['CY', 'Cyprus', 'EUR', 'CYP', 0],
    ['CZ', 'Czechia', 'CZK', 'CZE', 0],
    ['DE', 'Germany', 'EUR', 'DEU', 0],
    ['DJ', 'Djibouti', 'DJF', 'DJI', 0],
    ['DK', 'Denmark', 'DKK', 'DNK', 0],
    ['DM', 'Dominica', 'XCD', 'DMA', 0],
    ['DO', 'Dominican Republic', 'DOP', 'DOM', 0],
    ['DZ', 'Algeria', 'DZD', 'DZA', 0],
    ['EC', 'Ecuador', 'USD', 'ECU', 0],
    ['EE', 'Estonia', 'EUR', 'EST', 0],
    ['EG', 'Egypt', 'EGP', 'EGY', 0],
    ['EH', 'Western Sahara', 'MAD', 'ESH', 0],
    ['ER', 'Eritrea', 'ERN', 'ERI', 0],
    ['ES', 'Spain', 'EUR', 'ESP', 0],
    ['ET', 'Ethiopia', 'ETB', 'ETH', 0],
    ['FI', 'Finland', 'EUR', 'FIN', 0],
    ['FJ', 'Fiji', 'FJD', 'FJI', 0],
    ['FK', 'Falkland Islands', 'FKP', 'FLK', 0],
    ['FM', 'Micronesia', 'USD', 'FSM', 0],
    ['FO', 'Faroe Islands', 'DKK', 'FRO', 0],
    ['FR', 'France', 'EUR', 'FRA', 0],
    ['GA', 'Gabon', 'XAF', 'GAB', 0],
    ['GB', 'United Kingdom', 'GBP', 'GBR', 0],
    ['GD', 'Grenada', 'XCD', 'GRD', 0],
    ['GE', 'Georgia', 'GEL', 'GEO', 0],
    ['GF', 'French Guiana', 'EUR', 'GUF', 0],
    ['GG', 'Guernsey', 'GBP', 'GGY', 0],
    ['GH', 'Ghana', 'GHS', 'GHA', 0],
    ['GI', 'Gibraltar', 'GIP', 'GIB', 0],
    ['GL', 'Greenland', 'DKK', 'GRL', 0],
    ['GM', 'Gambia', 'GMD', 'GMB', 0],
    ['GN', 'Guinea', 'GNF', 'GIN', 0],
    ['GP', 'Guadeloupe', 'EUR', 'GLP', 0],
    ['GQ', 'Equatorial Guinea', 'XAF', 'GNQ', 0],
    ['GR', 'Greece', 'EUR', 'GRC', 0],
    ['GS', 'South Georgia and the South Sandwich Islands', 'GBP', 'SGS', 0],
    ['GT', 'Guatemala', 'GTQ', 'GTM', 0],
    ['GU', 'Guam', 'USD', 'GUM', 0],
    ['GW', 'Guinea-Bissau', 'XOF', 'GNB', 0],
    ['GY', 'Guyana', 'GYD', 'GUY', 0],
    ['HK', 'Hong Kong', 'HKD', 'HKG', 0],
    ['HM', 'Heard Island and McDonald Islands', 'AUD', 'HMD', 0],
    ['HN', 'Honduras', 'HNL', 'HND', 0],
    ['HR', 'Croatia', 'HRK', 'HRV', 0],
    ['HT', 'Haiti', 'HTG', 'HTI', 0],
    ['HU', 'Hungary', 'HUF', 'HUN', 0],
    ['ID', 'Indonesia', 'IDR', 'IDN', 0],
    ['IE', 'Ireland', 'EUR', 'IRL', 0],
    ['IL', 'Israel', 'ILS', 'ISR', 0],
    ['IM', 'Isle of Man', 'GBP', 'IMN', 0],
    ['IN', 'India', 'INR', 'IND', 0],
    ['IO', 'British Indian Ocean Territory', 'USD', 'IOT', 0],
    ['IQ', 'Iraq', 'IQD', 'IRQ', 0],
    ['IR', 'Iran', 'IRR', 'IRN', 0],
    ['IS', 'Iceland', 'ISK', 'ISL', 0],
    ['IT', 'Italy', 'EUR', 'ITA', 0],
    ['JE', 'Jersey', 'GBP', 'JEY', 0],
    ['JM', 'Jamaica', 'JMD', 'JAM', 0],
    ['JO', 'Jordan', 'JOD', 'JOR', 0],
    ['JP', 'Japan', 'JPY', 'JPN', 0],
    ['KE', 'Kenya', 'KES', 'KEN', 0],
    ['KG', 'Kyrgyzstan', 'KGS', 'KGZ', 0],
    ['KH', 'Cambodia', 'KHR', 'KHM', 0],
    ['KI', 'Kiribati', 'AUD', 'KIR', 0],
    ['KM', 'Comoros', 'KMF', 'COM', 0],
    ['KN', 'Saint Kitts and Nevis', 'XCD', 'KNA', 0],
    ['KP', 'North Korea', 'KPW', 'PRK', 0],
    ['KR', 'South Korea', 'KRW', 'KOR', 0],
    ['KW', 'Kuwait', 'KWD', 'KWT', 0],
    ['KY', 'Cayman Islands', 'KYD', 'CYM', 0],
    ['KZ', 'Kazakhstan', 'KZT', 'KAZ', 0],
    ['LA', 'Laos', 'LAK', 'LAO', 0],
    ['LB', 'Lebanon', 'LBP', 'LBN', 0],
    ['LC', 'Saint Lucia', 'XCD', 'LCA', 0],
    ['LI', 'Liechtenstein', 'CHF', 'LIE', 0],
    ['LK', 'Sri Lanka', 'LKR', 'LKA', 0],
    ['LR', 'Liberia', 'LRD', 'LBR', 0],
    ['LS', 'Lesotho', 'LSL', 'LSO', 0],
    ['LT', 'Lithuania', 'LTL', 'LTU', 0],
    ['LU', 'Luxembourg', 'EUR', 'LUX', 0],
    ['LV', 'Latvia', 'LVL', 'LVA', 0],
    ['LY', 'Libya', 'LYD', 'LBY', 0],
    ['MA', 'Morocco', 'MAD', 'MAR', 0],
    ['MC', 'Monaco', 'EUR', 'MCO', 0],
    ['MD', 'Moldova', 'MDL', 'MDA', 0],
    ['ME', 'Montenegro', 'EUR', 'MNE', 0],
    ['MF', 'Saint Martin', 'EUR', 'MAF', 0],
    ['MG', 'Madagascar', 'MGA', 'MDG', 0],
    ['MH', 'Marshall Islands', 'USD', 'MHL', 0],
    ['MK', 'Macedonia', 'MKD', 'MKD', 0],
    ['ML', 'Mali', 'XOF', 'MLI', 0],
    ['MM', 'Myanmar [Burma]', 'MMK', 'MMR', 0],
    ['MN', 'Mongolia', 'MNT', 'MNG', 0],
    ['MO', 'Macao', 'MOP', 'MAC', 0],
    ['MP', 'Northern Mariana Islands', 'USD', 'MNP', 0],
    ['MQ', 'Martinique', 'EUR', 'MTQ', 0],
    ['MR', 'Mauritania', 'MRO', 'MRT', 0],
    ['MS', 'Montserrat', 'XCD', 'MSR', 0],
    ['MT', 'Malta', 'EUR', 'MLT', 0],
    ['MU', 'Mauritius', 'MUR', 'MUS', 0],
    ['MV', 'Maldives', 'MVR', 'MDV', 0],
    ['MW', 'Malawi', 'MWK', 'MWI', 0],
    ['MX', 'Mexico', 'MXN', 'MEX', 0],
    ['MY', 'Malaysia', 'MYR', 'MYS', 0],
    ['MZ', 'Mozambique', 'MZN', 'MOZ', 0],
    ['NA', 'Namibia', 'NAD', 'NAM', 0],
    ['NC', 'New Caledonia', 'XPF', 'NCL', 0],
    ['NE', 'Niger', 'XOF', 'NER', 0],
    ['NF', 'Norfolk Island', 'AUD', 'NFK', 0],
    ['NG', 'Nigeria', 'NGN', 'NGA', 0],
    ['NI', 'Nicaragua', 'NIO', 'NIC', 0],
    ['NL', 'Netherlands', 'EUR', 'NLD', 0],
    ['NO', 'Norway', 'NOK', 'NOR', 0],
    ['NP', 'Nepal', 'NPR', 'NPL', 0],
    ['NR', 'Nauru', 'AUD', 'NRU', 0],
    ['NU', 'Niue', 'NZD', 'NIU', 0],
    ['NZ', 'New Zealand', 'NZD', 'NZL', 0],
    ['OM', 'Oman', 'OMR', 'OMN', 0],
    ['PA', 'Panama', 'PAB', 'PAN', 0],
    ['PE', 'Peru', 'PEN', 'PER', 0],
    ['PF', 'French Polynesia', 'XPF', 'PYF', 0],
    ['PG', 'Papua New Guinea', 'PGK', 'PNG', 0],
    ['PH', 'Philippines', 'PHP', 'PHL', 0],
    ['PK', 'Pakistan', 'PKR', 'PAK', 0],
    ['PL', 'Poland', 'PLN', 'POL', 0],
    ['PM', 'Saint Pierre and Miquelon', 'EUR', 'SPM', 0],
    ['PN', 'Pitcairn Islands', 'NZD', 'PCN', 0],
    ['PR', 'Puerto Rico', 'USD', 'PRI', 0],
    ['PS', 'Palestine', 'ILS', 'PSE', 0],
    ['PT', 'Portugal', 'EUR', 'PRT', 0],
    ['PW', 'Palau', 'USD', 'PLW', 0],
    ['PY', 'Paraguay', 'PYG', 'PRY', 0],
    ['QA', 'Qatar', 'QAR', 'QAT', 0],
    ['RE', 'R&eacute;union', 'EUR', 'REU', 0],
    ['RO', 'Romania', 'RON', 'ROU', 0],
    ['RS', 'Serbia', 'RSD', 'SRB', 0],
    ['RU', 'Russia', 'RUB', 'RUS', 0],
    ['RW', 'Rwanda', 'RWF', 'RWA', 0],
    ['SA', 'Saudi Arabia', 'SAR', 'SAU', 0],
    ['SB', 'Solomon Islands', 'SBD', 'SLB', 0],
    ['SC', 'Seychelles', 'SCR', 'SYC', 0],
    ['SD', 'Sudan', 'SDG', 'SDN', 0],
    ['SE', 'Sweden', 'SEK', 'SWE', 0],
    ['SG', 'Singapore', 'SGD', 'SGP', 0],
    ['SH', 'Saint Helena', 'SHP', 'SHN', 0],
    ['SI', 'Slovenia', 'EUR', 'SVN', 0],
    ['SJ', 'Svalbard and Jan Mayen', 'NOK', 'SJM', 0],
    ['SK', 'Slovakia', 'EUR', 'SVK', 0],
    ['SL', 'Sierra Leone', 'SLL', 'SLE', 0],
    ['SM', 'San Marino', 'EUR', 'SMR', 0],
    ['SN', 'Senegal', 'XOF', 'SEN', 0],
    ['SO', 'Somalia', 'SOS', 'SOM', 0],
    ['SR', 'Suriname', 'SRD', 'SUR', 0],
    ['SS', 'South Sudan', 'SSP', 'SSD', 0],
    ['ST', 'S&atilde;o Tom&eacute; and Pr&iacute;ncipe', 'STD', 'STP', 0],
    ['SV', 'El Salvador', 'USD', 'SLV', 0],
    ['SX', 'Sint Maarten', 'ANG', 'SXM', 0],
    ['SY', 'Syria', 'SYP', 'SYR', 0],
    ['SZ', 'Swaziland', 'SZL', 'SWZ', 0],
    ['TC', 'Turks and Caicos Islands', 'USD', 'TCA', 0],
    ['TD', 'Chad', 'XAF', 'TCD', 0],
    ['TF', 'French Southern Territories', 'EUR', 'ATF', 0],
    ['TG', 'Togo', 'XOF', 'TGO', 0],
    ['TH', 'Thailand', 'THB', 'THA', 0],
    ['TJ', 'Tajikistan', 'TJS', 'TJK', 0],
    ['TK', 'Tokelau', 'NZD', 'TKL', 0],
    ['TL', 'East Timor', 'USD', 'TLS', 0],
    ['TM', 'Turkmenistan', 'TMT', 'TKM', 0],
    ['TN', 'Tunisia', 'TND', 'TUN', 0],
    ['TO', 'Tonga', 'TOP', 'TON', 0],
    ['TR', 'Turkey', 'TRY', 'TUR', 0],
    ['TT', 'Trinidad and Tobago', 'TTD', 'TTO', 0],
    ['TV', 'Tuvalu', 'AUD', 'TUV', 0],
    ['TW', 'Taiwan', 'TWD', 'TWN', 0],
    ['TZ', 'Tanzania', 'TZS', 'TZA', 0],
    ['UA', 'Ukraine', 'UAH', 'UKR', 0],
    ['UG', 'Uganda', 'UGX', 'UGA', 0],
    ['UM', 'U.S. Minor Outlying Islands', 'USD', 'UMI', 0],
    ['US', 'United States', 'USD', 'USA', 1],
    ['UY', 'Uruguay', 'UYU', 'URY', 0],
    ['UZ', 'Uzbekistan', 'UZS', 'UZB', 0],
    ['VA', 'Vatican City', 'EUR', 'VAT', 0],
    ['VC', 'Saint Vincent and the Grenadines', 'XCD', 'VCT', 0],
    ['VE', 'Venezuela', 'VEF', 'VEN', 0],
    ['VG', 'British Virgin Islands', 'USD', 'VGB', 0],
    ['VI', 'U.S. Virgin Islands', 'USD', 'VIR', 0],
    ['VN', 'Vietnam', 'VND', 'VNM', 0],
    ['VU', 'Vanuatu', 'VUV', 'VUT', 0],
    ['WF', 'Wallis and Futuna', 'XPF', 'WLF', 0],
    ['WS', 'Samoa', 'WST', 'WSM', 0],
    ['XB', 'World (cryptocurrency)', 'BTC', 'BTC', 0],
    ['XD', 'World (cryptocurrency)', 'DOGE', 'DOGE', 0],
    ['XK', 'Kosovo', 'EUR', 'XKX', 0],
    ['YE', 'Yemen', 'YER', 'YEM', 0],
    ['YT', 'Mayotte', 'EUR', 'MYT', 0],
    ['ZA', 'South Africa', 'ZAR', 'ZAF', 0],
    ['ZM', 'Zambia', 'ZMK', 'ZMB', 0],
    ['ZW', 'Zimbabwe', 'ZWL', 'ZWE', 0],
];

foreach ($currencies as $currency) {
    $value = Database::select(
        '*',
        $currencyTable,
        [
            'where' => ['country_code = ?' => $currency[0]],
        ],
        'first'
    );

    if (!empty($value)) {
        continue;
    }

    Database::insert(
        $currencyTable,
        [
            'country_code' => $currency[0],
            'country_name' => $currency[1],
            'iso_code' => $currency[2],
            'status' => $currency[4],
        ]
    );
}

$baseExtraFields = [
    BuyCoursesPlugin::EXTRA_FIELD_COMPANY => BuyCoursesPlugin::get_lang('Company'),
    BuyCoursesPlugin::EXTRA_FIELD_VAT => BuyCoursesPlugin::get_lang('VAT'),
    BuyCoursesPlugin::EXTRA_FIELD_ADDRESS => BuyCoursesPlugin::get_lang('Address'),
    BuyCoursesPlugin::EXTRA_FIELD_MAX_COURSES => BuyCoursesPlugin::get_lang('BenefitMaxCoursesTitle'),
    BuyCoursesPlugin::EXTRA_FIELD_HOSTING_LIMIT => BuyCoursesPlugin::get_lang('BenefitHostingLimitTitle'),
    BuyCoursesPlugin::EXTRA_FIELD_DOCUMENT_QUOTA => BuyCoursesPlugin::get_lang('BenefitDocumentQuotaTitle'),
];

foreach ($baseExtraFields as $fieldlabel => $fieldtitle) {
    UserManager::create_extra_field($fieldlabel, '1', $fieldtitle, '');
}
