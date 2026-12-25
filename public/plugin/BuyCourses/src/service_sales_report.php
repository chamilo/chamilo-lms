<?php

declare(strict_types=1);

/* For license terms, see /license.txt */

/*
 * List of service sales of the Buy Courses plugin.
 */

use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;

require_once '../config.php';

require_once __DIR__.'/admin_token.lib.php';

require_once __DIR__.'/sales_message.lib.php';

/**
 * Add classes to an element without removing existing ones.
 */
function addTailwindClassesToElement(DOMElement $element, array $classes): void
{
    $existing = trim((string) $element->getAttribute('class'));
    $currentClasses = '' === $existing ? [] : preg_split('/\s+/', $existing);
    $currentClasses = is_array($currentClasses) ? $currentClasses : [];

    foreach ($classes as $class) {
        if (!in_array($class, $currentClasses, true)) {
            $currentClasses[] = $class;
        }
    }

    $element->setAttribute('class', trim(implode(' ', array_filter($currentClasses))));
}

/**
 * Return the inner HTML of a DOM element.
 */
function getElementInnerHtml(DOMElement $element): string
{
    $html = '';

    foreach ($element->childNodes as $childNode) {
        $html .= $element->ownerDocument->saveHTML($childNode);
    }

    return $html;
}

/**
 * Style legacy FormValidator markup with Tailwind utility classes.
 */
