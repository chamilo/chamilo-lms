<?php

declare(strict_types=1);
/* For license terms, see /license.txt */

/**
 * Success page for the purchase of a course in the Buy Courses plugin.
 */
require_once '../config.php';

$plugin = BuyCoursesPlugin::create();
$cecabankEnabled = 'true' === $plugin->get('cecabank_enable');

if (!$cecabankEnabled) {
    api_not_allowed(true);
}

$numOperacion = isset($_POST['Num_operacion']) && is_string($_POST['Num_operacion']) ? trim($_POST['Num_operacion']) : '';
$receivedFirma = isset($_POST['Firma']) && is_string($_POST['Firma']) ? strtolower(trim($_POST['Firma'])) : '';
$rawAmount = isset($_POST['Importe']) && (is_string($_POST['Importe']) || is_int($_POST['Importe'])) ? trim((string) $_POST['Importe']) : '';
$bankReference = isset($_POST['Referencia']) && is_string($_POST['Referencia']) ? trim($_POST['Referencia']) : '';

if ('' === $numOperacion || '' === $receivedFirma || '' === $bankReference || '' === $rawAmount || !ctype_digit($rawAmount) || (int) $rawAmount <= 0) {
    api_not_allowed(true);
}

$signature = $plugin->getCecabankResponseSignature($numOperacion, $rawAmount, $bankReference);

if (!hash_equals($signature, $receivedFirma)) {
    api_not_allowed(true);
}

$sale = $plugin->getSaleFromReference($numOperacion);

if (empty($sale)) {
    api_not_allowed(true);
}

$buyingCourse = false;
$buyingSession = false;

switch ($sale['product_type']) {
    case BuyCoursesPlugin::PRODUCT_TYPE_COURSE:
        $buyingCourse = true;
        $course = $plugin->getCourseInfo($sale['product_id']);

        break;

    case BuyCoursesPlugin::PRODUCT_TYPE_SESSION:
        $buyingSession = true;
        $session = $plugin->getSessionInfo($sale['product_id']);

        break;
}

// The signature binds the amount the bank charged: it must be the price of the sale.
if (!BuyCoursesPlugin::gatewayAmountMatchesSale(trim((string) $_POST['Importe']), $sale)) {
    error_log(
        '[BuyCourses] Cecabank notification refused: amount '.(string) $_POST['Importe']
        .' does not match the price of sale '.(int) $sale['id']
    );
    api_not_allowed(true);
}

$plugin->completeSale($sale['id'], $newlyCompleted);
if ($newlyCompleted) {
    $plugin->storePayouts($sale['id']);
}
