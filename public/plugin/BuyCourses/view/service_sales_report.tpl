{% autoescape false %}
{% set formShell = 'rounded-3xl border border-gray-25 bg-white p-5 shadow-sm [&_form]:space-y-6 [&_.form-group]:mb-0 [&_.form-group]:rounded-2xl [&_.form-group]:border [&_.form-group]:border-gray-25 [&_.form-group]:bg-white [&_.form-group]:p-5 [&_.form-group]:shadow-sm [&_label]:mb-2 [&_label]:block [&_label]:text-sm [&_label]:font-semibold [&_label]:text-gray-90 [&_input:not([type=radio]):not([type=checkbox])]:block [&_input:not([type=radio]):not([type=checkbox])]:w-full [&_input:not([type=radio]):not([type=checkbox])]:rounded-xl [&_input:not([type=radio]):not([type=checkbox])]:border-gray-25 [&_input:not([type=radio]):not([type=checkbox])]:bg-white [&_input:not([type=radio]):not([type=checkbox])]:text-sm [&_input:not([type=radio]):not([type=checkbox])]:text-gray-90 [&_input:not([type=radio]):not([type=checkbox])]:shadow-sm [&_input:not([type=radio]):not([type=checkbox])]:placeholder:text-gray-50 [&_input:not([type=radio]):not([type=checkbox])]:focus:border-primary [&_input:not([type=radio]):not([type=checkbox])]:focus:ring-primary [&_select]:block [&_select]:w-full [&_select]:rounded-xl [&_select]:border-gray-25 [&_select]:bg-white [&_select]:text-sm [&_select]:text-gray-90 [&_select]:shadow-sm [&_select]:focus:border-primary [&_select]:focus:ring-primary [&_.btn]:inline-flex [&_.btn]:items-center [&_.btn]:justify-center [&_.btn]:gap-2 [&_.btn]:rounded-xl [&_.btn]:px-4 [&_.btn]:py-2.5 [&_.btn]:text-sm [&_.btn]:font-semibold [&_.btn]:shadow-sm [&_.btn]:transition [&_.btn]:hover:opacity-90 [&_.btn]:focus:outline-none [&_.btn]:focus:ring-2 [&_.btn]:focus:ring-offset-2 [&_.btn-primary]:bg-primary [&_.btn-primary]:text-white [&_.btn-primary]:focus:ring-primary-border [&_.btn-success]:bg-success [&_.btn-success]:text-white [&_.btn-success]:focus:ring-success-border [&_.btn-default]:border [&_.btn-default]:border-gray-25 [&_.btn-default]:bg-white [&_.btn-default]:text-gray-90 [&_.help-block]:mt-2 [&_.help-block]:block [&_.help-block]:text-sm [&_.help-block]:text-gray-90 [&_.col-sm-2]:w-full [&_.col-sm-3]:w-full [&_.col-sm-7]:w-full [&_.col-sm-8]:w-full [&_.col-sm-10]:w-full [&_.col-sm-11]:w-full' %}

