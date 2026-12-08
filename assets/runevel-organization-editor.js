(function () {
    'use strict';
    document.querySelectorAll('.runevel-organization-editor').forEach(function (pane) {
        var form = pane.querySelector('form input[value="runevel_organization_preview"]')
            || pane.querySelector('form input[value="navira_organization_preview"]');
        form = form && form.form;
        if (form) {
            var kind = form.querySelector('[data-organization-kind]');
            var copy = JSON.parse(form.querySelector('[data-organization-name-copy]').dataset.organizationNameCopy);
            var idCopy = JSON.parse(form.querySelector('[data-organization-id-copy]').dataset.organizationIdCopy);
            function updateKind() {
                var location = kind.value === 'Location';
                var person = kind.value === 'Person';
                form.querySelectorAll('[data-organization-location], [data-organization-person]').forEach(function (group) {
                    var show = group.hasAttribute('data-organization-location') ? location : person;
                    group.hidden = !show;
                    group.querySelectorAll('input, select, textarea').forEach(function (input) { input.disabled = !show; });
                });
                var parent = form.querySelector('[name="entity[organization]"]');
                parent.disabled = kind.value === 'Organization';
                parent.required = location;
                form.querySelector('[name="entity[address]"]').required = location;
                var idSlot = location ? 'branch_id' : 'id';
                var idInput = form.querySelector('#runevel-organization-id');
                var idLabel = idInput.closest('label');
                var idCaption = idLabel.querySelector('[data-runevel-copy]');
                idLabel.dataset.runevelSlot = idSlot + '-field';
                idCaption.dataset.runevelCopy = idCopy[idSlot].key;
                idCaption.textContent = idCopy[idSlot].text;
                idInput.dataset.runevelSlot = idSlot;
                idInput.dataset.runevelCopyAriaLabel = idCopy[idSlot].key;
                idInput.setAttribute('aria-label', idCopy[idSlot].text);
                var input = form.querySelector('#runevel-organization-name');
                var name = input.closest('label');
                var nameSlot = location ? 'branch' : (person ? 'person_name' : 'seo-field-organization');
                name.dataset.runevelSlot = nameSlot + '-field';
                var caption = name.querySelector('[data-runevel-copy]');
                caption.dataset.runevelCopy = copy[kind.value].key;
                caption.textContent = copy[kind.value].text;
                input.dataset.runevelSlot = nameSlot;
                input.setAttribute('aria-label', copy[kind.value].text);
                input.dataset.runevelCopyAriaLabel = copy[kind.value].key;
            }
            kind.addEventListener('change', updateKind);
            updateKind();
            function updateHours(select) {
                var open = select.value === 'open';
                select.closest('[data-organization-hour-row]').querySelectorAll('[data-organization-hour]').forEach(function (input) {
                    input.readOnly = !open;
                    if (!open) { input.value = ''; }
                });
            }
            form.querySelectorAll('[data-organization-hours-state]').forEach(updateHours);
            form.addEventListener('change', function (event) {
                if (event.target.matches('[data-organization-hours-state]')) { updateHours(event.target); }
            });
            var special = form.querySelector('[data-special-hours-editor]');
            if (special) {
                var periods = special.querySelector('[data-special-hours-list]');
                var add = special.querySelector('[data-special-hours-add]');
                function updatePeriodLimit() { add.disabled = periods.children.length >= Number(add.dataset.limit); }
                updatePeriodLimit();
                add.addEventListener('click', function () {
                    var row = special.querySelector('template').content.firstElementChild.cloneNode(true);
                    var index = Number(periods.dataset.nextIndex);
                    periods.dataset.nextIndex = String(index + 1);
                    row.querySelectorAll('[name]').forEach(function (input) {
                        input.name = input.name.replace('__period__', String(index));
                    });
                    periods.appendChild(row);
                    updateHours(row.querySelector('[data-organization-hours-state]'));
                    updatePeriodLimit();
                    row.querySelector('input[type=date]').focus();
                });
                periods.addEventListener('click', function (event) {
                    var remove = event.target.closest('[data-special-hours-remove]');
                    if (remove) {
                        remove.closest('[data-special-hours-period]').remove();
                        updatePeriodLimit();
                        add.focus();
                    }
                });
            }
        }
        pane.querySelectorAll('.runevel-organization-form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (!form.checkValidity()) { return; }
                if (form.dataset.submitting === '1') { event.preventDefault(); return; }
                form.dataset.submitting = '1';
                form.setAttribute('aria-busy', 'true');
                form.querySelector('.runevel-organization-loading').hidden = false;
                form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                    button.setAttribute('aria-disabled', 'true');
                });
            });
        });
    });
}());
