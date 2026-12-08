(function (wp, definitions) {
    'use strict';
    const h = wp.element.createElement;

    Object.entries(definitions).forEach(function ([name, definition]) {
        wp.blocks.registerBlockType(name, {
            apiVersion: definition.apiVersion,
            title: definition.title,
            category: 'widgets',
            attributes: definition.attributes,
            supports: definition.supports,
            edit: function () {
                return h('div', wp.blockEditor.useBlockProps(),
                    h(wp.components.Placeholder, { label: definition.title }, definition.message));
            },
            save: function () { return null; }
        });
    });
})(window.wp, window.RunevelManagedBlocks || {});