<div class="mx-auto w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
    <section class="rounded-3xl border border-gray-25 bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-6 lg:flex-row lg:items-start lg:justify-between">
            <div class="space-y-3">
                <div class="inline-flex items-center rounded-full bg-support-1 px-3 py-1 text-xs font-semibold text-support-4">
                    {{ plugin_title|default('BuyCourses') }}
                </div>

                <div>
                    <h1 class="text-2xl font-semibold tracking-tight text-gray-90 sm:text-3xl">
                        {{ page_title }}
                    </h1>
                    <p class="mt-2 max-w-3xl text-sm leading-6 text-gray-90">
                        {{ 'ServiceSalesReportIntroFull'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                </div>
            </div>

            <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                <a
                    href="{{ back_url }}"
                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                >
                    <em class="mdi mdi-arrow-left rtl:rotate-180"></em>
                    {{ 'Back'|get_lang }}
                </a>

                <a
                    href="{{ export_report_url }}"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                >
                    <em class="mdi mdi-file-excel fa-fw"></em>
                    {{ 'GenerateReport'|get_plugin_lang('BuyCoursesPlugin') }}
                </a>

                {% if paypal_enable and commissions_enable %}
                    <a
                        href="{{ paypal_payout_url }}"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-secondary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-secondary-border focus:ring-offset-2"
                    >
                        <em class="mdi mdi-bank-transfer"></em>
                        {{ 'PaypalPayoutCommissions'|get_plugin_lang('BuyCoursesPlugin') }}
                    </a>
                {% endif %}

                {% if commissions_enable %}
                    <a
                        href="{{ payout_report_url }}"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-info px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-info-border focus:ring-offset-2"
                    >
                        <em class="mdi mdi-cash"></em>
                        {{ 'PayoutReport'|get_plugin_lang('BuyCoursesPlugin') }}
                    </a>
                {% endif %}
            </div>
        </div>

        <div class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-2xl border border-gray-25 bg-support-2 p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                    {{ 'Results'|get_lang }}
                </div>
                <div class="mt-2 text-base font-semibold text-gray-90">
                    {{ sales_count }}
                </div>
            </div>

            <div class="rounded-2xl border border-gray-25 bg-support-2 p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                    {{ 'OrderStatus'|get_plugin_lang('BuyCoursesPlugin') }}
                </div>
                <div class="mt-2 text-base font-semibold text-gray-90">
                    {{ selected_status_label ?: '—' }}
                </div>
            </div>

            <div class="rounded-2xl border border-gray-25 bg-support-2 p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                    {{ 'Scope'|get_lang }}
                </div>
                <div class="mt-2 text-sm leading-6 text-gray-90">
                    {{ 'ServiceSalesReportIntro'|get_plugin_lang('BuyCoursesPlugin') }}
                </div>
            </div>

            <div class="rounded-2xl border border-gray-25 bg-support-2 p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                    {{ 'Invoicing'|get_plugin_lang('BuyCoursesPlugin') }}
                </div>
                <div class="mt-2 text-base font-semibold text-gray-90">
                    {{ invoicing_enable ? 'Enabled'|get_lang : 'Disabled'|get_lang }}
                </div>
            </div>
        </div>
    </section>

    <nav class="overflow-x-auto">
        <div class="inline-flex min-w-full rounded-2xl border border-gray-25 bg-white p-1 shadow-sm sm:min-w-0">
            <a
                href="sales_report.php"
                class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary"
            >
                {{ 'CourseSessionBlock'|get_plugin_lang('BuyCoursesPlugin') }}
            </a>

                <a
                    href="service_sales_report.php"
                    class="inline-flex items-center justify-center rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm"
                >
                    {{ 'Services'|get_plugin_lang('BuyCoursesPlugin') }}
                </a>

            <a
                href="subscription_sales_report.php"
                class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary"
            >
                {{ 'Subscriptions'|get_plugin_lang('BuyCoursesPlugin') }}
            </a>

            <a
                    href="{{ export_report_url }}"
                    class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary"
            >
                {{ 'Export'|get_plugin_lang('BuyCoursesPlugin') }}
            </a>
        </div>
    </nav>

    <section class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'Search'|get_lang }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'ServiceSalesFilterHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="p-6">
            <div class="{{ formShell }}">
                {{ form }}
            </div>
        </div>
    </section>

    <section class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'Services'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'ServiceSalesTableIntro'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table id="buycourses-service-sales-table" class="min-w-full divide-y divide-gray-25">
                <thead class="bg-gray-15">
                    <tr>
                        <th class="px-4 py-3 text-start text-xs font-semibold text-gray-90">{{ 'Select'|get_lang|e }}</th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'OrderReference'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'OrderStatus'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'OrderDate'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'PaymentMethod'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'Price'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'LastPayment'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'TotalCollected'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'CouponDiscount'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'Coupon'|get_plugin_lang('BuyCoursesPlugin') }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'Name'|get_lang }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'UserName'|get_lang }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'Email'|get_lang }}
                        </th>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                            {{ 'Actions'|get_lang }}
                        </th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-gray-25 bg-white">
                    {% for sale in sale_list %}
                        <tr class="transition hover:bg-support-2" id="service-sale-row-{{ sale.id }}">
                            <td class="px-4 py-3">
                                <input type="checkbox" name="sale_choice" value="{{ sale.id|e('html_attr') }}"
                                       class="buycourses-sale-choice rounded border-gray-25" aria-label="{{ 'Select'|get_lang|e('html_attr') }}">
                            </td>
                            <td class="px-4 py-4 text-sm font-medium text-gray-90">
                                {{ sale.reference|default('') }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {% if sale.status == sale_status_cancelled %}
                                    <span class="inline-flex items-center rounded-full bg-danger px-3 py-1 text-xs font-semibold text-white">
                                        {{ sale.status_label }}
                                    </span>
                                {% elseif sale.status == sale_status_pending %}
                                    <span class="inline-flex items-center rounded-full bg-warning px-3 py-1 text-xs font-semibold text-gray-90">
                                        {{ sale.status_label }}
                                    </span>
                                {% elseif sale.status == sale_status_completed %}
                                    <span class="inline-flex items-center rounded-full bg-success px-3 py-1 text-xs font-semibold text-white">
                                        {{ sale.status_label }}
                                    </span>
                                {% else %}
                                    <span class="inline-flex items-center rounded-full bg-gray-20 px-3 py-1 text-xs font-semibold text-gray-90">
                                        {{ sale.status_label }}
                                    </span>
                                {% endif %}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ sale.buy_date|default('')|api_get_local_time }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ sale.payment_type_label|default('') }}
                            </td>

                            <td class="px-4 py-4 text-end text-sm font-semibold text-gray-90">
                                {{ sale.total_price|default('') }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {% if sale.last_payment_date|default('') %}
                                    {{ sale.last_payment_date|api_get_local_time }}
                                {% else %}
                                    —
                                {% endif %}
                            </td>

                            <td class="px-4 py-4 text-end text-sm font-semibold text-gray-90">
                                {{ sale.total_collected|default('') }}
                            </td>

                            <td class="px-4 py-4 text-end text-sm text-gray-90">
                                {{ sale.total_discount|default('') }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ sale.coupon_code|default('') }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ sale.service_name|default(sale.name|default('')) }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ sale.username|default('') }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ sale.email|default('') }}
                            </td>

                            <td class="px-4 py-4 text-sm text-gray-90">
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                                        onclick="openServiceSaleInfo({{ sale.id|default(0) }})"
                                    >
                                        <em class="mdi mdi-information-outline"></em>
                                        {{ 'Info'|get_lang }}
                                    </button>

                                    {% if sale.status == sale_status_pending %}
                                        <button
                                            type="button"
                                            class="inline-flex items-center justify-center gap-2 rounded-xl bg-success px-3 py-2 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-success-border focus:ring-offset-2"
                                            onclick="runServiceSaleAction('service_sale_confirm', {{ sale.id|default(0) }})"
                                        >
                                            <em class="mdi mdi-check-circle-outline"></em>
                                            {{ 'ConfirmOrder'|get_plugin_lang('BuyCoursesPlugin') }}
                                        </button>

                                        <button
                                            type="button"
                                            class="inline-flex items-center justify-center gap-2 rounded-xl bg-danger px-3 py-2 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-danger-border focus:ring-offset-2"
                                            onclick="runServiceSaleAction('service_sale_cancel', {{ sale.id|default(0) }})"
                                        >
                                            <em class="mdi mdi-close-circle-outline"></em>
                                            {{ 'CancelOrder'|get_plugin_lang('BuyCoursesPlugin') }}
                                        </button>
                                    {% endif %}
                                </div>
                            </td>
                        </tr>
                    {% else %}
                        <tr>
                            <td colspan="14" class="px-4 py-10 text-center">
                                <div class="mx-auto max-w-md space-y-2">
                                    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-support-2 text-primary">
                                        <em class="mdi mdi-briefcase text-xl"></em>
                                    </div>
                                    <h3 class="text-lg font-semibold text-gray-90">
                                        {{ 'NoResults'|get_lang }}
                                    </h3>
                                    <p class="text-sm text-gray-90">
                                        {{ 'NoServiceSalesFound'|get_plugin_lang('BuyCoursesPlugin') }}
                                    </p>
                                </div>
                            </td>
                        </tr>
                    {% endfor %}
                </tbody>
            </table>
        </div>

        <div class="border-t border-gray-25 bg-gray-15 px-6 py-4">
            {% include 'BuyCourses/view/pagination.tpl' %}
            {% include 'BuyCourses/view/sales_message_selection.tpl' with {sales_message_table: 'buycourses-service-sales-table'} %}
        </div>
    </section>
