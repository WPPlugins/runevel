(function () {
    'use strict';

    function primeLiteralValues(scope) {
        if (!scope) { return; }
        scope.querySelectorAll('textarea.runevel-literal-copy[readonly]').forEach(function (field) {
            field.value = field.value;
        });
    }



    function restoreLegacySection() {
        var match = /^#navira-([a-z0-9_-]+)$/.exec(window.location.hash);
        if (!match || document.getElementById(match[0].slice(1))) { return; }
        var target = document.getElementById('runevel-' + match[1]);
        if (target && target.closest('#runevel-app')) { target.scrollIntoView(); }
    }
    restoreLegacySection();
    window.addEventListener('hashchange', restoreLegacySection);

    document.querySelectorAll('[data-runevel-link-pane]').forEach(function (pane) {
        var root = pane.closest('#runevel-app') || pane;
        root.addEventListener('submit', function (event) {
            var form = event.target;
            if (pane.dataset.runevelWriteUnconfirmed === 'true'
                && form instanceof HTMLFormElement && form.method === 'post') {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }, true);
        var copy = JSON.parse(pane.dataset.runevelCopyJson);
        var status = pane.querySelector('[data-runevel-link-status]');
        var graphForm = pane.querySelector('[data-runevel-graph-filter]');
        if (graphForm) {
            var graphDirection = graphForm.elements.namedItem('graph_direction');
            graphDirection.addEventListener('change', function () {
                ['graph_nofollow', 'graph_http'].forEach(function (name) {
                    var field = graphForm.elements.namedItem(name);
                    if (field) { field.disabled = graphDirection.value === 'orphan'; }
                });
            });
        }
        var graphFieldCopy = {
            graph_url: 'seo.graph.material_url',
            graph_direction: 'seo.graph.direction',
            graph_nofollow: 'seo.graph.nofollow_attribute',
            graph_http: 'seo.graph.http_status'
        };
        var serial = 0;
        var message = function (text, key, isError) {
            if (status.dataset.runevelSlot === 'validation-error-status') {
                status.removeAttribute('data-runevel-slot');
                var errorIds = [status.id];
                pane.querySelectorAll('[data-runevel-link-field-error]').forEach(function (error) {
                    errorIds.push(error.id);
                    error.remove();
                });
                pane.querySelectorAll('[data-runevel-graph-filter]').forEach(function (form) {
                    form.classList.remove('runevel-link-validation');
                });
                pane.querySelectorAll('[aria-describedby]').forEach(function (field) {
                    var ids = field.getAttribute('aria-describedby').split(/\s+/);
                    if (!ids.some(function (id) { return errorIds.indexOf(id) !== -1; })) { return; }
                    ids = ids.filter(function (id) { return errorIds.indexOf(id) === -1; });
                    if (ids.length) { field.setAttribute('aria-describedby', ids.join(' ')); }
                    else { field.removeAttribute('aria-describedby'); }
                    field.removeAttribute('aria-invalid');
                });
            }
            status.setAttribute('role', isError ? 'alert' : 'status');
            status.setAttribute('aria-live', isError ? 'assertive' : 'polite');
            status.textContent = text;
            status.dataset.runevelCopy = key;
        };
        pane.addEventListener('submit', async function (event) {
            var form = event.target;
            var read = form.matches('[data-runevel-graph-filter]');
            if (!read && !form.matches('[data-runevel-link-write]')) { return; }
            event.preventDefault();
            if (pane.dataset.runevelWritePending === 'true') { return; }
            if (!read && pane.dataset.runevelWriteUnconfirmed === 'true') { return; }
            if (!read) { pane.dataset.runevelWritePending = 'true'; }
            var current = ++serial;
            var data = new FormData(form);
            var graphWrite = !read && ['exclude', 'probe'].indexOf(data.get('operation')) !== -1;
            var refreshGraph = false;
            var result = read ? pane.querySelector('[data-runevel-graph-result]') : (graphWrite ? null : pane.querySelector('[data-runevel-link-set-result]'));
            var buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
            buttons.forEach(function (button) { button.disabled = true; });
            pane.setAttribute('aria-busy', 'true');
            message(copy.loading, 'common.loading');
            if (read) {
                data.set('action', 'runevel_link_graph');
                data.set('_ajax_nonce', pane.dataset.runevelReadNonce);
            }
            try {
                var response = await fetch(pane.dataset.runevelAjax, {method: 'POST', credentials: 'same-origin', body: data});
                var value = await response.json();
                if (current !== serial) { return; }
                if (!response.ok || !value.success) {
                    if (!read && response.status >= 500) {
                        pane.dataset.runevelWriteUnconfirmed = 'true';
                        message(window.RunevelText('error.recovery_pending'), 'error.recovery_pending', true);
                        return;
                    }
                    var reason = value.data && value.data.reason;
                    var key = ({span_changed: 'seo.graph.span_changed', duplicate: 'seo.graph.duplicate', target_unavailable: 'seo.graph.target_unavailable'})[reason];
                    if (read && value.data && value.data.validation === true) {
                        message(value.data.message, 'seo.reason.field', true);
                        status.dataset.runevelSlot = 'validation-error-status';
                        status.removeAttribute('data-runevel-copy');
                        var validationText = document.createElement('span');
                        validationText.dataset.runevelCopy = 'seo.reason.field';
                        validationText.textContent = value.data.message;
                        status.textContent = '';
                        status.appendChild(validationText);
                        var fieldKey = Object.prototype.hasOwnProperty.call(graphFieldCopy, value.data.field) ? graphFieldCopy[value.data.field] : null;
                        var field = fieldKey ? form.elements.namedItem(value.data.field) : null;
                        if (field) {
                            var inlineError = document.createElement('span');
                            inlineError.id = field.id + '-error';
                            inlineError.dataset.runevelLinkFieldError = '';
                            inlineError.dataset.runevelCopy = 'seo.reason.field';
                            inlineError.textContent = value.data.message;
                            field.insertAdjacentElement('afterend', inlineError);
                            form.classList.add('runevel-link-validation');
                            var summaryLink = document.createElement('a');
                            summaryLink.href = '#' + field.id;
                            summaryLink.textContent = field.getAttribute('aria-label');
                            summaryLink.dataset.runevelCopy = fieldKey;
                            status.appendChild(document.createTextNode(' '));
                            status.appendChild(summaryLink);
                            field.setAttribute('aria-invalid', 'true');
                            var ids = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
                            if (ids.indexOf(inlineError.id) === -1) { ids.push(inlineError.id); }
                            field.setAttribute('aria-describedby', ids.join(' '));
                            field.focus();
                        }
                        return;
                    }
                    message(value.data && value.data.message || copy.error, key || (response.status === 409 ? 'seo.state.conflict' : (read ? 'error.read_unavailable' : 'seo.reason.field')), true);
                    return;
                }
                if (result) {
                    result.innerHTML = value.data.html;
                    primeLiteralValues(result);
                    if (data.get('operation') === 'preview_nofollow') {
                        var previewHeading = result.querySelector('h3');
                        if (previewHeading) {
                            previewHeading.setAttribute('tabindex', '-1');
                            previewHeading.focus();
                        }
                    }
                }
                refreshGraph = graphWrite || value.data.refresh_graph === true;
                if (read) {
                    root.dispatchEvent(new Event('runevel:graph-updated'));
                    var httpOptions = form.querySelector('#runevel-graph-http optgroup');
                    if (httpOptions && Array.isArray(value.data.http_codes)) {
                        value.data.http_codes.forEach(function (code) {
                            if (!Number.isInteger(code) || code < 200 || code > 599) { return; }
                            var options = Array.from(httpOptions.querySelectorAll('option'));
                            if (options.some(function (option) { return Number(option.value) === code; })) { return; }
                            var next = options.find(function (option) { return Number(option.value) > code; });
                            httpOptions.insertBefore(new Option(String(code), String(code)), next || null);
                        });
                    }
                    if (pane.dataset.runevelWriteUnconfirmed === 'true') {
                        message(window.RunevelText('error.recovery_pending'), 'error.recovery_pending', true);
                    } else {
                        status.textContent = '';
                        status.removeAttribute('data-runevel-copy');
                    }
                } else {
                    message(value.data.message, data.get('operation') === 'rollback' ? 'decision.rolled_back' : 'common.saved');
                    if (value.data.set_id) {
                        var url = new URL(window.location.href);
                        url.searchParams.set('link_set', value.data.set_id);
                        url.hash = 'graph';
                        window.history.replaceState(null, '', url);
                        var contextFilter = document.querySelector('#runevel-app form[data-runevel-links-filter]');
                        if (contextFilter) {
                            var selectedSet = contextFilter.querySelector('input[name="link_set"]');
                            if (!selectedSet) {
                                selectedSet = document.createElement('input');
                                selectedSet.type = 'hidden';
                                selectedSet.name = 'link_set';
                                contextFilter.appendChild(selectedSet);
                            }
                            selectedSet.value = value.data.set_id;
                        }
                    }
                }
            } catch (error) {
                if (current === serial) {
                    if (read) { message(copy.error, 'error.read_unavailable', true); }
                    else {
                        pane.dataset.runevelWriteUnconfirmed = 'true';
                        message(window.RunevelText('error.recovery_pending'), 'error.recovery_pending', true);
                    }
                }
            } finally {
                if (!read) { delete pane.dataset.runevelWritePending; }
                buttons.forEach(function (button) { button.disabled = !read && pane.dataset.runevelWriteUnconfirmed === 'true'; });
                if (pane.dataset.runevelWriteUnconfirmed === 'true') {
                    root.querySelectorAll('form').forEach(function (writeForm) {
                        if (writeForm.method !== 'post') { return; }
                        Array.from(writeForm.elements).forEach(function (control) {
                            if (control.type === 'submit') { control.disabled = true; }
                        });
                    });
                }
                if (current === serial) { pane.removeAttribute('aria-busy'); }
                if (refreshGraph) { pane.querySelector('[data-runevel-graph-filter]').requestSubmit(); }
            }
        });
    });

    document.querySelectorAll('[data-runevel-scope-kind]').forEach(function (scope) {
        var form = scope.closest('form');
        var ordinary = form.querySelector('[data-runevel-scope-ordinary]');
        var archive = form.querySelector('[data-runevel-scope-archive]');
        if (!ordinary || !archive) { return; }
        var update = function () {
            var isArchive = scope.value === 'archive';
            ordinary.hidden = isArchive;
            archive.hidden = !isArchive;
            ordinary.querySelector('input').disabled = isArchive;
            archive.querySelector('select').disabled = !isArchive;
            ordinary.querySelector('input').readOnly = scope.value === 'site';
            if (scope.value === 'site') { ordinary.querySelector('input').value = '0'; }
        };
        scope.addEventListener('change', update);
        update();
    });
    document.querySelectorAll('[data-runevel-policy-number]').forEach(function (root) {
        var inherit = root.querySelector('[data-runevel-number-inherit]');
        var input = root.querySelector('input[type="number"]');
        if (!inherit || !input) { return; }
        var update = function () { input.disabled = inherit.disabled || inherit.checked; };
        inherit.addEventListener('change', update);
        update();
    });

    var i18n = window.RunevelI18n || {};
    var messages = i18n.messages || {};
    var emergency = i18n.emergency || 'Не удалось загрузить язык интерфейса. Обновите страницу.';
    window.RunevelText = function (messageId, params) {
        var value = messages[messageId];
        params = params || {};
        if (Array.isArray(value)) {
            if (!Number.isSafeInteger(params.count) || typeof Intl.PluralRules !== 'function') { return emergency; }
            try {
                var category = new Intl.PluralRules((i18n.locale || 'ru_RU').replace(/_/g, '-')).select(params.count);
                var index = (i18n.plural_categories || []).indexOf(category);
                value = value[index < 0 ? value.length - 1 : index];
            } catch (error) { return emergency; }
        }
        if (typeof value !== 'string' || !value) { return emergency; }
        var declared = (i18n.params || {})[messageId] || [];
        declared.forEach(function (key) {
            if (Object.prototype.hasOwnProperty.call(params, key) && (typeof params[key] === 'string' || typeof params[key] === 'number')) {
                value = value.split('{' + key + '}').join(String(params[key]));
            }
        });
        return value;
    };
    var text = window.RunevelText;

    document.addEventListener('DOMContentLoaded', function () {
        var app = document.getElementById('runevel-app') || document.querySelector('.runevel-wizard[data-runevel="app"]');
        document.querySelectorAll('[data-runevel-news-terms]').forEach(function (root) {
            var search = root.querySelector('[data-runevel-news-term-search]');
            var input = search.querySelector('input');
            var labels = root.querySelectorAll('[data-runevel-news-term]');
            search.hidden = false;
            input.addEventListener('input', function () {
                var query = input.value.trim().toLocaleLowerCase();
                labels.forEach(function (label) {
                    label.hidden = !label.querySelector('input').checked && !label.textContent.toLocaleLowerCase().includes(query);
                });
            });
        });
        if (!app) {
            return;
        }

        app.addEventListener('focusin', function (event) {
            var control = event.target;
            if (!(control instanceof Element)) { return; }
            requestAnimationFrame(function () {
                var keyboardFocus = control.matches(':focus-visible') || (control.matches('input[type="date"]') && control.matches(':focus-within'));
                if (document.activeElement !== control || !keyboardFocus || control.closest('dialog[open]')) { return; }
                var visual = control.matches('input[type="file"]') && getComputedStyle(control).opacity === '0' ? control.closest('.runevel-file-picker') : control;
                if (!visual) { return; }
                var rect = visual.getBoundingClientRect();
                if (!rect.width || !rect.height) { return; }
                var style = getComputedStyle(visual);
                var extent = Math.max(0, parseFloat(style.outlineOffset) || 0) + (parseFloat(style.outlineWidth) || 0);
                var top = 8;
                var bottom = window.innerHeight - 8;
                var toolbar = document.getElementById('wpadminbar');
                if (toolbar) {
                    var toolbarRect = toolbar.getBoundingClientRect();
                    var position = getComputedStyle(toolbar).position;
                    if ((position === 'fixed' || position === 'sticky') && toolbarRect.height && toolbarRect.bottom > 0 && toolbarRect.left < rect.right && toolbarRect.right > rect.left) {
                        top = Math.max(top, toolbarRect.bottom + 8);
                    }
                }
                var delta = 0;
                if (rect.top - extent < top) {
                    delta = rect.top - extent - top;
                } else if (rect.bottom + extent > bottom && rect.height + 2 * extent <= bottom - top) {
                    delta = rect.bottom + extent - bottom;
                }
                if (delta) { window.scrollBy({top: delta, left: 0, behavior: 'instant'}); }
            });
        });

        var enableKeyboardLinks = function (root) {
            var links = root.matches && root.matches('a[href]:not([tabindex])') ? [root] : [];
            links = links.concat(Array.prototype.slice.call(root.querySelectorAll('a[href]:not([tabindex])')));
            links.forEach(function (link) { link.setAttribute('tabindex', '0'); });
        };
        var controlSerial = 0;
        var associateLabels = function () {
            var seen = Object.create(null);
            Array.prototype.forEach.call(app.querySelectorAll('[id], input, select, textarea'), function (control) {
                var labels = Array.prototype.slice.call(control.labels || []);
                var id = control.id;
                var duplicate = id && (seen[id] || document.getElementById(id) !== control);
                var needsLabel = control.matches('input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="reset"]), select, textarea');
                if (duplicate || (!id && needsLabel && labels.length)) {
                    do { id = 'runevel-control-' + (++controlSerial); } while (document.getElementById(id));
                    control.id = id;
                }
                if (id) { seen[id] = true; }
                if (needsLabel && id) {
                    labels.forEach(function (label) {
                        if (app.contains(label)) { label.htmlFor = id; }
                    });
                }
            });
        };
        var associateTables = function () {
            Array.prototype.forEach.call(app.querySelectorAll('table'), function (table) {
                if (!table.caption) {
                    var before = table;
                    var heading = null;
                    while (before && app.contains(before) && !heading) {
                        var previous = before.previousElementSibling;
                        while (previous && !heading) {
                            if (previous.matches('h2,h3')) { heading = previous; }
                            else {
                                var headings = previous.querySelectorAll('h2,h3');
                                heading = headings[headings.length - 1] || null;
                            }
                            previous = previous.previousElementSibling;
                        }
                        before = before.parentElement;
                    }
                    if (heading) {
                        var caption = document.createElement('caption');
                        caption.className = 'screen-reader-text';
                        caption.textContent = heading.textContent.trim();
                        var copy = heading.matches('[data-runevel-copy]') ? heading : heading.querySelector('[data-runevel-copy]');
                        if (copy && copy.textContent.trim() === caption.textContent) { caption.setAttribute('data-runevel-copy', copy.getAttribute('data-runevel-copy')); }
                        table.insertBefore(caption, table.firstChild);
                    }
                }
                Array.prototype.forEach.call(table.querySelectorAll('thead th:not([scope])'), function (header) {
                    header.scope = header.colSpan > 1 ? 'colgroup' : 'col';
                });
            });
        };
        enableKeyboardLinks(app);
        associateLabels();
        associateTables();
        new MutationObserver(function (records) {
            records.forEach(function (record) {
                Array.prototype.forEach.call(record.addedNodes, function (node) {
                    if (node.nodeType === 1) { enableKeyboardLinks(node); associateLabels(); associateTables(); }
                });
            });
        }).observe(app, {childList: true, subtree: true});

        var panel = app.querySelector('#runevel-panel');
        var loading = panel && panel.querySelector('[data-runevel-slot="loading"]');
        var migrationSection = panel && panel.querySelector('[data-runevel-section="migration"]');
        var migrationLoading = migrationSection && migrationSection.querySelector('[data-runevel-slot="loading"]');
        var migrationStatus = migrationSection && migrationSection.querySelector('[data-runevel-slot="migration-status"]');
        var migrationState = migrationSection && migrationSection.getAttribute('data-runevel-state');
        var seoOwnerSection = panel && panel.querySelector('[data-runevel-section="seo-owner"]');
        var seoOwnerLoading = seoOwnerSection && seoOwnerSection.querySelector('[data-runevel-slot="loading"]');
        var seoOwnerActionStatus = seoOwnerSection && seoOwnerSection.querySelector('[data-runevel-slot="action-status"]');
        var seoOwnerNotices = seoOwnerSection && seoOwnerSection.querySelectorAll('[data-runevel-slot="owner-status"]');
        var seoOwnerState = seoOwnerSection && seoOwnerSection.getAttribute('data-runevel-state');
        var seoOwnerInlineStatus = false;
        var indexingSection = panel && panel.querySelector('[data-runevel-section="indexing"]');
        var indexingLoading = indexingSection && indexingSection.querySelector('[data-runevel-slot="loading"]');
        var indexingNotices = indexingSection && indexingSection.querySelectorAll('.runevel-state:not([data-runevel-slot="loading"])');
        var indexingState = indexingSection && indexingSection.getAttribute('data-runevel-state');
        var showLoading = function () {
            if (!loading) {
                return;
            }
            loading.hidden = false;
            if (migrationLoading) {
                migrationLoading.hidden = false;
                migrationSection.setAttribute('data-runevel-state', 'loading');
                if (migrationStatus) {
                    migrationStatus.hidden = true;
                }
            }
            panel.setAttribute('aria-busy', 'true');
            app.setAttribute('data-runevel-state', 'loading');
        };
        var hideLoading = function () {
            if (!loading) {
                return;
            }
            loading.hidden = true;
            if (migrationLoading) {
                migrationLoading.hidden = true;
                migrationSection.setAttribute('data-runevel-state', migrationState);
                if (migrationStatus) {
                    migrationStatus.hidden = false;
                }
            }
            if (seoOwnerLoading) {
                seoOwnerLoading.hidden = true;
                seoOwnerSection.setAttribute('data-runevel-state', seoOwnerState);
                if (seoOwnerActionStatus) {
                    seoOwnerActionStatus.hidden = !seoOwnerInlineStatus;
                }
                Array.prototype.forEach.call(seoOwnerNotices, function (notice) {
                    notice.hidden = seoOwnerInlineStatus;
                });
                Array.prototype.forEach.call(seoOwnerSection.querySelectorAll('button[type="submit"]'), function (button) {
                    button.disabled = seoOwnerState === 'readonly' || seoOwnerState === 'recovery_pending';
                });
            }
            if (indexingSection) {
                indexingSection.setAttribute('data-runevel-state', indexingState);
                if (indexingLoading) {
                    indexingLoading.hidden = true;
                }
                Array.prototype.forEach.call(indexingNotices, function (notice) {
                    notice.hidden = false;
                });
            }
            panel.removeAttribute('aria-busy');
            app.removeAttribute('data-runevel-state');
        };
        window.addEventListener('pageshow', hideLoading);
        if (indexingSection) {
            indexingSection.addEventListener('submit', function (event) {
                if (!(event.target instanceof HTMLFormElement)
                    || !event.target.hasAttribute('data-runevel-indexing-form')) {
                    return;
                }
                indexingSection.setAttribute('data-runevel-state', 'loading');
                Array.prototype.forEach.call(indexingNotices, function (notice) {
                    notice.hidden = true;
                });
                if (indexingLoading) {
                    indexingLoading.hidden = false;
                }
                if (panel) {
                    panel.setAttribute('aria-busy', 'true');
                }
            });
        }
        if (seoOwnerSection) {
            seoOwnerSection.addEventListener('submit', async function (event) {
                if (event.defaultPrevented || !(event.target instanceof HTMLFormElement)) {
                    return;
                }
                event.preventDefault();
                if (seoOwnerSection.getAttribute('data-runevel-state') === 'loading'
                    || seoOwnerSection.getAttribute('data-runevel-state') === 'readonly'
                    || seoOwnerSection.getAttribute('data-runevel-state') === 'recovery_pending') {
                    return;
                }
                var form = event.target;
                var button = form.querySelector('button[type="submit"]');
                if (button) {
                    button.disabled = true;
                }
                if (seoOwnerLoading) {
                    seoOwnerLoading.hidden = false;
                }
                if (seoOwnerActionStatus) {
                    seoOwnerActionStatus.hidden = true;
                }
                Array.prototype.forEach.call(seoOwnerNotices, function (notice) {
                    notice.hidden = true;
                });
                seoOwnerSection.setAttribute('data-runevel-state', 'loading');
                panel.setAttribute('aria-busy', 'true');
                app.setAttribute('data-runevel-state', 'loading');
                var state = 'recovery_pending';
                var messageId = 'error.recovery_pending';
                try {
                    var response = await fetch(form.getAttribute('action'), {
                        method: 'POST', body: new FormData(form), credentials: 'same-origin', redirect: 'follow'
                    });
                    var destination = new URL(response.url);
                    if (response.ok && response.redirected && destination.origin === window.location.origin
                        && destination.pathname.endsWith('/wp-admin/admin.php')
                        && ['runevel', 'navira'].indexOf(destination.searchParams.get('page')) !== -1
                        && destination.searchParams.get('view') === 'settings') {
                        await response.text();
                        window.location.assign(destination.href);
                        return;
                    }
                    var errorCode = response.headers.get('X-Runevel-Error-Code') || response.headers.get('X-Navira-Error-Code') || '';
                    if (response.status === 409) {
                        state = 'conflict';
                        messageId = errorCode === 'navira_seo_owner_conflict'
                            ? 'seo.error.ownership' : 'seo.state.conflict';
                        if (errorCode === 'navira_sitemap_not_ready') {
                            state = 'empty';
                            messageId = 'seo.state.loading';
                        } else if (errorCode === 'navira_sitemap_private') {
                            state = 'empty';
                            messageId = 'signal.meta_noindex';
                        }
                    } else if (response.status === 403 && errorCode === 'navira_seo_owner_forbidden') {
                        state = 'readonly';
                        messageId = 'seo.state.readonly';
                    } else if (response.status === 503 && errorCode === 'navira_seo_owner_read') {
                        state = 'conflict';
                        messageId = 'error.read_unavailable';
                    }
                } catch (error) {
                    state = 'recovery_pending';
                }
                seoOwnerState = state;
                seoOwnerInlineStatus = true;
                seoOwnerSection.setAttribute('data-runevel-state', state);
                if (seoOwnerLoading) {
                    seoOwnerLoading.hidden = true;
                }
                if (seoOwnerActionStatus) {
                    seoOwnerActionStatus.setAttribute('data-runevel-copy', messageId);
                    seoOwnerActionStatus.textContent = text(messageId);
                    seoOwnerActionStatus.hidden = false;
                }
                Array.prototype.forEach.call(seoOwnerSection.querySelectorAll('button[type="submit"]'), function (submitButton) {
                    submitButton.disabled = state === 'readonly' || state === 'recovery_pending';
                });
                panel.removeAttribute('aria-busy');
                app.removeAttribute('data-runevel-state');
            });
        }
        app.addEventListener('click', function (event) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || !(event.target instanceof Element)) {
                return;
            }
            var link = event.target.closest('a[href]');
            if (!link || !app.contains(link) || link.hasAttribute('download') || (link.target && link.target !== '_self')) {
                return;
            }
            var destination;
            try {
                destination = new URL(link.href, window.location.href);
            } catch (error) {
                return;
            }
            if (destination.origin !== window.location.origin || !destination.pathname.endsWith('/wp-admin/admin.php') || ['runevel', 'navira'].indexOf(destination.searchParams.get('page')) === -1) {
                return;
            }
            if (destination.hash && destination.pathname === window.location.pathname && destination.search === window.location.search) {
                return;
            }
            showLoading();
        });

        var sectionSelect = app.querySelector('[data-runevel-section-select]');
        if (sectionSelect) {
            sectionSelect.addEventListener('change', function () {
                if (sectionSelect.value) {
                    showLoading();
                    window.location.assign(sectionSelect.value);
                }
            });
        }

        var liveSearch = app.querySelector('[data-runevel-live-search]');
        var searchAll = app.querySelector('[data-runevel-search-all]');
        var searchReset = app.querySelector('[data-runevel-search-reset]');
        var filterEmpty = app.querySelector('[data-runevel-filter-empty]');
        var resultsContent = app.querySelector('[data-runevel-results-content]');
        if (liveSearch) {
            var filterVisibleRows = function () {
                var needle = liveSearch.value.trim().toLocaleLowerCase();
                var rows = app.querySelectorAll('.runevel-panel table tbody tr:not(.runevel-table-empty-row), .runevel-panel .runevel-card');
                var matches = 0;
                Array.prototype.forEach.call(rows, function (row) {
                    row.hidden = needle !== '' && row.textContent.toLocaleLowerCase().indexOf(needle) === -1;
                    if (!row.hidden) {
                        matches += 1;
                    }
                });
                var noMatches = needle !== '' && rows.length !== 0 && matches === 0;
                if (filterEmpty) {
                    filterEmpty.hidden = !noMatches;
                }
                if (resultsContent) {
                    var hasAlert = resultsContent.querySelector('[role="alert"], .notice-error, .notice-warning');
                    resultsContent.hidden = noMatches && !hasAlert;
                }
            };
            var resetSearch = function () {
                liveSearch.value = '';
                filterVisibleRows();
                liveSearch.focus();
            };
            liveSearch.addEventListener('input', filterVisibleRows);
            app.addEventListener('runevel:graph-updated', filterVisibleRows);
            if (searchAll) {
                searchAll.addEventListener('click', resetSearch);
            }
            if (searchReset) {
                searchReset.addEventListener('click', resetSearch);
            }
        }

        var menuToggle = app.querySelector('.runevel-section-menu-toggle');
        var mobileMenu = app.querySelector('.runevel-section-menu--mobile');
        var menuClose = app.querySelector('.runevel-section-menu-close');
        if (menuToggle && mobileMenu) {
            var closeMenu = function () {
                menuToggle.setAttribute('aria-expanded', 'false');
                mobileMenu.hidden = true;
            };
            menuToggle.addEventListener('click', function () {
                var expanded = menuToggle.getAttribute('aria-expanded') === 'true';
                menuToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
                mobileMenu.hidden = expanded;
            });
            if (menuClose) {
                menuClose.addEventListener('click', function () {
                    closeMenu();
                    menuToggle.focus();
                });
            }
            app.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && menuToggle.getAttribute('aria-expanded') === 'true') {
                    closeMenu();
                    menuToggle.focus();
                }
            });
        }

        Array.prototype.forEach.call(app.querySelectorAll('[data-runevel-dialog-open]'), function (trigger) {
            var dialog = document.getElementById(trigger.getAttribute('data-runevel-dialog-open'));
            if (!dialog || dialog.tagName !== 'DIALOG') {
                return;
            }
            var returnFocus = null;
            trigger.addEventListener('click', function () {
                returnFocus = trigger;
                if (!dialog.open) {
                    dialog.showModal();
                }
                var firstInput = dialog.querySelector('input:not([type="hidden"]),button:not([disabled])');
                if (firstInput) {
                    firstInput.focus();
                }
            });
            Array.prototype.forEach.call(dialog.querySelectorAll('[data-runevel-dialog-close]'), function (button) {
                button.addEventListener('click', function () {
                    if (dialog.open) {
                        dialog.close('cancel');
                    }
                });
            });
            dialog.addEventListener('keydown', function (event) {
                if (event.key !== 'Tab' || !dialog.open || event.ctrlKey || event.metaKey || event.altKey) { return; }
                var controls = Array.prototype.filter.call(dialog.querySelectorAll('a[href], button, input:not([type="hidden"]), select, textarea, [tabindex]'), function (control) {
                    return control.tabIndex >= 0 && !control.matches(':disabled') && control.getClientRects().length && getComputedStyle(control).visibility !== 'hidden';
                });
                var first = controls[0];
                var last = controls[controls.length - 1];
                if (!first) { return; }
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            });
            dialog.addEventListener('close', function () {
                if (returnFocus && document.contains(returnFocus)) {
                    returnFocus.focus();
                }
                returnFocus = null;
            });
        });

        Array.prototype.forEach.call(app.querySelectorAll('[data-runevel-confirmation-form]'), function (form) {
            var input = form.querySelector('input[name="confirmation"]');
            var submit = form.querySelector('[data-runevel-confirm-submit]');
            var expected = form.getAttribute('data-runevel-confirmation-word') || text('confirmation.purge_word');
            if (!input || !submit) {
                return;
            }
            var sync = function () {
                submit.disabled = input.value !== expected;
            };
            input.addEventListener('input', sync);
            form.addEventListener('submit', function (event) {
                if (input.value !== expected) {
                    event.preventDefault();
                    input.focus();
                }
            });
            sync();
        });

        Array.prototype.forEach.call(app.querySelectorAll('.runevel-preview-toggle'), function (button) {
            button.addEventListener('click', function () {
                var preview = document.getElementById(button.getAttribute('aria-controls'));
                if (!preview) {
                    return;
                }
                var expanded = button.getAttribute('aria-expanded') === 'true';
                button.setAttribute('aria-expanded', expanded ? 'false' : 'true');
                preview.hidden = expanded;
            });
        });

        Array.prototype.forEach.call(app.querySelectorAll('.runevel-file-control input[type="file"]'), function (input) {
            var filename = input.closest('.runevel-file-control').querySelector('.runevel-file-name');
            if (!filename) {
                return;
            }
            var syncFilename = function () {
                var file = input.files && input.files[0];
                filename.textContent = file ? file.name : text('common.none');
                if (file) {
                    filename.removeAttribute('data-runevel-copy');
                } else {
                    filename.setAttribute('data-runevel-copy', 'common.none');
                }
            };
            input.addEventListener('change', syncFilename);
            syncFilename();
        });

        Array.prototype.forEach.call(app.querySelectorAll('.runevel-navigation-field select'), function (select) {
            // Keep the native control and its options; wrap only its selected display text.
            var wrap = document.createElement('span');
            var display = document.createElement('span');
            wrap.className = 'runevel-select-wrap';
            display.className = 'runevel-select-display';
            display.setAttribute('aria-hidden', 'true');
            select.parentNode.insertBefore(wrap, select);
            wrap.appendChild(select);
            wrap.appendChild(display);
            var syncSelection = function () {
                var option = select.options[select.selectedIndex];
                display.textContent = option ? option.textContent : '';
            };
            select.addEventListener('change', syncSelection);
            if (select.form) {
                select.form.addEventListener('reset', function () {
                    window.requestAnimationFrame(syncSelection);
                });
            }
            syncSelection();
        });

        Array.prototype.forEach.call(app.querySelectorAll('.runevel-table-wrap table'), function (table) {
            var headers = Array.prototype.map.call(table.querySelectorAll('thead tr:last-child th'), function (header) {
                return header.textContent.trim();
            });
            table.classList.add('runevel-responsive-table');
            Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (row) {
                var cells = row.cells;
                if (cells.length === 1 && cells[0].hasAttribute('colspan')) {
                    row.classList.add('runevel-table-empty-row');
                    return;
                }
                Array.prototype.forEach.call(cells, function (cell, cellIndex) {
                    if (!cell.hasAttribute('data-label')) {
                        cell.setAttribute('data-label', headers[cellIndex] || text('field.value'));
                    }
                });
            });
        });
    });
}());

