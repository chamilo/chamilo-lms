{% autoescape false %}
<div class="mx-auto w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
    <section class="rounded-3xl border border-gray-25 bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-6 lg:flex-row lg:items-start lg:justify-between">
            <div class="space-y-3">
                <div class="inline-flex items-center rounded-full bg-support-1 px-3 py-1 text-xs font-semibold text-support-4">
                    {{ plugin_title }}
                </div>

                <div>
                    <h1 class="text-2xl font-semibold tracking-tight text-gray-90 sm:text-3xl">
                        {{ page_title }}
                    </h1>
                    <p class="mt-2 max-w-3xl text-sm leading-6 text-gray-90">
                        {{ 'PaymentSetupIntro'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                </div>
            </div>

            <div class="flex flex-col gap-3 sm:flex-row">
                <a
                        href="{{ plugin_index_url }}"
                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                >
                    <em class="mdi mdi-arrow-left rtl:rotate-180"></em>
                    {{ 'Back'|get_lang }}
                </a>

                <a
                        href="{{ plugin_settings_url }}"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                >
                    <em class="mdi mdi-tune"></em>
                    {{ 'PluginSettings'|get_plugin_lang('BuyCoursesPlugin') }}
                </a>
            </div>
        </div>

        <div class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-2xl border border-gray-25 bg-support-2 p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                    {{ 'Currency'|get_lang }}
                </div>
                <div class="mt-2 text-base font-semibold text-gray-90">
                    {{ selected_currency_label }}
                </div>
            </div>

            <div class="rounded-2xl border border-gray-25 bg-support-2 p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                    {{ 'ActivePaymentMethods'|get_plugin_lang('BuyCoursesPlugin') }}
                </div>
                <div class="mt-2 text-base font-semibold text-gray-90">
                    {{ enabled_payment_method_count }}
                </div>
            </div>

            <div class="rounded-2xl border border-gray-25 bg-support-2 p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-90">
                    {{ 'TaxSettings'|get_plugin_lang('BuyCoursesPlugin') }}
                </div>
                <div class="mt-2 text-base font-semibold text-gray-90">
                    {{ tax_enable ? 'Enabled'|get_lang : 'Disabled'|get_lang }}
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

        <div class="mt-4 flex flex-wrap gap-2">
            {% if enabled_payment_method_labels %}
            {% for methodName in enabled_payment_method_labels %}
            <span class="inline-flex items-center rounded-full bg-primary px-3 py-1 text-xs font-semibold text-white">
                        {{ methodName }}
                    </span>
            {% endfor %}
            {% else %}
            <span class="inline-flex items-center rounded-full bg-gray-20 px-3 py-1 text-xs font-semibold text-gray-90">
                    {{ 'NoPaymentMethodsEnabledYet'|get_plugin_lang('BuyCoursesPlugin') }}
                </span>
            {% endif %}
        </div>
    </section>

    <section class="rounded-2xl border border-info-border bg-support-2 px-4 py-4 text-sm text-gray-90 shadow-sm">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex items-start gap-3">
                <div class="mt-0.5 text-primary">
                    <em class="mdi mdi-information-outline text-lg"></em>
                </div>
                <div class="space-y-1">
                    <p class="font-semibold text-gray-90">
                        {{ 'GatewayAvailability'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                    <p class="leading-6 text-gray-90">
                        {{ 'PluginInstruction'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                </div>
            </div>

            <a
                    href="{{ plugin_settings_url }}"
                    class="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl border border-primary-border bg-white px-4 py-2.5 text-sm font-semibold text-primary transition hover:border-primary-border focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
            >
                <em class="mdi mdi-open-in-new"></em>
                {{ 'OpenPluginSettings'|get_plugin_lang('BuyCoursesPlugin') }}
            </a>
        </div>
    </section>

    <nav class="overflow-x-auto">
        <div class="inline-flex min-w-full rounded-2xl border border-gray-25 bg-white p-1 shadow-sm sm:min-w-0">
            <a href="#global-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                {{ 'GlobalConfig'|get_plugin_lang('BuyCoursesPlugin') }}
            </a>

            {% if paypal_enable %}
            <a href="#paypal-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                PayPal
            </a>
            {% endif %}

            {% if tpv_redsys_enable %}
            <a href="#redsys-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                Redsys
            </a>
            {% endif %}

            {% if commissions_enable %}
            <a href="#commissions-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                {{ 'Commissions'|get_plugin_lang('BuyCoursesPlugin') }}
            </a>
            {% endif %}

            {% if transfer_enable %}
            <a href="#transfer-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                {{ 'TransfersConfig'|get_plugin_lang('BuyCoursesPlugin') }}
            </a>
            {% endif %}

            {% if culqi_enable %}
            <a href="#culqi-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                Culqi
            </a>
            {% endif %}

            {% if stripe_enable %}
            <a href="#stripe-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                Stripe
            </a>
            {% endif %}

            {% if btcpay_enable %}
            <a href="#btcpay-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                BTCPay Server
            </a>
            {% endif %}

            {% if nano_enable %}
            <a href="#nano-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                Nano (XNO)
            </a>
            {% endif %}

            {% if cecabank_enable %}
            <a href="#cecabank-config" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:bg-support-2 hover:text-primary">
                Cecabank
            </a>
            {% endif %}
        </div>
    </nav>

    <section id="global-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'GlobalConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'GeneralSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="p-6">
            {{ global_config_form }}
        </div>
    </section>

    {% if paypal_enable %}
    <section id="paypal-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'PayPalConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'PayPalSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="grid gap-6 p-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
            <aside class="rounded-2xl border border-gray-25 bg-support-2 p-5">
                <h3 class="text-sm font-semibold text-gray-90">
                    {{ 'InfoApiCredentials'|get_plugin_lang('BuyCoursesPlugin') }}
                </h3>

                <ul class="mt-4 space-y-3 text-sm leading-6 text-gray-90">
                    <li class="flex gap-3">
                        <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-bold text-white">1</span>
                        <span>{{ 'InfoApiStepOne'|get_plugin_lang('BuyCoursesPlugin') }}</span>
                    </li>
                    <li class="flex gap-3">
                        <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-bold text-white">2</span>
                        <span>{{ 'InfoApiStepTwo'|get_plugin_lang('BuyCoursesPlugin') }}</span>
                    </li>
                    <li class="flex gap-3">
                        <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-bold text-white">3</span>
                        <span>{{ 'InfoApiStepThree'|get_plugin_lang('BuyCoursesPlugin') }}</span>
                    </li>
                </ul>
            </aside>

            <div>
                {{ paypal_form }}
            </div>
        </div>
    </section>
    {% endif %}

    {% if tpv_redsys_enable %}
    <section id="redsys-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'TpvRedsysConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'RedsysSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="p-6">
            {{ tpv_redsys_form }}
        </div>
    </section>
    {% endif %}

    {% if commissions_enable %}
    <section id="commissions-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'CommissionsConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'CommissionsSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="grid gap-6 p-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
            <aside class="rounded-2xl border border-gray-25 bg-support-2 p-5 text-sm leading-6 text-gray-90">
                {{ 'InfoCommissions'|get_plugin_lang('BuyCoursesPlugin') }}
            </aside>

            <div
                class="rounded-2xl border border-gray-25 bg-white p-5 shadow-sm
            >
                {{ commission_form }}
            </div>
        </div>
    </section>
    {% endif %}

    {% if transfer_enable %}
    <section id="transfer-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'TransfersConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'BankTransferSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="grid gap-6 p-6 xl:grid-cols-[380px_minmax(0,1fr)]">
            <div>
                {{ transfer_form }}
            </div>

            <div class="overflow-hidden rounded-2xl border border-gray-25 bg-white shadow-sm">
                <div class="border-b border-gray-25 bg-gray-15 px-5 py-4">
                    <h3 class="text-base font-semibold text-gray-90">
                        {{ 'BankAccounts'|get_plugin_lang('BuyCoursesPlugin') }}
                    </h3>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-25">
                        <thead class="bg-gray-15">
                        <tr>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                                {{ 'Name'|get_lang }}
                            </th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                                {{ 'BankAccount'|get_plugin_lang('BuyCoursesPlugin') }}
                            </th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                                {{ 'SWIFT'|get_plugin_lang('BuyCoursesPlugin') }}
                            </th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                                {{ 'Actions'|get_lang }}
                            </th>
                        </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-25 bg-white">
                        {% for account in transfer_accounts %}
                        <tr class="transition hover:bg-support-2">
                            <td class="px-4 py-4 text-sm font-medium text-gray-90">
                                {{ account.name }}
                            </td>
                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ account.account }}
                            </td>
                            <td class="px-4 py-4 text-sm text-gray-90">
                                {{ account.swift }}
                            </td>
                            <td class="px-4 py-4 text-end">
                                <a
                                        href="{{ delete_transfer_base_url ~ '?' ~ {'action': 'delete_taccount', 'id': account.id, 'buycourses_admin_sec_token': admin_token}|url_encode }}"
                                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-danger px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-danger-border focus:ring-offset-2"
                                >
                                    <em class="mdi mdi-close"></em>
                                    {{ 'Delete'|get_lang }}
                                </a>
                            </td>
                        </tr>
                        {% else %}
                        <tr>
                            <td colspan="4" class="px-4 py-8 text-center text-sm text-gray-90">
                                {{ 'NoBankAccountsConfiguredYet'|get_plugin_lang('BuyCoursesPlugin') }}
                            </td>
                        </tr>
                        {% endfor %}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="border-t border-gray-25 p-6">
            <div class="rounded-2xl border border-gray-25 bg-gray-10 p-5">
                <div class="mb-4">
                    <h3 class="text-base font-semibold text-gray-90">
                        {{ 'TransferEmailInformation'|get_plugin_lang('BuyCoursesPlugin') }}
                    </h3>
                    <p class="mt-1 text-sm text-gray-90">
                        {{ 'TransferEmailHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                </div>

                {{ transfer_info_form }}
            </div>
        </div>
    </section>
    {% endif %}

    {% if culqi_enable %}
    <section id="culqi-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'CulqiConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'CulqiSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="grid gap-6 p-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
            <aside class="rounded-2xl border border-gray-25 bg-support-2 p-5 text-sm leading-6 text-gray-90">
                {{ 'InfoCulqiCredentials'|get_plugin_lang('BuyCoursesPlugin') }}
            </aside>

            <div>
                {{ culqi_form }}
            </div>
        </div>
    </section>
    {% endif %}

    {% if stripe_enable %}
    <section id="stripe-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'StripeConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'StripeSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="grid gap-6 p-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
            <aside class="rounded-2xl border border-gray-25 bg-support-2 p-5 text-sm leading-6 text-gray-90">
                {{ 'InfoStripeCredentials'|get_plugin_lang('BuyCoursesPlugin') }}
            </aside>

            <div>
                {{ stripe_form }}
            </div>
        </div>
    </section>
    {% endif %}

    {% if btcpay_enable %}
    <section id="btcpay-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">BTCPay Server</h2>
                <p class="text-sm text-gray-90">
                    {{ 'BtcPaySetupHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="grid gap-6 p-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
            <aside class="space-y-4 rounded-2xl border border-gray-25 bg-support-2 p-5 text-sm leading-6 text-gray-90">
                <p>{{ 'BtcPayPermissionsHelp'|get_plugin_lang('BuyCoursesPlugin') }}</p>

                <div>
                    <div class="font-semibold text-gray-90">
                        {{ 'BtcPayWebhookUrl'|get_plugin_lang('BuyCoursesPlugin') }}
                    </div>
                    <div class="mt-2 flex items-start gap-2">
                        <code id="btcpay-webhook-url" class="min-w-0 flex-1 break-all rounded-xl border border-gray-25 bg-white px-3 py-2 text-xs text-gray-90">{{ btcpay_webhook_url|e }}</code>
                        <button
                            type="button"
                            id="btcpay-copy-webhook"
                            class="inline-flex shrink-0 items-center justify-center rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 transition hover:bg-gray-15"
                        >
                            {{ 'BtcPayCopyWebhookUrl'|get_plugin_lang('BuyCoursesPlugin') }}
                        </button>
                    </div>
                    <p class="mt-2 text-xs text-gray-90">
                        {{ 'BtcPayWebhookPublicHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                </div>

                {% if btcpay_connection_test_result %}
                    <div class="rounded-xl border p-3 {{ btcpay_connection_test_result.type == 'success' ? 'border-success-border bg-success-light text-gray-90' : 'border-danger-border bg-danger-light text-gray-90' }}">
                        <div class="font-semibold">
                            {{ btcpay_connection_test_result.message|e }}
                        </div>
                    </div>
                {% endif %}

                <div class="rounded-xl border border-gray-25 bg-white p-3">
                    <span class="font-semibold {{ btcpay_configured ? 'text-success' : 'text-danger' }}">
                        {{ (btcpay_configured ? 'BtcPayReady' : 'BtcPayNotReady')|get_plugin_lang('BuyCoursesPlugin') }}
                    </span>
                </div>
            </aside>

            <div class="space-y-3">
                <div class="flex flex-wrap gap-2 text-xs">
                    <span class="rounded-full border px-3 py-1 font-semibold {{ btcpay_api_key_saved ? 'border-success-border bg-success-light text-gray-90' : 'border-gray-25 bg-gray-15 text-gray-90' }}">
                        {{ (btcpay_api_key_saved ? 'BtcPayApiKeySaved' : 'BtcPayApiKeyNotSaved')|get_plugin_lang('BuyCoursesPlugin') }}
                    </span>
                    <span class="rounded-full border px-3 py-1 font-semibold {{ btcpay_webhook_secret_saved ? 'border-success-border bg-success-light text-gray-90' : 'border-gray-25 bg-gray-15 text-gray-90' }}">
                        {{ (btcpay_webhook_secret_saved ? 'BtcPayWebhookSecretSaved' : 'BtcPayWebhookSecretNotSaved')|get_plugin_lang('BuyCoursesPlugin') }}
                    </span>
                </div>
                {{ btcpay_form }}
            </div>
        </div>
    </section>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const button = document.getElementById('btcpay-copy-webhook');
            const value = document.getElementById('btcpay-webhook-url');

            if (!button || !value || !navigator.clipboard) {
                return;
            }

            button.addEventListener('click', async function () {
                try {
                    await navigator.clipboard.writeText(value.textContent.trim());
                    const originalText = button.textContent;
                    button.textContent = {{ 'BtcPayWebhookUrlCopied'|get_plugin_lang('BuyCoursesPlugin')|json_encode|raw }};
                    window.setTimeout(function () {
                        button.textContent = originalText;
                    }, 1800);
                } catch (error) {
                    // The URL remains visible so it can still be copied manually.
                }
            });
        });
    </script>
    {% endif %}

    {% if nano_enable %}
    <section id="nano-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">Nano (XNO)</h2>
                <p class="text-sm text-gray-50">
                    {{ 'NanoSetupHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>
        <div class="p-6">
            <div class="space-y-4">
                <p class="text-sm font-semibold {{ nano_configured ? 'text-success' : 'text-danger' }}">
                    {{ (nano_configured ? 'NanoReady' : 'NanoNotReady')|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
                {{ nano_form }}
            </div>
        </div>
    </section>
    {% endif %}

    {% if cecabank_enable %}
    <section id="cecabank-config" class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 bg-gray-15 px-6 py-4">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-gray-90">
                    {{ 'CecabankConfig'|get_plugin_lang('BuyCoursesPlugin') }}
                </h2>
                <p class="text-sm text-gray-90">
                    {{ 'CecabankSettingsHelp'|get_plugin_lang('BuyCoursesPlugin') }}
                </p>
            </div>
        </div>

        <div class="p-6">
            {{ cecabank_form }}
        </div>
    </section>
    {% endif %}
</div>
{% endautoescape %}
