/* Reader library page and the Continue button on series pages. */
(function () {
  'use strict';
  const config = window.mangaverseLibrary, text = config.text, PREFIX = 'mangaverse-state-v1:';
  const fill = (template, ...values) => values.reduce((result, value, index) => result.replace(new RegExp('%(' + (index + 1) + '\\$)?s'), () => value), template);
  const make = (tag, className, content) => { const node = document.createElement(tag); if (className) node.className = className; if (content !== undefined) node.textContent = content; return node; };
  let user = 0, nonce = '';

  function apiURL(route, query) {
    const url = new URL(config.rest, location.href);
    if (url.searchParams.has('rest_route')) url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + route);
    else url.pathname = url.pathname.replace(/\/$/, '') + route;
    for (const key in query || {}) url.searchParams.set(key, query[key]);
    return url.href;
  }
  async function request(url, options) {
    const response = await fetch(url, {cache: 'no-store', signal: AbortSignal.timeout ? AbortSignal.timeout(15000) : undefined, ...options});
    if (!response.ok) { const error = new Error('Request failed'); error.status = response.status; throw error; }
    return response;
  }
  // Identity comes from an uncached request, never from the (possibly cached) page.
  async function identify() {
    const {data} = await (await request(config.session, {method: 'POST', credentials: 'same-origin'})).json();
    user = data.can_sync ? data.user_id : 0; nonce = data.nonce;
  }
  const personal = (route, query, method) => request(apiURL(route, query), {method: method || 'GET', credentials: 'same-origin', headers: {'X-WP-Nonce': nonce}});

  const validItem = item => item && Number.isInteger(item.chapter_id) && item.chapter_id > 0 && Number.isInteger(item.page_index) && item.page_index > 0;
  /** Saved state on this device for one account; 0 is a guest. */
  function deviceState(owner) {
    const states = [];
    try {
      for (let index = 0; index < localStorage.length; index++) {
        const key = localStorage.key(index);
        if (!key.startsWith(PREFIX + owner + ':')) continue;
        try {
          const cache = JSON.parse(localStorage.getItem(key));
          states.push({key, series: Number(key.split(':').pop()), progress: validItem(cache.progress) ? cache.progress : null, bookmarks: Array.isArray(cache.bookmarks) ? cache.bookmarks.filter(validItem) : []});
        } catch { /* Skip damaged entries. */ }
      }
    } catch { /* Storage may be blocked. */ }
    return states;
  }
  async function details(items) {
    const ids = [...new Set(items.map(item => item.chapter_id))], found = new Map();
    for (let start = 0; start < ids.length; start += 100) {
      const list = await (await request(apiURL('/library/chapters', {ids: ids.slice(start, start + 100).join(',')}), {credentials: 'omit'})).json();
      for (const chapter of list) found.set(chapter.id, chapter);
    }
    return found;
  }
  /** Where "Continue" leads: the saved page, or the next chapter once this one is finished. */
  function target(item, chapter) {
    const finished = item.page_index >= chapter.page_count;
    if (finished && chapter.next) return {url: chapter.next.url, next: chapter.next.number};
    return {url: chapter.url + '#mv-resume', done: finished};
  }

  async function library(root) {
    const find = name => root.querySelector('[data-' + name + ']');
    const status = find('status'), retry = find('retry'), error = find('error'), size = {reading: 24, bookmarks: 50}, page = {reading: 0, bookmarks: 0};
    function cover(chapter) {
      const box = make('span', 'mangaverse-cover');
      if (chapter.series.cover) { const image = make('img'); image.src = chapter.series.cover; image.alt = ''; image.loading = 'lazy'; box.append(image); }
      else { const letter = make('span', '', [...chapter.series.title][0] || ''); letter.setAttribute('aria-hidden', 'true'); box.append(letter); }
      return box;
    }
    const chapterName = chapter => fill(text.chapter, chapter.number) + (chapter.title ? ' — ' + chapter.title : '');
    function readingRow(item, chapter) {
      const row = make('li'), info = make('div'), goal = target(item, chapter), series = make('a', 'mangaverse-library__title', chapter.series.title);
      series.href = chapter.series.url;
      const bar = make('progress'); bar.max = Math.max(1, chapter.page_count); bar.value = Math.min(item.page_index, bar.max); bar.setAttribute('aria-hidden', 'true');
      const link = make('a', 'wp-element-button', goal.next ? fill(text.next, goal.next) : text.continue); link.href = goal.url;
      link.setAttribute('aria-label', link.textContent + ': ' + chapter.series.title);
      info.append(series, make('span', '', chapterName(chapter)), make('span', 'mangaverse-library__page', goal.done ? text.caughtUp : fill(text.page, item.page_index, chapter.page_count)), bar, link);
      row.append(cover(chapter), info); return row;
    }
    function bookmarkRow(item, chapter) {
      const row = make('li'), link = make('a', 'mangaverse-library__mark'), info = make('span');
      link.href = chapter.url + '#mv-page-' + item.page_index;
      info.append(make('strong', '', chapter.series.title), make('span', '', chapterName(chapter) + ' · ' + fill(text.page, item.page_index, chapter.page_count)));
      if (item.label) info.append(make('em', '', item.label));
      link.append(cover(chapter), info);
      const remove = make('button', 'mangaverse-library__remove', text.remove); remove.type = 'button';
      remove.setAttribute('aria-label', fill(text.removeOf, chapter.series.title, item.page_index));
      remove.addEventListener('click', async () => {
        remove.disabled = true; error.hidden = true;
        try {
          if (user) await personal('/me/bookmarks/' + item.chapter_id + '/' + item.page_index, null, 'DELETE');
          forget(chapter.series.id, item);
          const near = (row.nextElementSibling || row.previousElementSibling)?.querySelector('button'); row.remove(); near?.focus(); empty();
        } catch { remove.disabled = false; error.textContent = text.notSaved; error.hidden = false; }
      });
      row.append(link, remove); return row;
    }
    /** Drops a bookmark from this device's copy, including a pending upload of it. */
    function forget(series, item) {
      const key = PREFIX + user + ':' + series, same = other => other?.chapter_id === item.chapter_id && other.page_index === item.page_index;
      try {
        const cache = JSON.parse(localStorage.getItem(key)); if (!cache) return;
        cache.bookmarks = (cache.bookmarks || []).filter(other => !same(other)); cache.ops = (cache.ops || []).filter(op => !same(op?.item));
        localStorage.setItem(key, JSON.stringify(cache));
      } catch (problem) { if (!user) throw problem; }
    }
    function empty() {
      for (const name of ['reading', 'bookmarks']) find('no-' + name).hidden = find(name).children.length > 0 || !root.querySelector('[data-more="' + name + '"]').hidden;
    }
    async function show(name, items, more) {
      const chapters = await details(items), row = name === 'reading' ? readingRow : bookmarkRow;
      find(name).append(...items.filter(item => chapters.has(item.chapter_id)).map(item => row(item, chapters.get(item.chapter_id))));
      root.querySelector('[data-more="' + name + '"]').hidden = !more; empty();
    }
    async function load(name) {
      const number = page[name] + 1, route = name === 'reading' ? '/me/history' : '/me/bookmarks';
      const response = await personal(route, {page: number, per_page: size[name]});
      let items = await response.json();
      if (name === 'reading') {
        // Positions this device has not uploaded yet are newer than the server's.
        const unsent = deviceState(user).filter(state => state.progress?.dirty);
        items = items.map(item => unsent.find(state => state.series === item.series_id)?.progress || item);
        if (number === 1) for (const state of unsent) if (!items.includes(state.progress)) items.unshift(state.progress);
      }
      page[name] = number;
      await show(name, items, number < Number(response.headers.get('X-WP-TotalPages')));
    }
    async function start() {
      retry.hidden = true; status.hidden = false; page.reading = page.bookmarks = 0; find('reading').replaceChildren(); find('bookmarks').replaceChildren();
      try {
        await identify();
        find('guest').hidden = user > 0;
        if (user) await Promise.all([load('reading'), load('bookmarks')]);
        else {
          const states = deviceState(0);
          await Promise.all([
            show('reading', states.map(state => state.progress).filter(Boolean).sort((a, b) => (b.saved_at || 0) - (a.saved_at || 0))),
            show('bookmarks', states.flatMap(state => state.bookmarks))
          ]);
        }
        status.hidden = true; find('content').hidden = false;
      } catch { status.textContent = text.failed; retry.hidden = false; }
    }
    retry.addEventListener('click', start);
    for (const button of root.querySelectorAll('[data-more]')) button.addEventListener('click', async () => { button.disabled = true; try { await load(button.dataset.more); } catch { error.textContent = text.failed; error.hidden = false; } button.disabled = false; });
    await start();
    // Going "back" from the reader must show the new position.
    window.addEventListener('pageshow', event => { if (event.persisted) start(); });
  }

  async function continueButton(link) {
    const series = Number(link.dataset.mvContinue);
    let item = null;
    try {
      // Guests are answered from the device alone, without a request to the server.
      if (document.body.classList.contains('logged-in')) {
        await identify();
        const local = deviceState(user).find(state => state.series === series)?.progress;
        item = user ? (local?.dirty ? local : await (await personal('/me/history/' + series)).json()) : local;
      } else item = deviceState(0).find(state => state.series === series)?.progress;
      if (!validItem(item)) return;
      const chapter = (await details([item])).get(item.chapter_id);
      if (!chapter) return;
      const goal = target(item, chapter);
      if (goal.done) return;
      link.href = goal.url; link.textContent = goal.next ? fill(text.next, goal.next) : fill(text.resume, chapter.number, item.page_index);
      link.hidden = false;
      // One main action: reading from the start becomes the quieter choice.
      link.parentElement.querySelector('[data-mv-start]')?.classList.add('mangaverse-button--secondary');
    } catch { /* The normal buttons stay as they are. */ }
  }

  for (const root of document.querySelectorAll('[data-mv-library]')) library(root);
  for (const link of document.querySelectorAll('[data-mv-continue]')) {
    continueButton(link);
    window.addEventListener('pageshow', event => { if (event.persisted) continueButton(link); });
  }
})();