function styleBuyCoursesFormHtml(string $html): string
{
    if (!class_exists(DOMDocument::class) || '' === trim($html)) {
        return $html;
    }

    $previousUseInternalErrors = libxml_use_internal_errors(true);

    $document = new DOMDocument('1.0', 'UTF-8');
    $wrappedHtml = '<?xml encoding="utf-8" ?><div id="buycourses-form-root">'.$html.'</div>';

    $loaded = $document->loadHTML($wrappedHtml, \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD);

    if (!$loaded) {
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);

        return $html;
    }

    $xpath = new DOMXPath($document);
    $root = $document->getElementById('buycourses-form-root');

    if (!$root) {
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);

        return $html;
    }

    $forms = $xpath->query('.//form', $root);
    if ($forms) {
        foreach ($forms as $form) {
            if (!$form instanceof DOMElement) {
                continue;
            }

            addTailwindClassesToElement($form, ['space-y-6']);
        }
    }

    $formGroups = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " form-group ")]', $root);
    if ($formGroups) {
        foreach ($formGroups as $group) {
            if (!$group instanceof DOMElement) {
                continue;
            }

            addTailwindClassesToElement($group, [
                'rounded-2xl',
                'border',
                'border-gray-25',
                'bg-white',
                'p-5',
                'shadow-sm',
                'space-y-3',
            ]);
        }
    }

    $labels = $xpath->query('.//label', $root);
    if ($labels) {
        foreach ($labels as $label) {
            if (!$label instanceof DOMElement) {
                continue;
            }

            addTailwindClassesToElement($label, [
                'mb-2',
                'block',
                'text-sm',
                'font-semibold',
                'text-gray-90',
            ]);
        }
    }

    $columns = $xpath->query(
        './/*[contains(concat(" ", normalize-space(@class), " "), " col-sm-2 ")
            or contains(concat(" ", normalize-space(@class), " "), " col-sm-3 ")
            or contains(concat(" ", normalize-space(@class), " "), " col-sm-7 ")
            or contains(concat(" ", normalize-space(@class), " "), " col-sm-8 ")
            or contains(concat(" ", normalize-space(@class), " "), " col-sm-10 ")
            or contains(concat(" ", normalize-space(@class), " "), " col-sm-11 ")]',
        $root
    );

    if ($columns) {
        foreach ($columns as $column) {
            if (!$column instanceof DOMElement) {
                continue;
            }

            addTailwindClassesToElement($column, ['w-full', 'max-w-none']);
        }
    }

    $inputs = $xpath->query('.//input', $root);
    if ($inputs) {
        foreach ($inputs as $input) {
            if (!$input instanceof DOMElement) {
                continue;
            }

            $type = strtolower((string) $input->getAttribute('type'));

            if ('hidden' === $type) {
                continue;
            }

            if (in_array($type, ['checkbox', 'radio'], true)) {
                addTailwindClassesToElement($input, [
                    'h-4',
                    'w-4',
                    'rounded',
                    'border-gray-50',
                    'text-primary',
                    'focus:ring-primary',
                ]);

                continue;
            }

            if (in_array($type, ['submit', 'button'], true)) {
                addTailwindClassesToElement($input, [
                    'inline-flex',
                    'items-center',
                    'justify-center',
                    'gap-2',
                    'rounded-xl',
                    'bg-primary',
                    'px-4',
                    'py-2.5',
                    'text-sm',
                    'font-semibold',
                    'text-white',
                    'shadow-sm',
                    'transition',
                    'hover:opacity-90',
                    'focus:outline-none',
                    'focus:ring-2',
                    'focus:ring-primary-border',
                    'focus:ring-offset-2',
                ]);

                continue;
            }

            addTailwindClassesToElement($input, [
                'block',
                'w-full',
                'rounded-xl',
                'border-gray-25',
                'bg-white',
                'text-sm',
                'text-gray-90',
                'shadow-sm',
                'placeholder:text-gray-50',
                'focus:border-primary',
                'focus:ring-primary',
            ]);
        }
    }

    $selects = $xpath->query('.//select', $root);
    if ($selects) {
        foreach ($selects as $select) {
            if (!$select instanceof DOMElement) {
                continue;
            }

            addTailwindClassesToElement($select, [
                'block',
                'w-full',
                'rounded-xl',
                'border-gray-25',
                'bg-white',
                'text-sm',
                'text-gray-90',
                'shadow-sm',
                'focus:border-primary',
                'focus:ring-primary',
            ]);
        }
    }

    $buttons = $xpath->query('.//button');
    if ($buttons) {
        foreach ($buttons as $button) {
            if (!$button instanceof DOMElement) {
                continue;
            }

            addTailwindClassesToElement($button, [
                'inline-flex',
                'items-center',
                'justify-center',
                'gap-2',
                'rounded-xl',
                'bg-primary',
                'px-4',
                'py-2.5',
                'text-sm',
                'font-semibold',
                'text-white',
                'shadow-sm',
                'transition',
                'hover:opacity-90',
                'focus:outline-none',
                'focus:ring-2',
                'focus:ring-primary-border',
                'focus:ring-offset-2',
            ]);
        }
    }

    $helpBlocks = $xpath->query(
        './/*[contains(concat(" ", normalize-space(@class), " "), " help-block ")
            or contains(concat(" ", normalize-space(@class), " "), " form-control-feedback ")]',
        $root
    );
    if ($helpBlocks) {
        foreach ($helpBlocks as $helpBlock) {
            if (!$helpBlock instanceof DOMElement) {
                continue;
            }

            addTailwindClassesToElement($helpBlock, [
                'mt-2',
                'block',
                'text-sm',
                'text-gray-90',
            ]);
        }
    }

    $result = getElementInnerHtml($root);

    libxml_clear_errors();
    libxml_use_internal_errors($previousUseInternalErrors);

    return $result;
}

api_protect_admin_script();

$plugin = BuyCoursesPlugin::create();
$httpRequest = Container::getRequest();

$paypalEnable = 'true' === $plugin->get('paypal_enable');
$commissionsEnable = 'true' === $plugin->get('commissions_enable');
$includeServices = 'true' === $plugin->get('include_services');
$invoicingEnable = 'true' === $plugin->get('invoicing_enable');

$saleStatuses = $plugin->getServiceSaleStatuses();
// FormValidator can treat the numeric value 0 as an empty default. Keep pending first.
$saleStatuses = [BuyCoursesPlugin::SERVICE_STATUS_PENDING => $saleStatuses[BuyCoursesPlugin::SERVICE_STATUS_PENDING]] + $saleStatuses;
$selectedStatus = $httpRequest->query->getInt('status', BuyCoursesPlugin::SERVICE_STATUS_PENDING);
$searchUser = trim((string) $httpRequest->query->get('user', ''));
$searchServiceName = trim((string) $httpRequest->query->get('service_name', ''));

