<?php

declare(strict_types=1);

/* For license terms, see /license.txt */

use ChamiloSession as Session;

/**
 * Process payments for the Buy Courses plugin.
 */
require_once '../config.php';

$currentUserId = api_get_user_id();

$plugin = BuyCoursesPlugin::create();
$includeSession = 'true' === $plugin->get('include_sessions');
$paypalEnabled = 'true' === $plugin->get('paypal_enable');
$transferEnabled = 'true' === $plugin->get('transfer_enable');
$culqiEnabled = 'true' === $plugin->get('culqi_enable');
$tpvRedsysEnable = 'true' === $plugin->get('tpv_redsys_enable');
$stripeEnable = 'true' === $plugin->get('stripe_enable');
$btcpayEnable = 'true' === $plugin->get('btcpay_enable');
if ($btcpayEnable) {
    require_once __DIR__.'/btcpay_client.php';
    $btcpayEnable = BuyCoursesBtcPayClient::isConfigured($plugin);
}
$nanoEnable = 'true' === $plugin->get('nano_enable');
if ($nanoEnable) {
    require_once __DIR__.'/nano_client.php';
    $nanoEnable = BuyCoursesNanoClient::isConfigured($plugin);
}
$tpvCecabankEnable = 'true' === $plugin->get('cecabank_enable');

$registrationUrl = api_get_path(WEB_CODE_PATH).'auth/registration.php';

$normalizeRelativePath = static function (string $url): string {
    $path = (string) parse_url($url, PHP_URL_PATH);
    $query = (string) parse_url($url, PHP_URL_QUERY);

    if ('' === $path) {
        $path = '/plugin/BuyCourses/src/process.php';
    }

    return '' !== $query ? $path.'?'.$query : $path;
};

if (
    !$paypalEnabled &&
    !$transferEnabled &&
    !$culqiEnabled &&
    !$tpvRedsysEnable &&
    !$stripeEnable &&
    !$btcpayEnable &&
    !$nanoEnable &&
    !$tpvCecabankEnable
) {
    api_not_allowed(true);
}

if (!isset($_REQUEST['t'], $_REQUEST['i'])) {
    api_not_allowed(true);
}

$productType = (int) $_REQUEST['t'];
$productId = (int) $_REQUEST['i'];

if ($productId <= 0 || $productType <= 0) {
    api_not_allowed(true);
}

$currency = $plugin->getSelectedCurrency();
$buyingCourse = BuyCoursesPlugin::PRODUCT_TYPE_COURSE === $productType;
$buyingSession = BuyCoursesPlugin::PRODUCT_TYPE_SESSION === $productType;

if (!$buyingCourse && !$buyingSession) {
    api_not_allowed(true);
}

if ($buyingSession && !$includeSession) {
    api_not_allowed(true);
}

$queryString = 'i='.$productId.'&t='.$productType;

// Coupons are redeemed by their secret CODE only (see the "confirm_coupon" form below);
// the resolved coupon id is then kept server-side, scoped to this exact product, rather than
// trusted from a client-controlled "c" parameter (which would let anyone apply any coupon
// linked to this product just by guessing its sequential database id).
$couponSessionKey = 'buy_course_coupon_'.$productType.'_'.$productId;

$coupon = null;
$couponId = null;
$storedCouponId = (int) Session::read($couponSessionKey);

if ($storedCouponId > 0) {
    if ($buyingCourse) {
        $coupon = $plugin->getCoupon(
            $storedCouponId,
            BuyCoursesPlugin::PRODUCT_TYPE_COURSE,
            $productId,
            true
        );
    } else {
        $coupon = $plugin->getCoupon(
            $storedCouponId,
            BuyCoursesPlugin::PRODUCT_TYPE_SESSION,
            $productId,
            true
        );
    }

    if (empty($coupon)) {
        Session::erase($couponSessionKey);
    } else {
        $couponId = $storedCouponId;
    }
}

if (is_array($coupon) && !empty($coupon['restricted_sale_id'])) {
    $kind = (string) ($coupon['restricted_sale_kind'] ?? 'sale');
    header(
        'Location: '.api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/purchase_reminder_link.php?'.http_build_query([
            'k' => $kind,
            's' => (int) $coupon['restricted_sale_id'],
            'c' => (int) $coupon['id'],
        ])
    );
    exit;
}

