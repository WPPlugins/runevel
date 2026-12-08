/* Progressive enhancement: the complete native POST works without JavaScript. */
(function () {
    'use strict';
    document.querySelectorAll('.runevel-navigation-manager').forEach(function (panel) {
        const status = panel.querySelector('.runevel-navigation-status');
        panel.querySelectorAll('form').forEach(function (form) {
            let submitted = false;
            form.addEventListener('submit', function (event) {
                if (submitted) { event.preventDefault(); return; }
                if (!form.checkValidity()) return;
                submitted = true;
                panel.setAttribute('aria-busy', 'true');
                panel.dataset.runevelNavigationState = 'loading';
                if (status) {
                    status.setAttribute('role', 'status');
                    status.dataset.runevelCopy = 'common.loading';
                    status.textContent = panel.dataset.runevelLoading;
                }
                form.querySelectorAll('button[type="submit"]').forEach(function (button) { button.disabled = true; });
            });
        });
        window.addEventListener('pageshow', function () {
            if (panel.getAttribute('aria-busy') === 'true') window.location.reload();
        });
    });
}());