if (!isset($saleStatuses[$selectedStatus])) {
    $selectedStatus = BuyCoursesPlugin::SERVICE_STATUS_PENDING;
}

$form = new FormValidator('search', 'get');

if ($form->validate()) {
    $selectedStatus = (int) $form->getSubmitValue('status');
    $searchUser = trim((string) $form->getSubmitValue('user'));
    $searchServiceName = trim((string) $form->getSubmitValue('service_name'));

    if (!isset($saleStatuses[$selectedStatus])) {
        $selectedStatus = BuyCoursesPlugin::SERVICE_STATUS_PENDING;
    }
}

$searchLabel = get_lang('Search').' ('.get_lang('User').', '.get_lang('Email').', '.get_lang('Name').', '.$plugin->get_lang('OrderReference').')';

$form->addSelect('status', $plugin->get_lang('OrderStatus'), $saleStatuses);
$form->addText('user', $searchLabel, false);
$form->addText('service_name', $plugin->get_lang('ServiceName'), false);
$form->addButtonSearch(get_lang('Search'), 'search');
$form->setDefaults([
    'status' => $selectedStatus,
    'user' => $searchUser,
    'service_name' => $searchServiceName,
]);

$pageSize = BuyCoursesPlugin::PAGINATION_PAGE_SIZE;
$currentPage = max(1, $httpRequest->query->getInt('page', 1));
$hasSearch = '' !== $searchUser || '' !== $searchServiceName;

if ($hasSearch) {
    // Search terms are matched in PHP against fields derived after hydration below,
    // so the full status-filtered set is needed before it can be paginated.
    $servicesSales = $plugin->getServiceSales(0, $selectedStatus);
} else {
    $totalItems = (int) $plugin->getServiceSales(0, $selectedStatus, 0, 0, 0, 0, 'count');
    $pagesCount = $totalItems > 0 ? (int) ceil($totalItems / $pageSize) : 1;
    $currentPage = min($currentPage, $pagesCount);
    $first = $pageSize * ($currentPage - 1);
    $servicesSales = $plugin->getServiceSales(0, $selectedStatus, 0, 0, $first, $pageSize);
}

$paymentTypeLabels = $plugin->getPaymentTypes();

foreach ($servicesSales as &$sale) {
    $sale['total_discount'] = '';
    $sale['coupon_code'] = '';
    $sale['service_name'] = (string) ($sale['service']['name'] ?? $sale['name'] ?? '');
    $sale['complete_user_name'] = (string) ($sale['buyer']['name'] ?? '');
    $sale['username'] = (string) ($sale['buyer']['username'] ?? '');
    $sale['email'] = (string) ($sale['buyer']['email'] ?? '');
    $sale['status_label'] = $saleStatuses[$sale['status']] ?? ($sale['status'] ?? '');
    $sale['payment_type_label'] = $paymentTypeLabels[(int) ($sale['payment_type'] ?? 0)] ?? '';
    $sale['total_price'] = $plugin->getPriceWithCurrencyFromIsoCode(
        (float) ($sale['price'] ?? 0),
        (string) ($sale['service']['currency'] ?? '')
    );

    if (0.0 !== (float) ($sale['discount_amount'] ?? 0)) {
        $sale['total_discount'] = $plugin->getPriceWithCurrencyFromIsoCode(
            (float) ($sale['discount_amount'] ?? 0),
            (string) ($sale['service']['currency'] ?? '')
        );
        $sale['coupon_code'] = $plugin->getServiceSaleCouponCode($sale['id']);
    }
}
unset($sale);