if (empty($currentUserId)) {
    $currentPath = $normalizeRelativePath(
        (string) ($_SERVER['REQUEST_URI'] ?? (api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/process.php?'.$queryString))
    );

    Session::write('buy_course_redirect', $currentPath);
    header('Location: '.$registrationUrl);
    exit;
}

$item = null;
$courseInfo = [];
$sessionInfo = [];

if ($buyingCourse) {
    $courseInfo = $plugin->getCourseInfo($productId, $coupon);
    $item = $plugin->getItemByProduct($productId, BuyCoursesPlugin::PRODUCT_TYPE_COURSE);
} elseif ($buyingSession) {
    $sessionInfo = $plugin->getSessionInfo($productId, $coupon);
    $item = $plugin->getItemByProduct($productId, BuyCoursesPlugin::PRODUCT_TYPE_SESSION);
}

if (empty($item)) {
    Display::addFlash(
        Display::return_message($plugin->get_lang('NoPaymentOptionAvailable'), 'error', false)
    );
    header('Location: '.api_get_path(WEB_PLUGIN_PATH).'BuyCourses/index.php');
    exit;
}

$form = new FormValidator('confirm_sale');

if ($form->validate()) {
    $formValues = $form->getSubmitValues();
    $paymentType = isset($formValues['payment_type']) ? (int) $formValues['payment_type'] : 0;
    // The coupon id is never trusted from the submitted form: it is the one resolved
    // server-side above, from the redeemed code kept in session.
    $submittedCouponId = $couponId;

    if (!array_key_exists($paymentType, $plugin->getPaymentTypes(true, true, true))) {
        Display::addFlash(
            Display::return_message($plugin->get_lang('NeedToSelectPaymentType'), 'error', false)
        );
        header('Location: '.api_get_self().'?'.$queryString);
        exit;
    }

    $vatErrors = $plugin->validateVatBuyerData($formValues);

    if (!empty($vatErrors)) {
        foreach ($vatErrors as $vatError) {
            Display::addFlash(
                Display::return_message($vatError, 'error', false)
            );
        }

        header('Location: '.api_get_self().'?'.$queryString);
        exit;
    }

    $saleId = $plugin->registerSale($item['id'], $paymentType, $submittedCouponId ?? 0, $formValues);

    if ($saleId) {
        $_SESSION['bc_sale_id'] = $saleId;

        // The coupon actually applied (its usage slot already claimed inside registerSale(), in the
        // same transaction as the sale): a submitted coupon is not necessarily the one applied, if its
        // usage limit was reached by a concurrent sale in the meantime.
        $appliedCouponId = $plugin->getLastAppliedCouponId();

        if (null !== $appliedCouponId) {
            $couponSaleId = $plugin->registerCouponSale($saleId, $appliedCouponId);

            if (false !== $couponSaleId) {
                $_SESSION['bc_coupon_id'] = $appliedCouponId;
                Session::erase($couponSessionKey);
            }
        }

        header('Location: '.api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/process_confirm.php');
        exit;
    }

    exit;
}

$paymentTypesOptions = $plugin->getPaymentTypes(true, true, true);

$count = count($paymentTypesOptions);
if (0 === $count) {
    $form->addHtml($plugin->get_lang('NoPaymentOptionAvailable'));
    $form->addHtml('<br />');
    $form->addHtml('<br />');
} elseif (1 === $count) {
    foreach ($paymentTypesOptions as $type => $value) {
        $form->addHtml(sprintf($plugin->get_lang('XIsOnlyPaymentMethodAvailable'), $value));
        $form->addHtml('<br />');
        $form->addHtml('<br />');
        $form->addHidden('payment_type', (int) $type);
    }
} else {
    $form->addHtml(
        Display::return_message(
            $plugin->get_lang('PleaseSelectThePaymentMethodBeforeConfirmYourOrder'),
            'info'
        )
    );
    $form->addRadio('payment_type', null, $paymentTypesOptions);
}

$form->addHtml(
    '<div class="mt-6 rounded-2xl border border-gray-20 bg-white p-4 shadow-sm">'.
    '<h3 class="mb-2 text-body-1 font-semibold text-gray-90">'.$plugin->get_lang('VATBuyerInformation').'</h3>'.
    '<p class="mb-4 text-body-2 text-gray-90">'.$plugin->get_lang('VATBuyerInformationHelp').'</p>'.
    '</div>'
);

$form->addSelect(
    'buyer_country',
    $plugin->get_lang('BuyerCountry'),
    $plugin->getVatCountryOptions()
);
$form->addText('buyer_postcode', $plugin->get_lang('BuyerPostcode'));
$form->addSelect(
    'buyer_type',
    $plugin->get_lang('BuyerType'),
    [
        'individual' => $plugin->get_lang('BuyerTypeIndividual'),
        'business' => $plugin->get_lang('BuyerTypeBusiness'),
    ]
);
$form->addText('buyer_vat_number', $plugin->get_lang('BuyerVatNumber'));
$form->addText('buyer_business_name', $plugin->get_lang('BuyerBusinessName'));
$form->addTextarea('buyer_business_address', $plugin->get_lang('BuyerBusinessAddress'));
$form->addCheckBox('invoice_requested', null, $plugin->get_lang('RequestVatInvoice'));

$form->setDefaults([
    'buyer_type' => 'individual',
]);

$form->addHidden('t', $productType);
$form->addHidden('i', $productId);

$form->addButton('submit', $plugin->get_lang('ConfirmOrder'), 'check', 'success', 'btn-lg pull-right');

$formCoupon = new FormValidator('confirm_coupon');

if ($formCoupon->validate()) {
    $formCouponValues = $formCoupon->getSubmitValues();
    $couponCode = trim((string) ($formCouponValues['coupon_code'] ?? ''));

    if ('' === $couponCode) {
        Display::addFlash(
            Display::return_message($plugin->get_lang('NeedToAddCouponCode'), 'error', false)
        );
        header('Location: '.api_get_self().'?'.$queryString);
        exit;
    }

    if ($buyingCourse) {
        $coupon = $plugin->getCouponByCode(
            $couponCode,
            BuyCoursesPlugin::PRODUCT_TYPE_COURSE,
            $productId
        );
    } else {
        $coupon = $plugin->getCouponByCode(
            $couponCode,
            BuyCoursesPlugin::PRODUCT_TYPE_SESSION,
            $productId
        );
    }

    if (null == $coupon) {
        Display::addFlash(
            Display::return_message($plugin->get_lang('CouponNotValid'), 'error', false)
        );
        header('Location: '.api_get_self().'?'.$queryString);
        exit;
    }

    Display::addFlash(
        Display::return_message($plugin->get_lang('CouponRedeemed'), 'success', false)
    );

    // Keep the resolved coupon id server-side; never round-trip it through the URL/form,
    // or any visitor could apply it again (or any other product-linked coupon) by id alone.
    Session::write($couponSessionKey, (int) $coupon['id']);

    header(
        'Location: '.api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/process.php?i='.
        $productId.'&t='.$productType
    );
    exit;
}

$formCoupon->addText('coupon_code', $plugin->get_lang('CouponsCode'), true);
$formCoupon->addHidden('t', $productType);
$formCoupon->addHidden('i', $productId);
$formCoupon->addButton('submit', $plugin->get_lang('RedeemCoupon'), 'check', 'success', 'btn-lg pull-right');

// View
$templateName = $plugin->get_lang('PaymentMethods');
$interbreadcrumb[] = [
    'url' => $buyingCourse ? 'course_catalog.php' : 'session_catalog.php',
    'name' => $plugin->get_lang('CourseListOnSale'),
];

$tpl = new Template($templateName);
$tpl->assign('item_type', $productType);
$tpl->assign('buying_course', $buyingCourse);
$tpl->assign('buying_session', $buyingSession);
$tpl->assign('user', api_get_user_info());
$tpl->assign('form_coupon', $formCoupon->returnForm());
$tpl->assign('form', $form->returnForm());

if ($buyingCourse) {
    // Avoid overriding the global `course` template variable used by the core layout.
    $tpl->assign('buy_course', $courseInfo);
} elseif ($buyingSession) {
    $tpl->assign('buy_session', $sessionInfo);
}

$content = $tpl->fetch('BuyCourses/view/process.tpl');

$tpl->assign('content', $content);
$tpl->display_one_col_template();
