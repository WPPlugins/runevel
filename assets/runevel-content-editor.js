(function () {
  'use strict';

    function primeLiteralValues(scope) {
        if (!scope) { return; }
        scope.querySelectorAll('textarea.runevel-literal-copy[readonly]').forEach(function (field) {
            field.value = field.value;
        });
    }


  function sourceFor(pane) {
    var textarea = pane.querySelector('[data-runevel-content-field="content"]');
    if (textarea.readOnly) return textarea.value;
    if (window.wp && wp.data) {
      var editor = wp.data.select('core/editor');
      if (editor && Number(editor.getCurrentPostId()) === Number(pane.dataset.runevelContentPost)) {
        return editor.getEditedPostContent();
      }
    }
    if (window.tinymce) {
      var visual = tinymce.get('content');
      if (visual && !visual.isHidden()) return visual.getContent();
    }
    var nativeSource = document.getElementById('content');
    return nativeSource ? nativeSource.value : textarea.value;
  }
  function status(target, id, text, slot) {
    target.replaceChildren();
    var p = document.createElement('p');
    p.setAttribute('role', 'status'); p.dataset.runevelCopy = id; p.dataset.runevelSlot = slot;
    p.textContent = text; target.appendChild(p);
  }
  async function request(url, data) {
    var response = await fetch(url, { method: 'POST', credentials: 'same-origin', body: data });
    var result = await response.json();
    if (!response.ok || !result.success || !result.data) throw result.data || {};
    return result.data;
  }
  function phrasesFor(pane) {
    var lines = pane.querySelector('[data-runevel-content-field="focus_phrase"]').value.split(/\r?\n/);
    var variants = pane.querySelector('[data-runevel-content-field="variants"]').value.split(/\r?\n/);
    return lines.map(function (line, index) {
      return {
        phrase: line.trim(),
        variants: (variants[index] || '').split('|').map(function (variant) { return variant.trim(); }).filter(Boolean),
        confirmed: true
      };
    }).filter(function (item) { return item.phrase !== ''; });
  }
  document.addEventListener('click', async function (event) {
    var button = event.target.closest('[data-runevel-focus-save]');
    if (!button) return;
    var pane = button.closest('[data-runevel-content-post]');
    var target = pane.querySelector('[data-runevel-focus-result]');
    var copy = JSON.parse(pane.querySelector('[data-runevel-content-copy]').textContent);
    var data = new URLSearchParams({
      action: 'runevel_seo_content_focus_save',
      nonce: pane.dataset.runevelFocusNonce,
      post_id: pane.dataset.runevelContentPost,
      version: pane.dataset.runevelFocusVersion,
      phrases: JSON.stringify(phrasesFor(pane))
    });
    button.disabled = true;
    status(target, copy.ids.loading, copy.labels.loading, 'focus-loading-status');
    try {
      var result = await request(pane.dataset.runevelAjax, data);
      if (typeof result.version !== 'string' || !/^[a-f0-9]{64}$/.test(result.version)) throw {};
      pane.dataset.runevelFocusVersion = result.version;
      status(target, copy.ids.saved, copy.labels.saved, 'focus-saved-status');
    } catch (error) {
      var known = error && ['seo.reason.field', 'seo.content.too_many_phrases', 'error.forbidden',
        'seo.content.focus_conflict', 'seo.content.focus_unavailable'].includes(error.message_id);
      var id = known ? error.message_id : copy.ids.focus_error;
      var text = known && typeof error.message === 'string' ? error.message : copy.labels.focus_error;
      status(target, id, text, 'focus-error-status');
    } finally {
      button.disabled = false;
    }
  });
  async function saveCornerstone(event) {
    var button = event.currentTarget;
    if (button.disabled) return;
    var pane = button.closest('[data-runevel-content-post]');
    var target = pane.querySelector('[data-runevel-cornerstone-result]');
    var copy = JSON.parse(pane.querySelector('[data-runevel-content-copy]').textContent);
    var previous = button.getAttribute('aria-pressed') === 'true' ? '1' : '0';
    var next = previous === '1' ? '0' : '1';
    var data = new URLSearchParams({
      action: 'runevel_seo_cornerstone_save',
      nonce: button.dataset.runevelCornerstoneNonce,
      post_id: pane.dataset.runevelContentPost,
      previous: previous,
      marked: next
    });
    button.disabled = true;
    status(target, copy.ids.loading, copy.labels.loading, 'cornerstone-loading-status');
    try {
      var result = await request(pane.dataset.runevelAjax, data);
      if (result.marked !== next) throw {};
      button.setAttribute('aria-pressed', next === '1' ? 'true' : 'false');
      button.classList.toggle('button-primary', next === '1');
      status(target, copy.ids.saved, copy.labels.saved, 'cornerstone-saved-status');
    } catch (error) {
      var known = error && ['seo.error.validation', 'error.forbidden', 'error.version', 'error.read_unavailable'].includes(error.message_id);
      var id = known ? error.message_id : copy.ids.error;
      var text = known && typeof error.message === 'string' ? error.message : copy.labels.error;
      status(target, id, text, 'cornerstone-error-status');
    } finally {
      button.disabled = false;
    }
  }
  function bindCornerstone(scope) {
    scope.querySelectorAll('[data-runevel-cornerstone-toggle]').forEach(function (button) {
      button.addEventListener('click', saveCornerstone);
      button.disabled = false;
    });
  }
  async function confirmEmptyStylesheet(url) {
    var target = new URL(url, window.location.href);
    if (!['http:', 'https:'].includes(target.protocol) || target.origin !== window.location.origin) throw {};
    var controller = new AbortController();
    var timer = setTimeout(function () { controller.abort(); }, 20000);
    try {
      var response = await fetch(target.href, {
        mode: 'same-origin', credentials: 'omit', redirect: 'error', referrerPolicy: 'no-referrer',
        cache: 'no-store', signal: controller.signal
      });
      if (!response.ok || !/^text\/css(?:;|$)/i.test(response.headers.get('content-type') || '')) throw {};
      var text = '', length = 0;
      if (response.body) {
        var reader = response.body.getReader(), decoder = new TextDecoder();
        while (true) {
          var chunk = await reader.read();
          if (chunk.done) break;
          length += chunk.value.byteLength;
          if (length > 262144) throw {};
          text += decoder.decode(chunk.value, { stream: true });
        }
        text += decoder.decode();
      }
      // A missing sheet and an empty sheet can expose the same CSSOM.
      if (text.replace(/^@charset "[a-z0-9_-]+";/i, '').replace(/\/\*[\s\S]*?\*\//g, '').trim() !== '') throw {};
    } finally {
      clearTimeout(timer);
      controller.abort();
    }
  }
  async function visiblePreview(pane, html) {
    var holder = pane.querySelector('[data-runevel-content-browser]'); holder.replaceChildren();
    var frame = document.createElement('iframe');
    frame.setAttribute('sandbox', 'allow-same-origin');
    frame.referrerPolicy = 'no-referrer';
    frame.title = pane.querySelector('[data-runevel-copy="seo.field.content"]').textContent;
    frame.dataset.runevelContentFrame = '';
    var loaded = new Promise(function (resolve, reject) {
      var timer = setTimeout(function () { reject({}); }, 20000);
      frame.addEventListener('load', function () { clearTimeout(timer); resolve(); }, { once: true });
    });
    frame.srcdoc = html; holder.appendChild(frame); await loaded;
    var doc = frame.contentDocument, view = frame.contentWindow, observations = {};
    if (!doc || !view) throw {};
    // CSSOM is available after frame load even when WebKit emits no stylesheet event.
    var styleNodes = Array.from(doc.querySelectorAll('link[rel="stylesheet"], style')).filter(function (node) {
      return node.tagName.toLowerCase() !== 'style' || !node.type || node.type.toLowerCase() === 'text/css';
    });
    if (styleNodes.length > 100) throw {};
    var sheets = new Set(), emptyStylesheets = new Set(), ruleCount = 0;
    function checkSheet(sheet, url) {
      if (!sheet) throw {};
      if (sheets.has(sheet)) return;
      if (sheets.size >= 100) throw {};
      sheets.add(sheet);
      var rules = Array.from(sheet.cssRules);
      if (rules.length === 0 && (sheet.href || url)) emptyStylesheets.add(sheet.href || url);
      rules.forEach(function (rule) {
        if (++ruleCount > 10000) throw {};
        if (rule.type === 3) checkSheet(rule.styleSheet, new URL(rule.href, sheet.href || doc.baseURI).href);
      });
    }
    styleNodes.forEach(function (node) { checkSheet(node.sheet, node.href); });
    Array.from(doc.styleSheets).forEach(function (sheet) { checkSheet(sheet); });
    await Promise.all(Array.from(emptyStylesheets).map(confirmEmptyStylesheet));
    Array.from(doc.querySelectorAll('[data-runevel-content-observe]')).forEach(function (node) {
      var hidden = false;
      for (var current = node; current && current.nodeType === 1; current = current.parentElement) {
        var style = view.getComputedStyle(current), rect = current.getBoundingClientRect();
        if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse'
          || style.contentVisibility === 'hidden' || Number(style.opacity) === 0
          || ((style.overflowX === 'hidden' || style.overflowY === 'hidden') && (rect.width === 0 || rect.height === 0))) {
          hidden = true; break;
        }
      }
      observations[node.dataset.runevelContentObserve] = hidden;
    });
    return observations;
  }
  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-runevel-synonym]');
    if (!button) return;
    var pane = button.closest('[data-runevel-content-post]');
    var result = pane.querySelector('[data-runevel-content-result]');
    var target = button.closest('.runevel-content-phrase').querySelector('[data-runevel-synonym-status]');
    if (!target || !pane.dataset.runevelFocusNonce) return;
    var copy = JSON.parse(pane.querySelector('[data-runevel-content-copy]').textContent);
    var focus = pane.querySelector('[data-runevel-content-field="focus_phrase"]').value;
    var locale = pane.querySelector('[data-runevel-content-field="locale"]').value;
    if (focus !== result.dataset.runevelFocusSnapshot || locale !== result.dataset.runevelLocaleSnapshot) {
      status(target, copy.ids.synonym_stale, copy.labels.synonym_stale, 'synonym-stale-status');
      return;
    }
    var indices = [];
    focus.split(/\r?\n/).forEach(function (line, index) { if (line.trim()) indices.push(index); });
    var index = indices[Number(button.dataset.runevelSynonymIndex)];
    if (index === undefined) return;
    var field = pane.querySelector('[data-runevel-content-field="variants"]');
    var lines = field.value.split(/\r?\n/);
    var items = (lines[index] || '').split('|').map(function (item) { return item.trim(); }).filter(Boolean);
    var synonym = button.dataset.runevelSynonym;
    var fold = function (text) { return text.trim().replace(/’/g, "'").toLowerCase(); };
    if (items.some(function (item) { return fold(item) === fold(synonym); })) {
      button.disabled = true;
      return;
    }
    items.push(synonym);
    while (lines.length <= index) lines.push('');
    lines[index] = items.join(' | ');
    var updated = lines.join('\n');
    if (items.length > 10 || updated.length > field.maxLength) {
      status(target, copy.ids.synonym_limit, copy.labels.synonym_limit, 'synonym-limit-status');
      return;
    }
    field.value = updated;
    button.disabled = true;
    status(target, copy.ids.synonym_added, copy.labels.synonym_added, 'synonym-added-status');
  });
  document.addEventListener('click', async function (event) {
    var button = event.target.closest('[data-runevel-content-preview]'); if (!button) return;
    var pane = button.closest('[data-runevel-content-post]');
    var target = pane.querySelector('[data-runevel-content-result]');
    var copy = JSON.parse(pane.querySelector('[data-runevel-content-copy]').textContent);
    var focusSnapshot = pane.querySelector('[data-runevel-content-field="focus_phrase"]').value;
    var data = new URLSearchParams({ action: 'runevel_seo_content_preview', nonce: pane.dataset.runevelNonce,
      post_id: pane.dataset.runevelContentPost, locale: pane.querySelector('[data-runevel-content-field="locale"]').value,
      source: sourceFor(pane), phrases: JSON.stringify(phrasesFor(pane)) });
    button.disabled = true; status(target, copy.ids.loading, copy.labels.loading, 'loading-status');
    try {
      data.set('mode', 'render');
      var rendered = await request(pane.dataset.runevelAjax, data);
      if (typeof rendered.preview_html !== 'string' || typeof rendered.render_token !== 'string') throw {};
      var visibility = await visiblePreview(pane, rendered.preview_html);
      data.set('mode', 'analyze'); data.set('render_token', rendered.render_token); data.set('visibility', JSON.stringify(visibility));
      var result = await request(pane.dataset.runevelAjax, data);
      if (typeof result.html !== 'string') throw {};
      // Only escaped, first-party result markup; never insert or rewrite editor content.
      target.innerHTML = result.html; primeLiteralValues(target);
      target.dataset.runevelFocusSnapshot = focusSnapshot;
      target.dataset.runevelLocaleSnapshot = data.get('locale');
    } catch (error) {
      var known = error && ['seo.reason.field', 'seo.content.too_many_phrases', 'error.forbidden', 'error.read_unavailable'].includes(error.message_id);
      var id = known ? error.message_id : copy.ids.error;
      var text = known && typeof error.message === 'string' ? error.message : copy.labels.error;
      var slot = id === 'seo.reason.field' ? 'validation-error-status'
        : id === 'seo.content.too_many_phrases' ? 'too_many_phrases-status' : 'load-error-status';
      status(target, id, text, slot);
    }
    finally { button.disabled = false; }
  });
  bindCornerstone(document);
  if (window.RunevelContentSidebar && window.wp && wp.plugins && wp.editor && wp.editor.PluginSidebar) {
    var cfg = window.RunevelContentSidebar;
    // SlotFill can mount the sidebar again; keep this document's query/preview DOM.
    var contentHost = document.createElement('div');
    contentHost.innerHTML = cfg.html; primeLiteralValues(contentHost); bindCornerstone(contentHost);
    function attachContent(container) {
      if (container && contentHost.parentNode !== container) container.appendChild(contentHost);
    }
    wp.plugins.registerPlugin('runevel-content-analysis', {
      render: function () {
        return wp.element.createElement(wp.editor.PluginSidebar, { name: 'runevel-content-analysis', title: cfg.title, icon: 'editor-spellcheck' },
          wp.element.createElement('div', { ref: attachContent }));
      }
    });
  }
}());