</div>

<div
    id="service-sale-modal"
    class="fixed inset-0 z-50 hidden items-center justify-center bg-overlay p-4"
    onclick="if (event.target === this) { closeServiceSaleModal() }"
>
    <div class="w-full max-w-3xl rounded-2xl bg-white shadow-xl">
        <div class="flex items-center justify-between border-b border-gray-25 px-6 py-4">
            <h3 class="m-0 text-lg font-semibold text-gray-90">
                {{ 'Info'|get_lang }}
            </h3>
            <button
                type="button"
                class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                onclick="closeServiceSaleModal()"
            >
                {{ 'Close'|get_lang }}
            </button>
        </div>

        <div
            id="service-sale-modal-body"
            class="max-h-[75vh] overflow-y-auto px-6 py-5 text-sm text-gray-90"
        >
            {{ 'Loading'|get_lang }}...
        </div>
    </div>
</div>
<script>
    const buyCoursesServiceSaleAjaxUrl = 'buycourses.ajax.php'
    const buyCoursesLoadingLabel = '{{ 'Loading'|get_lang|e('js') }}...'
    const buyCoursesErrorLabel = '{{ 'Error'|get_lang|e('js') }}'
    const buyCoursesConfirmOrderLabel = '{{ 'ConfirmOrder'|get_plugin_lang('BuyCoursesPlugin')|e('js') }}'
    const buyCoursesCancelOrderLabel = '{{ 'CancelOrder'|get_plugin_lang('BuyCoursesPlugin')|e('js') }}'
    const buyCoursesCancelServiceLabel = '{{ 'CancelService'|get_plugin_lang('BuyCoursesPlugin')|e('js') }}'
    const buyCoursesCloseLabel = '{{ 'Close'|get_lang|e('js') }}'
    let buyCoursesCurrentServiceSaleActions = []

    function escapeHtml(value) {
        return String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;')
    }

    function buildInfoDetails(details) {
        return `
            <dl class="mt-3 grid gap-2 sm:grid-cols-2">
                ${details.map((detail) => `
                    <div class="rounded-lg border border-gray-25 bg-white px-3 py-2.5">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                            ${escapeHtml(detail.label)}
                        </dt>
                        <dd class="mt-1 break-words text-sm text-gray-90">
                            ${escapeHtml(detail.value || '—')}
                        </dd>
                    </div>
                `).join('')}
            </dl>
        `
    }

    function buildInfoRow(row) {
        const safeLabel = escapeHtml(row.label)

        if (Array.isArray(row.details) && row.details.length) {
            const metaHtml = row.meta
                ? `<span class="text-xs font-medium text-gray-90">${escapeHtml(row.meta)}</span>`
                : ''

            return `
                <div class="rounded-xl border border-gray-25 bg-support-2 px-4 py-3">
                    <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                        <dt class="text-sm font-semibold text-gray-90">${safeLabel}</dt>
                        ${metaHtml}
                    </div>
                    <dd>${buildInfoDetails(row.details)}</dd>
                </div>
            `
        }

        const safeValue = escapeHtml(row.value || '—')
        const valueHtml = row.url
            ? `<a href="${escapeHtml(row.url)}" class="font-semibold text-primary hover:underline">${safeValue}</a>`
            : safeValue
        const valueClasses = row.multiline ? 'whitespace-pre-line leading-6' : ''

        return `
            <div class="grid gap-1 rounded-xl border border-gray-25 bg-support-2 px-4 py-3 sm:grid-cols-[180px_minmax(0,1fr)]">
                <dt class="text-sm font-semibold text-gray-90">${safeLabel}</dt>
                <dd class="break-words text-sm text-gray-90 ${valueClasses}">${valueHtml}</dd>
            </div>
        `
    }

    function buildInfoSection(section) {
        if (!section.rows || !section.rows.length) {
            return ''
        }

        return `
            <section class="space-y-3">
                <h4 class="text-sm font-semibold uppercase tracking-wide text-gray-90">
                    ${escapeHtml(section.title)}
                </h4>
                <dl class="space-y-3">
                    ${section.rows.map(buildInfoRow).join('')}
                </dl>
            </section>
        `
    }

    function buildServiceSaleInfoHtml(data) {
        const imageHtml = data.imageUrl
            ? `
                <div class="overflow-hidden rounded-2xl border border-gray-25 bg-support-2">
                    <img
                        src="${escapeHtml(data.imageUrl)}"
                        alt="${escapeHtml(data.imageAlt || 'Service image')}"
                        class="h-auto w-full object-cover"
                    >
                </div>
            `
            : ''

        const sections = (data.sections || []).map(buildInfoSection).filter(Boolean)

        if (!sections.length) {
            return `
                <div class="space-y-4">
                    ${imageHtml}
                    <div class="rounded-2xl border border-gray-25 bg-support-2 px-4 py-3 text-sm text-gray-90">
                        {{ 'NoDetailsAvailable'|get_plugin_lang('BuyCoursesPlugin') }}
                    </div>
                </div>
            `
        }

        buyCoursesCurrentServiceSaleActions = Array.isArray(data.actions) ? data.actions : []
        const actionButtons = buyCoursesCurrentServiceSaleActions.map((action, index) => {
            if ('cancel_service' !== action.type) {
                return ''
            }

            return `
                <button
                    type="button"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-danger px-3 py-2 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-danger-border focus:ring-offset-2"
                    onclick="cancelServiceRenewalFromReport(${index})"
                >
                    <em class="mdi mdi-cancel"></em>
                    ${escapeHtml(action.label || buyCoursesCancelServiceLabel)}
                </button>
            `
        }).join('')

        return `
            <div class="space-y-4">
                ${imageHtml}
                ${sections.join('')}
                <div class="flex flex-wrap justify-end gap-2 pt-2">
                    ${actionButtons}
                    <button
                        type="button"
                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                        onclick="closeServiceSaleModal()"
                    >
                        ${buyCoursesCloseLabel}
                    </button>
                </div>
            </div>
        `
    }

    function openServiceSaleInfo(saleId) {
        const modal = document.getElementById('service-sale-modal')
        const body = document.getElementById('service-sale-modal-body')
        const requestBody = new URLSearchParams()

        requestBody.append('id', saleId)
        body.innerHTML = buyCoursesLoadingLabel

        modal.classList.remove('hidden')
        modal.classList.add('flex')

        fetch(buyCoursesServiceSaleAjaxUrl + '?a=service_sale_info', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            },
            body: requestBody.toString(),
        })
            .then((response) => response.json())
            .then((data) => {
                body.innerHTML = buildServiceSaleInfoHtml(data)
            })
            .catch(() => {
                body.innerHTML = '<div class="rounded-2xl border border-danger bg-support-6 px-4 py-3 text-sm text-gray-90">' + buyCoursesErrorLabel + '</div>'
            })
    }

    function closeServiceSaleModal() {
        const modal = document.getElementById('service-sale-modal')

        buyCoursesCurrentServiceSaleActions = []
        modal.classList.add('hidden')
        modal.classList.remove('flex')
    }

    function cancelServiceRenewalFromReport(actionIndex) {
        const action = buyCoursesCurrentServiceSaleActions[actionIndex]
        if (!action || 'cancel_service' !== action.type || !action.url || !action.saleId || !action.token) {
            return
        }

        if (!window.confirm(action.confirmation || buyCoursesCancelServiceLabel + '?')) {
            return
        }

        const modal = document.getElementById('service-sale-modal')
        const body = document.getElementById('service-sale-modal-body')
        const requestBody = new URLSearchParams()

        requestBody.append('order', String(action.saleId))
        requestBody.append('action', 'cancel_recurring_payment')
        requestBody.append('sec_token', String(action.token))
        body.innerHTML = buyCoursesLoadingLabel

        fetch(action.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            },
            body: requestBody.toString(),
        })
            .then(async (response) => {
                const data = await response.json().catch(() => ({}))
                if (!response.ok || true !== data.success) {
                    throw new Error(data.message || buyCoursesErrorLabel)
                }

                return data
            })
            .then((data) => {
                body.innerHTML = '<div class="rounded-2xl border border-success bg-support-3 px-4 py-3 text-sm text-gray-90">' + escapeHtml(data.message || buyCoursesCancelServiceLabel) + '</div>'
                window.setTimeout(() => window.location.reload(), 1200)
            })
            .catch((error) => {
                body.innerHTML = '<div class="rounded-2xl border border-danger bg-support-6 px-4 py-3 text-sm text-gray-90">' + escapeHtml(error.message || buyCoursesErrorLabel) + '</div>'
            })
    }

    function runServiceSaleAction(action, saleId) {
        const body = document.getElementById('service-sale-modal-body')
        const modal = document.getElementById('service-sale-modal')
        const requestBody = new URLSearchParams()
        const message = 'service_sale_confirm' === action
            ? buyCoursesConfirmOrderLabel + '?'
            : buyCoursesCancelOrderLabel + '?'

        if (!window.confirm(message)) {
            return
        }

        requestBody.append('id', saleId)
        requestBody.append('buycourses_admin_sec_token', '{{ admin_token|e('js') }}')
        body.innerHTML = buyCoursesLoadingLabel

        modal.classList.remove('hidden')
        modal.classList.add('flex')

        fetch(buyCoursesServiceSaleAjaxUrl + '?a=' + action, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            },
            body: requestBody.toString(),
        })
            .then((response) => response.text())
            .then((html) => {
                body.innerHTML = `
                    <div class="space-y-4">
                        <div class="rounded-2xl border border-gray-25 bg-support-2 px-4 py-3 text-sm text-gray-90">
                            ${html}
                        </div>
                    </div>
                `

                window.setTimeout(() => {
                    window.location.reload()
                }, 1200)
            })
            .catch(() => {
                body.innerHTML = '<div class="rounded-2xl border border-danger bg-support-6 px-4 py-3 text-sm text-gray-90">' + buyCoursesErrorLabel + '</div>'
            })
    }

    document.addEventListener('keydown', function (event) {
        if ('Escape' === event.key) {
            closeServiceSaleModal()
        }
    })
</script>
{% endautoescape %}
