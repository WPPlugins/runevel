(function () {
    'use strict';
    document.querySelectorAll('.runevel-media-manager').forEach(function (panel) {
        panel.querySelectorAll('form[method="post"]').forEach(function (form) {
            let submitted = false;
            form.addEventListener('submit', function (event) {
                if (submitted) { event.preventDefault(); return; }
                if (!form.checkValidity()) return;
                submitted = true;
                panel.setAttribute('aria-busy', 'true');
                const status = panel.querySelector('.runevel-media-status');
                if (status) {
                    status.hidden = false;
                    status.setAttribute('role', 'status');
                    status.dataset.runevelSlot = 'loading-status';
                    status.innerHTML = '';
                    const caption = document.createElement('span');
                    caption.dataset.runevelCopy = 'common.loading';
                    caption.textContent = panel.dataset.runevelLoading;
                    status.appendChild(caption);
                }
                form.querySelectorAll('button[type="submit"]').forEach(function (button) { button.disabled = true; });
            });
        });
        const selector = panel.querySelector('[data-runevel-slot="seo-metadata-select_image"]');
        if (selector && window.wp && window.wp.media) {
            selector.addEventListener('click', function (event) {
                event.preventDefault();
                const frame = window.wp.media({ title: panel.dataset.runevelMediaTitle,
                    button: { text: panel.dataset.runevelMediaUse }, library: { type: 'image' }, multiple: false });
                frame.on('select', function () {
                    const image = frame.state().get('selection').first();
                    if (!image) return;
                    const id = image.get('id');
                    if (!Number.isSafeInteger(id) || id < 1) return;
                    selector.form.querySelector('[name="runevel_media_attachment"]').value = String(id);
                    selector.form.submit();
                });
                frame.open();
            });
        }
        window.addEventListener('pageshow', function () {
            if (panel.getAttribute('aria-busy') === 'true') window.location.reload();
        });
    });
}());
