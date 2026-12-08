(function (wp, labels) {
    'use strict';
    if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components || !wp.serverSideRender
        || !labels.title || !labels.description) return;
    const h = wp.element.createElement;
    const ServerSideRender = wp.serverSideRender.ServerSideRender || wp.serverSideRender;
    if (typeof ServerSideRender !== 'function') return;
    function empty() {
        return h(wp.components.Placeholder, { label: labels.title }, labels.empty);
    }
    function loading() {
        return h(wp.components.Placeholder, { label: labels.title }, h(wp.components.Spinner), labels.loading);
    }
    function error() {
        return h(wp.components.Notice, { status: 'error', isDismissible: false }, labels.error);
    }
    for (const name of ['runevel/breadcrumbs', 'navira/breadcrumbs']) {
        wp.blocks.registerBlockType(name, {
            apiVersion: 3,
            title: labels.title,
            description: labels.description,
            category: 'widgets',
            icon: 'menu-alt',
            usesContext: ['postId', 'postType'],
            supports: { html: false, inserter: name === 'runevel/breadcrumbs' },
            attributes: {
                post_id: { type: 'integer', default: 0 },
                breadcrumb_title: { type: 'string', default: '' },
                primary_taxonomy: { type: 'string', default: '' },
                primary_term: { type: 'integer', default: 0 }
            },
            edit: function (props) {
                const postId = props.attributes.post_id || (props.context && props.context.postId) || 0;
                const attributes = Object.assign({}, props.attributes, { post_id: postId });
                const settings = labels.settingsUrl + (postId > 0 ? '&runevel_navigation_post=' + encodeURIComponent(postId) : '') + '#runevel-navigation';
                return h('div', wp.blockEditor.useBlockProps(),
                    h(ServerSideRender, { block: name, attributes: attributes, httpMethod: 'POST',
                        EmptyResponsePlaceholder: empty, ErrorResponsePlaceholder: error, LoadingResponsePlaceholder: loading }),
                    h('p', null, labels.note, ' ', h('a', { href: settings, target: '_blank', rel: 'noopener' }, labels.settings)));
            },
            save: function () { return null; }
        });
    }
})(window.wp, window.RunevelBreadcrumbBlockText || {});
