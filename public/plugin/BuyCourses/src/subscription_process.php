<?php

declare(strict_types=1);
/* For license terms, see /license.txt */

use ChamiloSession as Session;

/**
 * Process subscription payments for the Buy Courses plugin.
 */
require_once '../config.php';

$currentUserId = api_get_user_id();

$plugin = BuyCoursesPlugin::create();
$includeSession = 'true' === $plugin->get('include_sessions');
$paypalEnabled = 'true' === $plugin->get('paypal_enable');
$transferEnabled = 'true' === $plugin->get('transfer_enable');
$culqiEnabled = 'true' === $plugin->get('culqi_enable');
$tpvRedsysEnable = 'true' === $plugin->get('tpv_redsys_enable');

$registrationUrl = api_get_path(WEB_CODE_PATH).'auth/registration.php';
$messagePayment = '';
$coupon = null;
$subscriptionItem = null;
$courseInfo = [];
$sessionInfo = [];

$normalizeRelativePath = static function (string $url): string {
    $path = (string) parse_url($url, PHP_URL_PATH);
    $query = (string) parse_url($url, PHP_URL_QUERY);

    if ('' === $path) {
        $path = '/plugin/BuyCourses/src/subscription_process.php';
    }

    return '' !== $query ? $path.'?'.$query : $path;
};

if (!$paypalEnabled && !$transferEnabled && !$culqiEnabled && !$tpvRedsysEnable) {
    api_not_allowed(true);
}

if (!isset($_REQUEST['t'], $_REQUEST['i'])) {
    api_not_allowed(true);
}

$productType = (int) $_REQUEST['t'];
$productId = (int) $_REQUEST['i'];
$buyingCourse = BuyCoursesPlugin::PRODUCT_TYPE_COURSE === $productType;
$buyingSession = BuyCoursesPlugin::PRODUCT_TYPE_SESSION === $productType;

if (!$buyingCourse && !$buyingSession) {
    api_not_allowed(true);
}

if ($buyingSession && !$includeSession) {
    api_not_allowed(true);
}

$queryString = 'i='.$productId.'&t='.$productType;

// Coupons are redeemed by their secret CODE only (see the "confirm_coupon" form below); the
// resolved coupon id is then kept server-side, scoped to this exact product, rather than
// trusted from a client-controlled "c" parameter (which would let anyone apply any coupon
// linked to this product just by guessing its sequential database id).
$couponSessionKey = 'buy_course_coupon_'.$productType.'_'.$productId;
$couponId = null;

if (isset($_REQUEST['c']) && '' !== trim((string) $_REQUEST['c'])) {
    $couponCode = trim((string) $_REQUEST['c']);

    if ($buyingCourse) {
        $coupon = $plugin->getCouponByCode($couponCode, BuyCoursesPlugin::PRODUCT_TYPE_COURSE, $productId);
    } else {
        $coupon = $plugin->getCouponByCode($couponCode, BuyCoursesPlugin::PRODUCT_TYPE_SESSION, $productId);
    }

    if (!empty($coupon) && !empty($coupon['id'])) {
        Session::write($couponSessionKey, (int) $coupon['id']);
        $queryString .= '&c='.urlencode((string) $coupon['code']);
    }
}

$storedCouponId = (int) Session::read($couponSessionKey);

if ($storedCouponId > 0) {
    $coupon = $buyingCourse
        ? $plugin->getCoupon($storedCouponId, BuyCoursesPlugin::PRODUCT_TYPE_COURSE, $productId, true)
        : $plugin->getCoupon($storedCouponId, BuyCoursesPlugin::PRODUCT_TYPE_SESSION, $productId, true);

    if (empty($coupon)) {
        Session::erase($couponSessionKey);
        $coupon = null;
    } else {
        $couponId = $storedCouponId;
    }
}