(function () {
    'use strict';

    function primeLiteralValues(scope) {
        if (!scope) { return; }
        scope.querySelectorAll('textarea.runevel-literal-copy[readonly]').forEach(function (field) {
            field.value = field.value;
        });
    }


    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-runevel-commerce]').forEach(function (pane) {
            var form = pane.querySelector('[data-runevel-commerce-query]');
            var result = pane.querySelector('[data-runevel-commerce-result]');
            var previous = pane.querySelector('[data-runevel-commerce-previous]');
            var next = pane.querySelector('[data-runevel-commerce-next]');
            if (!form || !result) { return; }
            var page = 1, pages = 0, sequence = 0, started = false;
            function status(text, slot, copy) {
                var paragraph = document.createElement('p'); paragraph.setAttribute('role', 'status');
                paragraph.dataset.runevelSlot = slot; paragraph.dataset.runevelCopy = copy;
                paragraph.textContent = text; result.replaceChildren(paragraph);
            }
            async function read() {
                started = true; var current = ++sequence;
                var data = new FormData(form); data.set('action', 'runevel_commerce_read');
                data.set('_ajax_nonce', pane.dataset.runevelNonce); data.set('page', String(page));
                result.setAttribute('aria-busy', 'true'); status(pane.dataset.runevelLoading, 'load-status', 'common.loading');
                previous.disabled = true; next.disabled = true;
                try {
                    var response = await fetch(pane.dataset.runevelAjax, {method: 'POST', credentials: 'same-origin', body: data});
                    var value = await response.json(); if (current !== sequence) { return; }
                    if (!response.ok || !value.success) {
                        status(value.data && value.data.message || pane.dataset.runevelError, 'load-error-status', 'error.read_unavailable');
                    } else {
                        result.innerHTML = value.data.html; primeLiteralValues(result); pages = value.data.pages;
                        previous.disabled = page <= 1; next.disabled = page >= pages;
                    }
                } catch (error) { if (current === sequence) { status(pane.dataset.runevelError, 'load-error-status', 'error.read_unavailable'); } }
                finally { if (current === sequence) { result.removeAttribute('aria-busy'); } }
            }
            form.addEventListener('submit', function (event) { event.preventDefault(); page = 1; read(); });
            previous.addEventListener('click', function () { if (page > 1) { --page; read(); } });
            next.addEventListener('click', function () { if (page < pages) { ++page; read(); } });
            var details = pane.closest('details');
            details.addEventListener('toggle', function () { if (details.open && !started) { read(); } });
            if (window.location.hash === '#commerce') { details.open = true; }
            if (details.open) { read(); }
        });
    });
}());

