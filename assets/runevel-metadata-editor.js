(function () {
    'use strict';

    function readCopy(root) {
        var source = root.querySelector('[data-runevel-metadata-copy]');
        if (!source) { return null; }
        try {
            var copy = JSON.parse(source.textContent);
            return copy && copy.labels && copy.fields && copy.ids ? copy : null;
        } catch (error) { return null; }
    }

    // Server revisions are decimal integers, including values beyond binary64 precision.
    function incrementRevision(value) {
        if (!/^(?:0|[1-9][0-9]*)$/.test(value)) { throw new Error(''); }
        var digits = value.split('');
        var carry = 1;
        for (var index = digits.length - 1; index >= 0 && carry; index -= 1) {
            var digit = digits[index].charCodeAt(0) - 48 + carry;
            digits[index] = String(digit % 10);
            carry = digit === 10 ? 1 : 0;
        }
        if (carry) { digits.unshift('1'); }
        return digits.join('');
    }

    function bindMedia(root) {
        var copy = readCopy(root);
        if (!copy) { return; }
        root.querySelectorAll('[data-runevel-media-select]').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = document.getElementById(button.dataset.runevelMediaSelect || '');
                if (!input || input.disabled || !window.wp || !window.wp.media) { return; }
                var frame = window.wp.media({
                    title: copy.labels.mediaTitle,
                    library: { type: 'image' },
                    button: { text: copy.labels.mediaUse },
                    multiple: false
                });
                frame.on('select', function () {
                    var selected = frame.state().get('selection').first();
                    if (!selected) { return; }
                    input.value = String(selected.get('id'));
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                });
                frame.open();
            });
        });
    }

    document.querySelectorAll('.runevel-metadata').forEach(function (root) {
        bindMedia(root);
        root.querySelectorAll('form').forEach(function (form) {
            form.addEventListener('submit', function () {
                root.dataset.runevelState = 'loading';
                root.querySelectorAll('.runevel-state:not([data-runevel-slot="loading"])').forEach(function (notice) {
                    notice.hidden = true;
                });
                var loading = root.querySelector('[data-runevel-slot="loading"]');
                if (loading) { loading.hidden = false; }
            });
        });
    });

    document.querySelectorAll('.runevel-editor-metadata').forEach(function (root) {
        var copy = readCopy(root);
        if (!copy) { return; }
        bindMedia(root);
        var previewButton = root.querySelector('[data-runevel-meta-action="preview"]');
        var confirmButton = root.querySelector('[data-runevel-meta-action="confirm"]');
        var rollbackButton = root.querySelector('[data-runevel-meta-action="rollback"]');
        var status = root.querySelector('[data-runevel-meta-status]');
        var result = root.querySelector('[data-runevel-meta-result]');
        if (!previewButton || !confirmButton || !rollbackButton || !status || !result || result.tagName !== 'TEXTAREA' || !result.readOnly) {
            return;
        }
        result.value = result.value;
        var token = '';
        var batchId = '';
        var previewBeforeFields = null;
        var rollbackFields = null;
        var busy = false;
        var recoveryRequired = false;
        var editGeneration = {};
        var lockedFields = [];
        var labels = copy.labels;
        var fieldLabels = copy.fields;

        function setBusy(value, lockFields) {
            if (value && lockFields) {
                root.querySelectorAll('[data-runevel-meta-field], [data-runevel-media-select]').forEach(function (field) {
                    lockedFields.push({ field: field, disabled: field.disabled });
                    field.disabled = true;
                });
            } else if (!value) {
                lockedFields.forEach(function (entry) { entry.field.disabled = entry.disabled; });
                lockedFields = [];
            }
            busy = value;
            root.setAttribute('aria-busy', value ? 'true' : 'false');
            previewButton.disabled = value || recoveryRequired;
            confirmButton.disabled = value || recoveryRequired;
            rollbackButton.disabled = value || recoveryRequired;
            if (value) {
                status.textContent = labels.loading;
                status.dataset.runevelCopy = copy.ids.loading;
            }
        }

        function request(action, extra) {
            var body = new FormData();
            body.append('action', 'runevel_seo_metadata_' + action);
            body.append('nonce', root.getAttribute('data-runevel-nonce-' + action) || '');
            Object.keys(extra || {}).forEach(function (key) {
                body.append(key, extra[key]);
            });
            return fetch(root.dataset.runevelAjax || '', {
                method: 'POST', credentials: 'same-origin', body: body,
                headers: { 'Accept': 'application/json' }
            }).then(function (response) {
                return response.json().then(function (payload) {
                    if (!response.ok || !payload.success) {
                        var failure = new Error('');
                        if (payload.data && payload.data.message_id && payload.data.message) {
                            failure.runevelMessage = payload.data.message;
                            failure.runevelCopy = payload.data.message_id;
                        } else if (response.status === 403) {
                            failure.runevelMessage = labels.requestAuth;
                            failure.runevelCopy = copy.ids.requestAuth;
                        }
                        throw failure;
                    }
                    return payload.data;
                });
            });
        }

        function showError(error, fallback) {
            status.textContent = error.runevelMessage || labels[fallback];
            status.dataset.runevelCopy = error.runevelCopy || copy.ids[fallback];
        }

        root.querySelectorAll('[data-runevel-meta-field]').forEach(function (field) {
            field.addEventListener('input', function () {
                editGeneration = {};
                token = '';
                previewBeforeFields = null;
                confirmButton.hidden = true;
                result.value = '';
                result.hidden = true;
                status.textContent = busy ? labels.loading : '';
                if (busy) { status.dataset.runevelCopy = copy.ids.loading; }
                else { delete status.dataset.runevelCopy; }
            });
        });

        previewButton.addEventListener('click', function () {
            if (busy) { return; }
            var extra = {
                kind: 'post', id: root.dataset.runevelMetadataPost || '',
                expected_version: root.dataset.runevelVersion || '0'
            };
            root.querySelectorAll('[data-runevel-meta-field]').forEach(function (field) {
                extra['fields[' + field.dataset.runevelMetaField + ']'] = field.type === 'checkbox'
                    ? (field.checked ? '1' : '') : field.value;
            });
            var requestedGeneration = editGeneration;
            setBusy(true);
            request('preview', extra).then(function (data) {
                if (requestedGeneration !== editGeneration) {
                    status.textContent = '';
                    delete status.dataset.runevelCopy;
                    return;
                }
                token = data.token;
                previewBeforeFields = data.before_fields;
                var before = data.before || {};
                var after = data.after || {};
                result.value = labels.preview + '\n'
                    + ['title', 'description', 'canonical', 'social_title', 'social_description',
                        'social_image_url', 'social_image_alt'].map(function (field) {
                        return fieldLabels[field] + ': ' + (before[field] || '') + ' → ' + (after[field] || '');
                    }).join('\n');
                if (after.canonical_external_warning) {
                    result.value += '\n' + after.canonical_external_warning;
                }
                result.hidden = false;
                confirmButton.hidden = false;
                status.textContent = labels.preview;
                status.dataset.runevelCopy = copy.ids.preview;
            }).catch(function (error) {
                if (requestedGeneration === editGeneration) { showError(error, 'previewError'); }
                else { status.textContent = ''; delete status.dataset.runevelCopy; }
            }).finally(function () { setBusy(false); });
        });

        confirmButton.addEventListener('click', function () {
            if (busy || !token) { return; }
            var confirmedBeforeFields = previewBeforeFields;
            setBusy(true, true);
            request('confirm', { token: token }).then(function (data) {
                batchId = data.batch_id;
                rollbackFields = confirmedBeforeFields;
                token = '';
                previewBeforeFields = null;
                root.dataset.runevelVersion = incrementRevision(root.dataset.runevelVersion || '0');
                confirmButton.hidden = true;
                rollbackButton.hidden = false;
                status.textContent = labels.saved;
                status.dataset.runevelCopy = copy.ids.saved;
            }).catch(function (error) {
                showError(error, 'error');
            }).finally(function () { setBusy(false); });
        });

        rollbackButton.addEventListener('click', function () {
            if (busy || !batchId) { return; }
            setBusy(true, true);
            request('rollback', { batch_id: batchId }).then(function () {
                root.querySelectorAll('[data-runevel-meta-field]').forEach(function (field) {
                    var value = rollbackFields && rollbackFields[field.dataset.runevelMetaField];
                    if (field.type === 'checkbox') {
                        field.checked = Boolean(value);
                    } else {
                        field.value = value === undefined || value === null ? '' : String(value);
                    }
                });
                batchId = '';
                rollbackFields = null;
                token = '';
                previewBeforeFields = null;
                root.dataset.runevelVersion = incrementRevision(root.dataset.runevelVersion || '0');
                confirmButton.hidden = true;
                rollbackButton.hidden = true;
                result.value = '';
                result.hidden = true;
                status.textContent = labels.rolledBack;
                status.dataset.runevelCopy = copy.ids.rolledBack;
            }).catch(function (error) {
                showError(error, 'rollbackError');
                token = '';
                confirmButton.hidden = true;
                recoveryRequired = true;
            }).finally(function () { setBusy(false); });
        });
    });
}());