if ($hasSearch) {
    $normalizedSearch = api_strtolower($searchUser);
    $normalizedServiceName = api_strtolower($searchServiceName);

    $servicesSales = array_values(array_filter(
        $servicesSales,
        static function (array $sale) use ($normalizedSearch, $normalizedServiceName): bool {
            if ('' !== $normalizedServiceName && !str_contains(
                api_strtolower((string) ($sale['service_name'] ?? '')),
                $normalizedServiceName
            )) {
                return false;
            }

            if ('' === $normalizedSearch) {
                return true;
            }

            $haystacks = [
                (string) ($sale['complete_user_name'] ?? ''),
                (string) ($sale['username'] ?? ''),
                (string) ($sale['email'] ?? ''),
                (string) ($sale['service_name'] ?? ''),
                (string) ($sale['reference'] ?? ''),
            ];

            foreach ($haystacks as $haystack) {
                if (str_contains(api_strtolower($haystack), $normalizedSearch)) {
                    return true;
                }
            }

            return false;
        }
    ));
}

usort(
    $servicesSales,
    static fn (array $a, array $b): int => strtotime((string) ($b['buy_date'] ?? '')) <=> strtotime((string) ($a['buy_date'] ?? ''))
);

if ($hasSearch) {
    $totalItems = count($servicesSales);
    $pagesCount = $totalItems > 0 ? (int) ceil($totalItems / $pageSize) : 1;
    $currentPage = min($currentPage, $pagesCount);
    $first = $pageSize * ($currentPage - 1);
    $servicesSales = array_slice($servicesSales, $first, $pageSize);
}

buycoursesHandleSalesMessageSelection($httpRequest, $servicesSales, true);

foreach ($servicesSales as &$sale) {
    if ($plugin->shouldReconcileStripeRecurringServiceSale($sale)) {
        $plugin->reconcileStripeRecurringServiceSale((int) ($sale['id'] ?? 0));
    }

    $paymentSummary = $plugin->getServiceSalePaymentSummary($sale);
    $sale['last_payment_date'] = (string) ($paymentSummary['last_payment_date'] ?? '');
    $sale['total_collected'] = $plugin->getPriceWithCurrencyFromIsoCode(
        (float) ($paymentSummary['total_collected'] ?? 0),
        (string) ($sale['service']['currency'] ?? '')
    );
}
unset($sale);

$interbreadcrumb[] = [
    'url' => '../index.php',
    'name' => $plugin->get_lang('plugin_title'),
];

$defaultBackUrl = api_get_path(WEB_PLUGIN_PATH).'BuyCourses/index.php';
$backUrl = $defaultBackUrl;

$templateName = $plugin->get_lang('SalesReport');

$template = new Template($templateName);
$template->assign('header', $templateName);
$template->assign('admin_token', buycoursesAdminToken());
$template->assign('page_title', $templateName);
$template->assign('plugin_title', $plugin->get_lang('plugin_title'));
$template->assign('back_url', $backUrl);

$template->assign(
    'export_report_url',
    api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/export_report.php?source=service'
);
$template->assign(
    'paypal_payout_url',
    api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/paypal_payout.php'
);
$template->assign(
    'payout_report_url',
    api_get_path(WEB_PLUGIN_PATH).'BuyCourses/src/payout_report.php'
);

$template->assign('paypal_enable', $paypalEnable);
$template->assign('commissions_enable', $commissionsEnable);

$template->assign('form', styleBuyCoursesFormHtml($form->returnForm()));
$template->assign('showing_services', true);
$template->assign('services_are_included', $includeServices);
$template->assign('sale_list', $servicesSales);
$template->assign('sales_count', $totalItems);

$template->assign('pagination_current_page', $currentPage);
$template->assign('pagination_pages_count', $pagesCount);
$template->assign('pagination_total_items', $totalItems);
$template->assign('pagination_base_path', 'service_sales_report.php');

$template->assign('selected_status', $selectedStatus);
$template->assign('selected_status_label', $saleStatuses[$selectedStatus] ?? null);

$template->assign('sale_status_cancelled', BuyCoursesPlugin::SERVICE_STATUS_CANCELLED);
$template->assign('sale_status_pending', BuyCoursesPlugin::SERVICE_STATUS_PENDING);
$template->assign('sale_status_completed', BuyCoursesPlugin::SERVICE_STATUS_COMPLETED);

$template->assign('invoicing_enable', $invoicingEnable);

$content = $template->fetch('BuyCourses/view/service_sales_report.tpl');
$template->assign('content', $content);
$template->display_one_col_template();