if (isset($_REQUEST['d']) && '' !== trim((string) $_REQUEST['d'])) {
    $duration = (int) $_REQUEST['d'];

    if ($duration > 0) {
        if ($buyingCourse) {
            $subscriptionItem = $plugin->getSubscription(BuyCoursesPlugin::PRODUCT_TYPE_COURSE, $productId, $duration, $coupon);
        } else {
            $subscriptionItem = $plugin->getSubscription(BuyCoursesPlugin::PRODUCT_TYPE_SESSION, $productId, $duration, $coupon);
        }
    }
}

if (empty($currentUserId)) {
    $currentPath = $normalizeRelativePath(
        (string) ($_SERVER['REQUEST_URI'] ?? (api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/subscription_process.php?'.$queryString))
    );

    Session::write('buy_course_redirect', $currentPath);
    header('Location: '.$registrationUrl);
    exit;
}

$subscriptionItems = $plugin->getSubscriptionsItemsByProduct($productId, $productType);

if (empty($subscriptionItems)) {
    api_not_allowed(true);
}

if (empty($subscriptionItem)) {
    $subscriptionItem = $plugin->getSubscription(
        (int) $subscriptionItems[0]['product_type'],
        (int) $subscriptionItems[0]['product_id'],
        (int) $subscriptionItems[0]['duration'],
        $coupon
    );
}

$queryString .= '&d='.(int) $subscriptionItem['duration'];

if ($buyingCourse) {
    $courseInfo = $plugin->getSubscriptionCourseInfo($productId, $coupon);
    $item = $plugin->getSubscriptionItemByProduct($productId, BuyCoursesPlugin::PRODUCT_TYPE_COURSE);
} else {
    $sessionInfo = $plugin->getSubscriptionSessionInfo($productId, $coupon);
    $item = $plugin->getSubscriptionItemByProduct($productId, BuyCoursesPlugin::PRODUCT_TYPE_SESSION);
}

$form = new FormValidator('confirm_sale');
if ($form->validate()) {
    $formValues = $form->getSubmitValues();
    $paymentType = isset($formValues['payment_type']) ? (int) $formValues['payment_type'] : 0;
    $selectedDuration = isset($formValues['d']) ? (int) $formValues['d'] : 0;
    // The coupon id is never trusted from the submitted form: it is the one resolved
    // server-side above, from the redeemed code kept in session.
    $submittedCouponId = $couponId;

    if ($paymentType <= 0) {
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

    $saleId = $plugin->registerSubscriptionSale(
        (int) $item['product_id'],
        (int) $item['product_type'],
        $paymentType,
        $selectedDuration,
        $submittedCouponId ?? 0,
        $formValues
    );

    if (false !== $saleId) {
        $_SESSION['bc_sale_id'] = $saleId;

        // The coupon actually applied (its usage slot already claimed inside
        // registerSubscriptionSale(), in the same transaction as the sale): a submitted coupon is not
        // necessarily the one applied, if its usage limit was reached by a concurrent sale meanwhile.
        $appliedCouponId = $plugin->getLastAppliedCouponId();

        if (null !== $appliedCouponId) {
            $couponSaleId = $plugin->registerCouponSubscriptionSale($saleId, $appliedCouponId);
            if (false !== $couponSaleId) {
                $_SESSION['bc_coupon_id'] = $appliedCouponId;
                Session::erase($couponSessionKey);
            }
        }

        header('Location: '.api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/process_subscription_confirm.php');
    }

    exit;
}

$paymentTypesOptions = $plugin->getPaymentTypes(true);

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
    '<p class="mb-4 text-body-2 text-gray-60">'.$plugin->get_lang('VATBuyerInformationHelp').'</p>'.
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
$form->addHidden('d', (int) $subscriptionItem['duration']);
$form->addButton('submit', $plugin->get_lang('ConfirmOrder'), 'check', 'success', 'btn-lg pull-right');

$formSubscription = new FormValidator('confirm_subscription');
if ($formSubscription->validate()) {
    $formSubscriptionValues = $formSubscription->getSubmitValues();
    $selectedDuration = isset($formSubscriptionValues['duration']) ? (int) $formSubscriptionValues['duration'] : 0;

    if ($selectedDuration <= 0) {
        Display::addFlash(
            Display::return_message($plugin->get_lang('NeedToAddDuration'), 'error', false)
        );
        header('Location: '.api_get_self().'?'.$queryString);
        exit;
    }

    if ($buyingCourse) {
        $subscription = $plugin->getSubscription(BuyCoursesPlugin::PRODUCT_TYPE_COURSE, $productId, $selectedDuration);
    } else {
        $subscription = $plugin->getSubscription(BuyCoursesPlugin::PRODUCT_TYPE_SESSION, $productId, $selectedDuration);
    }

    if (null == $subscription) {
        Display::addFlash(
            Display::return_message($plugin->get_lang('SubscriptionNotValid'), 'error', false)
        );
        header('Location: '.api_get_self().'?'.$queryString);
        exit;
    }

    header(
        'Location: '.api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/subscription_process.php?i='.
        $productId.'&t='.$productType.'&d='.$selectedDuration
    );
    exit;
}

$frequencies = $plugin->getFrequencies();
$selectedFrequencies = [];

foreach ($subscriptionItems as $si) {
    if (isset($frequencies[$si['duration']])) {
        $selectedFrequencies[$si['duration']] = $frequencies[$si['duration']].' - '.$si['price_formatted'].' '.$si['iso_code'];
    }
}

$formSubscription->addRadio('duration', null, $selectedFrequencies);

if (!empty($selectedFrequencies)) {
    $formSubscriptionDefaults['duration'] = $subscriptionItem['duration'];
    $formSubscription->setDefaults($formSubscriptionDefaults);
}

$selectedDurationName = $frequencies[$subscriptionItem['duration']];

$formSubscription->addHidden('t', $productType);
$formSubscription->addHidden('i', $productId);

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
        $coupon = $plugin->getCouponByCode($couponCode, BuyCoursesPlugin::PRODUCT_TYPE_COURSE, $productId);
    } else {
        $coupon = $plugin->getCouponByCode($couponCode, BuyCoursesPlugin::PRODUCT_TYPE_SESSION, $productId);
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

    header(
        'Location: '.api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/subscription_process.php?i='.
        $productId.'&t='.$productType.'&d='.(int) $subscriptionItem['duration'].'&c='.
        urlencode((string) $coupon['code'])
    );
    exit;
}
$formCoupon->addText('coupon_code', $plugin->get_lang('CouponsCode'), true);
$formCoupon->addHidden('t', $productType);
$formCoupon->addHidden('i', $productId);
$formCoupon->addHidden('d', (int) $subscriptionItem['duration']);
$formCoupon->addButton('submit', $plugin->get_lang('RedeemCoupon'), 'check', 'success', 'btn-lg pull-right');

// View
$templateName = $plugin->get_lang('PaymentMethods');
$interbreadcrumb[] = [
    'url' => $buyingCourse ? 'subscription_course_catalog.php' : 'subscription_session_catalog.php',
    'name' => $plugin->get_lang('CourseListOnSale'),
];

$tpl = new Template($templateName);
$tpl->assign('item_type', $productType);
$tpl->assign('buying_course', $buyingCourse);
$tpl->assign('buying_session', $buyingSession);
$tpl->assign('user', api_get_user_info());
$tpl->assign('form_coupon', $formCoupon->returnForm());
$tpl->assign('message_payment', $messagePayment);
$tpl->assign('selected_duration_name', $selectedDurationName);
$tpl->assign('form', $form->returnForm());
$tpl->assign('form_subscription', $formSubscription->returnForm());

if ($buyingCourse) {
    $tpl->assign('course', $courseInfo);
} elseif ($buyingSession) {
    $tpl->assign('session', $sessionInfo);
}

$tpl->assign('subscription', $subscriptionItem);

$content = $tpl->fetch('BuyCourses/view/subscription_process.tpl');

$tpl->assign('content', $content);
$tpl->display_one_col_template();
