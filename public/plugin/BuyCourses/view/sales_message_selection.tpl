{# Only checkboxes rendered on the current report page are selected. #}
<form method="post" id="buycourses-sales-message-form" class="mt-4 flex flex-wrap items-center gap-3">
    <input type="hidden" name="buycourses_admin_sec_token" value="{{ admin_token|e('html_attr') }}">
    <input type="hidden" name="buycourses_message_sale_ids" value="">
    <label class="inline-flex items-center gap-2 text-sm">
        <input type="checkbox" id="buycourses-select-sales" name="select_sales" class="rounded border-gray-25">
        {{ 'Select all'|get_lang|e }}
    </label>
    <button type="submit" id="buycourses-compose-message" disabled
            class="inline-flex items-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
        <em class="mdi mdi-email-outline" aria-hidden="true"></em>
        {{ 'Send message'|get_lang|e }}
    </button>
    <span id="buycourses-selected-count" class="text-sm text-gray-50" aria-live="polite">0</span>
</form>
<script>
    $(function () {
        const form = document.getElementById('buycourses-sales-message-form');
        const table = document.getElementById('{{ sales_message_table|e('js') }}');
        const selectAll = document.getElementById('buycourses-select-sales');
        const button = document.getElementById('buycourses-compose-message');
        const count = document.getElementById('buycourses-selected-count');
        const selection = form.elements.buycourses_message_sale_ids;
        const choices = () => Array.from(table.querySelectorAll('.buycourses-sale-choice'));
        const update = () => {
            const rows = choices();
            const checked = rows.filter((row) => row.checked);
            selectAll.disabled = rows.length === 0;
            selectAll.checked = rows.length > 0 && checked.length === rows.length;
            selectAll.indeterminate = checked.length > 0 && checked.length < rows.length;
            button.disabled = checked.length === 0 || checked.length > 100;
            count.textContent = String(checked.length);
            selection.value = checked.map((row) => row.value).join(',');
        };
        selectAll.addEventListener('change', () => {
            choices().forEach((row) => { row.checked = selectAll.checked; });
            update();
        });
        table.addEventListener('change', (event) => {
            if (event.target.matches('.buycourses-sale-choice')) {
                update();
            }
        });
        form.addEventListener('submit', (event) => {
            update();
            if (button.disabled) {
                event.preventDefault();
            }
        });
        // jqGrid replaces rows when sorting or paging. Never carry a hidden selection forward.
        new MutationObserver(update).observe(table, {childList: true, subtree: true});
        update();
    });
</script>
