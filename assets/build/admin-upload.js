/* Upload screen: file checks, upload progress and the recent-uploads list. The form also works without it. */
(function () {
  'use strict';
  const config = window.mangaverseUpload, text = config.text;
  const form = document.getElementById('mv-upload-form');
  if (form) {
    const drop = form.querySelector('.mv-drop'), input = form.elements.archive, title = drop.querySelector('strong'), hint = drop.querySelector('[data-hint]');
    const number = form.elements.chapter_number, error = form.querySelector('.mv-error'), submit = form.querySelector('[type="submit"]');
    const bar = form.querySelector('progress'), label = form.querySelector('[data-progress]'), date = form.querySelector('[data-release]');
    const titleText = title.textContent, hintText = hint.textContent;
    let suggested = '';
    const fail = message => { error.textContent = message; error.hidden = !message; };
    const size = bytes => bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    function check(file) {
      const extension = file.name.split('.').pop().toLowerCase();
      if (!config.extensions.includes(extension)) return text.wrongType.replace('%s', file.name);
      if (file.size > config.maxBytes) return text.tooLarge.replace('%1$s', size(file.size)).replace('%2$s', size(config.maxBytes));
      return '';
    }
    function showFile() {
      const file = input.files[0];
      const problem = file ? check(file) : '';
      fail(problem);
      if (problem) input.value = '';
      const ok = file && !problem;
      drop.classList.toggle('has-file', Boolean(ok));
      title.textContent = ok ? file.name : titleText;
      hint.textContent = ok ? size(file.size) + ' · ' + text.change : hintText;
      // Offer the number in names like "chapter-12.5.cbz", without replacing one the user typed.
      const match = ok && file.name.replace(/\.[^.]+$/, '').match(/(?:ch(?:apter)?|ep(?:isode)?)[\s._-]*(\d{1,4}(?:\.\d{1,2})?)|^(\d{1,4}(?:\.\d{1,2})?)$/i);
      if (match && (!number.value || number.value === suggested)) number.value = suggested = String(Number(match[1] || match[2]));
    }
    input.addEventListener('change', showFile);
    for (const type of ['dragenter', 'dragover']) drop.addEventListener(type, () => drop.classList.add('is-over'));
    for (const type of ['dragleave', 'drop']) drop.addEventListener(type, () => drop.classList.remove('is-over'));
    const syncStatus = () => { const scheduled = form.elements.status.value === 'scheduled'; date.hidden = !scheduled; form.elements.release_date.required = scheduled; };
    form.addEventListener('change', syncStatus); syncStatus();
    function busy(on) { submit.disabled = on; bar.hidden = label.hidden = !on; }
    form.addEventListener('submit', event => {
      event.preventDefault(); fail('');
      const request = new XMLHttpRequest();
      request.open('POST', form.getAttribute('action')); busy(true); bar.value = 0; label.textContent = text.uploading.replace('%s', '0');
      request.upload.onprogress = progress => {
        if (!progress.lengthComputable) return;
        const percent = Math.round(progress.loaded / progress.total * 100);
        bar.value = percent; label.textContent = percent < 100 ? text.uploading.replace('%s', percent) : text.finishing;
      };
      request.onerror = () => { busy(false); fail(text.failed); };
      request.onload = () => {
        if (request.status < 400 && new URL(request.responseURL).searchParams.has('enqueued')) { location.assign(request.responseURL); return; }
        const page = new DOMParser().parseFromString(request.responseText, 'text/html');
        busy(false); fail(page.querySelector('.wp-die-message')?.textContent.trim() || text.failed);
      };
      request.send(new FormData(form));
    });
  }

  const list = document.querySelector('.mv-jobs__list'), empty = document.querySelector('.mv-jobs__empty'), refresh = document.querySelector('.mv-jobs__refresh');
  const make = (tag, className, content) => { const node = document.createElement(tag); node.className = className; if (content) node.textContent = content; return node; };
  async function post(action, fields) {
    const body = new FormData(); body.append('action', action); body.append('nonce', config.nonce);
    for (const key in fields || {}) body.append(key, fields[key]);
    const response = await fetch(config.ajax, {method: 'POST', body});
    return response.json();
  }
  function row(job) {
    const item = make('li', '');
    item.append(make('span', 'mv-jobs__name', job.label), make('span', 'mv-badge mv-badge--' + job.status, text.status[job.status] || job.status));
    const actions = make('span', '');
    const kind = {failed: 'retry', cancelled: 'retry', queued: 'cancel'}[job.status];
    if (kind) {
      const button = make('button', 'button button-small', text[kind]); button.type = 'button';
      button.setAttribute('aria-label', text[kind] + ': ' + job.label);
      button.addEventListener('click', async () => { button.disabled = true; try { await post('mangaverse_queue_action', {job_action: kind, job_id: job.id}); } finally { load(); } });
      actions.append(button);
    } else if (job.status === 'done') {
      for (const [key, url] of [['edit', job.edit], ['view', job.url]]) if (url) { const link = make('a', '', text[key]); link.href = url; actions.append(link, ' '); }
    }
    item.append(actions);
    if (job.status === 'running') { const bar = make('progress', ''); bar.max = 100; bar.value = job.progress; bar.setAttribute('aria-label', job.label); item.append(bar); }
    const note = [job.when, job.message].filter(Boolean).join(' · ');
    if (note) item.append(make('span', 'mv-jobs__note', note));
    return item;
  }
  let last = '';
  async function load() {
    refresh.disabled = true;
    try {
      const result = await post('mangaverse_jobs_list');
      if (!result.success) throw new Error('Request refused');
      // Redraw only on change, so focus on a button is not lost while polling.
      const state = JSON.stringify(result.data.jobs);
      if (state !== last) { last = state; list.replaceChildren(...result.data.jobs.map(row)); }
      empty.hidden = result.data.jobs.length > 0; empty.textContent = text.none;
    } catch { empty.hidden = false; empty.textContent = text.listFailed; } finally { refresh.disabled = false; }
  }
  refresh.addEventListener('click', load); load();
  setInterval(() => { if (!document.hidden) load(); }, 5000);
})();
