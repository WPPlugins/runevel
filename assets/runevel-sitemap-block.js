(function (wp, labels) {
    'use strict';

    if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components) {
        return;
    }

    const { createElement: h, Fragment, useEffect, useState } = wp.element;
    const { InspectorControls, useBlockProps } = wp.blockEditor;
    const { CheckboxControl, ComboboxControl, PanelBody, Placeholder, SelectControl, TextControl, ToggleControl } = wp.components;
    const title = labels.title || 'Runevel';
    const description = labels.description || '';

    function filters(options, value, onChange) {
        const choices = options || [];
        const keys = choices.map(option => option.value);
        const selected = value === '*' ? keys : value.split(',').filter(key => keys.includes(key));
        return choices.map(option => h(CheckboxControl, {
            key: option.value,
            label: option.label,
            checked: selected.includes(option.value),
            onChange(checked) {
                const remaining = selected.filter(key => key !== option.value);
                if (checked) {
                    remaining.push(option.value);
                }
                const all = remaining.length === keys.length && keys.every(key => remaining.includes(key));
                onChange(all ? '*' : remaining.join(','));
            }
        }));
    }

    function FindExcluded({ type, label, value, onChange }) {
        const [query, setQuery] = useState('');
        const [result, setResult] = useState({ query: '', options: [], failed: false });
        useEffect(() => {
            if (query === '') {
                return;
            }
            let active = true;
            const timer = setTimeout(async () => {
                const terms = new URLSearchParams({ type, search: query, per_page: '10', _fields: 'id,title' });
                const search = params => wp.apiFetch({ path: '/wp/v2/search?' + params.toString() });
                const requests = [search(terms)];
                const lookupSlug = type === 'post' && !/\s/.test(query);
                if (lookupSlug) {
                    const slugTerms = new URLSearchParams(terms);
                    slugTerms.set('runevel_sitemap_slug', query);
                    requests.unshift(search(slugTerms));
                }
                const responses = await Promise.allSettled(requests);
                if (!active) {
                    return;
                }
                const matches = new Map();
                let failed = false;
                for (const [index, response] of responses.entries()) {
                    if (response.status !== 'fulfilled' || !Array.isArray(response.value)) {
                        failed = true;
                        continue;
                    }
                    for (const item of response.value) {
                        const value = String(item.id);
                        if (matches.has(value)) {
                            continue;
                        }
                        const title = wp.htmlEntities.decodeEntities(item.title) || query;
                        const mayMatchSlug = type === 'term' || (lookupSlug && index === 0);
                        // WordPress filters the option labels against the text currently in the field.
                        const slug = mayMatchSlug && !title.toLowerCase().includes(query.toLowerCase()) ? ' · ' + query : '';
                        matches.set(value, { label: title + slug + ' (#' + value + ')', value });
                    }
                }
                setResult({ query, options: Array.from(matches.values()).slice(0, 10), failed });
            }, 250);
            return () => {
                active = false;
                clearTimeout(timer);
            };
        }, [query, type]);

        const excluded = new Set(value.split(',').map(id => id.trim().replace(/^0+(?=[0-9])/, '')));
        const options = result.query === query ? result.options.filter(option => !excluded.has(option.value)) : [];
        return h(ComboboxControl, {
            label,
            options,
            value: null,
            isLoading: query !== '' && result.query !== query,
            help: result.query === query && result.failed ? labels.searchError : undefined,
            onFilterValueChange: search => setQuery(search.trim()),
            onChange(id) {
                if (id && !excluded.has(id)) {
                    onChange(value.trim() === '' ? id : value + ', ' + id);
                }
                setQuery('');
            }
        });
    }

    const settings = {
        apiVersion: 3,
        title,
        description,
        category: 'widgets',
        icon: 'networking',
        attributes: {
            page: { type: 'number', default: 0 },
            post_types: { type: 'string', default: '*' },
            taxonomies: { type: 'string', default: '*' },
            sort: { type: 'string', default: 'default' },
            direction: { type: 'string', default: 'default' },
            show_dates: { type: 'boolean', default: false },
            hierarchy: { type: 'string', default: 'default' },
            groups: { type: 'string', default: 'default' },
            exclude_posts: { type: 'string', default: '' },
            exclude_terms: { type: 'string', default: '' }
        },
        edit({ attributes, setAttributes }) {
            const blockProps = useBlockProps();
            return h(Fragment, null,
                h(InspectorControls, null,
                    h(PanelBody, { title },
                        h(SelectControl, {
                            label: labels.sortLabel,
                            value: attributes.sort,
                            options: labels.sortOptions || [],
                            onChange: sort => setAttributes({ sort })
                        }),
                        attributes.sort !== 'default' && h(SelectControl, {
                            label: labels.directionLabel,
                            value: attributes.direction,
                            options: labels.directionOptions || [],
                            onChange: direction => setAttributes({ direction })
                        }),
                        h(SelectControl, {
                            label: labels.layoutLabel,
                            value: attributes.hierarchy,
                            options: labels.layoutOptions || [],
                            onChange: hierarchy => setAttributes({ hierarchy })
                        }),
                        h(SelectControl, {
                            label: labels.groupsLabel,
                            value: attributes.groups,
                            options: labels.groupsOptions || [],
                            onChange: groups => setAttributes({ groups })
                        }),
                        h(ToggleControl, {
                            label: labels.showDatesLabel,
                            checked: attributes.show_dates,
                            onChange: show_dates => setAttributes({ show_dates })
                        })
                    ),
                    h(PanelBody, { title: labels.postTypesLabel, initialOpen: false },
                        filters(labels.postTypes, attributes.post_types, post_types => setAttributes({ post_types }))
                    ),
                    h(PanelBody, { title: labels.taxonomiesLabel, initialOpen: false },
                        filters(labels.taxonomies, attributes.taxonomies, taxonomies => setAttributes({ taxonomies }))
                    ),
                    h(PanelBody, { title: labels.exclusionsLabel, initialOpen: false },
                        h(TextControl, {
                            label: labels.excludedPostsLabel,
                            help: labels.exclusionHelp,
                            value: attributes.exclude_posts,
                            onChange: exclude_posts => setAttributes({ exclude_posts })
                        }),
                        h(FindExcluded, {
                            type: 'post',
                            label: labels.findPostsLabel,
                            value: attributes.exclude_posts,
                            onChange: exclude_posts => setAttributes({ exclude_posts })
                        }),
                        h(TextControl, {
                            label: labels.excludedTermsLabel,
                            help: labels.exclusionHelp,
                            value: attributes.exclude_terms,
                            onChange: exclude_terms => setAttributes({ exclude_terms })
                        }),
                        h(FindExcluded, {
                            type: 'term',
                            label: labels.findTermsLabel,
                            value: attributes.exclude_terms,
                            onChange: exclude_terms => setAttributes({ exclude_terms })
                        })
                    )
                ),
                h('div', blockProps, h(Placeholder, { label: title }, description))
            );
        },
        save: () => null
    };

    wp.blocks.registerBlockType('runevel/sitemap', settings);
    wp.blocks.registerBlockType('navira/sitemap', Object.assign({}, settings, { supports: { inserter: false } }));
})(window.wp, window.RunevelSitemapBlockText || {});
