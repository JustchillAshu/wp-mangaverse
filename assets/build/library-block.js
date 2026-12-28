/* Editor preview; the block itself is rendered by PHP and filled in for each reader. */
(function (blocks, element, editor, i18n) {
  'use strict';
  const el = element.createElement, __ = i18n.__;
  blocks.registerBlockType('mangaverse/library', {
    apiVersion: 3, title: __('Manga library', 'wp-mangaverse'), category: 'widgets', icon: 'book-alt',
    description: __('Shows each reader where they left off, and their bookmarks.', 'wp-mangaverse'),
    supports: {html: false, multiple: false},
    edit: () => el('div', editor.useBlockProps({style: {padding: '2rem', border: '1px dashed currentColor', borderRadius: '8px', textAlign: 'center'}}),
      el('strong', null, __('Manga library', 'wp-mangaverse')),
      el('p', null, __('Each reader sees their own “Continue reading” list and bookmarks here.', 'wp-mangaverse'))),
    save: () => null
  });
  blocks.registerBlockType('mangaverse/coins', {
    apiVersion: 3, title: __('Manga coins', 'wp-mangaverse'), category: 'widgets', icon: 'money-alt',
    description: __('Balance, membership, coin packs and history.', 'wp-mangaverse'),
    supports: {html: false, multiple: false},
    edit: () => el('div', editor.useBlockProps({style: {padding: '2rem', border: '1px dashed currentColor', borderRadius: '8px', textAlign: 'center'}}),
      el('strong', null, __('Manga coins', 'wp-mangaverse')),
      el('p', null, __('Each reader sees their own coins, membership and history here.', 'wp-mangaverse'))),
    save: () => null
  });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.i18n);
