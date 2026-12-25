{% autoescape false %}
{% set activeTab = 'courses' %}
{% if showing_services|default(false) %}
{% set activeTab = 'services' %}
{% elseif showing_sessions|default(false) %}
{% set activeTab = 'sessions' %}
{% endif %}

<div class="mx-auto w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <section class="rounded-3xl border border-gray-25 bg-white p-6 shadow-sm">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                <div class="space-y-2">
                    <div class="inline-flex items-center rounded-full bg-support-1 px-3 py-1 text-xs font-semibold text-support-4">
                        {{ plugin_title|default('plugin_title'|get_plugin_lang('BuyCoursesPlugin')) }}
                    </div>

                    <div>
                        <h1 class="text-2xl font-semibold tracking-tight text-gray-90 sm:text-3xl">
                            {{ page_title|default('AvailableCourses'|get_plugin_lang('BuyCoursesPlugin')) }}
                        </h1>
                        <p class="mt-2 text-sm leading-6 text-gray-90">
                            {{ 'ConfigurationOfCoursesAndPrices'|get_plugin_lang('BuyCoursesPlugin') }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    {% if back_url is defined and back_url %}
                        <a
                            href="{{ back_url }}"
                            class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                        >
                            <em class="mdi mdi-arrow-left rtl:rotate-180"></em>
                            {{ 'Back'|get_lang }}
                        </a>
                    {% endif %}

                    {% if activeTab == 'services' %}
                        <a
                            href="{{ path('admin_vue_entrypoint', {vueRouting: 'buycourses/course-lifecycle'}) }}"
                            class="inline-flex items-center justify-center rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 transition hover:border-primary-border hover:text-primary"
                        >
                            Course lifecycle
                        </a>
                        <a
                            href="{{ url('index') ~ 'plugin/BuyCourses/src/services_add.php' }}"
                            class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                        >
                            <em class="mdi mdi-cart-plus"></em>
                            {{ 'NewService'|get_plugin_lang('BuyCoursesPlugin') }}
                        </a>
                    {% endif %}
                </div>
            </div>
        </section>

    {% if sessions_are_included or services_are_included %}
    <nav class="overflow-x-auto">

    </nav>
    {% endif %}

    {% if activeTab == 'courses' %}
    <section class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 px-6 py-4">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-gray-90">
                        {{ 'AvailableCourses'|get_plugin_lang('BuyCoursesPlugin') }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-90">
                        {{ 'ConfigurationOfCoursesAndPrices'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table id="courses_table" class="min-w-full divide-y divide-gray-25">
                <thead class="bg-gray-15">
                <tr>
                    <th class="px-6 py-4 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Title'|get_lang }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'OfficialCode'|get_lang }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'VisibleInCatalog'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    <th class="px-6 py-4 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Price'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    {% if tax_enable and (tax_applies_to == 1 or tax_applies_to == 2) %}
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ tax_name }}
                    </th>
                    {% endif %}
                    <th class="px-6 py-4 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Options'|get_lang }}
                    </th>
                </tr>
                </thead>
                <tbody class="divide-y divide-gray-25 bg-white">
                {% for item in courses %}
                {% set buy_data = course_buy_data[item.id]|default([]) %}
                <tr data-item="{{ item.id }}" data-type="course" class="align-middle transition hover:bg-support-2">
                    <td class="px-6 py-4">
                        <div class="flex min-w-[20rem] items-center gap-3">
                            <div class="shrink-0">
                                {% if item.visibility == 0 %}
                                <img
                                        src="{{ 'bullet_red.png'|icon() }}"
                                        alt="{{ 'CourseVisibilityClosed'|get_lang }}"
                                        title="{{ 'CourseVisibilityClosed'|get_lang }}"
                                        class="h-5 w-5 rounded-full"
                                >
                                {% elseif item.visibility == 1 %}
                                <img
                                        src="{{ 'bullet_orange.png'|icon() }}"
                                        alt="{{ 'Private'|get_lang }}"
                                        title="{{ 'Private'|get_lang }}"
                                        class="h-5 w-5 rounded-full"
                                >
                                {% elseif item.visibility == 2 %}
                                <img
                                        src="{{ 'bullet_green.png'|icon() }}"
                                        alt="{{ 'OpenToThePlatform'|get_lang }}"
                                        title="{{ 'OpenToThePlatform'|get_lang }}"
                                        class="h-5 w-5 rounded-full"
                                >
                                {% elseif item.visibility == 3 %}
                                <img
                                        src="{{ 'bullet_blue.png'|icon() }}"
                                        alt="{{ 'OpenToTheWorld'|get_lang }}"
                                        title="{{ 'OpenToTheWorld'|get_lang }}"
                                        class="h-5 w-5 rounded-full"
                                >
                                {% elseif item.visibility == 4 %}
                                <img
                                        src="{{ 'bullet_grey.png'|icon() }}"
                                        alt="{{ 'CourseVisibilityHidden'|get_lang }}"
                                        title="{{ 'CourseVisibilityHidden'|get_lang }}"
                                        class="h-5 w-5 rounded-full"
                                >
                                {% endif %}
                            </div>

                            <div class="min-w-0">
                                <a
                                        href="{{ url('chamilo_core_course_home', { cid: item.id }) }}"
                                        class="block truncate text-sm font-semibold text-gray-90 transition hover:text-primary"
                                >
                                    {{ item.title }}
                                </a>

                                <div class="mt-2">
                                                <span class="inline-flex items-center rounded-full bg-support-1 px-3 py-1 text-xs font-semibold text-support-4">
                                                    {{ item.code }}
                                                </span>
                                </div>
                            </div>
                        </div>
                    </td>

                    <td class="px-6 py-4 text-center text-sm font-medium text-gray-90">
                        <span class="whitespace-nowrap">{{ item.code }}</span>
                    </td>

                    <td class="px-6 py-4 text-center">
                        {% if buy_data %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-success-light px-3 py-1 text-xs font-semibold text-gray-90">
                                            <em class="mdi mdi-check"></em>
                                            {{ 'Yes'|get_lang }}
                                        </span>
                        {% else %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-gray-20 px-3 py-1 text-xs font-semibold text-gray-90">
                                            <em class="mdi mdi-close"></em>
                                            {{ 'No'|get_lang }}
                                        </span>
                        {% endif %}
                    </td>

                    <td class="px-6 py-4 text-end text-sm font-semibold text-gray-90">
                        {% if buy_data and buy_data.price_formatted %}
                        <span class="whitespace-nowrap">{{ buy_data.price_formatted }}</span>
                        {% else %}
                        <span class="text-gray-90">—</span>
                        {% endif %}
                    </td>

                    {% if tax_enable and (tax_applies_to == 1 or tax_applies_to == 2) %}
                    <td class="px-6 py-4 text-center text-sm text-gray-90">
                        {% if buy_data and buy_data.tax_perc_show is defined %}
                        {{ buy_data.tax_perc_show }} %
                        {% else %}
                        <span class="text-gray-90">—</span>
                        {% endif %}
                    </td>
                    {% endif %}

                    <td class="px-6 py-4 text-end">
                        <a
                                href="{{ url('index') ~ 'plugin/BuyCourses/src/configure_course.php?' ~ {'id': item.id, 'type': product_type_course}|url_encode }}"
                                class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                        >
                            <em class="mdi mdi-wrench"></em>
                            {{ 'Configure'|get_lang }}
                        </a>
                    </td>
                </tr>
                {% else %}
                <tr>
                    <td colspan="{{ tax_enable and (tax_applies_to == 1 or tax_applies_to == 2) ? 6 : 5 }}" class="px-6 py-10 text-center text-sm text-gray-90">
                        {{ 'No Results'|get_lang }}
                    </td>
                </tr>
                {% endfor %}
                </tbody>
            </table>
        </div>

        {% if course_pages_count > 1 %}
        {% set paginationBaseUrl = url('index') ~ 'plugin/BuyCourses/src/list.php?' %}
        {% set startPage = course_current_page - 2 %}
        {% set endPage = course_current_page + 2 %}

        {% if startPage < 1 %}
        {% set endPage = endPage + (1 - startPage) %}
        {% set startPage = 1 %}
        {% endif %}

        {% if endPage > course_pages_count %}
        {% set startPage = startPage - (endPage - course_pages_count) %}
        {% set endPage = course_pages_count %}
        {% endif %}

        {% if startPage < 1 %}
        {% set startPage = 1 %}
        {% endif %}

        <div class="border-t border-gray-25 px-6 py-4">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-gray-90">
                    {{ 'Page'|get_lang }} {{ course_current_page }} / {{ course_pages_count }}
                </p>

                <nav class="flex flex-wrap items-center gap-2" aria-label="Pagination">
                    {% set previousPage = course_current_page - 1 %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': previousPage, 'type': product_type_course}|url_encode }}"
                            class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-4 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary {{ course_current_page <= 1 ? 'pointer-events-none opacity-50' : '' }}"
                    >
                        {{ 'Previous'|get_lang }}
                    </a>

                    {% if startPage > 1 %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': 1, 'type': product_type_course}|url_encode }}"
                            class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary"
                    >
                        1
                    </a>

                    {% if startPage > 2 %}
                    <span class="inline-flex min-h-10 min-w-10 items-center justify-center px-1 text-sm font-semibold text-gray-90">
                            …
                        </span>
                    {% endif %}
                    {% endif %}

                    {% for pageNumber in startPage..endPage %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': pageNumber, 'type': product_type_course}|url_encode }}"
                            class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-xl border px-3 py-2 text-sm font-semibold no-underline transition
                        {{ pageNumber == course_current_page
                            ? 'border-primary bg-primary text-white'
                            : 'border-gray-25 bg-white text-gray-90 hover:border-primary-border hover:text-primary'
                            }}"
                    >
                        {{ pageNumber }}
                    </a>
                    {% endfor %}

                    {% if endPage < course_pages_count %}
                    {% if endPage < course_pages_count - 1 %}
                    <span class="inline-flex min-h-10 min-w-10 items-center justify-center px-1 text-sm font-semibold text-gray-90">
                            …
                        </span>
                    {% endif %}

                    <a
                            href="{{ paginationBaseUrl ~ {'page': course_pages_count, 'type': product_type_course}|url_encode }}"
                            class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary"
                    >
                        {{ course_pages_count }}
                    </a>
                    {% endif %}

                    {% set nextPage = course_current_page + 1 %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': nextPage, 'type': product_type_course}|url_encode }}"
                            class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-4 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary {{ course_current_page >= course_pages_count ? 'pointer-events-none opacity-50' : '' }}"
                    >
                        {{ 'Next'|get_lang }}
                    </a>
                </nav>
            </div>
        </div>
        {% endif %}
    </section>
    {% endif %}

    {% if sessions_are_included and activeTab == 'sessions' %}
    <section class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 px-6 py-4">
            <h2 class="text-lg font-semibold text-gray-90">
                {{ 'Sessions'|get_lang }}
            </h2>
        </div>

        <div class="overflow-x-auto">
            <table id="session_table" class="min-w-full divide-y divide-gray-25">
                <thead class="bg-gray-15">
                <tr>
                    <th class="px-6 py-4 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Title'|get_lang }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'StartDate'|get_lang }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'EndDate'|get_lang }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'VisibleInCatalog'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    <th class="px-6 py-4 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Price'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    {% if tax_enable and (tax_applies_to == 1 or tax_applies_to == 3) %}
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ tax_name }}
                    </th>
                    {% endif %}
                    <th class="px-6 py-4 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Options'|get_lang }}
                    </th>
                </tr>
                </thead>
                <tbody class="divide-y divide-gray-25 bg-white">
                {% for item in sessions %}
                {% set buy_data = session_buy_data[item.id]|default([]) %}
                <tr data-item="{{ item.id }}" data-type="session" class="align-middle transition hover:bg-support-2">
                    <td class="px-6 py-4">
                        <a
                                href="{{ url('index') ~ 'main/session/index.php?' ~ {'session_id': item.id}|url_encode() }}"
                                class="block min-w-[18rem] text-sm font-semibold text-gray-90 transition hover:text-primary"
                        >
                            {{ item.title }}
                        </a>
                    </td>

                    <td class="px-6 py-4 text-center text-sm text-gray-90">
                        {{ item.displayStartDate|api_convert_and_format_date(6) }}
                    </td>

                    <td class="px-6 py-4 text-center text-sm text-gray-90">
                        {{ item.displayEndDate|api_convert_and_format_date(6) }}
                    </td>

                    <td class="px-6 py-4 text-center">
                        {% if buy_data %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-success-light px-3 py-1 text-xs font-semibold text-gray-90">
                                            <em class="mdi mdi-check"></em>
                                            {{ 'Yes'|get_lang }}
                                        </span>
                        {% else %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-gray-20 px-3 py-1 text-xs font-semibold text-gray-90">
                                            <em class="mdi mdi-close"></em>
                                            {{ 'No'|get_lang }}
                                        </span>
                        {% endif %}
                    </td>

                    <td class="px-6 py-4 text-end text-sm font-semibold text-gray-90">
                        {% if buy_data and buy_data.price_formatted is defined %}
                        <span class="whitespace-nowrap">{{ buy_data.price_formatted }}</span>
                        {% else %}
                        <span class="text-gray-90">—</span>
                        {% endif %}
                    </td>

                    {% if tax_enable and (tax_applies_to == 1 or tax_applies_to == 3) %}
                    <td class="px-6 py-4 text-center text-sm text-gray-90">
                        {% if buy_data and buy_data.tax_perc_show is defined %}
                        {{ buy_data.tax_perc_show }} %
                        {% else %}
                        <span class="text-gray-90">—</span>
                        {% endif %}
                    </td>
                    {% endif %}

                    <td class="px-6 py-4 text-end">
                        <a
                                href="{{ url('index') ~ 'plugin/BuyCourses/src/configure_course.php?' ~ {'id': item.id, 'type': product_type_session}|url_encode }}"
                                class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                        >
                            <em class="mdi mdi-wrench"></em>
                            {{ 'Configure'|get_lang }}
                        </a>
                    </td>
                </tr>
                {% else %}
                <tr>
                    <td colspan="{{ tax_enable and (tax_applies_to == 1 or tax_applies_to == 3) ? 7 : 6 }}" class="px-6 py-10 text-center text-sm text-gray-90">
                        {{ 'No Results'|get_lang }}
                    </td>
                </tr>
                {% endfor %}
                </tbody>
            </table>
        </div>

        {% if session_pages_count > 1 %}
        {% set paginationBaseUrl = url('index') ~ 'plugin/BuyCourses/src/list_session.php?' %}
        {% set startPage = session_current_page - 2 %}
        {% set endPage = session_current_page + 2 %}

        {% if startPage < 1 %}
        {% set endPage = endPage + (1 - startPage) %}
        {% set startPage = 1 %}
        {% endif %}

        {% if endPage > session_pages_count %}
        {% set startPage = startPage - (endPage - session_pages_count) %}
        {% set endPage = session_pages_count %}
        {% endif %}

        {% if startPage < 1 %}
        {% set startPage = 1 %}
        {% endif %}

        <div class="border-t border-gray-25 px-6 py-4">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-gray-90">
                    {{ 'Page'|get_lang }} {{ session_current_page }} / {{ session_pages_count }}
                </p>

                <nav class="flex flex-wrap items-center gap-2" aria-label="Pagination">
                    {% set previousPage = session_current_page - 1 %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': previousPage, 'type': product_type_session}|url_encode }}"
                            class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-4 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary {{ session_current_page <= 1 ? 'pointer-events-none opacity-50' : '' }}"
                    >
                        {{ 'Previous'|get_lang }}
                    </a>

                    {% if startPage > 1 %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': 1, 'type': product_type_session}|url_encode }}"
                            class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary"
                    >
                        1
                    </a>

                    {% if startPage > 2 %}
                    <span class="inline-flex min-h-10 min-w-10 items-center justify-center px-1 text-sm font-semibold text-gray-90">
                …
            </span>
                    {% endif %}
                    {% endif %}

                    {% for pageNumber in startPage..endPage %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': pageNumber, 'type': product_type_session}|url_encode }}"
                            class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-xl border px-3 py-2 text-sm font-semibold no-underline transition
                {{ pageNumber == session_current_page
                            ? 'border-primary bg-primary text-white'
                            : 'border-gray-25 bg-white text-gray-90 hover:border-primary-border hover:text-primary'
                            }}"
                    >
                        {{ pageNumber }}
                    </a>
                    {% endfor %}

                    {% if endPage < session_pages_count %}
                    {% if endPage < session_pages_count - 1 %}
                    <span class="inline-flex min-h-10 min-w-10 items-center justify-center px-1 text-sm font-semibold text-gray-90">
                …
            </span>
                    {% endif %}

                    <a
                            href="{{ paginationBaseUrl ~ {'page': session_pages_count, 'type': product_type_session}|url_encode }}"
                            class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary"
                    >
                        {{ session_pages_count }}
                    </a>
                    {% endif %}

                    {% set nextPage = session_current_page + 1 %}
                    <a
                            href="{{ paginationBaseUrl ~ {'page': nextPage, 'type': product_type_session}|url_encode }}"
                            class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-25 bg-white px-4 py-2 text-sm font-semibold text-gray-90 no-underline transition hover:border-primary-border hover:text-primary {{ session_current_page >= session_pages_count ? 'pointer-events-none opacity-50' : '' }}"
                    >
                        {{ 'Next'|get_lang }}
                    </a>
                </nav>
            </div>
        </div>
        {% endif %}
    </section>
    {% endif %}

    {% if services_are_included and activeTab == 'services' %}
    <section class="overflow-hidden rounded-3xl border border-gray-25 bg-white shadow-sm">
        <div class="border-b border-gray-25 px-6 py-4">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-gray-90">
                        {{ 'Services'|get_plugin_lang('BuyCoursesPlugin') }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-90">
                        {{ 'Service'|get_plugin_lang('BuyCoursesPlugin') }}
                    </p>
                </div>            </div>
        </div>

        <div class="overflow-x-auto">
            <table id="services_table" class="min-w-full divide-y divide-gray-25">
                <thead class="bg-gray-15">
                <tr>
                    <th class="px-6 py-4 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Service'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    <th class="px-6 py-4 text-start text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Description'|get_lang }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Duration'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'ActiveService'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'VisibleInCatalog'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Owner'|get_lang }}
                    </th>
                    <th class="px-6 py-4 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Price'|get_plugin_lang('BuyCoursesPlugin') }}
                    </th>
                    {% if tax_enable and (tax_applies_to == 1 or tax_applies_to == 4) %}
                    <th class="px-6 py-4 text-center text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ tax_name }}
                    </th>
                    {% endif %}
                    <th class="px-6 py-4 text-end text-xs font-semibold uppercase tracking-wide text-gray-90">
                        {{ 'Options'|get_lang }}
                    </th>
                </tr>
                </thead>
                <tbody class="divide-y divide-gray-25 bg-white">
                {% for item in services %}
                <tr data-item="{{ item.id }}" data-type="service" class="align-middle transition hover:bg-support-2">
                    <td class="px-6 py-4 text-sm font-semibold text-gray-90">
                        {{ item.name }}
                    </td>

                    <td class="px-6 py-4 text-sm text-gray-90">
                        {{ item.description }}
                    </td>

                    <td class="px-6 py-4 text-center text-sm text-gray-90">
                        {% if item.duration_days == 0 %}
                        {{ 'NoLimit'|get_lang }}
                        {% else %}
                        {{ 'ServiceDurationXDays'|get_plugin_lang('BuyCoursesPlugin')|format(item.duration_days) }}
                        {% endif %}
                    </td>

                    <td class="px-6 py-4 text-center">
                        {% if item.active is not defined or item.active == 1 %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-success-light px-3 py-1 text-xs font-semibold text-gray-90">
                            <em class="mdi mdi-check"></em>
                            {{ 'Yes'|get_lang }}
                        </span>
                        {% else %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-warning-light px-3 py-1 text-xs font-semibold text-gray-90">
                            <em class="mdi mdi-pause-circle-outline"></em>
                            {{ 'No'|get_lang }}
                        </span>
                        {% endif %}
                    </td>

                    <td class="px-6 py-4 text-center">
                        {% if item.visibility == 1 %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-success-light px-3 py-1 text-xs font-semibold text-gray-90">
                                            <em class="mdi mdi-check"></em>
                                            {{ 'Yes'|get_lang }}
                                        </span>
                        {% else %}
                        <span class="inline-flex items-center gap-2 rounded-full bg-gray-20 px-3 py-1 text-xs font-semibold text-gray-90">
                                            <em class="mdi mdi-close"></em>
                                            {{ 'No'|get_lang }}
                                        </span>
                        {% endif %}
                    </td>

                    <td class="px-6 py-4 text-center text-sm text-gray-90">
                        {{ item.owner_name }}
                    </td>

                    <td class="px-6 py-4 text-end text-sm font-semibold text-gray-90">
                        <span class="whitespace-nowrap">{{ item.price_formatted }}</span>
                    </td>

                    {% if tax_enable and (tax_applies_to == 1 or tax_applies_to == 4) %}
                    <td class="px-6 py-4 text-center text-sm text-gray-90">
                        {% if item.tax_perc is null %}
                        {{ global_tax_perc }} %
                        {% else %}
                        {{ item.tax_perc }} %
                        {% endif %}
                    </td>
                    {% endif %}

                    <td class="px-6 py-4 text-end">
                        <div class="inline-flex flex-wrap items-center justify-end gap-2">
                            <a
                                    href="{{ url('index') ~ 'plugin/BuyCourses/src/services_edit.php?' ~ {'id': item.id}|url_encode }}"
                                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                            >
                                <em class="mdi mdi-wrench"></em>
                                {{ 'Edit'|get_lang }}
                            </a>

                            <form
                                    method="post"
                                    action="{{ url('index') ~ 'plugin/BuyCourses/src/list_service.php' }}"
                                    class="inline-flex"
                            >
                                <input type="hidden" name="action" value="copy_service">
                                <input type="hidden" name="id" value="{{ item.id }}">
                                <input type="hidden" name="copy_service_token" value="{{ copy_service_token }}">
                                <button
                                        type="submit"
                                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 shadow-sm transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                                >
                                    <em class="mdi mdi-content-copy"></em>
                                    {{ 'Copy'|get_lang }}
                                </button>
                            </form>

                            {% set serviceShareUrl = url('index') ~ 'plugin/BuyCourses/src/service_information.php?' ~ {'service_id': item.id}|url_encode %}
                            <button
                                    type="button"
                                    class="buycourses-copy-service-link inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 shadow-sm transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2"
                                    data-service-link="{{ serviceShareUrl|e('html_attr') }}"
                                    data-default-label="{{ 'CopyServiceLink'|get_plugin_lang('BuyCoursesPlugin')|e('html_attr') }}"
                                    data-success-label="{{ 'ServiceLinkCopied'|get_plugin_lang('BuyCoursesPlugin')|e('html_attr') }}"
                                    data-error-message="{{ 'ServiceLinkCopyFailed'|get_plugin_lang('BuyCoursesPlugin')|e('html_attr') }}"
                            >
                                <em class="mdi mdi-link"></em>
                                <span>{{ 'CopyServiceLink'|get_plugin_lang('BuyCoursesPlugin') }}</span>
                            </button>
                        </div>
                    </td>
                </tr>
                {% else %}
                <tr>
                    <td colspan="{{ tax_enable and (tax_applies_to == 1 or tax_applies_to == 4) ? 9 : 8 }}" class="px-6 py-10 text-center text-sm text-gray-90">
                        {{ 'NoResults'|get_lang }}
                    </td>
                </tr>
                {% endfor %}
                </tbody>
            </table>
        </div>

        <div
                class="border-t border-gray-25 px-6 py-4
                [&_.pagination]:m-0
                [&_.pagination]:flex
                [&_.pagination]:flex-wrap
                [&_.pagination]:items-center
                [&_.pagination]:justify-center
                [&_.pagination]:gap-2
                [&_.pagination]:list-none
                [&_.pagination]:p-0
                [&_.pagination>li]:m-0
                [&_.pagination>li>a]:inline-flex
                [&_.pagination>li>a]:min-h-10
                [&_.pagination>li>a]:min-w-10
                [&_.pagination>li>a]:items-center
                [&_.pagination>li>a]:justify-center
                [&_.pagination>li>a]:rounded-xl
                [&_.pagination>li>a]:border
                [&_.pagination>li>a]:border-gray-25
                [&_.pagination>li>a]:bg-white
                [&_.pagination>li>a]:px-3
                [&_.pagination>li>a]:py-2
                [&_.pagination>li>a]:text-sm
                [&_.pagination>li>a]:font-semibold
                [&_.pagination>li>a]:text-gray-90
                [&_.pagination>li>a]:no-underline
                [&_.pagination>li>a:hover]:border-primary-border
                [&_.pagination>li>a:hover]:text-primary
                [&_.pagination>li>span]:inline-flex
                [&_.pagination>li>span]:min-h-10
                [&_.pagination>li>span]:min-w-10
                [&_.pagination>li>span]:items-center
                [&_.pagination>li>span]:justify-center
                [&_.pagination>li>span]:rounded-xl
                [&_.pagination>li>span]:border
                [&_.pagination>li>span]:border-gray-25
                [&_.pagination>li>span]:bg-white
                [&_.pagination>li>span]:px-3
                [&_.pagination>li>span]:py-2
                [&_.pagination>li>span]:text-sm
                [&_.pagination>li>span]:font-semibold
                [&_.pagination>li>span]:text-gray-90
                [&_.pagination>li.active>a]:border-primary
                [&_.pagination>li.active>a]:bg-primary
                [&_.pagination>li.active>a]:text-white
                [&_.pagination>li.active>span]:border-primary
                [&_.pagination>li.active>span]:bg-primary
                [&_.pagination>li.active>span]:text-white
                [&_.pagination>li.disabled>span]:cursor-not-allowed
                [&_.pagination>li.disabled>span]:opacity-50"
        >
            {{ service_pagination }}
        </div>
    </section>
    {% endif %}
</div>
<script>
(function () {
    var buttons = document.querySelectorAll('.buycourses-copy-service-link');

    if (!buttons.length) {
        return;
    }

    var fallbackCopy = function (text) {
        var input = document.createElement('textarea');
        input.value = text;
        input.setAttribute('readonly', 'readonly');
        input.style.position = 'fixed';
        input.style.opacity = '0';
        document.body.appendChild(input);
        input.select();

        try {
            return document.execCommand('copy');
        } finally {
            document.body.removeChild(input);
        }
    };

    var copyText = function (text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            if (fallbackCopy(text)) {
                resolve();
                return;
            }

            reject(new Error('Copy command failed'));
        });
    };

    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            var link = button.getAttribute('data-service-link') || '';
            var defaultLabel = button.getAttribute('data-default-label') || '';
            var successLabel = button.getAttribute('data-success-label') || '';
            var errorMessage = button.getAttribute('data-error-message') || '';
            var label = button.querySelector('span');

            copyText(link)
                .then(function () {
                    if (label && successLabel) {
                        label.textContent = successLabel;
                    }

                    window.setTimeout(function () {
                        if (label && defaultLabel) {
                            label.textContent = defaultLabel;
                        }
                    }, 2000);
                })
                .catch(function () {
                    window.prompt(errorMessage, link);
                });
        });
    });
})();
</script>
{% endautoescape %}
