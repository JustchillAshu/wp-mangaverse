(function () {
  'use strict';
  const root = document.getElementById('mangaverse-reader-root');
  if (!root || root.dataset.disabled === '1') return;
  const text = window.mangaverseReaderText;
  const status = document.getElementById('mv-reader-status');
  const container = document.getElementById('mv-reader-pages');
  const jump = document.getElementById('mv-reader-jump');
  const jumpLabel = document.getElementById('mv-reader-jump-label');
  const progress = document.getElementById('mv-reader-progress');
  const toolbar = document.querySelector('.mv-reader-toolbar');
  const modes = document.getElementById('mv-reader-modes');
  const modeSelect = document.getElementById('mv-reader-mode');
  const direction = document.getElementById('mv-reader-direction');
  const cover = document.getElementById('mv-reader-cover');
  const coverLabel = document.getElementById('mv-reader-cover-label');
  const paging = document.getElementById('mv-reader-paging');
  const previousButton = document.getElementById('mv-reader-previous');
  const nextButton = document.getElementById('mv-reader-next');
  const controls = document.getElementById('mv-reader-controls');
  const appearance = document.getElementById('mv-reader-appearance');
  const fit = document.getElementById('mv-reader-fit');
  const brightness = document.getElementById('mv-reader-brightness');
  const fullscreen = document.getElementById('mv-reader-fullscreen');
  const autoScroll = document.getElementById('mv-reader-autoscroll');
  const speed = document.getElementById('mv-reader-speed');
  const continueChapter = document.getElementById('mv-reader-continue');
  const announcement = document.getElementById('mv-reader-announcement');
  const settings = document.getElementById('mv-reader-settings');
  const panel = document.getElementById('mv-reader-panel');
  const dock = document.querySelector('.mv-reader-dock');
  let lastY = 0, syncSegments = () => {};
  // Page tracking uses the bar's fixed height so hiding it never shifts the saved position.
  const inset = () => toolbar.offsetHeight;
  function showBars(visible) {
    document.body.classList.toggle('mv-bars-hidden', !visible);
    if (!visible) document.body.classList.add('mv-reading');
  }
  function trackScroll() {
    const y = Math.max(0, window.scrollY), delta = y - lastY;
    if (Math.abs(delta) < 6) return;
    lastY = y;
    if (mode !== 'vertical' || !panel.hidden) return;
    showBars(delta < 0 || y < 80);
  }
  function openPanel(open, focus = true) {
    panel.hidden = !open; settings.setAttribute('aria-expanded', String(open));
    document.body.classList.toggle('mv-panel-open', open);
    if (open) showBars(true);
    if (focus) (open ? panel : settings).focus({preventScroll:true});
  }
  function buildSegments() {
    const updates = [];
    for (const select of document.querySelectorAll('select[data-segmented]')) {
      const group = document.createElement('div'); group.className = 'mv-segments';
      group.setAttribute('role','group'); group.setAttribute('aria-label', select.labels[0].textContent);
      const buttons = [...select.options].map(option => button(option.textContent, () => {
        select.value = option.value; select.dispatchEvent(new Event('change',{bubbles:true}));
      }));
      group.append(...buttons); select.after(group);
      select.classList.add('mv-segmented'); select.tabIndex = -1; select.setAttribute('aria-hidden','true');
      updates.push(() => buttons.forEach((node,index) => {
        node.setAttribute('aria-pressed', String(select.selectedIndex === index)); node.disabled = select.disabled;
      }));
    }
    syncSegments = () => updates.forEach(update => update());
  }
  let nextChapter = document.getElementById('mv-reader-chapter-next');
  let previousChapter = document.getElementById('mv-reader-chapter-previous');
  let navigationReady = false, swapped = false;
  // The one locked chapter the server opened for this reader on this page.
  const unlocked = root.dataset.private;
  let autoFrame = 0, autoLast = 0, continuing = false, suspended = false, endArmed = false;
  let mode = 'vertical', currentPage = 0, groups = [], groupIndex = 0;
  let state, currentChapter, pendingResume;
  // Library links: #mv-resume continues at the saved position, #mv-page-N opens a bookmark.
  let entry = /^#mv-(resume|page-(\d+))$/.exec(location.hash);
  if (entry) history.replaceState(history.state,'',location.pathname+location.search);
  let controller, observer, resizeObserver, model, slots = [], pages = [], mounted = new Map(), frame = 0;
  const pageLabel = index => text.page.replace('%s', index);
  function updateNavigation(data) {
    const bottom = document.getElementById('mv-reader-chapters');
    const quick = document.querySelector('.mv-reader-chapter-quick');
    bottom.replaceChildren(); if (quick) quick.replaceChildren();
    previousChapter = nextChapter = null;
    for (const key of ['previous','next']) {
      const chapter = data[key];
      if (!chapter) continue;
      const url = new URL(chapter.url,location.href);
      if (url.origin !== location.origin) continue;
      const anchor = document.createElement('a'); anchor.href = url.href;
      anchor.id = 'mv-reader-chapter-'+key; anchor.textContent = key==='next'?text.nextChapter:text.previousChapter;
      anchor.dataset.locked = chapter.is_locked?'1':'0'; anchor.rel = key==='next'?'next':'prev';
      bottom.append(anchor);
      if (quick) { const copy=anchor.cloneNode(true); copy.id='mv-reader-toolbar-chapter-'+key; quick.append(copy); }
      if (key==='next') nextChapter=anchor; else previousChapter=anchor;
    }
    continueChapter.disabled = mode !== 'vertical' || !nextChapter || nextChapter.dataset.locked === '1';
    navigationReady = true;
  }
  function openChapter(link) {
    if (!link || !navigationReady) return;
    const url = new URL(link.href,location.href), slug = url.searchParams.get('mangaverse_chapter');
    if (url.origin !== location.origin || !slug || slug.length>100) return;
    // The server decides what a locked chapter shows this reader.
    if (link.dataset.locked === '1') { location.assign(link.href); return; }
    swapped = true; navigationReady = false; stopScroll(); root.dataset.chapter=slug;
    history.pushState({mangaverse:true},'',url.href); window.scrollTo({top:0,behavior:'instant'}); load();
  }
  function savePreferences() {
    try { sessionStorage.setItem('mangaverse-reader-controls', JSON.stringify({appearance:appearance.value,brightness:brightness.value,speed:speed.value,continue:continueChapter.checked})); } catch { /* Storage is optional. */ }
  }
  function applyAppearance() {
    document.body.dataset.appearance = appearance.value;
    root.style.setProperty('--mv-brightness', String(Number(brightness.value) / 100));
    savePreferences();
  }
  function stopScroll() {
    if (autoFrame) cancelAnimationFrame(autoFrame);
    autoFrame = autoLast = 0;
    autoScroll.textContent = text.startScroll; autoScroll.setAttribute('aria-pressed','false');
  }
  function maybeContinue() {
    if (!model || !endArmed || continuing || !continueChapter.checked || continueChapter.disabled || !nextChapter) return;
    if (window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 2) {
      continuing = true; stopScroll(); openChapter(nextChapter);
    }
  }
  function scrollTick(now) {
    if (!model || mode !== 'vertical' || document.hidden) { stopScroll(); return; }
    if (autoLast) window.scrollBy({top:Number(speed.value) * Math.min(100,now-autoLast)/1000,behavior:'instant'});
    autoLast = now;
    if (window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 2) { stopScroll(); maybeContinue(); return; }
    autoFrame = requestAnimationFrame(scrollTick);
  }
  function toggleScroll() {
    if (autoFrame) { stopScroll(); return; }
    if (!model || mode !== 'vertical' || document.hidden) return;
    endArmed = true; openPanel(false, !panel.hidden);
    autoScroll.textContent = text.stopScroll; autoScroll.setAttribute('aria-pressed','true');
    autoFrame = requestAnimationFrame(scrollTick);
  }
  async function toggleFullscreen() {
    try {
      if (document.fullscreenElement) await document.exitFullscreen();
      else if (document.fullscreenEnabled && document.documentElement.requestFullscreen) await document.documentElement.requestFullscreen();
      else announcement.textContent = text.fullscreenFailed;
    } catch { announcement.textContent = text.fullscreenFailed; }
  }
  const button = (label, action) => {
    const node = document.createElement('button');
    node.type = 'button'; node.textContent = label; node.addEventListener('click', action);
    return node;
  };
  function apiURL(path) {
    const url = new URL(root.dataset.rest, window.location.href);
    const [route,query]=path.split('?');
    if (url.searchParams.has('rest_route')) url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + route);
    else url.pathname = url.pathname.replace(/\/$/, '') + route;
    if(query)for(const [key,value] of new URLSearchParams(query))url.searchParams.set(key,value);
    return url.href;
  }
  function position() {
    if(!model||!pages[currentPage]||!currentChapter)return null;
    const height=model.offsets[currentPage+1]-model.offsets[currentPage];
    const y=inset()-container.getBoundingClientRect().top-model.offsets[currentPage];
    return {series_id:Number(root.dataset.seriesId),chapter_id:currentChapter.id,chapter_slug:currentChapter.slug,url:currentChapter.url,page_index:pages[currentPage].index,scroll_percentage:mode==='vertical'?Math.max(0,Math.min(100,y/height*100)):0};
  }
  function resumePosition(saved) {
    if(!saved||!Number.isInteger(saved.page_index)||!Number.isInteger(saved.chapter_id))return;
    if(currentChapter?.id!==saved.chapter_id){
      const url=new URL(saved.url,location.href);if(url.origin!==location.origin)return;
      pendingResume=saved;const link=document.createElement('a');link.href=url.href;openChapter(link);return;
    }
    const index=pages.findIndex(page=>page.index===saved.page_index);if(index<0)return;
    goPage(index);
    if(mode==='vertical'&&saved.scroll_percentage){
      const extra=(model.offsets[index+1]-model.offsets[index])*Math.max(0,Math.min(100,saved.scroll_percentage))/100;
      window.scrollBy({top:extra,behavior:'instant'});lastY=window.scrollY;render();
    }
  }
  async function get(path, signal, personal = false) {
    const response = await fetch(apiURL(path), personal
      ? { signal, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-WP-Nonce': root.dataset.nonce } }
      : { signal, credentials: 'omit', headers: { Accept: 'application/json' } });
    if (!response.ok) { const error = new Error('API failure'); error.status = response.status; throw error; }
    return response.json();
  }
  function unmount(index) {
    const img = mounted.get(index);
    if (img) { img.onload = img.onerror = null; img.removeAttribute('src'); img.remove(); }
    slots[index].replaceChildren(); slots[index].setAttribute('aria-hidden', 'true'); mounted.delete(index);
    slots[index].classList.remove('mv-reader-page--mounted');
  }
  function mount(index) {
    const slot = slots[index], page = pages[index];
    slot.replaceChildren(); slot.removeAttribute('aria-hidden');
    slot.classList.add('mv-reader-page--mounted');
    const img = document.createElement('img');
    img.alt = pageLabel(page.index); img.width = page.width; img.height = page.height;
    img.decoding = 'async'; img.draggable = false;
    img.onerror = () => {
      if (mounted.get(index) !== img) return;
	  stopScroll();
	  img.onerror = null;
      img.removeAttribute('src'); img.hidden = true;
      slot.classList.remove('mv-reader-page--mounted');
      const error = document.createElement('div'); error.className = 'mv-reader-image-error';
      const label = document.createElement('p'); label.textContent = pageLabel(page.index) + ': ' + text.imageFailed;
      error.append(label, button(text.retry, () => { unmount(index); mount(index); })); slot.append(error);
    };
    mounted.set(index, img); slot.append(img); img.src = page.url;
  }
  function render() {
    frame = 0;
    if (suspended) return;
    if (!model || !slots.length) return;
    if (mode !== 'vertical') { renderPaged(); return; }
    const y = Math.max(0, inset() - container.getBoundingClientRect().top);
    const range = model.range(y, Math.max(0, window.innerHeight - inset()));
    // Pages behind the bar become visible when it hides.
    range.start = Math.min(range.start, model.pageAt(Math.max(0, y - inset())));
    currentPage = range.current;
    for (const index of mounted.keys()) if (index < range.start || index >= range.end) unmount(index);
    for (let index = range.start; index < range.end; index++) if (!mounted.has(index)) mount(index);
    jump.value = String(range.current);
    progress.textContent = text.pageCount.replace('%1$s', pages[range.current].index).replace('%2$s', pages.length);
    showProgress((y + window.innerHeight - inset()) / model.offsets.at(-1));
    state?.observe(position());
    if (window.scrollY > 8) endArmed = true;
    maybeContinue();
  }
  function showProgress(value) { toolbar.style.setProperty('--mv-progress', String(Math.max(0, Math.min(1, value)))); }
  function schedule() { if (!suspended && !frame) frame = requestAnimationFrame(render); }
  function resize() {
    if (!model || suspended) return;
    if (mode !== 'vertical') { renderPaged(); return; }
    container.style.maxWidth = fit.value === 'page' ? Math.max(1,Math.min(800,...pages.map(page => Math.max(160,window.innerHeight-inset())*page.width/page.height)))+'px' : '';
    model.resize(container.clientWidth);
    // Use measured positions to avoid accumulated subpixel rounding on long chapters.
    const top = container.getBoundingClientRect().top;
    model.offsets = slots.map(slot => slot.getBoundingClientRect().top - top);
    model.offsets.push(slots.at(-1).getBoundingClientRect().bottom - top);
    schedule();
  }
  function renderPaged() {
    if (!pages.length) return;
    const doublePage = mode === 'spread' && window.innerWidth >= 768;
    groups = window.MangaverseSpreads(pages, doublePage, cover.checked);
    groupIndex = Math.max(0, groups.findIndex(group => group.includes(currentPage)));
    const active = groups[groupIndex];
    currentPage = active[0];
    container.dataset.direction = paging.dataset.direction = direction.value;
    container.style.height = Math.max(160, window.innerHeight - inset() - dock.offsetHeight - 28) + 'px';
    for (const index of mounted.keys()) if (!active.includes(index)) unmount(index);
    slots.forEach((slot, index) => { slot.hidden = !active.includes(index); });
    for (const index of active) if (!mounted.has(index)) mount(index);
    jump.value = String(currentPage);
    progress.textContent = active.length === 1
      ? text.pageCount.replace('%1$s', pages[currentPage].index).replace('%2$s', pages.length)
      : text.pageRange.replace('%1$s', pages[active[0]].index).replace('%2$s', pages[active[1]].index).replace('%3$s', pages.length);
    showProgress((active.at(-1) + 1) / pages.length);
    previousButton.disabled = groupIndex === 0;
    nextButton.disabled = groupIndex === groups.length - 1;
    state?.observe(position());
  }
  function goPage(index) {
    if (!model || !Number.isInteger(index) || !slots[index]) return;
    stopScroll();
    currentPage = index;
    if (mode !== 'vertical') { renderPaged(); return; }
    resize();
    const top = window.scrollY + container.getBoundingClientRect().top + model.offsets[index] - inset() + 1;
    window.scrollTo({top, behavior:'instant'}); lastY = window.scrollY; render();
  }
  function turn(delta) {
    if (mode === 'vertical' || !groups[groupIndex + delta]) return;
    goPage(groups[groupIndex + delta][0]);
  }
  function configureMode() {
    if (!model) return;
    const anchor = currentPage;
    observer?.disconnect(); resizeObserver?.disconnect();
    for (const index of mounted.keys()) unmount(index);
    root.dataset.mode = mode; showBars(true);
    direction.disabled = mode === 'vertical';
    autoScroll.disabled = speed.disabled = mode !== 'vertical';
    continueChapter.disabled = mode !== 'vertical' || !nextChapter || nextChapter.dataset.locked === '1';
    coverLabel.hidden = mode !== 'spread'; paging.hidden = mode === 'vertical';
    syncSegments();
    container.style.height = '';
    container.style.maxWidth = '';
    slots.forEach((slot, index) => {
      slot.hidden = mode !== 'vertical';
      slot.style.aspectRatio = mode === 'vertical' ? pages[index].width + ' / ' + pages[index].height : 'auto';
    });
    if (mode === 'vertical') {
      if ('IntersectionObserver' in window) {
        observer = new IntersectionObserver(schedule);
        for (const slot of slots) observer.observe(slot);
      }
    } else { window.scrollTo({top:0,behavior:'instant'}); }
    if ('ResizeObserver' in window) {
      resizeObserver = new ResizeObserver(resize); resizeObserver.observe(container);
      resizeObserver.observe(toolbar);
    }
    goPage(anchor);
  }
  let viewTimer;
  /** Counts a view after five seconds of reading, once per chapter in 12 hours on this device. */
  function countView(chapter) {
    clearTimeout(viewTimer);
    viewTimer = setTimeout(() => {
      if (document.hidden) { countView(chapter); return; }
      const now = Date.now(), key = 'mangaverse-viewed', seen = {};
      try {
        for (const [id,time] of Object.entries(JSON.parse(localStorage.getItem(key) || '{}'))) if (now-time < 43200000) seen[id] = time;
        if (seen[chapter.id]) return;
        seen[chapter.id] = now; localStorage.setItem(key, JSON.stringify(seen));
      } catch { return; /* Without storage repeats cannot be recognized, so do not count. */ }
      fetch(apiURL('/chapters/'+chapter.id+'/view'), {method:'POST',credentials:'omit',keepalive:true}).catch(() => {});
    }, 5000);
  }
  function clear() {
    clearTimeout(viewTimer);
    state?.leave();
    stopScroll();
    observer?.disconnect(); resizeObserver?.disconnect();
    if (frame) cancelAnimationFrame(frame);
    frame = 0;
    for (const index of mounted.keys()) unmount(index);
    container.replaceChildren(); jump.replaceChildren(); jump.hidden = jumpLabel.hidden = true;
    modes.hidden = true; groups = []; currentPage = 0; root.dataset.mode = 'vertical'; container.style.height = '';
    controls.hidden = settings.hidden = paging.hidden = true; showProgress(0); container.style.maxWidth = ''; continuing = false; endArmed = false;
    progress.textContent = ''; model = null; slots = []; pages = [];
  }
  async function load() {
    suspended = false; showBars(true); document.body.classList.remove('mv-reading'); lastY = 0;
    navigationReady = false;
    announcement.replaceChildren();
    controller?.abort(); clear(); status.replaceChildren(document.createTextNode(text.loading)); status.hidden = false;
    const active = new AbortController(); controller = active;
    const timeout = setTimeout(() => active.abort(), 20000);
    try {
      const chapter = await get('/series/' + root.dataset.seriesId + '/chapters/' + encodeURIComponent(root.dataset.chapter), active.signal);
      if (controller !== active || suspended) return;
      currentChapter=chapter;
      const heading=text.chapter.replace('%s',String(chapter.chapter_number).replace(/(\.\d*?[1-9])0+$|\.0+$/,'$1'));
      document.querySelector('.mv-reader-toolbar h1').textContent=heading+(chapter.title?' — '+chapter.title:'');
      document.title=document.querySelector('.mv-reader-toolbar h1').textContent;
      try {
        const navigation = await get('/chapters/'+chapter.id+'/navigation',active.signal);
        if (controller !== active || suspended) return;
        updateNavigation(navigation);
      } catch {
        if (controller !== active || suspended) return;
        updateNavigation({previous:null,next:null});
        announcement.replaceChildren(document.createTextNode(text.navigationFailed+' '),button(text.retry,load));
      }
      const paid = chapter.is_locked && unlocked === root.dataset.chapter;
      if (chapter.is_locked && !paid && swapped) { location.reload(); return; }
      if (chapter.is_locked && !paid) { openPanel(false, false); status.textContent = text.locked; return; }
      const manifest = await get((paid ? '/me' : '') + '/chapters/' + chapter.id + '/pages', active.signal, paid);
      if (controller !== active || suspended) return;
      if (!Array.isArray(manifest.pages) || manifest.pages.length > 5000) throw new Error('Invalid manifest');
      if (!manifest.pages.length) { status.textContent = text.empty; return; }
      pages = manifest.pages;
      let previous = -1;
      for (const page of pages) {
        const url = new URL(page.url, window.location.href);
        if (!Number.isInteger(page.index) || page.index <= previous || !(page.width > 0) || !(page.height > 0) || !Number.isFinite(page.width) || !Number.isFinite(page.height) || !['http:', 'https:'].includes(url.protocol)) throw new Error('Invalid page');
        previous = page.index;
      }
      model = new window.MangaverseReaderWindow(pages);
      const fragment = document.createDocumentFragment();
      pages.forEach((page, index) => {
        const slot = document.createElement('div'); slot.className = 'mv-reader-page';
        slot.style.aspectRatio = page.width + ' / ' + page.height; slot.setAttribute('aria-hidden', 'true');
        fragment.append(slot); slots.push(slot);
        const option = document.createElement('option'); option.value = String(index); option.textContent = pageLabel(page.index); jump.append(option);
      });
      container.append(fragment); status.hidden = true; jump.hidden = jumpLabel.hidden = modes.hidden = false;
      controls.hidden = settings.hidden = false; if (!paid) countView(chapter);
      configureMode();
      const entered = entry; entry = null;
      if (entered?.[2]) goPage(pages.findIndex(page => page.index === Number(entered[2])));
      state.enter(chapter).then(()=>{if(controller!==active)return;if(entered&&!entered[2]&&state.saved){resumePosition(state.saved);return;}if(pendingResume?.chapter_id===chapter.id){const saved=pendingResume;pendingResume=null;resumePosition(saved);}}).catch(()=>state.message(text.syncPending,true));
    } catch (error) {
      if (controller !== active || suspended) return;
      clear(); openPanel(false, false); status.textContent = error.status === 403 ? text.locked : error.status === 404 ? text.missing : text.failed;
      if (![403, 404].includes(error.status)) status.append(' ', button(text.retry, load));
    } finally { clearTimeout(timeout); }
  }
  jump.addEventListener('change', () => {
    goPage(Number(jump.value));
  });
  modeSelect.addEventListener('change', () => { mode = modeSelect.value; fit.value = mode === 'vertical' ? 'width' : 'page'; root.dataset.fit = fit.value; configureMode(); });
  direction.addEventListener('change', renderPaged);
  cover.addEventListener('change', renderPaged);
  previousButton.addEventListener('click', () => turn(-1));
  nextButton.addEventListener('click', () => turn(1));
  document.addEventListener('keydown', event => {
    if (!model || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.repeat || event.target.closest('input,select,textarea,button,a,[contenteditable]')) return;
    if (event.key.toLowerCase() === 'f') { event.preventDefault(); toggleFullscreen(); return; }
    if (event.key === ' ' && mode === 'vertical') { event.preventDefault(); toggleScroll(); return; }
    if (event.key === '[' || event.key === ']') {
      const link = event.key === '[' ? previousChapter : nextChapter;
      if (link) { event.preventDefault(); stopScroll(); openChapter(link); }
      return;
    }
    if (event.key === 'Home' || event.key === 'End') { event.preventDefault(); goPage(event.key === 'Home' ? 0 : pages.length-1); return; }
    if (event.key === 'PageDown' || event.key === 'PageUp') {
      event.preventDefault();
      if (mode === 'vertical') goPage(Math.max(0,Math.min(pages.length-1,currentPage+(event.key==='PageDown'?1:-1))));
      else turn(event.key==='PageDown'?1:-1);
      return;
    }
    if (mode === 'vertical') { if (event.key.startsWith('Arrow')) stopScroll(); return; }
    const forward = direction.value === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
    const backward = direction.value === 'rtl' ? 'ArrowRight' : 'ArrowLeft';
    if (event.key === forward || event.key === backward) { event.preventDefault(); turn(event.key === forward ? 1 : -1); }
  });
  settings.addEventListener('click', () => openPanel(panel.hidden));
  document.getElementById('mv-reader-panel-close').addEventListener('click', () => openPanel(false));
  document.addEventListener('keydown', event => { if (event.key === 'Escape' && !panel.hidden) openPanel(false); });
  for (const bar of [toolbar, dock]) bar.addEventListener('focusin', () => showBars(true));
  container.addEventListener('click', event => {
    if (!model || event.target.closest('button')) return;
    if (!panel.hidden) { openPanel(false, false); return; }
    const side = event.clientX / window.innerWidth;
    if (mode !== 'vertical' && (side < .3 || side > .7)) { turn((side > .7) === (direction.value === 'ltr') ? 1 : -1); return; }
    showBars(document.body.classList.contains('mv-bars-hidden'));
  });
  let touchStart;
  container.addEventListener('pointerdown', event => { if (event.pointerType === 'touch' && mode !== 'vertical') touchStart = {x:event.clientX,y:event.clientY}; });
  container.addEventListener('pointercancel', () => { touchStart = null; });
  container.addEventListener('pointerup', event => {
    if (!touchStart || event.pointerType !== 'touch') return;
    const dx = event.clientX - touchStart.x, dy = event.clientY - touchStart.y; touchStart = null;
    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) turn((dx > 0) === (direction.value === 'rtl') ? 1 : -1);
  });
  window.addEventListener('scroll', () => { trackScroll(); schedule(); }, { passive: true });
  appearance.addEventListener('change', applyAppearance);
  brightness.addEventListener('input', applyAppearance);
  speed.addEventListener('input', savePreferences);
  fit.addEventListener('change', () => { const anchor = currentPage; root.dataset.fit = fit.value; resize(); goPage(anchor); });
  autoScroll.addEventListener('click', toggleScroll);
  fullscreen.addEventListener('click', toggleFullscreen);
  continueChapter.disabled = mode !== 'vertical' || !nextChapter || nextChapter.dataset.locked === '1';
  continueChapter.addEventListener('change', () => { savePreferences(); });
  document.addEventListener('click',event=>{
    const link=event.target.closest('.mv-reader-chapter-quick a, #mv-reader-chapters a');
    if (!link || event.button!==0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault(); openChapter(link);
  });
  window.addEventListener('popstate',()=>{
    const url=new URL(location.href);
    const slug=url.searchParams.get('mangaverse_chapter') || decodeURIComponent(url.pathname.replace(/\/$/,'').split('/').at(-1));
    if (slug) { swapped = true; root.dataset.chapter=slug; window.scrollTo({top:0,behavior:'instant'}); load(); }
  });
  window.addEventListener('wheel', stopScroll, {passive:true});
  window.addEventListener('touchstart', stopScroll, {passive:true});
  document.addEventListener('visibilitychange', () => { if (document.hidden) stopScroll(); });
  document.addEventListener('fullscreenchange', () => {
    fullscreen.textContent = document.fullscreenElement ? text.exitFullscreen : text.fullscreen;
    fullscreen.setAttribute('aria-pressed',String(Boolean(document.fullscreenElement))); resize();
  });
  window.addEventListener('resize', resize, { passive: true });
  window.addEventListener('pagehide', () => {
    state?.leave();
    suspended = true; controller?.abort(); observer?.disconnect(); resizeObserver?.disconnect();
    if (autoFrame) cancelAnimationFrame(autoFrame);
    autoFrame = autoLast = 0;
    if (frame) cancelAnimationFrame(frame);
    frame = 0;
    // Let the browser own DOM/image disposal during cross-document navigation.
    // The bfcache snapshot still contains only the bounded viewport image window.
  });
  window.addEventListener('pageshow', event => { if (event.persisted) load(); });
  try {
    const saved = JSON.parse(sessionStorage.getItem('mangaverse-reader-controls') || '{}');
    if (['dark','light','sepia'].includes(saved.appearance)) appearance.value = saved.appearance;
    if (Number(saved.brightness)>=20 && Number(saved.brightness)<=100) brightness.value = saved.brightness;
    if (Number(saved.speed)>=10 && Number(saved.speed)<=200) speed.value = saved.speed;
    continueChapter.checked = saved.continue === true;
  } catch { /* Private browsing/storage restrictions must not break reading. */ }
  fullscreen.hidden = !document.fullscreenEnabled || !document.documentElement.requestFullscreen;
  if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
  state=new window.MangaverseReaderState({apiURL,sessionURL:root.dataset.session,series:Number(root.dataset.seriesId),text,current:position,resume:resumePosition});
  buildSegments();
  document.addEventListener('change', syncSegments);
  root.dataset.fit = fit.value; applyAppearance(); syncSegments(); load();
})();
