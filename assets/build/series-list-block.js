/* Block editor controls for series lists; the list itself is rendered by PHP. */
(function (wp) {
  'use strict';
  const {createElement: el, Fragment} = wp.element, {__} = wp.i18n, ServerSideRender = wp.serverSideRender.ServerSideRender || wp.serverSideRender.default || wp.serverSideRender;
  const {InspectorControls, useBlockProps} = wp.blockEditor, {PanelBody, SelectControl, RangeControl, TextControl, ToggleControl, Disabled} = wp.components;
  const NAME = 'mangaverse/series-list', next = {__nextHasNoMarginBottom: true, __next40pxDefaultSize: true};
  const sources = {updated: __('Latest updates', 'wp-mangaverse'), popular: __('Popular series', 'wp-mangaverse'), newest: __('New series', 'wp-mangaverse')};
  wp.blocks.registerBlockType(NAME, {
    apiVersion: 3, title: __('Manga series', 'wp-mangaverse'), category: 'widgets', icon: 'grid-view',
    description: __('A row of series: latest updates, popular or new.', 'wp-mangaverse'),
    supports: {html: false, align: ['wide', 'full']},
    attributes: {
      source: {type: 'string', default: 'updated'}, period: {type: 'string', default: 'month'}, count: {type: 'integer', default: 6}, columns: {type: 'integer', default: 6},
      genre: {type: 'string', default: ''}, title: {type: 'string', default: ''}, more: {type: 'boolean', default: true}
    },
    variations: Object.keys(sources).map(source => ({name: source, title: sources[source], icon: {updated: 'update', popular: 'star-filled', newest: 'plus-alt'}[source], attributes: {source}, isActive: ['source'], scope: ['inserter', 'transform']})),
    edit: function ({attributes, setAttributes}) {
      const genres = wp.data.useSelect(select => select('core').getEntityRecords('taxonomy', 'manga_genre', {per_page: 100, hide_empty: true}), []) || [];
      const set = name => value => setAttributes({[name]: value});
      return el(Fragment, null,
        el(InspectorControls, null, el(PanelBody, {title: __('Series', 'wp-mangaverse')},
          el(SelectControl, {...next, label: __('Show', 'wp-mangaverse'), value: attributes.source, options: Object.keys(sources).map(value => ({value, label: sources[value]})), onChange: set('source')}),
          attributes.source === 'popular' && el(SelectControl, {...next, label: __('Based on views', 'wp-mangaverse'), value: attributes.period, options: [{value: 'week', label: __('in the last 7 days', 'wp-mangaverse')}, {value: 'month', label: __('in the last 30 days', 'wp-mangaverse')}, {value: 'all', label: __('of all time', 'wp-mangaverse')}], onChange: set('period')}),
          el(SelectControl, {...next, label: __('Genre', 'wp-mangaverse'), value: attributes.genre, options: [{value: '', label: __('All genres', 'wp-mangaverse')}].concat(genres.map(term => ({value: term.slug, label: wp.htmlEntities.decodeEntities(term.name)}))), onChange: set('genre')}),
          el(RangeControl, {...next, label: __('Number of series', 'wp-mangaverse'), value: attributes.count, min: 1, max: 24, onChange: set('count')}),
          el(RangeControl, {...next, label: __('Columns', 'wp-mangaverse'), help: __('Fewer are used when there is not enough room.', 'wp-mangaverse'), value: attributes.columns, min: 2, max: 8, onChange: set('columns')}),
          el(TextControl, {...next, label: __('Title', 'wp-mangaverse'), placeholder: sources[attributes.source], value: attributes.title, onChange: set('title')}),
          el(ToggleControl, {__nextHasNoMarginBottom: true, label: __('Show “See all” link', 'wp-mangaverse'), checked: attributes.more, onChange: set('more')})
        )),
        el('div', useBlockProps(), el(Disabled, null, el(ServerSideRender, {block: NAME, attributes}))));
    },
    save: () => null
  });
})(window.wp);
