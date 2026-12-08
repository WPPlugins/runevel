/* Progressive enhancement; native forms remain complete without JavaScript. */
(function () {
  'use strict';
  const terminalStatuses = ['403', '404', '410', '451'];
  function registerLogSearch(panel) {
    const search = panel.querySelector('[data-runevel-log-search]');
    if (!search) return;
    const path = search.querySelector('input[name="journal_path"]');
    const button = search.querySelector('[data-runevel-log-find]');
    const result = search.querySelector('[data-runevel-log-result]');
    const visits = search.querySelector('[data-runevel-log-visits]');
    const message = search.querySelector('[data-runevel-log-message]');
    const editor = panel.querySelector('[data-runevel-main-redirect-form]');
    const draft = search.querySelector('[data-runevel-log-draft]');
    let foundSource = '';

    function clearResult() {
      foundSource = '';
      result.hidden = true;
      message.textContent = '';
    }

    async function find() {
      if (button.disabled) return;
      clearResult();
      const query = path.value.trim();
      if (!query) {
        message.textContent = search.dataset.invalid;
        return;
      }

      button.disabled = true;
      message.textContent = panel.dataset.runevelLoading;
      try {
        const body = new URLSearchParams({ action: 'runevel_redirect_log_search', nonce: search.dataset.nonce, path: query });
        const response = await fetch(search.dataset.url, { method: 'POST', credentials: 'same-origin', body });
        if (query !== path.value.trim()) return;
        if (response.status === 400) {
          message.textContent = search.dataset.invalid;
          return;
        }
        if (!response.ok) throw new Error('log search failed');
        const { success, data } = await response.json();
        if (query !== path.value.trim()) return;
        if (!success || !Number.isSafeInteger(data?.visits) || data.visits < 0) throw new Error('invalid log search');
        if (data.visits === 0) {
          message.textContent = search.dataset.notFound;
          return;
        }
        if (typeof data.source !== 'string' || !data.source.startsWith('/')) throw new Error('invalid log source');
        foundSource = data.source;
        visits.textContent = String(data.visits);
        message.textContent = '';
        result.hidden = false;
      } catch (error) {
        if (query === path.value.trim()) message.textContent = search.dataset.error;
      } finally {
        button.disabled = false;
      }
    }

    button.addEventListener('click', find);
    path.addEventListener('input', clearResult);
    path.addEventListener('keydown', function (event) {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      find();
    });
    draft.addEventListener('click', function () {
      if (!foundSource || !editor) return;
      const source = editor.querySelector('[name="source"]');
      const target = editor.querySelector('[name="target"]');
      const samples = editor.querySelector('[name="samples"]');
      if (editor.querySelector('[name="rule_id"]').value || source.value || target.value || samples.value
        || editor.querySelector('[name="mode"]').value !== 'exact') {
        message.textContent = search.dataset.draftBusy;
        return;
      }
      source.value = foundSource;
      samples.value = foundSource;
      target.focus();
    });
    search.hidden = false;
  }

  function registerResponseHeaderFields(panel) {
    panel.querySelectorAll('[data-runevel-response-headers]').forEach(function (field) {
      const lines = field.querySelector('textarea');
      const originInput = field.querySelector('input[name="headers_cors_origin"]');
      const status = field.querySelector('[data-runevel-header-status]');

      function append(headers) {
        const existing = lines.value.trimEnd();
        const names = new Set(existing.split(/\r?\n/).map(line => line.split(':', 1)[0].trim().toLowerCase()));
        const additions = headers.filter(line => !names.has(line.split(':', 1)[0].toLowerCase()));
        lines.value = [existing, ...additions].filter(Boolean).join('\n');
        lines.focus();
      }

      field.querySelector('[data-runevel-header-security]').addEventListener('click', function () {
        append([
          'X-Content-Type-Options: nosniff',
          'X-Frame-Options: SAMEORIGIN',
          'Referrer-Policy: strict-origin-when-cross-origin',
        ]);
      });

      field.querySelector('[data-runevel-header-cors]').addEventListener('click', function () {
        status.textContent = '';
        let origin;
        try {
          const entered = new URL(originInput.value.trim());
          if (!['http:', 'https:'].includes(entered.protocol) || entered.username || entered.password
            || entered.pathname !== '/' || entered.search || entered.hash) throw new Error('invalid origin');
          origin = entered.origin;
        } catch (error) {
          status.textContent = field.dataset.invalidOrigin;
          return;
        }
        append(['Access-Control-Allow-Origin: ' + origin, 'Access-Control-Allow-Methods: GET, HEAD, OPTIONS']);
      });

      field.querySelector('[data-runevel-header-presets]').hidden = false;
    });
  }

  document.querySelectorAll('.runevel-redirect-manager').forEach(function (panel) {
    registerLogSearch(panel);
    registerResponseHeaderFields(panel);
    const feedback = panel.querySelector('.runevel-redirect-status');
    function loadingText() {
      return panel.dataset.runevelLoading;
    }
    panel.querySelectorAll('form[method="post"]').forEach(function (form) {
      const all = form.querySelector('[data-runevel-bulk-all]');
      if (all) {
        const boxes = Array.from(form.querySelectorAll('[name="bulk_rule_ids[]"]'));
        function syncAll() {
          const checked = boxes.filter(function (box) { return box.checked; }).length;
          all.checked = checked === boxes.length;
          all.indeterminate = checked > 0 && checked < boxes.length;
        }
        all.closest('[data-runevel-bulk-toggle]').hidden = false;
        all.addEventListener('change', function () {
          boxes.forEach(function (box) { box.checked = all.checked; });
          syncAll();
        });
        boxes.forEach(function (box) { box.addEventListener('change', syncAll); });
        syncAll();
      }
      const operation = form.querySelector('select[name="bulk_operation"]');
      if (operation) {
        ['category', 'target'].forEach(function (name) {
          const container = form.querySelector('[data-runevel-bulk-' + name + ']');
          if (!container) return;
          const input = container.querySelector('input');
          function syncField() {
            const enabled = operation.value === name;
            container.hidden = !enabled;
            input.disabled = !enabled;
          }
          operation.addEventListener('change', syncField);
          syncField();
        });
      }
      const missingFallback = form.querySelector('select[name="missing_fallback"]');
      if (missingFallback) {
        const target = form.querySelector('input[name="missing_target"]');
        function syncMissingTarget() {
          const selected = missingFallback.value === 'custom';
          target.closest('.runevel-redirect-field').hidden = !selected;
          target.disabled = !selected;
          target.required = selected;
        }
        missingFallback.addEventListener('change', syncMissingTarget);
        syncMissingTarget();
      }
      const picker = form.querySelector('[data-runevel-target-search]');
      if (picker) {
        const target = form.querySelector('input[name="target"]');
        const term = picker.querySelector('input[type="search"]');
        const search = picker.querySelector('[data-runevel-search-submit]');
        const message = picker.querySelector('[data-runevel-search-status]');
        const results = picker.querySelector('[data-runevel-search-results]');
        const mode = form.querySelector('select[name="mode"]');
        const status = form.querySelector('select[name="status"]');
        const available = () => mode.value !== 'site' && !terminalStatuses.includes(status.value);
        function syncPicker() { picker.hidden = !available(); }
        mode.addEventListener('change', syncPicker);
        status.addEventListener('change', syncPicker);
        syncPicker();

        async function findTargets() {
          const query = term.value.trim();
          if (!query || search.disabled) return;
          results.replaceChildren();
          message.textContent = loadingText();
          search.disabled = true;
          try {
            const body = new URLSearchParams({
              action: 'runevel_redirect_target_search', nonce: picker.dataset.nonce, term: query
            });
            const response = await fetch(picker.dataset.url, { method: 'POST', credentials: 'same-origin', body });
            const found = await response.json();
            if (!response.ok || !found.success || !Array.isArray(found.data)) throw new Error('search');
            if (term.value.trim() !== query || !available()) { message.textContent = ''; return; }
            message.textContent = found.data.length ? '' : picker.dataset.empty;
            found.data.forEach(function (item) {
              const row = document.createElement('li');
              const button = document.createElement('button');
              button.type = 'button';
              button.className = 'button';
              button.textContent = item.label;
              button.title = item.url;
              button.addEventListener('click', function () {
                target.value = item.url;
                target.dispatchEvent(new Event('input', { bubbles: true }));
                picker.open = false;
                target.focus();
              });
              row.appendChild(button);
              results.appendChild(row);
            });
          } catch {
            message.textContent = picker.dataset.error;
          } finally {
            search.disabled = false;
          }
        }

        search.addEventListener('click', findTargets);
        term.addEventListener('input', function () {
          results.replaceChildren();
          message.textContent = '';
        });
        term.addEventListener('keydown', function (event) {
          if (event.key === 'Enter') { event.preventDefault(); findTargets(); }
        });
      }
      const conditions = form.querySelector('[data-runevel-request-conditions]');
      if (conditions) {
        const rows = conditions.querySelector('[data-runevel-request-rows]');
        const template = conditions.querySelector('[data-runevel-request-template]');
        const add = conditions.querySelector('[data-runevel-request-add]');
        const limit = Number(conditions.dataset.runevelRequestConditions);
        let nextIndex = rows.children.length;
        function setHint(row) {
          const type = row.querySelector('select');
          const field = row.querySelector('input');
          field.placeholder = type.selectedOptions[0]?.dataset.example || '';
          if (type.value === 'role') field.setAttribute('list', 'runevel-redirect-request-roles');
          else field.removeAttribute('list');
        }
        function syncConditions() {
          rows.querySelectorAll('[data-runevel-request-remove]').forEach(function (button) { button.hidden = false; });
          add.disabled = rows.children.length >= limit;
        }
        add.hidden = false;
        add.addEventListener('click', function () {
          if (rows.children.length >= limit) return;
          const row = template.content.firstElementChild.cloneNode(true);
          row.querySelectorAll('[data-runevel-request-field]').forEach(function (field) {
            field.name = 'request_conditions[' + nextIndex + '][' + field.dataset.runevelRequestField + ']';
          });
          nextIndex += 1;
          rows.appendChild(row);
          syncConditions();
          row.querySelector('select').focus();
        });
        rows.addEventListener('click', function (event) {
          const remove = event.target.closest('[data-runevel-request-remove]');
          if (!remove) return;
          remove.closest('[data-runevel-request-row]').remove();
          syncConditions();
          add.focus();
        });
        rows.addEventListener('change', function (event) {
          if (event.target.matches('select[data-runevel-request-field]')) {
            setHint(event.target.closest('[data-runevel-request-row]'));
          }
        });
        Array.from(rows.children).forEach(setHint);
        syncConditions();
      }
      const sourceGroup = form.querySelector('[data-runevel-source-group]');
      if (sourceGroup) {
        const rows = sourceGroup.querySelector('[data-runevel-source-rows]');
        const template = sourceGroup.querySelector('[data-runevel-source-template]');
        const add = sourceGroup.querySelector('[data-runevel-source-add]');
        const limit = Number(sourceGroup.dataset.runevelSourceGroup);
        let nextIndex = rows.children.length;
        function syncSources() {
          rows.querySelectorAll('[data-runevel-source-remove]').forEach(function (button) { button.hidden = false; });
          add.disabled = rows.children.length >= limit;
        }
        add.hidden = false;
        add.addEventListener('click', function () {
          if (rows.children.length >= limit) return;
          const row = template.content.firstElementChild.cloneNode(true);
          row.querySelectorAll('[data-runevel-source-field]').forEach(function (control) {
            control.name = 'additional_sources[' + nextIndex + '][' + control.dataset.runevelSourceField + ']';
          });
          nextIndex += 1;
          rows.appendChild(row);
          syncSources();
          row.querySelector('[data-runevel-source-field="source"]').focus();
        });
        rows.addEventListener('click', function (event) {
          const button = event.target.closest('[data-runevel-source-remove]');
          if (!button) return;
          button.closest('[data-runevel-source-row]').remove();
          syncSources();
          add.focus();
        });
        syncSources();
      }
      const mode = form.querySelector('select[name="mode"]');
      const move = form.querySelector('[data-runevel-site-move]');
      if (mode && move) {
        const source = form.querySelector('input[name="source"]');
        const letterCase = form.querySelector('select[name="case_mode"]');
        function syncMove() {
          const selected = mode.value === 'site';
          move.hidden = !selected;
          if (source) source.disabled = selected;
          if (letterCase) letterCase.disabled = selected;
        }
        mode.addEventListener('change', syncMove);
        syncMove();
      }
      const status = form.querySelector('select[name="status"]');
      const signedInTarget = form.querySelector('input[name="signed_in_target"]');
      const audience = form.querySelector('select[name="audience"]');
      if (status && mode && audience && signedInTarget) {
        function syncSignedInTarget() {
          signedInTarget.disabled = terminalStatuses.includes(status.value) || mode.value === 'site' || audience.value !== 'everyone';
        }
        status.addEventListener('change', syncSignedInTarget);
        mode.addEventListener('change', syncSignedInTarget);
        audience.addEventListener('change', syncSignedInTarget);
        syncSignedInTarget();
      }
      const legal = form.querySelector('[data-runevel-legal-notice]');
      if (status && legal) {
        const notice = legal.querySelector('textarea');
        const target = form.querySelector('input[name="target"]');
        function syncLegalNotice() {
          const selected = status.value === '451';
          legal.hidden = !selected;
          notice.disabled = !selected;
          if (target) target.disabled = terminalStatuses.includes(status.value);
        }
        status.addEventListener('change', syncLegalNotice);
        syncLegalNotice();
      }
      const cache = form.querySelector('[data-runevel-cache-policy]');
      if (cache && status && mode) {
        const seconds = cache.querySelector('input');
        function syncCache() {
          const selected = !terminalStatuses.includes(status.value) && mode.value !== 'site';
          cache.hidden = !selected;
          seconds.disabled = !selected;
        }
        status.addEventListener('change', syncCache);
        mode.addEventListener('change', syncCache);
        syncCache();
      }
      let submitted = false;
      const query = form.querySelector('[name="query_mode"]');
      const keys = form.querySelector('[name="query_allowlist"]');
      function syncQuery() { if (keys && query) keys.disabled = query.value !== 'allowlist'; }
      if (query) { query.addEventListener('change', syncQuery); syncQuery(); }
      form.addEventListener('submit', function (event) {
        const action = form.querySelector('[name="action"]');
        if (action && ['runevel_redirect_export', 'navira_redirect_export',
          'runevel_redirect_export_server', 'navira_redirect_export_server',
          'runevel_redirect_log_export', 'navira_redirect_log_export'].includes(action.value)) return;
        if (submitted) { event.preventDefault(); return; }
        if (!form.checkValidity()) return;
        submitted = true;
        panel.setAttribute('aria-busy', 'true');
        panel.dataset.runevelRedirectState = 'loading';
        if (feedback && loadingText()) {
          feedback.setAttribute('role', 'status');
          feedback.dataset.runevelCopy = 'common.loading';
          feedback.textContent = loadingText();
        }
        // A named submitter is not used: action fields remain in the native POST.
        form.querySelectorAll('button[type="submit"]').forEach(function (button) { button.disabled = true; });
      });
    });
    window.addEventListener('pageshow', function () {
      // Restore the browser's native history document after a completed navigation.
      if (panel.getAttribute('aria-busy') === 'true') window.location.reload();
    });
  });
}());