(function () {
    'use strict';

    function primeLiteralValues(scope) {
        if (!scope) { return; }
        scope.querySelectorAll('textarea.runevel-literal-copy[readonly]').forEach(function (field) {
            field.value = field.value;
        });
    }


    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-runevel-opportunities]').forEach(function (pane) {
            var form = pane.querySelector('[data-runevel-opportunities-filter]');
            var result = pane.querySelector('[data-runevel-opportunities-result]');
            var copy = JSON.parse(pane.querySelector('[data-runevel-opportunities-copy]').textContent);
            var request = 0;
            function status(message, slot, id) {
                var paragraph = document.createElement('p');
                paragraph.setAttribute('role', 'status'); paragraph.dataset.runevelSlot = slot;
                if (id) { paragraph.dataset.runevelCopy = id; }
                paragraph.textContent = message; result.replaceChildren(paragraph);
            }
            form.addEventListener('submit', async function (event) {
                event.preventDefault(); var current = ++request;
                var data = new FormData(form); data.set('action', 'runevel_seo_opportunities_read');
                data.set('_ajax_nonce', pane.dataset.runevelNonce);
                result.setAttribute('aria-busy', 'true'); status(copy.loading, 'loading-status', 'common.loading');
                try {
                    var response = await fetch(pane.dataset.runevelAjax, {method: 'POST', credentials: 'same-origin', body: data});
                    var value = await response.json();
                    if (current !== request) { return; }
                    if (!response.ok || !value.success) {
                        status(value.data && value.data.message || copy.error, value.data && value.data.validation ? 'validation-error-status' : 'load-error-status', value.data && value.data.validation ? 'seo.reason.field' : 'error.read_unavailable');
                    } else { result.innerHTML = value.data.html; primeLiteralValues(result); }
                } catch (error) { if (current === request) { status(copy.error, 'load-error-status', 'error.read_unavailable'); } }
                finally { if (current === request) { result.removeAttribute('aria-busy'); } }
            });
        });
    });
}());
