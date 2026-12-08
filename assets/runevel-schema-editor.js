(function () {
  'use strict';
  document.querySelectorAll('.runevel-schema-editor').forEach(function (root) {
    var form = root.querySelector('[data-runevel-schema-edit]');
    if (!form) return;
    var config;
    try { config = JSON.parse(form.querySelector('[data-runevel-schema-config]').textContent); }
    catch (error) { return; }
    var nodes = Array.isArray(config.nodes) ? config.nodes : [];
    var labels = config.labels;
    function canonical(copyKey) { return (config.copy_ids || {})[copyKey] || copyKey; }
    function ownString(map, key, fallback) {
      return map && typeof map === 'object' && Object.prototype.hasOwnProperty.call(map, key)
        && typeof map[key] === 'string' && map[key] !== '' ? map[key] : fallback;
    }
    function enumId(group, value) { return ownString((config.enum_ids || {})[group], value, ''); }
    function enumLabel(group, value, fallback) {
      return ownString((config.enum_labels || {})[group], value, fallback);
    }
    function typeCaption(type) { return enumLabel('schema_types', type, config.type_label); }
    function propertyCaption(field) {
      return field.label || enumLabel('schema_properties', field.property, config.property_label);
    }
    var container = form.querySelector('[data-runevel-schema-nodes]');
    var kinds = ['text', 'url', 'date', 'number', 'boolean', 'reference', 'references', 'texts',
      'custom-text', 'custom-url', 'custom-date', 'custom-number', 'custom-boolean', 'typed_json'];
    var sources = ['literal', 'native_title', 'native_excerpt', 'native_url', 'native_date_published', 'native_date_modified'];
    function element(tag, text, className) {
      var item = document.createElement(tag);
      if (text !== undefined) item.textContent = text;
      if (className) item.className = className;
      return item;
    }
    function label(text, input, copyKey) {
      var item = element('label', undefined, 'runevel-schema-field');
      var caption = element('span', text);
      if (copyKey) caption.dataset.runevelCopy = canonical(copyKey);
      item.appendChild(caption); item.appendChild(input);
      return item;
    }
    function input(value) { var item = element('input'); item.type = 'text'; item.value = value || ''; return item; }
    function select(values, selected, title, copyKey) {
      var item = element('select');
      values.forEach(function (value) {
        var option = element('option', title(value)); option.value = value;
        if (copyKey && copyKey(value)) option.dataset.runevelCopy = canonical(copyKey(value));
        item.appendChild(option);
      });
      item.value = selected;
      return item;
    }
    var unique = 'runevel-schema-' + config.post_id + '-';
    function datalist(name, values, group, fallback) {
      var list = element('datalist'); list.id = unique + name;
      values.forEach(function (value) {
        var option = element('option'); option.value = value;
        option.label = enumLabel(group, value, fallback);
        if (enumId(group, value)) option.dataset.runevelCopy = enumId(group, value);
        list.appendChild(option);
      });
      form.appendChild(list); return list.id;
    }
    var typeList = datalist('types', config.types, 'schema_types', config.type_label);
    var propertyList = datalist('properties', config.properties, 'schema_properties', config.property_label);
    var validationError = root.querySelector('.runevel-schema-field-error');
    var validationPath = validationError && validationError.querySelector('code');
    var typeError = validationPath && /^@graph\.(\d+)\.@type$/.exec(validationPath.textContent.trim());
    var invalidTypeNode = typeError && nodes[Number(typeError[1])];
    var invalidTypeKey = invalidTypeNode ? invalidTypeNode.key : null;
    if (invalidTypeNode) validationError.id = unique + 'type-error';
    function fieldRow(node, field, index) {
      var row = element('fieldset', undefined, 'runevel-schema-property');
      var legend = element('legend', propertyCaption(field));
      row.appendChild(legend);
      var property = input(field.property); property.setAttribute('list', propertyList);
      property.addEventListener('input', function () {
        field.property = property.value; legend.textContent = propertyCaption(field);
      });
      row.appendChild(label(config.property_label, property, 'seo.field.schema_property'));
      var display = input(field.label); display.maxLength = 160;
      display.addEventListener('input', function () {
        field.label = display.value; legend.textContent = propertyCaption(field);
      });
      row.appendChild(label(labels.display_label, display, 'seo.schema_editor.display_label'));
      var kind = select(kinds, field.kind || 'text', function (value) {
        return value === 'typed_json' ? 'JSON-LD' : labels[value.indexOf('custom-') === 0
          ? value.replace('-', '_') : 'kind_' + value];
      }, function (value) {
        return value === 'typed_json' ? null : 'seo.schema_editor.' + (value.indexOf('custom-') === 0
          ? value.replace('-', '_') : 'kind_' + value);
      });
      var source = select(sources, field.source || 'literal', function (value) {
        return labels['source_' + value.replace('native_', '')];
      }, function (value) {
        return 'seo.schema_editor.source_' + value.replace('native_', '');
      });
      row.appendChild(label(labels.value_kind, kind, 'seo.schema_editor.value_kind'));
      row.appendChild(label(labels.value_source, source, 'seo.schema_editor.value_source'));
      var holder = element('div', undefined, 'runevel-schema-value'); row.appendChild(holder);
      function renderValue() {
        holder.replaceChildren();
        var value;
        if ((field.kind === 'boolean' || field.kind === 'custom-boolean') && field.source === 'literal') {
          value = select(['', 'true', 'false'], field.value || '', function (v) {
            return enumLabel('schema_boolean', v || 'unset', labels.kind_boolean);
          }, function (v) { return enumId('schema_boolean', v || 'unset'); });
        } else if (field.kind === 'reference' && field.source === 'literal') {
          var choices = [''].concat(nodes.map(function (target) { return config.id_prefix + target.key; }));
          value = select(choices, field.value || '', function (id) {
            var target = nodes.find(function (n) { return config.id_prefix + n.key === id; });
            return target ? typeCaption(target.type) + ' · ' + target.key
              : enumLabel('schema_boolean', 'unset', labels.kind_reference);
          });
        } else if (['texts', 'references', 'typed_json'].indexOf(field.kind) !== -1 && field.source === 'literal') {
          value = element('textarea'); value.rows = 3; value.value = field.value || '';
        } else {
          value = input(field.value);
          if (field.kind === 'number' || field.kind === 'custom-number') value.inputMode = 'decimal';
        }
        if (field.source !== 'literal') {
          value.value = ownString(config.native_values, field.source, '');
          value.disabled = true;
        }
        value.addEventListener('input', function () { field.value = value.value; });
        value.addEventListener('change', function () { field.value = value.value; });
        holder.appendChild(label(config.value_label, value, 'seo.field.schema_value'));
      }
      kind.addEventListener('change', function () { field.kind = kind.value; renderValue(); });
      source.addEventListener('change', function () { field.source = source.value; renderValue(); });
      renderValue();
      var remove = element('button', labels.remove_property, 'button'); remove.type = 'button';
      remove.dataset.runevelCopy = 'seo.schema_editor.remove_property';
      remove.addEventListener('click', function () { node.fields.splice(index, 1); render(); });
      row.appendChild(remove); return row;
    }
    function render() {
      container.replaceChildren();
      nodes.forEach(function (node, index) {
        var card = element('fieldset', undefined, 'runevel-schema-node');
        var nodeLegend = element('legend', typeCaption(node.type) + ' · ' + (index + 1));
        card.appendChild(nodeLegend);
        var type = input(node.type); type.setAttribute('list', typeList);
        if (node.key === invalidTypeKey) {
          type.setAttribute('aria-invalid', 'true');
          type.setAttribute('aria-describedby', validationError.id);
        }
        type.addEventListener('input', function () {
          node.type = type.value; nodeLegend.textContent = typeCaption(node.type) + ' · ' + (index + 1);
        });
        card.appendChild(label(config.type_label, type, 'seo.field.schema_type'));
        var identity = element('p', undefined, 'runevel-schema-identity');
        var identityLabel = element('span', labels.stable_id);
        identityLabel.dataset.runevelCopy = 'seo.schema_editor.stable_id';
        identity.appendChild(identityLabel); identity.appendChild(document.createTextNode(': '));
        identity.appendChild(element('code', config.id_prefix + node.key)); card.appendChild(identity);
        node.fields = Array.isArray(node.fields) ? node.fields : [];
        node.fields.forEach(function (field, i) { card.appendChild(fieldRow(node, field, i)); });
        var actions = element('div', undefined, 'runevel-schema-actions');
        var add = element('button', labels.add_property, 'button'); add.type = 'button';
        add.dataset.runevelCopy = 'seo.schema_editor.add_property';
        add.addEventListener('click', function () {
          if (node.fields.length >= 64) return;
          node.fields.push({property: '', label: '', kind: 'text', source: 'literal', value: ''}); render();
        });
        var remove = element('button', labels.remove_node, 'button'); remove.type = 'button';
        remove.dataset.runevelCopy = 'seo.schema_editor.remove_node';
        remove.addEventListener('click', function () { nodes.splice(index, 1); render(); });
        actions.appendChild(add); actions.appendChild(remove); card.appendChild(actions); container.appendChild(card);
      });
    }
    form.querySelector('[data-runevel-schema-add]').addEventListener('click', function () {
      if (nodes.length >= 100) return;
      var type = form.querySelector('[data-runevel-schema-template]').value;
      var bytes = new Uint8Array(8); window.crypto.getRandomValues(bytes);
      var key = 'node-' + Array.from(bytes).map(function (n) { return n.toString(16).padStart(2, '0'); }).join('');
      var fields = Object.keys(config.templates[type] || {}).map(function (property) {
        return {property: property, label: '', kind: config.templates[type][property], source: 'literal', value: ''};
      });
      nodes.push({key: key, type: type === 'generic' ? '' : type, fields: fields}); render();
    });
    form.addEventListener('submit', function () {
      form.querySelector('[name="editor_json"]').value = JSON.stringify(nodes.map(function (node) {
        return {key: node.key, type: node.type, fields: node.fields.map(function (field) {
          return {property: field.property, label: field.label, kind: field.kind, source: field.source, value: field.value};
        })};
      }));
    });
    root.querySelectorAll('.runevel-schema-form').forEach(function (submitted) {
      submitted.addEventListener('submit', function () {
        root.dataset.runevelSchemaState = 'loading'; root.setAttribute('aria-busy', 'true');
        var status = root.querySelector('.runevel-schema-status');
        status.textContent = config.loading_label; status.dataset.runevelCopy = 'seo.state.loading';
      });
    });
    render();
  });
}());
