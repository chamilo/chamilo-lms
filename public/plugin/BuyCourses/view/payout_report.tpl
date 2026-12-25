{% autoescape false %}
<div class="mx-auto w-full space-y-6 px-4 py-6 sm:px-6">
{{ form }}
<div class="overflow-hidden rounded-2xl border border-gray-25 bg-white shadow-sm">
    <table class="min-w-full divide-y divide-gray-25">
        <thead>
        <tr>
            <th class="text-center">{{ 'OrderReference'| get_plugin_lang('BuyCoursesPlugin') }}</th>
            <th class="text-center">{{ 'PayoutDate'| get_plugin_lang('BuyCoursesPlugin') }}</th>
            <th class="text-end">{{ 'Commission'| get_plugin_lang('BuyCoursesPlugin') }}</th>
            <th class="text-end">{{ 'Names'| get_lang }}</th>
            <th class="text-end">{{ 'PayPalAccount'| get_plugin_lang('BuyCoursesPlugin') }}</th>
        </tr>
        </thead>
        <tbody>
        {% for payout in payout_list %}
            <tr>
                <td class="text-center"><a id="{{ payout.sale_id }}" class="saleInfo"
                                                                         data-toggle="modal" data-target="#saleInfo"
                                                                         href="#">{{ payout.reference }}</a></td>
                <td class="text-center">{{ payout.payout_date }}</td>
                <td class="text-end"
                   >{{ payout.currency ~ ' ' ~ payout.commission }}</td>
                <td class="text-end">{{ payout.beneficiary }}</td>
                {% if payout.paypal_account %}
                    <td class="text-end">{{ payout.paypal_account }}</td>
                {% else %}
                    <td class="text-end"
                       >{{ 'NoPayPalAccountDetected'| get_plugin_lang('BuyCoursesPlugin') }}</td>
                {% endif %}
            </tr>
        {% endfor %}
        </tbody>
    </table>
    <div id="saleInfo" class="modal fade" role="dialog">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title">{{ 'SaleInfo'| get_plugin_lang('BuyCoursesPlugin') }}</h4>
                </div>
                <div class="modal-body" id="contentSale">

                </div>
                <div class="modal-footer">
                    <button type="button" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 shadow-sm transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2" data-dismiss="modal">{{ 'Close'|get_lang }}</button>
                </div>
            </div>
        </div>
    </div>

    <div id="reportStats" class="modal fade" role="dialog">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title">{{ 'Stats'| get_plugin_lang('BuyCoursesPlugin') }}</h4>
                </div>
                <div class="modal-body" id="contentStats">

                </div>
                <div class="modal-footer">
                    <button type="button" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-25 bg-white px-4 py-2.5 text-sm font-semibold text-gray-90 shadow-sm transition hover:border-primary-border hover:text-primary focus:outline-none focus:ring-2 focus:ring-primary-border focus:ring-offset-2" data-dismiss="modal">{{ 'Close'|get_lang }}</button>
                </div>
            </div>
        </div>
    </div>
</div>

<div>
    <button id="stats" type="button" class="btn btn-primary fa fa-line-chart" data-toggle="modal"
            data-target="#reportStats"> {{ 'Stats'|get_plugin_lang('BuyCoursesPlugin') }}
    </button>
</div>

<script>
    $(function () {
        $(".saleInfo").click(function () {
            var id = this.id;
            $.ajax({
                data: 'id=' + id,
                url: '{{ url('index') }}plugin/BuyCourses/src/buycourses.ajax.php?{{ { 'a': 'saleInfo' }|url_encode }}',
                type: 'POST',
                success: function (response) {
                    $("#contentSale").html(response);
                }
            });
        });

        $("#stats").click(function () {
            var id = this.id;
            $.ajax({
                data: 'id=' + id,
                url: '{{ url('index') ~ 'plugin/BuyCourses/src/buycourses.ajax.php?' ~  { 'a': 'stats' }|url_encode }}',
                type: 'POST',
                success: function (response) {
                    $("#contentStats").html(response);
                }
            });
        });

    });
</script>
</div>
{% endautoescape %}
