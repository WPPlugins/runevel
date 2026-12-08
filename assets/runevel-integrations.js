(function () {
    'use strict';
    document.querySelectorAll('.runevel-integrations-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.getAttribute('aria-busy') === 'true') { event.preventDefault(); return; }
            form.setAttribute('aria-busy', 'true');
            var status = form.querySelector('[data-runevel-slot="loading-status"]');
            if (status) { status.hidden = false; }
        });
    });
}());
