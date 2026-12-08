(function () {
    'use strict';
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-language-add]');
        if (!button) return;
        var form = button.closest('form'), rows = form.querySelector('[data-language-rows]');
        if (rows.children.length >= 32) return;
        var row = rows.firstElementChild.cloneNode(true), index = rows.children.length;
        row.querySelectorAll('[name]').forEach(function (input) {
            input.name = input.name.replace(/rows\[\d+\]/, 'rows[' + index + ']');
            input.value = '';
        });
        rows.appendChild(row);
        row.querySelector('select').focus();
    });
    document.addEventListener('change', function (event) {
        if (!event.target.matches('[data-language-object]')) return;
        var option = event.target.selectedOptions[0], row = event.target.closest('.runevel-languages-row');
        row.querySelector('[data-language-url]').value = option ? option.dataset.url || '' : '';
    });
    document.addEventListener('submit', function (event) {
        if (!event.target.matches('.runevel-languages-form')) return;
        var form = event.target, status = form.querySelector('.runevel-languages-loading');
        if (status) status.hidden = false;
        form.setAttribute('aria-busy', 'true');
    });
}());
