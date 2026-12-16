{% autoescape 'html' %}
<div class="mx-auto w-full max-w-none space-y-6 px-4 py-6 lg:px-6 xl:px-8">
    <section class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm space-y-3">
        <a href="{{ back_url }}" class="btn btn--plain">{{ 'Back'|get_lang }}</a>
        <h2 class="text-2xl font-semibold text-gray-90">{{ 'LearningAnalytics'|get_plugin_lang('BBBPlugin') }}</h2>
        <p class="text-lg font-medium">{{ meeting_title }}</p>
        <p class="text-body-2 text-gray-50">{{ 'AnalyticsManualSource'|get_plugin_lang('BBBPlugin') }}</p>
        {% if error %}<p role="alert" class="text-danger">{{ error }}</p>{% endif %}
        {% if not report %}<p>{{ 'AnalyticsNoReport'|get_plugin_lang('BBBPlugin') }}</p>{% endif %}
        {% if can_manage %}
            <div class="space-y-1 text-body-2 break-all">
                <p>BBB meeting ID: {{ remote_id }}</p>
                <p>BBB internal meeting ID: {{ internal_id }}</p>
            </div>
            {% if has_ids %}
                <p>{{ 'AnalyticsImportHelp'|get_plugin_lang('BBBPlugin') }}</p>
                <form method="post" enctype="multipart/form-data" action="{{ analytics_url }}" class="flex flex-wrap items-center gap-3">
                    <input type="hidden" name="bbb_token" value="{{ token }}">
                    <input type="hidden" name="analytics_action" value="import">
                    <input type="file" name="analytics_file" accept=".json,application/json" required aria-label="{{ 'AnalyticsImport'|get_plugin_lang('BBBPlugin') }}">
                    <button type="submit" class="btn btn--primary">{{ 'AnalyticsImport'|get_plugin_lang('BBBPlugin') }}</button>
                </form>
            {% else %}
                <p>{{ 'AnalyticsMissingIds'|get_plugin_lang('BBBPlugin') }}</p>
            {% endif %}
        {% else %}
            <p>{{ 'AnalyticsManualOnly'|get_plugin_lang('BBBPlugin') }}</p>
        {% endif %}
    </section>
    {% if report %}
    <section class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm space-y-4">
        <div class="grid gap-4 md:grid-cols-3">
            <div><p>{{ 'Participants'|get_plugin_lang('BBBPlugin') }}</p><p class="text-xl font-semibold">{{ report.attendees|length }}</p></div>
            <div><p>{{ 'AnalyticsDuration'|get_plugin_lang('BBBPlugin') }}</p><p class="text-xl font-semibold">{{ report.duration }}</p></div>
            <div><p>{{ 'AnalyticsImportedAt'|get_plugin_lang('BBBPlugin') }}</p><p>{{ imported_at }}</p></div>
        </div>
        <p>{{ 'Start date'|get_lang }} (UTC): {{ report.start }} — {{ 'End date'|get_lang }} (UTC): {{ report.finish }}</p>
        <p class="text-body-2 text-gray-50">{{ 'AnalyticsUnavailable'|get_plugin_lang('BBBPlugin') }}</p>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-25">
                <thead class="bg-support-2"><tr>
                    {% for key in ['AnalyticsAttendee', 'AnalyticsModerator', 'AnalyticsDuration', 'Messages', 'AnalyticsTalkEvents', 'Hands', 'Reactions', 'AnalyticsPollVotes', 'AnalyticsTalkSeconds'] %}
                        <th scope="col" class="px-3 py-3 text-start text-caption font-semibold">{{ key|get_plugin_lang('BBBPlugin') }}</th>
                    {% endfor %}
                </tr></thead>
                <tbody class="divide-y divide-gray-20">
                {% for row in report.attendees %}
                    <tr>
                        <td class="px-3 py-3">{{ row.name }}</td>
                        <td class="px-3 py-3">{{ (row.moderator ? 'Yes' : 'No')|get_lang }}</td>
                        <td class="px-3 py-3">{{ row.duration }}</td>
                        {% for key in ['chats', 'talks', 'raisehand', 'emojis', 'poll_votes', 'talk_time'] %}
                            <td class="px-3 py-3">{{ row.engagement[key] ?? '—' }}</td>
                        {% endfor %}
                    </tr>
                {% endfor %}
                </tbody>
            </table>
        </div>
        <a href="{{ download_url }}" class="btn btn--primary">{{ 'AnalyticsExport'|get_plugin_lang('BBBPlugin') }}</a>
        {% if can_manage %}
            <form method="post" action="{{ analytics_url }}" class="flex flex-wrap items-center gap-3">
                <input type="hidden" name="bbb_token" value="{{ token }}">
                <input type="hidden" name="analytics_action" value="remove">
                <label><input type="checkbox" name="confirm_remove" value="1" required> {{ 'AnalyticsConfirmRemove'|get_plugin_lang('BBBPlugin') }}</label>
                <button type="submit" class="btn btn--danger">{{ 'AnalyticsRemove'|get_plugin_lang('BBBPlugin') }}</button>
            </form>
        {% endif %}
    </section>
    {% endif %}
</div>
{% endautoescape %}
