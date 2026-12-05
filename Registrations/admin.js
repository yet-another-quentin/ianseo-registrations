/*
 * Registrations — administration page. Depends on i18n.js and window.RG_CONTEXT (provided by index.php).
 * Single state, full re-render through innerHTML: every value coming from the database or a visitor goes through
 * esc() / th(). Settings and the manual addition being edited live in state (draft, add) so a re-render never loses
 * input.
 */
(function () {
  'use strict';
  let ctx = window.RG_CONTEXT;
  const { t, locale } = window.RGi18n.make(ctx.lang);
  const app = document.getElementById('rg-admin');

  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  // Translation with escaped params, for use inside HTML
  const th = (key, params) => {
    if (!params) return t(key);
    const p = {};
    for (const k in params) p[k] = esc(params[k]);
    return t(key, p);
  };

  const ST = { PENDING: 0, VALIDATED: 1, REFUSED: 2, WAITING: 3, PROPOSED: 4, WITHDRAWN: 5 };
  const PRIORITY = { 1: 'high', 0: 'normal', '-1': 'low' };

  const state = {
    tab: 'requests', filter: 'todo', selected: new Set(), busy: false, flash: '', flashErr: false,
    notes: {},   // notes being typed, per request (kept across re-renders until saved)
    proposing: null,   // proposal being prepared: {id (unit), to, until, force}
    fixing: null,      // correction of a file request being edited: {id, license, division, class, face, sessions, ack, exclude, reason}
    file: null,        // file being imported: {name, table, preview, mapping, result, profileName}
    showText: null,    // unit whose proposal text is shown (to send by hand)
    draft: null,
    add: null,
    channel: ctx.channel || 'stable', update: null, updateMsg: '',
    ts: { site: ctx.form.turnstileSite, secret: '', trustCf: ctx.form.trustCf },
    formUrl: ctx.form.formUrl || '',
  };

  function freshDraft() {
    const s = ctx.settings;
    return JSON.parse(JSON.stringify({
      source: s.source, directImport: s.directImport, waitlist: s.waitlist, proposalDays: s.proposalDays,
      quotas: s.quotas || {}, configs: s.configs || [], layout: s.layout || {}, deduceLayout: !!s.deduceLayout, form: s.form, image: s.image, mails: s.mails,
    }));
  }
  function freshAdd() {
    return { q: '', results: null, searching: false, offer: null, division: '', face: 0, sessions: new Set(), onFull: {}, email: '', comment: '', note: '' };
  }
  state.draft = freshDraft();
  state.add = freshAdd();

  // ---------- labels ----------

  const sessionLabel = s => t('session.label', { n: s.order }) + (s.name ? ' – ' + s.name : '');
  const sessionByOrder = o => ctx.sessions.find(s => s.order === o);
  const fmtDateTime = d => (d ? new Date(d).toLocaleString(locale, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '');
  function faceLabel(key) {
    const f = ctx.faceKeys.find(x => x.key === key);
    if (!f) return key;
    const k = 'face.' + f.family;
    return t(k) !== k ? t(k, { w: f.width }) : f.names.join(' / ');
  }
  function coupleLabel(key) {
    if (!key) return '?';
    const i = key.indexOf('|');
    return key.slice(0, i) + ' · ' + faceLabel(key.slice(i + 1));
  }
  const coupleOf = key => ctx.couples.find(c => c.key === key);

  // ---------- API ----------

  async function api(action, body) {
    const r = await fetch('api.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ action }, body || {})),
    });
    let j;
    try { j = await r.json(); } catch (e) { throw new Error('HTTP ' + r.status); }
    if (j && j.error) throw new Error(j.error);
    return j;
  }

  async function run(fn, okMsg) {
    if (state.busy) return;
    state.busy = true;
    render();
    try {
      const res = await fn();
      if (res && res.tour) ctx = res;
      flash(typeof okMsg === 'function' ? okMsg(res) : okMsg, false);
    } catch (e) {
      flash(t('admin.failed', { error: e.message }), true);
    } finally {
      state.busy = false;
      render();
    }
  }

  let flashTimer;
  function flash(m, err) {
    state.flash = m || '';
    state.flashErr = !!err;
    clearTimeout(flashTimer);
    if (m) flashTimer = setTimeout(() => { state.flash = ''; render(); }, 6000);
  }

  // ---------- actions ----------

  function saveSettings() {
    run(async () => {
      const res = await api('settings', { settings: state.draft });
      ctx = res;
      state.draft = freshDraft();
      return res;
    }, t('admin.saved'));
  }

  // Posts List load lines to IANSEO, which imports them and shows its report in another tab. The tab must be opened
  // during the click (popup blockers stop windows opened after a network call): callers pass it.
  function postListLoad(lines, win) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = ctx.listLoadUrl;
    const ta = document.createElement('textarea');
    ta.name = 'txtList';
    ta.value = lines.join('\n');
    const flag = document.createElement('input');
    flag.type = 'hidden';
    flag.name = 'TextList';
    flag.value = '1';
    form.append(ta, flag);
    // blocked anyway (no window): the report replaces this page
    form.target = win ? 'rg-listload' : '_self';
    form.style.display = 'none';
    document.body.appendChild(form);
    form.submit();
    form.remove();
    // back here, the page is refreshed: the entries now exist in IANSEO
    const refresh = () => { window.removeEventListener('focus', refresh); api('context').then(res => { ctx = res; render(); }).catch(() => {}); };
    window.addEventListener('focus', refresh);
    setTimeout(refresh, 8000);
  }

  async function doValidate(ids, win) {
    let res;
    try {
      res = await api('validate', { ids });
    } catch (e) {
      if (win) win.close();
      throw e;
    }
    state.selected.clear();
    if (!res.lines.length) {
      if (win) win.close();
      flash(t('requests.nothingToImport'));
      return api('context');
    }
    postListLoad(res.lines, win);
    return api('context');
  }

  function validate(ids) {
    if (!ids.length || state.busy) return;
    const over = overfilled(ids);
    if (over.length && !window.confirm(t('requests.overConfirm', { list: over.join(', ') }))) return;
    const win = window.open('', 'rg-listload');
    run(() => doValidate(ids, win), t('requests.importOpened'));
  }

  // Sessions (bow type quotas, distance and face) that taking these units would overfill: units that hold no place
  // yet (waiting list, validated but missing in IANSEO) take one now.
  function overfilled(ids) {
    const over = new Set();
    const count = {};
    for (const { req, unit } of unitRows()) {
      if (!ids.includes(unit.id)) continue;
      if (!(unit.state === ST.WAITING || (unit.state === ST.VALIDATED && unit.ianseo === 'missing'))) continue;
      const p = ctx.places[unit.session];
      if (!p) continue;
      const s = sessionByOrder(unit.session);
      const label = s ? sessionLabel(s) : String(unit.session);
      const add = k => (count[unit.session + '|' + k] = (count[unit.session + '|' + k] || 0) + 1);
      if (add('*') > p.free) over.add(label);
      const d = p.divisions[req.division];
      if (d && add('d' + req.division) > d.free) over.add(label + ' (' + req.division + ')');
      if (p.layout && add('c' + req.couple) > coupleFree(p, req.couple)) over.add(label + ' (' + coupleLabel(req.couple) + ')');
    }
    return [...over];
  }

  // Places left for a distance and face in a session with a target layout (core.php rg_couple_free())
  function coupleFree(p, key) {
    if (p.deduced) {
      const m = /^(.*)\|[a-z0-9]+-(\d+)$/.exec(key || '');
      const size = m ? m[1] + '|' + m[2] : null;
      return size !== null && size in p.sizes ? p.sizes[size] : p.open;
    }
    return p.couples[key] ? p.couples[key].free : 0;
  }

  function setState(action, ids) {
    if (!ids.length) return;
    run(async () => { state.selected.clear(); return api(action, { ids }); }, t('admin.saved'));
  }

  // Saved on its own (not through run()): a note left while another action is running must not be dropped.
  function saveNote(id) {
    if (!(id in state.notes)) return;
    const note = state.notes[id];
    api('note', { id, note }).then(res => {
      ctx = res;
      if (state.notes[id] === note) delete state.notes[id];
      flash(t('admin.saved'));
    }, e => flash(t('admin.failed', { error: e.message }), true)).then(render);
  }

  // ----- proposals -----

  const isoDay = d => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const defaultUntil = () => isoDay(new Date(Date.now() + 86400000 * (ctx.settings.proposalDays || 3)));
  const fmtDay = d => (d ? new Date(d + 'T12:00:00').toLocaleDateString(locale, { weekday: 'long', day: 'numeric', month: 'long' }) : '');

  // Opens the proposal form of a unit: the freed place of its own session (offer), or another session
  function startProposal(unit, same) {
    const others = ctx.sessions.filter(s => s.capacity > 0 && s.order !== unit.session);
    state.proposing = { id: unit.id, same, to: same ? unit.session : (others[0] || {}).order, until: defaultUntil(), force: false };
    state.showText = null;
    render();
  }

  function sendProposal() {
    const p = state.proposing;
    if (!p || !p.to) return;
    run(async () => {
      const res = await api('propose', { id: p.id, to: p.to, until: p.until, force: p.force });
      state.proposing = null;
      // not emailed (no Mailer, email switched off, no address): the text to send is shown
      state.showText = res.mailed ? null : p.id;
      return res;
    }, res => t(res && res.mailed ? 'proposal.mailed' : 'admin.saved'));
  }

  // Freed place offered to the first archer of a session's waiting list
  function offerFirst(order) {
    const first = unitRows().filter(({ req, unit }) => !req.excluded && unit.state === ST.WAITING && unit.session === order)
      .sort((a, b) => a.unit.rank - b.unit.rank)[0];
    if (!first) return;
    state.tab = 'requests';
    state.filter = 'waitlist';
    startProposal(first.unit, true);
  }

  function answer(id, value) {
    run(() => api('answer', { id, answer: value }), t('admin.saved'));
  }

  // Text of a proposal, for the organiser to send by email or read on the phone
  function proposalText(req, unit) {
    const label = o => { const s = sessionByOrder(o); return s ? sessionLabel(s) + (s.start ? ' (' + fmtDay(s.start.slice(0, 10)) + ' ' + s.start.slice(11, 16) + ')' : '') : String(o); };
    const p = { firstName: req.firstName, tour: ctx.tour.name, from: label(unit.session), to: label(unit.offered), until: fmtDay(unit.until) };
    return t(unit.offered === unit.session ? 'offer.text' : 'proposal.text', p);
  }

  function deleteRequest(id) {
    if (!window.confirm(t('requests.deleteConfirm'))) return;
    run(() => api('delete', { id }), t('admin.saved'));
  }

  // ----- manual addition -----

  async function search() {
    const a = state.add;
    if (!a.q.trim() || a.searching) return;
    a.searching = true;
    a.offer = null;
    render();
    try {
      a.results = (await api('search', { q: a.q })).archers;
    } catch (e) {
      a.results = [];
      flash(t('admin.failed', { error: e.message }), true);
    } finally {
      a.searching = false;
      render();
    }
  }

  function pick(code) {
    run(async () => {
      const offer = await api('offer', { code });
      const a = state.add;
      a.offer = offer;
      a.division = offer.divisions.length ? offer.divisions[0].id : '';
      a.face = 0;
      a.sessions = new Set();
      a.onFull = {};
      return offer;
    }, '');
  }

  const addDivision = () => (state.add.offer ? state.add.offer.divisions.find(d => d.id === state.add.division) : null);
  // Availability of the sessions for the face chosen (0 = the category's default face, the first one)
  function addFace() {
    const d = addDivision();
    if (!d) return null;
    return d.faces.find(f => f.id === state.add.face) || d.faces[0] || null;
  }

  function addPayload() {
    const a = state.add;
    const face = addFace();
    const sessions = [...a.sessions];
    const reason = s => (face && face.sessions[s] ? face.sessions[s].reason : '');
    return {
      code: a.offer.archer.code, division: a.division, face: a.face, sessions,
      wait: sessions.filter(s => reason(s) && a.onFull[s] === 'wait'),
      force: sessions.filter(s => reason(s) && a.onFull[s] !== 'wait'),
      email: a.email, comment: a.comment, note: a.note,
    };
  }

  function submitAdd(andImport) {
    if (state.busy || !state.add.offer || !state.add.sessions.size) return;
    const payload = addPayload();
    const win = andImport ? window.open('', 'rg-listload') : null;
    run(async () => {
      let res;
      try {
        res = await api('add', payload);
      } catch (e) {
        if (win) win.close();
        throw e;
      }
      ctx = res;
      state.add = freshAdd();
      if (!andImport) return res;
      const req = ctx.requests.find(r => r.id === res.id);
      const ids = req ? req.units.filter(u => u.state === ST.PENDING).map(u => u.id) : [];
      if (!ids.length) { if (win) win.close(); return res; }
      return doValidate(ids, win);
    }, andImport ? t('requests.importOpened') : t('add.done'));
  }

  // ----- target configurations -----

  const perTarget = () => (ctx.sessions.find(s => s.perTarget > 0) || { perTarget: 4 }).perTarget;
  function newConfigId() {
    let i = 1;
    while (state.draft.configs.some(c => c.id === 'c' + i)) i++;
    return 'c' + i;
  }
  const halves = n => (n % 2 === 0 && n > 1 ? [n / 2, n / 2] : [n]);

  // One configuration per distance and face of the archers already there, whole targets of that face. Nobody yet:
  // the default faces of the main distance (the one most categories shoot at).
  function suggestConfigs() {
    const d = state.draft;
    let couples = ctx.couples.filter(c => c.used);
    if (!couples.length) {
      const n = {};
      for (const c of ctx.couples) n[c.distance] = (n[c.distance] || 0) + c.categories.length;
      const main = Object.keys(n).sort((a, b) => n[b] - n[a])[0];
      couples = ctx.couples.filter(c => c.distance === main && c.defaultFor.length);
    }
    for (const c of couples) {
      const exists = d.configs.some(x => x.distance === c.distance && x.slots.every(s => s.face === c.face));
      if (exists) continue;
      d.configs.push({
        id: newConfigId(), name: c.distance + ' · ' + faceLabel(c.face), distance: c.distance,
        slots: halves(perTarget()).map(n => ({ face: c.face, archers: n })),
      });
    }
    render();
  }

  function addConfig() {
    const d = state.draft;
    const c = ctx.couples[0];
    d.configs.push({
      id: newConfigId(), name: '', distance: c ? c.distance : (ctx.distances[0] || ''),
      slots: halves(perTarget()).map(n => ({ face: c ? c.face : (ctx.faceKeys[0] || {}).key, archers: n })),
    });
    render();
  }

  // ---------- updates ----------

  async function checkUpdate(force) {
    try {
      state.update = await api('update-check', { force: !!force });
      state.updateMsg = state.update.error ? t('update.checkFailed', { error: state.update.error }) : '';
    } catch (e) {
      state.updateMsg = t('update.checkFailed', { error: e.message });
    }
    render();
  }

  async function setChannel(channel) {
    try {
      await api('update-channel', { channel });
      state.channel = channel;
      await checkUpdate(true);
    } catch (e) {
      flash(t('admin.failed', { error: e.message }), true);
      render();
    }
  }

  function installUpdate() {
    run(async () => {
      const res = await api('update-install');
      state.update = null;
      state.updateMsg = t('update.done', { version: res.version });
      return res;
    }, '');
  }

  // ---------- rendering ----------

  function render() {
    const focus = document.activeElement && document.activeElement.id;
    const fileSource = ctx.settings.source === 'file';
    const tabs = ['requests', 'add'].concat(fileSource ? ['file', 'report'] : [], ['places', 'settings']);
    if (!tabs.includes(state.tab)) state.tab = 'requests';
    app.innerHTML = [
      renderHeader(),
      renderAlerts(),
      state.flash ? `<div class="rg-alert ${state.flashErr ? 'rg-err' : 'rg-ok'}">${esc(state.flash)}</div>` : '',
      `<div class="rg-tabs">${tabs.map(k => `<button type="button" class="rg-tab ${state.tab === k ? 'on' : ''}" data-tab="${k}">${th('tab.' + k)}</button>`).join('')}</div>`,
      state.tab === 'requests' ? renderRequests() : '',
      state.tab === 'add' ? renderAdd() : '',
      state.tab === 'file' ? renderFile() : '',
      state.tab === 'report' ? renderReport() : '',
      state.tab === 'places' ? renderPlaces() + renderConfigs() + renderImage() : '',
      state.tab === 'settings' ? renderSettings() : '',
    ].join('');
    bind();
    if (focus) {
      const el = document.getElementById(focus);
      if (el) el.focus();
    }
  }

  function renderHeader() {
    let upd = '';
    if (ctx.isAdmin) {
      const u = state.update;
      upd = `<span class="rg-upd">
        <label>${th('update.channel')} <select id="rg-channel" ${state.busy ? 'disabled' : ''}>
          ${['stable', 'latest'].map(c => `<option value="${c}" ${state.channel === c ? 'selected' : ''}>${th('update.channel.' + c)}</option>`).join('')}
        </select></label>
        ${u && u.available ? `<span>${th('update.available', { latest: u.latest, current: ctx.version })}</span>
          <button type="button" id="rg-update" ${state.busy ? 'disabled' : ''}>${th('update.install')}</button>` : ''}
        ${u && !u.available && !u.error ? `<span class="rg-muted">${th('update.upToDate')}</span>` : ''}
        <button type="button" class="rg-linkbtn" id="rg-update-check">${th('update.check')}</button>
        ${state.updateMsg ? `<span>${esc(state.updateMsg)}</span>` : ''}
      </span>`;
    }
    // a test build (latest channel, or the sources in development) is marked, as in the menu
    const test = ctx.testBuild ? ` <span title="${esc(t('update.testBuild'))}">🧪</span>` : '';
    return `<div class="rg-head"><h2>${th('admin.title')}</h2><span class="rg-muted">v${esc(ctx.version)}${test}</span>${upd}</div>`;
  }

  function renderAlerts() {
    const a = [];
    if (!ctx.lookupCount) a.push(['rg-err', th('alert.noLookup', { ioc: ctx.tour.ioc || '?', url: ctx.syncUrl })]);
    if (!ctx.sessions.some(s => s.capacity > 0)) a.push(['rg-err', th('alert.noSessions')]);
    for (const s of ctx.sessions) {
      const p = ctx.places[s.order];
      if (!p) continue;
      if (p.mismatch.length) {
        const names = p.mismatch.map(id => (ctx.settings.configs.find(c => c.id === id) || { name: id }).name || id);
        a.push(['rg-warn', th('alert.mismatch', { n: s.order, list: names.join(', '), per: s.perTarget })]);
      }
      if (p.layout && p.targets > s.targets) a.push(['rg-warn', th('alert.overTargets', { n: s.order, planned: p.targets, targets: s.targets })]);
      const outside = Object.keys(p.outside || {});
      if (outside.length) {
        a.push(['rg-warn', th('alert.outside', { n: s.order, count: outside.reduce((n, k) => n + p.outside[k], 0), list: outside.map(coupleLabel).join(', ') })]);
      }
      // places freed (refusal, entry deleted in IANSEO…) while archers wait: the organiser decides who goes up
      const waiting = waitingCount(s.order);
      if (waiting && p.free) {
        a.push(['rg-warn', th('alert.waitlistFree', { n: s.order, free: p.free, waiting })
          + ` <button type="button" data-offer-first="${s.order}">${th('act.offerFirst')}</button>`]);
      }
    }
    return a.map(([c, m]) => `<div class="rg-alert ${c}">${m}</div>`).join('');
  }

  // ----- requests -----

  // One row per unit (request × session). A request without any unit (a file row whose sessions are unmapped or
  // already asked for elsewhere) still gets a row: a placeholder unit, id ≤ 0, never selectable.
  function unitRows() {
    const out = [];
    for (const req of ctx.requests) {
      if (!req.units.length) out.push({ req, unit: { id: -req.id, session: 0, state: -1, placeholder: true } });
      for (const unit of req.units) out.push({ req, unit });
    }
    return out;
  }

  // File requests: 'error', 'warn' (warnings not accepted) or 'ok'
  function fileStatus(req) {
    const d = req.data;
    if (!d || !d.issues) return 'ok';
    if (d.issues.errors.length) return 'error';
    if (d.issues.warnings.length && !d.ack) return 'warn';
    return 'ok';
  }
  const issueText = m => t('issue.' + m.k, m.p || {});

  const waitingCount = order => unitRows().filter(({ req, unit }) => !req.excluded && unit.state === ST.WAITING && unit.session === order).length;
  const isGone = (req, unit) => req.excluded || unit.state === ST.REFUSED || unit.state === ST.WITHDRAWN;

  // an archer in IANSEO in a session the request does not ask for is shown once, on the request's first unit
  // a file row to fix or to check, or missing from the last export, is shown on its first row
  const firstRow = (req, unit) => unit.placeholder || req.units[0].id === unit.id;
  const FILTERS = {
    todo: ({ req, unit }) => unit.ianseo === 'toDelete' || unit.expired || (req.elsewhere.length > 0 && firstRow(req, unit))
      || (!req.excluded && fileStatus(req) !== 'ok' && firstRow(req, unit)) || (req.data && req.data.missing && !req.excluded && firstRow(req, unit))
      || (!unit.placeholder && !isGone(req, unit) && (unit.state === ST.PENDING || unit.ianseo === 'missing')),
    waitlist: ({ req, unit }) => !req.excluded && unit.state === ST.WAITING,
    proposals: ({ req, unit }) => !req.excluded && unit.state === ST.PROPOSED,
    validated: ({ unit }) => unit.state === ST.VALIDATED,
    refused: ({ req, unit }) => isGone(req, unit),
    all: () => true,
  };

  function filteredRows() {
    const rows = unitRows().filter(FILTERS[state.filter]);
    if (state.filter === 'waitlist') rows.sort((a, b) => a.unit.session - b.unit.session || a.unit.rank - b.unit.rank);
    return rows;
  }

  function renderRequests() {
    const all = unitRows();
    const counts = {};
    for (const f in FILTERS) counts[f] = all.filter(FILTERS[f]).length;
    const rows = filteredRows();
    const sel = rows.filter(r => state.selected.has(r.unit.id));
    const nValidate = sel.filter(r => r.unit.state === ST.PENDING).length;
    const nPromote = sel.filter(r => r.unit.state === ST.WAITING).length;
    const nReimport = sel.filter(r => r.unit.ianseo === 'missing').length;
    const nRefuse = sel.filter(r => !isGone(r.req, r.unit)).length;
    return `<div class="rg-box">
      <div class="rg-row">${Object.keys(FILTERS).map(f =>
        `<button type="button" class="rg-filter ${state.filter === f ? 'on' : ''}" data-filter="${f}">${th('requests.' + f)} (${counts[f]})</button>`).join('')}</div>
      ${rows.length ? `<div class="rg-row">
        <button type="button" class="rg-primary" id="rg-validate-sel" ${nValidate && !state.busy ? '' : 'disabled'}>${th('requests.validateSel', { n: nValidate })}</button>
        ${counts.waitlist ? `<button type="button" class="rg-primary" id="rg-promote-sel" ${nPromote && !state.busy ? '' : 'disabled'}>${th('requests.promoteSel', { n: nPromote })}</button>` : ''}
        ${nReimport ? `<button type="button" id="rg-reimport-sel" ${state.busy ? 'disabled' : ''}>${th('requests.reimportSel', { n: nReimport })}</button>` : ''}
        <button type="button" id="rg-refuse-sel" ${nRefuse && !state.busy ? '' : 'disabled'}>${th('requests.refuseSel')}</button>
        <span class="rg-muted rg-small">${th('requests.help')}</span>
      </div>
      <div class="rg-scroll"><table class="rg-table rg-requests">
        <tr><th><input type="checkbox" id="rg-all" ${sel.length === rows.length ? 'checked' : ''}></th>
          <th>${th('requests.date')}</th><th>${th('requests.archer')}</th><th>${th('requests.category')}</th>
          <th>${th('requests.session')}</th><th>${th('requests.state')}</th><th>${th('requests.ianseo')}</th>
          <th>${th('requests.contact')}</th><th></th></tr>
        ${rows.map(renderRow).join('')}
      </table></div>` : `<p class="rg-muted">${th('requests.none')}</p>`}
    </div>`;
  }

  function renderRow({ req, unit }) {
    const s = sessionByOrder(unit.session);
    let st = unit.placeholder ? '–' : th('state.' + unit.state);
    if (unit.state === ST.WAITING) {
      st += `<div class="rg-small">${th('requests.rank', { n: unit.rank })}</div>
        <label class="rg-small">${th('requests.priority')} <select class="rg-prio" data-id="${unit.id}" ${state.busy ? 'disabled' : ''}>
          ${[1, 0, -1].map(p => `<option value="${p}" ${unit.priority === p ? 'selected' : ''}>${th('priority.' + PRIORITY[p])}</option>`).join('')}
        </select></label>`;
    }
    if (unit.forced) st += `<div class="rg-warn-text rg-small">${th('requests.forced')}</div>`;
    if (unit.waited && unit.state !== ST.WAITING) st += `<div class="rg-muted rg-small">${th('requests.waited')}</div>`;
    if (unit.state === ST.PROPOSED) {
      st += `<div class="rg-small">${th(unit.offered === unit.session ? 'proposal.offer' : 'proposal.other', { n: unit.offered, until: fmtDay(unit.until) })}</div>`;
      if (unit.expired) st += `<div class="rg-warn-text rg-small">${th('proposal.expired')}</div>`;
    }
    if (unit.from) st += `<div class="rg-muted rg-small">${th('requests.movedFrom', { n: unit.from })}</div>`;
    let ianseo = unit.ianseo ? `<span class="rg-ianseo rg-${esc(unit.ianseo)}" title="${unit.ianseo === 'missing' ? esc(t('ianseo.missingHelp')) : unit.ianseo === 'toDelete' ? esc(t('ianseo.toDeleteHelp')) : ''}">${th('ianseo.' + unit.ianseo)}</span>` : '';
    if (req.elsewhere.length && !isGone(req, unit)) ianseo += `<div class="rg-warn-text rg-small">${th('requests.elsewhere', { list: req.elsewhere.join(', ') })}</div>`;
    const acts = [];
    const act = (a, label) => acts.push(`<button type="button" data-act="${a}" data-id="${unit.id}">${th(label)}</button>`);
    const ready = fileStatus(req) === 'ok';
    if (req.source === 'file' && firstRow(req, unit)) acts.push(`<button type="button" data-fix="${req.id}">${th('act.fix')}</button>`);
    if (!req.excluded && !unit.placeholder) {
      if (unit.state === ST.PENDING) {
        if (ready) act('validate', 'act.validate');
        if (ctx.settings.waitlist) act('wait', 'act.wait');
        act('propose', 'act.propose');
        act('refuse', 'act.refuse');
      } else if (unit.state === ST.WAITING) {
        act('promote', 'act.promote');
        act('offer', 'act.offer');
        act('propose', 'act.propose');
        act('refuse', 'act.refuse');
      } else if (unit.state === ST.PROPOSED) {
        act('ans-accept', 'answer.accept');
        if (unit.offered !== unit.session) act('ans-acceptWait', 'answer.acceptWait');
        act('ans-refuseWait', 'answer.refuseWait');
        act('ans-refuse', 'answer.refuse');
        act('ans-cancel', 'answer.cancel');
        act('text', 'act.text');
      } else if (unit.state === ST.VALIDATED) {
        if (unit.ianseo === 'missing') act('reimport', 'act.reimport');
        act('withdraw', 'act.withdraw');
      } else act('reset', 'act.reset');
    }
    // a file request is deleted by the next import if still in the file: no delete button, set it aside instead
    const neverImported = req.units.every(u => !u.imported);
    if (req.source !== 'file' && neverImported && firstRow(req, unit)) acts.push(`<button type="button" class="rg-linkbtn" data-del="${req.id}">${th('act.delete')}</button>`);
    const face = req.faceName ? req.faceName : (req.couple ? faceLabel(req.couple.split('|')[1]) : '');
    return `<tr class="rg-st-${unit.state}">
      <td>${unit.placeholder ? '' : `<input type="checkbox" class="rg-sel" value="${unit.id}" ${state.selected.has(unit.id) ? 'checked' : ''}>`}</td>
      <td class="rg-nowrap">${esc(fmtDateTime(req.registered))}<div class="rg-muted rg-small">${th('source.' + req.source)}${req.data ? ' · ' + th('file.line', { n: req.data.line }) : ''}</div></td>
      <td><span class="rg-nowrap"><b>${esc(req.lastName)}</b> ${esc(req.firstName)}</span><div class="rg-muted rg-small">${esc(req.code)} · ${esc(req.club)}</div>${firstRow(req, unit) ? renderIssues(req) : ''}</td>
      <td><span class="rg-nowrap">${esc(req.division)} ${esc(req.class)}</span><div class="rg-muted rg-small">${esc(face)}</div></td>
      <td>${unit.placeholder ? '–' : esc(s ? sessionLabel(s) : t('session.label', { n: unit.session }))}</td>
      <td>${st}</td>
      <td class="rg-ianseo-col">${ianseo}</td>
      <td class="rg-contact">${esc(req.email)}${req.comment ? `<div class="rg-comment">${esc(req.comment)}</div>` : ''}
        <textarea class="rg-note" aria-label="${esc(t('requests.note'))}" title="${esc(t('requests.note'))}" id="rg-note-${unit.id}" data-id="${req.id}" rows="2" maxlength="1000" placeholder="${esc(t('requests.notePlaceholder'))}">${esc(req.id in state.notes ? state.notes[req.id] : req.note)}</textarea></td>
      <td><div class="rg-acts">${acts.join('')}</div></td>
    </tr>${state.fixing && state.fixing.id === req.id && firstRow(req, unit) ? renderFixForm(req) : ''}${renderProposalForm(unit)}${state.showText === unit.id && unit.state === ST.PROPOSED ? `<tr class="rg-sub"><td></td><td colspan="8">
      <div class="rg-muted rg-small">${th('proposal.textHelp')}</div>
      <textarea class="rg-text" readonly rows="9">${esc(proposalText(req, unit))}</textarea></td></tr>` : ''}`;
  }

  // ----- file source -----

  // Problems of a file row: errors (not imported, take no place), warnings (to accept), missing from the export…
  function renderIssues(req) {
    const d = req.data;
    if (!d) return '';
    const out = [];
    if (req.excluded) out.push(`<div class="rg-muted rg-small">${th(d.exclBy === 'source' ? 'file.refusedSource' : 'file.setAside', { reason: req.exclReason })}</div>`);
    if (d.missing) out.push(`<div class="rg-warn-text rg-small">${th('file.missing')}</div>`);
    for (const m of (d.issues || {}).errors || []) out.push(`<div class="rg-err-text rg-small">${esc(issueText(m))}</div>`);
    for (const m of (d.issues || {}).warnings || []) out.push(`<div class="${d.ack ? 'rg-muted' : 'rg-warn-text'} rg-small">${esc(issueText(m))}${d.ack ? ' ✓' : ''}</div>`);
    return out.join('');
  }

  function startFix(req) {
    const f = (req.data && req.data.fix) || {};
    state.fixing = {
      id: req.id, license: f.license || '', division: f.division || '', class: f.class || '', face: f.face != null ? String(f.face) : '',
      sessions: f.sessions ? f.sessions.slice() : null, ack: !!(req.data && req.data.ack), exclude: req.excluded && req.data.exclBy === 'organiser',
      reason: req.data && req.data.exclBy === 'organiser' ? req.exclReason : '',
    };
    state.proposing = null;
    render();
  }

  function saveFix() {
    const f = state.fixing;
    // an empty field gives the file's value back
    const fix = {
      license: f.license.trim() || null, division: f.division || null, class: f.class || null,
      face: f.face === '' ? null : parseInt(f.face, 10), sessions: f.sessions,
    };
    run(async () => {
      const res = await api('file-fix', { id: f.id, fix, ack: f.ack, exclude: f.exclude, reason: f.reason });
      state.fixing = null;
      return res;
    }, t('admin.saved'));
  }

  function renderFixForm(req) {
    const f = state.fixing;
    const src = req.data.src || {};
    const sessions = f.sessions || req.units.map(u => u.session);
    const opt = (v, label, cur) => `<option value="${esc(v)}" ${String(cur) === String(v) ? 'selected' : ''}>${esc(label)}</option>`;
    return `<tr class="rg-sub"><td></td><td colspan="8">
      <div class="rg-muted rg-small">${th('fix.help')}</div>
      <div class="rg-muted rg-small">${th('fix.file', { license: src.license, division: src.division, category: src.category, face: src.targetFace, sessions: (src.session || []).join(', ') })}</div>
      <div class="rg-row">
        <label>${th('fix.license')} <input type="text" id="rg-fix-license" value="${esc(f.license)}" placeholder="${esc(src.license)}" style="width:8em"></label>
        <label>${th('add.division')} <select id="rg-fix-division">${opt('', t('fix.fromFile'), f.division)}${ctx.divisions.map(d => opt(d.id, d.id + ' – ' + d.name, f.division)).join('')}</select></label>
        <label>${th('fix.class')} <select id="rg-fix-class">${opt('', t('fix.fromFile'), f.class)}${ctx.file.classes.map(c => opt(c.id, c.id + ' – ' + c.name, f.class)).join('')}</select></label>
        <label>${th('add.face')} <select id="rg-fix-face">${opt('', t('fix.fromFile'), f.face)}${opt('0', t('add.default'), f.face)}${ctx.file.faces.map(x => opt(x.id, x.name, f.face)).join('')}</select></label>
      </div>
      <div class="rg-row"><span>${th('add.sessions')}</span>${ctx.sessions.filter(s => s.capacity > 0).map(s => `<label class="rg-chk">
        <input type="checkbox" class="rg-fix-ses" value="${s.order}" ${sessions.includes(s.order) ? 'checked' : ''}> ${esc(sessionLabel(s))}</label>`).join('')}
        ${f.sessions ? `<button type="button" class="rg-linkbtn" id="rg-fix-ses-file">${th('fix.sessionsFromFile')}</button>` : ''}</div>
      <div class="rg-row">
        <label class="rg-chk"><input type="checkbox" id="rg-fix-ack" ${f.ack ? 'checked' : ''}> ${th('fix.ack')}</label>
        <label class="rg-chk"><input type="checkbox" id="rg-fix-exclude" ${f.exclude ? 'checked' : ''}> ${th('fix.exclude')}</label>
        ${f.exclude ? `<input type="text" id="rg-fix-reason" value="${esc(f.reason)}" maxlength="200" placeholder="${esc(t('fix.reason'))}">` : ''}
      </div>
      <div class="rg-row">
        <button type="button" class="rg-primary" id="rg-fix-save" ${state.busy ? 'disabled' : ''}>${th('settings.save')}</button>
        <button type="button" class="rg-linkbtn" id="rg-fix-cancel">${th('proposal.close')}</button>
      </div></td></tr>`;
  }

  // Reads the file in the browser (base64), the server returns its rows; nothing is stored until the import.
  function readFile(input) {
    const file = input.files && input.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => run(async () => {
      const data = String(reader.result).replace(/^data:[^,]*,/, '');
      const { table } = await api('file-read', { name: file.name, data });
      state.file = { name: file.name, table, preview: null, mapping: null, result: null, profileName: '' };
      await preview();
      return null;
    }, '');
    reader.readAsDataURL(file);
  }

  // Profile and columns → values to map. A profile change takes its columns and values; the last import's value
  // mapping is kept for the values it knows.
  async function preview(profile, columns) {
    const f = state.file;
    const p = await api('file-preview', { table: f.table, profile, columns });
    const last = (ctx.file.mapping && ctx.file.mapping.values) || {};
    const values = {};
    for (const field of ['session', 'division', 'face', 'state']) {
      values[field] = Object.assign({}, last[field] || {}, (p.profileValues || {})[field] || {}, ((f.mapping && f.mapping.values) || {})[field] || {});
    }
    f.preview = p;
    f.mapping = { profile: p.profile, columns: p.columns, values };
  }

  function importFile() {
    const f = state.file;
    if (!f || state.busy) return;
    // with direct import, the List load report opens in another tab: opened now, during the click
    const win = ctx.settings.directImport ? window.open('', 'rg-listload') : null;
    run(async () => {
      let res;
      try {
        res = await api('file-import', { table: f.table, mapping: f.mapping });
      } catch (e) {
        if (win) win.close();
        throw e;
      }
      ctx = res;
      f.result = res.result;
      if (win && res.result.ready.length) return doValidate(res.result.ready, win);
      if (win) win.close();
      return res;
    }, res => (res && res.lines ? t('requests.importOpened') : t('file.imported')));
  }

  function renderFile() {
    const f = state.file;
    let html = `<div class="rg-box"><h3>${th('file.title')}</h3>
      <div class="rg-muted rg-small">${th('file.help')}</div>
      ${ctx.file.mapping ? `<div class="rg-muted rg-small">${th('file.lastImport', { date: fmtDateTime(ctx.file.mapping.importedAt) })}</div>` : ''}
      <div class="rg-row"><input type="file" id="rg-file-input" accept=".csv,.txt,.xlsx,.xls,.ods" ${state.busy ? 'disabled' : ''}>
        ${f ? `<span class="rg-muted">${esc(f.name)} – ${th('file.rows', { n: f.preview ? f.preview.count : f.table.length - 1 })}</span>` : ''}</div>`;
    if (f && f.preview) html += renderMapping(f);
    if (f && f.result) {
      const r = f.result;
      html += `<div class="rg-alert rg-ok">${th('file.result', { added: r.added, updated: r.updated, missing: r.missing, errors: r.errors, warnings: r.warnings, ready: r.ready.length })}</div>`;
    }
    return html + '</div>';
  }

  function renderMapping(f) {
    const m = f.mapping;
    const headers = f.table[0];
    const multi = k => k === 'session' || k === 'comment';
    const profiles = ctx.file.profiles;
    const cols = ctx.file.fields.map(k => {
      const cur = m.columns[k] || [];
      const select = multi(k)
        ? `<select multiple size="3" class="rg-map-col" data-field="${k}">${headers.map(h => `<option ${cur.includes(h) ? 'selected' : ''}>${esc(h)}</option>`).join('')}</select>`
        : `<select class="rg-map-col" data-field="${k}"><option value="">–</option>${headers.map(h => `<option ${cur[0] === h ? 'selected' : ''}>${esc(h)}</option>`).join('')}</select>`;
      return `<tr><td>${th('field.' + k)}${ctx.file.required.includes(k) ? ' *' : ''}</td><td>${select}</td></tr>`;
    }).join('');
    const choices = {
      session: [['', t('file.auto')]].concat(ctx.sessions.map(s => [String(s.order), sessionLabel(s)])),
      division: [['', t('file.auto')]].concat(ctx.divisions.map(d => [d.id, d.id + ' – ' + d.name])),
      face: [['', t('file.auto')], ['*', t('file.faceDefault')], ['tri', t('file.faceTri')]].concat(ctx.file.faces.map(x => [x.name, x.name])),
      state: [['', t('file.auto')], ['pending', t('file.state.pending')], ['accepted', t('file.state.accepted')], ['refused', t('file.state.refused')]],
    };
    const autoLabel = (field, a) => {
      if (a === '' || a === 0 || a === '?') return t('file.unknown');
      const c = choices[field].find(x => x[0] === String(a));
      return c ? c[1] : String(a);
    };
    const values = ['session', 'division', 'face', 'state'].filter(k => f.preview.values[k].length).map(k => `<h4>${th('field.' + k)}</h4>
      <table class="rg-table">${f.preview.values[k].map(v => {
        const cur = (m.values[k] || {})[v.value] || '';
        return `<tr><td>${v.value === '' ? `<i>${th('file.empty')}</i>` : esc(v.value)}</td><td><select class="rg-map-val" data-field="${k}" data-value="${esc(v.value)}">
          ${choices[k].map(([val, label]) => `<option value="${esc(val)}" ${cur === val ? 'selected' : ''}>${esc(val === '' ? label + ' (' + autoLabel(k, v.auto) + ')' : label)}</option>`).join('')}
        </select></td></tr>`;
      }).join('')}</table>`).join('');
    const saved = profiles.filter(p => !p.builtin);
    return `<div class="rg-row"><label>${th('file.profile')} <select id="rg-file-profile">
        ${profiles.map(p => `<option value="${esc(p.id)}" ${m.profile === p.id ? 'selected' : ''}>${esc(p.name || t('file.profileCustom'))}</option>`).join('')}
      </select></label>
      ${saved.some(p => p.id === m.profile) ? `<button type="button" class="rg-linkbtn" id="rg-file-profile-del">${th('file.profileDelete')}</button>` : ''}</div>
      <div class="rg-cols"><div><h4>${th('file.columns')}</h4><table class="rg-table">${cols}</table></div>
        <div><h4>${th('file.values')}</h4>${values}</div></div>
      <div class="rg-row">
        <input type="text" id="rg-file-profile-name" value="${esc(f.profileName)}" placeholder="${esc(t('file.profileName'))}" maxlength="40">
        <button type="button" id="rg-file-profile-save" ${state.busy ? 'disabled' : ''}>${th('file.profileSave')}</button>
      </div>
      <div class="rg-row"><button type="button" class="rg-primary" id="rg-file-import" ${state.busy ? 'disabled' : ''}>${th(ctx.settings.directImport ? 'file.importDirect' : 'file.import')}</button>
        <span class="rg-muted rg-small">${th('file.importHelp')}</span></div>`;
  }

  // Decisions to record in SportRegions (registrations still "to process" there)
  function renderReport() {
    const r = ctx.file.report;
    const list = (items, why) => items.length ? `<ul>${items.map(i => `<li><b>${esc(i.lastName)}</b> ${esc(i.firstName)} · ${esc(i.code)}${why && i.why ? ` <span class="rg-muted">(${th('report.why.' + i.why)})</span>` : ''}</li>`).join('')}</ul>`
      : `<p class="rg-muted">${th('report.none')}</p>`;
    return `<div class="rg-box"><h3>${th('report.title')}</h3><div class="rg-muted rg-small">${th('report.help')}</div>
      <h4>${th('report.accept', { n: r.accept.length })}</h4>${list(r.accept, false)}
      <h4>${th('report.refuse', { n: r.refuse.length })}</h4>${list(r.refuse, true)}</div>`;
  }

  function renderProposalForm(unit) {
    const p = state.proposing;
    if (!p || p.id !== unit.id) return '';
    const sessions = ctx.sessions.filter(s => s.capacity > 0 && (p.same ? s.order === unit.session : s.order !== unit.session));
    return `<tr class="rg-sub"><td></td><td colspan="8"><div class="rg-row">
      <b>${th(p.same ? 'act.offer' : 'act.propose')}</b>
      <label>${th('requests.session')} <select id="rg-prop-to" ${p.same ? 'disabled' : ''}>
        ${sessions.map(s => `<option value="${s.order}" ${p.to === s.order ? 'selected' : ''}>${esc(sessionLabel(s))} – ${th('add.free', { n: (ctx.places[s.order] || { free: 0 }).free })}</option>`).join('')}
      </select></label>
      <label>${th('proposal.until')} <input type="date" id="rg-prop-until" value="${esc(p.until)}"></label>
      <label class="rg-chk"><input type="checkbox" id="rg-prop-force" ${p.force ? 'checked' : ''}> ${th('add.onFull.force')}</label>
      <button type="button" class="rg-primary" id="rg-prop-send" ${state.busy ? 'disabled' : ''}>${th('proposal.send')}</button>
      <button type="button" class="rg-linkbtn" id="rg-prop-cancel">${th('proposal.close')}</button>
    </div><div class="rg-muted rg-small">${th('proposal.help')}</div></td></tr>`;
  }

  // ----- manual addition -----

  function renderAdd() {
    const a = state.add;
    let html = `<div class="rg-box">
      <div class="rg-row">
        <label>${th('add.search')} <input type="text" id="rg-add-q" value="${esc(a.q)}" autocomplete="off" style="width:18em"></label>
        <button type="button" id="rg-add-search" ${a.searching ? 'disabled' : ''}>${th(a.searching ? 'add.searching' : 'add.searchButton')}</button>
      </div>`;
    if (a.results && !a.offer) {
      html += a.results.length ? `<div class="rg-scroll"><table class="rg-table">${a.results.map(r => `<tr>
          <td><b>${esc(r.lastName)}</b> ${esc(r.firstName)}</td><td>${esc(r.code)}</td><td>${esc(r.club)}</td>
          <td>${esc(r.dob)}</td><td>${r.valid ? '' : `<span class="rg-warn-text">${th('add.invalidLicense', { status: r.statusLabel })}</span>`}</td>
          <td><button type="button" data-pick="${esc(r.code)}" ${state.busy ? 'disabled' : ''}>${th('add.pick')}</button></td></tr>`).join('')}</table></div>`
        : `<p class="rg-muted">${th('add.noResult')}</p>`;
    }
    if (a.offer) html += renderAddForm();
    return html + '</div>';
  }

  function renderAddForm() {
    const a = state.add;
    const o = a.offer;
    const r = o.archer;
    let html = `<div class="rg-archer"><b>${esc(r.lastName)}</b> ${esc(r.firstName)} · ${esc(r.code)} · ${esc(r.club)}
      ${r.valid ? '' : ` <span class="rg-warn-text">${th('add.invalidLicense', { status: r.statusLabel })}</span>`}
      <button type="button" class="rg-linkbtn" id="rg-add-other">${th('add.other')}</button></div>`;
    if (!o.divisions.length) return html + `<p class="rg-warn-text">${th('add.noDivision')}</p>`;
    const d = addDivision();
    const face = addFace();
    html += `<div class="rg-row"><span>${th('add.division')}</span>${o.divisions.map(v => `<label class="rg-chk">
      <input type="radio" name="rg-add-div" class="rg-add-div" value="${esc(v.id)}" ${a.division === v.id ? 'checked' : ''}>
      ${esc(v.id)} – ${esc(v.name)} <span class="rg-muted">(${th('add.class', { name: v.class.name })})</span></label>`).join('')}</div>`;
    if (d && d.faces.length > 1) {
      html += `<div class="rg-row"><label>${th('add.face')} <select id="rg-add-face">
        ${d.faces.map((f, i) => `<option value="${i === 0 ? 0 : f.id}" ${(a.face || 0) === (i === 0 ? 0 : f.id) ? 'selected' : ''}>${esc(f.name)}${i === 0 ? ' (' + th('add.default') + ')' : ''}</option>`).join('')}
      </select></label></div>`;
    }
    html += `<fieldset><legend>${th('add.sessions')}</legend>${ctx.sessions.filter(s => s.capacity > 0).map(s => {
      const avail = face && face.sessions[s.order] ? face.sessions[s.order] : { reason: 'full', free: 0 };
      const reason = avail.reason;
      const checked = a.sessions.has(s.order);
      let extra = reason ? `<span class="rg-warn-text">${th('reason.' + reason)}</span>` : `<span class="rg-muted">${th('add.free', { n: avail.free })}</span>`;
      if (reason && reason !== 'already' && checked) {
        const choice = a.onFull[s.order] || (ctx.settings.waitlist ? 'wait' : 'force');
        extra += ` <select class="rg-add-onfull" data-ses="${s.order}">
          ${(ctx.settings.waitlist ? ['wait', 'force'] : ['force']).map(c => `<option value="${c}" ${choice === c ? 'selected' : ''}>${th('add.onFull.' + c)}</option>`).join('')}
        </select>`;
      }
      return `<label class="rg-chk"><input type="checkbox" class="rg-add-ses" value="${s.order}" ${checked ? 'checked' : ''} ${reason === 'already' ? 'disabled' : ''}>
        ${esc(sessionLabel(s))} ${extra}</label>`;
    }).join('')}</fieldset>`;
    html += `<div class="rg-grid">
      <label>${th('add.email')}<input type="text" id="rg-add-email" value="${esc(a.email)}" autocomplete="off"></label>
      <label>${th('add.comment')}<input type="text" id="rg-add-comment" value="${esc(a.comment)}" maxlength="1000"></label>
      <label>${th('add.note')}<input type="text" id="rg-add-note" value="${esc(a.note)}" maxlength="1000"></label>
    </div>
    <div class="rg-row">
      <button type="button" class="rg-primary" id="rg-add-import" ${a.sessions.size && !state.busy ? '' : 'disabled'}>${th('add.submitImport')}</button>
      <button type="button" id="rg-add-submit" ${a.sessions.size && !state.busy ? '' : 'disabled'}>${th('add.submit')}</button>
    </div>`;
    return html;
  }

  // ----- places and targets -----

  function renderPlaces() {
    if (!ctx.sessions.length) return '';
    return `<div class="rg-box"><h3>${th('places.title')}</h3>
      <div class="rg-scroll"><table class="rg-table">
        <tr><th></th><th>${th('places.capacity')}</th><th>${th('places.taken')}</th><th>${th('places.free')}</th><th>${th('places.waiting')}</th>
          <th>${th('places.handEntered')}</th><th>${th('places.byDivision')}</th><th>${th('places.byCouple')}</th></tr>
        ${ctx.sessions.map(s => {
          const p = ctx.places[s.order];
          if (!p) return '';
          const divs = Object.keys(p.divisions).map(k => `<span class="rg-chip ${p.divisions[k].free ? '' : 'rg-chip-full'}">${esc(k)} ${p.divisions[k].used}/${p.divisions[k].quota}</span>`).join(' ');
          const couples = p.layout ? Object.keys(p.couples).map(k => `<span class="rg-chip ${p.couples[k].free ? '' : 'rg-chip-full'}">${esc(coupleLabel(k))} ${p.couples[k].used}/${p.couples[k].capacity}</span>`).join(' ')
              + (p.deduced ? ` <span class="rg-muted rg-small">${th('places.open', { n: p.open, targets: p.targets, total: s.targets })}</span>` : '')
            : `<span class="rg-muted">${th('places.noLayout')}</span>`;
          return `<tr class="${p.free ? '' : 'rg-full'}"><td>${esc(sessionLabel(s))}</td><td>${p.capacity}</td><td>${p.used}</td><td>${p.free}</td>
            <td>${waitingCount(s.order) || ''}</td><td>${ctx.outside[s.order] || ''}</td><td>${divs}</td><td>${couples}</td></tr>`;
        }).join('')}
      </table></div>
      <div class="rg-muted rg-small">${th('places.help')}</div></div>`;
  }

  function renderConfigs() {
    const d = state.draft;
    if (!ctx.distances.length) return `<div class="rg-box"><h3>${th('configs.title')}</h3><p class="rg-muted">${th('configs.noDistance')}</p></div>`;
    const faceOptions = sel => ctx.faceKeys.map(f => `<option value="${esc(f.key)}" ${sel === f.key ? 'selected' : ''}>${esc(faceLabel(f.key))}</option>`).join('');
    const configs = d.configs.map((c, i) => `<tr>
      <td><input type="text" class="rg-cfg-name" data-i="${i}" id="rg-cfg-name-${i}" value="${esc(c.name)}" maxlength="40" style="width:12em"></td>
      <td><select class="rg-cfg-dist" data-i="${i}">${ctx.distances.map(x => `<option ${c.distance === x ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select></td>
      <td>${c.slots.map((s, j) => `<span class="rg-slot"><select class="rg-slot-face" data-i="${i}" data-j="${j}">${faceOptions(s.face)}</select>
          × <input type="number" min="1" max="12" class="rg-slot-n" data-i="${i}" data-j="${j}" id="rg-slot-${i}-${j}" value="${s.archers}">
          ${c.slots.length > 1 ? `<button type="button" class="rg-linkbtn rg-slot-del" data-i="${i}" data-j="${j}">×</button>` : ''}</span>`).join(' ')}
        <button type="button" class="rg-linkbtn rg-slot-add" data-i="${i}">${th('configs.addSlot')}</button>
        <div class="rg-muted rg-small">${esc(legend(c))}</div></td>
      <td><button type="button" class="rg-linkbtn rg-cfg-del" data-i="${i}">${th('configs.remove')}</button></td></tr>`).join('');
    const layout = d.configs.length ? `<h4>${th('layout.title')}</h4><div class="rg-scroll"><table class="rg-table">
      <tr><th></th>${d.configs.map(c => `<th>${esc(c.name || c.distance)}</th>`).join('')}<th></th></tr>
      ${ctx.sessions.filter(s => s.capacity > 0).map(s => {
        const row = d.layout[s.order] || {};
        const planned = d.configs.reduce((n, c) => n + (parseInt(row[c.id], 10) || 0), 0);
        return `<tr><td>${esc(sessionLabel(s))}</td>${d.configs.map(c => `<td><input type="number" min="0" max="999" class="rg-layout" id="rg-layout-${s.order}-${esc(c.id)}"
          data-ses="${s.order}" data-cfg="${esc(c.id)}" value="${row[c.id] ? esc(row[c.id]) : ''}" placeholder="–"></td>`).join('')}
          <td class="${planned > s.targets ? 'rg-warn-text' : 'rg-muted'}">${th('layout.planned', { planned, targets: s.targets })}</td></tr>`;
      }).join('')}</table></div>` : '';
    const deduce = `<label class="rg-chk"><input type="checkbox" id="rg-deduce" ${d.deduceLayout ? 'checked' : ''}> ${th('configs.deduce')}</label>
      <div class="rg-muted rg-small">${th('configs.deduceHelp')}</div>`;
    if (d.deduceLayout) {
      return `<div class="rg-box"><h3>${th('configs.title')}</h3>${deduce}
        <div class="rg-row"><button type="button" class="rg-primary" id="rg-save" ${state.busy ? 'disabled' : ''}>${th('settings.save')}</button></div></div>`;
    }
    return `<div class="rg-box"><h3>${th('configs.title')}</h3>${deduce}
      <div class="rg-muted rg-small">${th('configs.help')}</div>
      ${d.configs.length ? `<div class="rg-scroll"><table class="rg-table">
        <tr><th>${th('configs.name')}</th><th>${th('configs.distance')}</th><th>${th('configs.slots')}</th><th></th></tr>${configs}</table></div>`
        : `<p class="rg-muted">${th('configs.none')}</p>`}
      <div class="rg-row">
        <button type="button" id="rg-cfg-suggest">${th('configs.suggest')}</button>
        <button type="button" id="rg-cfg-add">${th('configs.add')}</button>
      </div>
      ${layout}
      <div class="rg-row"><button type="button" class="rg-primary" id="rg-save" ${state.busy ? 'disabled' : ''}>${th('settings.save')}</button></div>
    </div>`;
  }

  // Image of the places left: published or not, language, sessions shown, chips, format, preview and public address
  function renderImage() {
    const im = state.draft.image;
    const st = ctx.image;
    const fmt = state.imgFormat || 'full';
    const url = st.publicUrl ? st.publicUrl + (fmt === 'compact' ? '&f=compact' : '') : '';
    // HTML code to paste in a website: the competition's name may hold quotes
    const code = url ? `<img src="${esc(url)}" alt="${esc(t('image.alt', { name: ctx.tour.name }))}" style="max-width:100%">` : '';
    return `<div class="rg-box"><h3>${th('image.title')}</h3>
      <div class="rg-muted rg-small">${th('image.help')}</div>
      ${st.gd ? '' : `<div class="rg-alert rg-err">${th('image.noGd')}</div>`}
      <div class="rg-row">
        <label class="rg-chk"><input type="checkbox" id="rg-img-public" ${im.public ? 'checked' : ''}> ${th('image.public')}</label>
        <label>${th('image.lang')} <select id="rg-img-lang">${['fr', 'en'].map(l => `<option value="${l}" ${im.lang === l ? 'selected' : ''}>${th('image.lang.' + l)}</option>`).join('')}</select></label>
        <label class="rg-chk"><input type="checkbox" id="rg-img-divisions" ${im.divisions ? 'checked' : ''}> ${th('image.divisions')}</label>
        <label class="rg-chk"><input type="checkbox" id="rg-img-couples" ${im.couples ? 'checked' : ''}> ${th('image.couples')}</label>
      </div>
      <div class="rg-row"><span>${th('image.sessions')}</span>${ctx.sessions.filter(s => s.capacity > 0).map(s => `<label class="rg-chk">
        <input type="checkbox" class="rg-img-ses" value="${s.order}" ${im.hidden.includes(s.order) ? '' : 'checked'}> ${esc(sessionLabel(s))}</label>`).join('')}</div>
      <div class="rg-row"><button type="button" class="rg-primary" id="rg-save" ${state.busy ? 'disabled' : ''}>${th('settings.save')}</button>
        <span class="rg-muted rg-small">${th('image.previewHelp')}</span></div>
      <div class="rg-row"><label>${th('image.format')} <select id="rg-img-format">${['full', 'compact'].map(f => `<option value="${f}" ${fmt === f ? 'selected' : ''}>${th('image.format.' + f)}</option>`).join('')}</select></label></div>
      ${url ? `<div class="rg-row"><span>${th('image.url')}</span><input type="text" readonly value="${esc(url)}" style="flex:1;min-width:280px"></div>
      <div class="rg-row"><span>${th('image.html')}</span><input type="text" readonly value="${esc(code)}" style="flex:1;min-width:280px"></div>` : `<div class="rg-muted">${th('form.urlUnknown')}</div>`}
      ${st.gd ? `<div class="rg-preview"><img src="preview.php?v=${esc(st.hash)}${fmt === 'compact' ? '&f=compact' : ''}" alt=""></div>` : ''}
    </div>`;
  }

  // Categories a configuration's slots are for ("for CLS1H, CLS2F…")
  function legend(c) {
    const cats = new Set();
    for (const s of c.slots) {
      const couple = coupleOf(c.distance + '|' + s.face);
      if (couple) couple.categories.forEach(x => cats.add(x));
    }
    return cats.size ? t('couple.for', { list: [...cats].join(', ') }) : '';
  }

  // ----- settings -----

  function renderSettings() {
    const d = state.draft;
    const sessions = ctx.sessions.filter(s => s.capacity > 0);
    const quotas = sessions.length ? `<h4>${th('settings.quotas')}</h4>
      <div class="rg-muted rg-small">${th('settings.quotasHelp')}</div>
      <div class="rg-scroll"><table class="rg-table">
        <tr><th></th>${ctx.divisions.map(v => `<th>${esc(v.id)}</th>`).join('')}</tr>
        ${sessions.map(s => `<tr><td>${esc(sessionLabel(s))}</td>${ctx.divisions.map(v => {
          const q = (d.quotas[s.order] || {})[v.id];
          const p = ctx.places[s.order];
          const used = p && p.divisions[v.id] ? p.divisions[v.id].used : null;
          return `<td><input type="number" min="0" max="9999" class="rg-quota" id="rg-q-${s.order}-${esc(v.id)}" data-ses="${s.order}" data-div="${esc(v.id)}" value="${q ? esc(q) : ''}" placeholder="–">
            ${used !== null ? `<span class="rg-muted rg-small">${th('settings.used', { n: used })}</span>` : ''}</td>`;
        }).join('')}</tr>`).join('')}
      </table></div>` : '';
    return `<div class="rg-box">
      <h3>${th('settings.source')}</h3>
      ${['none', 'file', 'form'].map(s => `<label class="rg-chk"><input type="radio" name="rg-source" class="rg-source" value="${s}" ${d.source === s ? 'checked' : ''}>
        ${th('settings.source.' + s)}</label>`).join('')}
      <div class="rg-muted rg-small">${th('settings.sourceHelp')}</div>
      ${d.source === 'file' ? `<label class="rg-chk"><input type="checkbox" id="rg-direct" ${d.directImport ? 'checked' : ''}> ${th('settings.directImport')}</label>` : ''}
      ${d.source === 'form' ? renderFormSettings() : ''}
      <label class="rg-chk"><input type="checkbox" id="rg-waitlist" ${d.waitlist ? 'checked' : ''}> ${th('settings.waitlist')}</label>
      <label class="rg-chk">${th('settings.proposalDays')} <input type="number" min="1" max="30" id="rg-proposal-days" value="${esc(d.proposalDays)}"></label>
      ${quotas}
      ${renderMails()}
      <div class="rg-row"><button type="button" class="rg-primary" id="rg-save" ${state.busy ? 'disabled' : ''}>${th('settings.save')}</button></div>
    </div>
    ${ctx.isAdmin ? renderFormUrl() + renderTurnstile() : ''}`;
  }

  // Emails through the optional Mailer module. No acknowledgement of a request: it would be read as a confirmation.
  function renderMails() {
    const m = ctx.mailer;
    const d = state.draft;
    let head;
    if (!m.installed) head = `<div class="rg-muted rg-small">${th('mails.notInstalled')}</div>`;
    else if (!m.available) head = `<div class="rg-alert rg-warn">${th('mails.notReady', { url: m.url })}</div>`;
    else head = `<div class="rg-muted rg-small">${th('mails.ready', { url: m.url })}</div>`;
    const box = (k, extra) => `<label class="rg-chk"><input type="checkbox" class="rg-mail" value="${k}" ${d.mails[k] ? 'checked' : ''} ${m.installed ? '' : 'disabled'}> ${th('mails.' + k)}${extra || ''}</label>`;
    return `<h4>${th('mails.title')}</h4>${head}
      ${box('validated')}${box('promoted')}${box('refused')}${box('proposal')}
      ${box('organiser', m.available ? (m.contact ? ` <span class="rg-muted">(${esc(m.contact)})</span>` : ` <span class="rg-warn-text">${th('mails.noContact', { url: m.url })}</span>`) : '')}
      <div class="rg-muted rg-small">${th('mails.noAck')}</div>`;
  }

  // Online form: open, deadline, sessions and bow types offered, face choice, public link and its state
  function renderFormSettings() {
    const f = state.draft.form;
    const st = ctx.form;
    const saved = ctx.settings.source === 'form' && ctx.settings.form.open;
    const problems = [];
    if (!st.turnstile) problems.push(th('form.noTurnstile'));
    if (!st.https) problems.push(th('form.noHttps'));
    const isOpen = saved && !st.closed && !problems.length;
    return `<fieldset><legend>${th('settings.source.form')}</legend>
      <div class="rg-status ${isOpen ? 'rg-on' : ''}">${th(isOpen ? 'form.isOpen' : 'form.isClosed')}${saved && st.closed && st.closed !== 'closed' ? ' – ' + th('form.closed.' + st.closed) : ''}</div>
      ${problems.map(p => `<div class="rg-alert rg-err">${p}</div>`).join('')}
      <div class="rg-row">
        <label class="rg-chk"><input type="checkbox" id="rg-form-open" ${f.open ? 'checked' : ''}> ${th('form.open')}</label>
        <label>${th('form.deadline')} <input type="date" id="rg-form-deadline" value="${esc(f.deadline)}"></label>
        <label class="rg-chk"><input type="checkbox" id="rg-form-face" ${f.allowFace ? 'checked' : ''}> ${th('form.allowFace')}</label>
      </div>
      <div class="rg-row"><span>${th('form.sessions')}</span>${ctx.sessions.filter(s => s.capacity > 0).map(s => `<label class="rg-chk">
        <input type="checkbox" class="rg-form-ses" value="${s.order}" ${f.sessions.includes(s.order) ? 'checked' : ''}> ${esc(sessionLabel(s))}</label>`).join('')}</div>
      <div class="rg-row"><span>${th('form.divisions')}</span>${ctx.divisions.map(v => `<label class="rg-chk">
        <input type="checkbox" class="rg-form-div" value="${esc(v.id)}" ${f.divisions.includes(v.id) ? 'checked' : ''}> ${esc(v.id)}</label>`).join('')}</div>
      <div class="rg-muted rg-small">${th('form.noneTicked')}</div>
      <div class="rg-row"><span>${th('form.publicUrl')}</span>
        ${st.publicUrl ? `<input type="text" id="rg-form-url-public" readonly value="${esc(st.publicUrl)}" style="flex:1;min-width:280px">
        <button type="button" id="rg-form-copy">${th('form.copy')}</button>` : `<span class="rg-muted">${th('form.urlUnknown')}</span>`}</div>
    </fieldset>`;
  }

  function renderFormUrl() {
    return `<div class="rg-box"><h3>${th('formUrl.title')}</h3>
      <div class="rg-muted rg-small">${th('formUrl.help')}</div>
      <div class="rg-row">
        <input type="text" id="rg-formurl" autocomplete="off" placeholder="https://inscription.example.org/" value="${esc(state.formUrl)}" style="width:24em">
        <button type="button" id="rg-formurl-save" ${state.busy ? 'disabled' : ''}>${th('settings.save')}</button>
      </div></div>`;
  }

  function renderTurnstile() {
    const ts = state.ts;
    return `<div class="rg-box"><h3>${th('turnstile.title')}</h3>
      <div class="rg-muted rg-small">${th('turnstile.help')}</div>
      <div class="rg-grid">
        <label>${th('turnstile.site')}<input type="text" id="rg-ts-site" autocomplete="off" value="${esc(ts.site)}"></label>
        <label>${th('turnstile.secret')}<input type="password" id="rg-ts-secret" autocomplete="new-password" value="${esc(ts.secret)}" placeholder="${ctx.form.turnstile ? esc(t('turnstile.secretKept')) : ''}"></label>
      </div>
      <label class="rg-chk"><input type="checkbox" id="rg-ts-cf" ${ts.trustCf ? 'checked' : ''}> ${th('turnstile.trustCf')}</label>
      <div class="rg-row"><button type="button" id="rg-ts-save" ${state.busy ? 'disabled' : ''}>${th('settings.save')}</button></div>
    </div>`;
  }

  // ---------- events ----------

  function bind() {
    const $ = id => document.getElementById(id);
    const on = (id, ev, fn) => { const el = $(id); if (el) el.addEventListener(ev, fn); };
    const all = (sel, ev, fn) => app.querySelectorAll(sel).forEach(el => el.addEventListener(ev, () => fn(el)));
    const d = state.draft;
    const a = state.add;

    all('.rg-tab', 'click', el => { state.tab = el.dataset.tab; render(); });

    // requests
    all('.rg-filter', 'click', el => { state.filter = el.dataset.filter; state.selected.clear(); render(); });
    all('.rg-sel', 'change', el => {
      const id = parseInt(el.value, 10);
      el.checked ? state.selected.add(id) : state.selected.delete(id);
      render();
    });
    on('rg-all', 'change', e => {
      state.selected = new Set(e.target.checked ? filteredRows().map(r => r.unit.id) : []);
      render();
    });
    const selected = pred => unitRows().filter(r => state.selected.has(r.unit.id) && pred(r)).map(r => r.unit.id);
    on('rg-validate-sel', 'click', () => validate(selected(r => r.unit.state === ST.PENDING)));
    on('rg-promote-sel', 'click', () => validate(selected(r => r.unit.state === ST.WAITING)));
    on('rg-reimport-sel', 'click', () => validate(selected(r => r.unit.ianseo === 'missing')));
    on('rg-refuse-sel', 'click', () => setState('refuse', selected(r => !isGone(r.req, r.unit))));
    all('[data-act]', 'click', el => {
      const id = parseInt(el.dataset.id, 10);
      const act = el.dataset.act;
      const row = unitRows().find(r => r.unit.id === id);
      if (act === 'validate' || act === 'promote' || act === 'reimport') validate([id]);
      else if (act === 'propose' || act === 'offer') startProposal(row.unit, act === 'offer');
      else if (act === 'text') { state.showText = state.showText === id ? null : id; render(); }
      else if (act.startsWith('ans-')) answer(id, act.slice(4));
      else setState(act, [id]);
    });
    all('[data-offer-first]', 'click', el => offerFirst(parseInt(el.dataset.offerFirst, 10)));

    // corrections of file rows
    all('[data-fix]', 'click', el => startFix(ctx.requests.find(r => r.id === parseInt(el.dataset.fix, 10))));
    const fx = state.fixing;
    if (fx) {
      on('rg-fix-license', 'input', e => { fx.license = e.target.value; });
      on('rg-fix-division', 'change', e => { fx.division = e.target.value; });
      on('rg-fix-class', 'change', e => { fx.class = e.target.value; });
      on('rg-fix-face', 'change', e => { fx.face = e.target.value; });
      all('.rg-fix-ses', 'change', () => {
        fx.sessions = [...app.querySelectorAll('.rg-fix-ses')].filter(x => x.checked).map(x => parseInt(x.value, 10));
        render();
      });
      on('rg-fix-ses-file', 'click', () => { fx.sessions = null; render(); });
      on('rg-fix-ack', 'change', e => { fx.ack = e.target.checked; });
      on('rg-fix-exclude', 'change', e => { fx.exclude = e.target.checked; render(); });
      on('rg-fix-reason', 'input', e => { fx.reason = e.target.value; });
      on('rg-fix-save', 'click', saveFix);
      on('rg-fix-cancel', 'click', () => { state.fixing = null; render(); });
    }

    // file import
    on('rg-file-input', 'change', e => readFile(e.target));
    const fl = state.file;
    if (fl && fl.mapping) {
      on('rg-file-profile', 'change', e => { fl.mapping = null; run(() => preview(e.target.value), ''); });
      all('.rg-map-col', 'change', el => {
        const cols = Object.assign({}, fl.mapping.columns);
        cols[el.dataset.field] = el.multiple ? [...el.options].filter(o => o.selected).map(o => o.value) : (el.value ? [el.value] : []);
        run(() => preview(fl.mapping.profile, cols), '');
      });
      all('.rg-map-val', 'change', el => {
        const v = fl.mapping.values[el.dataset.field] || (fl.mapping.values[el.dataset.field] = {});
        if (el.value === '') delete v[el.dataset.value]; else v[el.dataset.value] = el.dataset.field === 'session' ? parseInt(el.value, 10) : el.value;
      });
      on('rg-file-profile-name', 'input', e => { fl.profileName = e.target.value; });
      on('rg-file-profile-save', 'click', () => run(async () => {
        const res = await api('profile-save', { name: fl.profileName, columns: fl.mapping.columns, values: fl.mapping.values });
        const p = res.file.profiles.find(x => x.name === fl.profileName.trim());
        if (p) fl.mapping.profile = p.id;
        return res;
      }, t('admin.saved')));
      on('rg-file-profile-del', 'click', () => run(() => api('profile-delete', { id: fl.mapping.profile }), t('admin.saved')));
      on('rg-file-import', 'click', importFile);
    }
    on('rg-prop-to', 'change', e => { state.proposing.to = parseInt(e.target.value, 10); });
    on('rg-prop-until', 'change', e => { state.proposing.until = e.target.value; });
    on('rg-prop-force', 'change', e => { state.proposing.force = e.target.checked; });
    on('rg-prop-send', 'click', sendProposal);
    on('rg-prop-cancel', 'click', () => { state.proposing = null; render(); });
    all('[data-del]', 'click', el => deleteRequest(parseInt(el.dataset.del, 10)));
    all('.rg-prio', 'change', el => {
      run(() => api('priority', { ids: [parseInt(el.dataset.id, 10)], priority: parseInt(el.value, 10) }), t('admin.saved'));
    });
    app.querySelectorAll('.rg-note').forEach(el => {
      el.addEventListener('input', () => { state.notes[el.dataset.id] = el.value; });
      el.addEventListener('change', () => saveNote(parseInt(el.dataset.id, 10)));
    });

    // manual addition
    on('rg-add-q', 'input', e => { a.q = e.target.value; });
    on('rg-add-q', 'keydown', e => { if (e.key === 'Enter') search(); });
    on('rg-add-search', 'click', search);
    all('[data-pick]', 'click', el => pick(el.dataset.pick));
    on('rg-add-other', 'click', () => { state.add = freshAdd(); render(); });
    all('.rg-add-div', 'change', el => { a.division = el.value; a.face = 0; a.sessions = new Set(); a.onFull = {}; render(); });
    on('rg-add-face', 'change', e => { a.face = parseInt(e.target.value, 10) || 0; render(); });
    all('.rg-add-ses', 'change', el => {
      const n = parseInt(el.value, 10);
      el.checked ? a.sessions.add(n) : a.sessions.delete(n);
      render();
    });
    all('.rg-add-onfull', 'change', el => { a.onFull[el.dataset.ses] = el.value; });
    on('rg-add-email', 'input', e => { a.email = e.target.value; });
    on('rg-add-comment', 'input', e => { a.comment = e.target.value; });
    on('rg-add-note', 'input', e => { a.note = e.target.value; });
    on('rg-add-submit', 'click', () => submitAdd(false));
    on('rg-add-import', 'click', () => submitAdd(true));

    // configurations and layout
    on('rg-deduce', 'change', e => { d.deduceLayout = e.target.checked; render(); });
    on('rg-cfg-suggest', 'click', suggestConfigs);
    on('rg-cfg-add', 'click', addConfig);
    all('.rg-cfg-name', 'input', el => { d.configs[el.dataset.i].name = el.value; });
    all('.rg-cfg-dist', 'change', el => { d.configs[el.dataset.i].distance = el.value; render(); });
    all('.rg-cfg-del', 'click', el => {
      const c = d.configs.splice(el.dataset.i, 1)[0];
      for (const s in d.layout) delete d.layout[s][c.id];
      render();
    });
    all('.rg-slot-face', 'change', el => { d.configs[el.dataset.i].slots[el.dataset.j].face = el.value; render(); });
    all('.rg-slot-n', 'input', el => { d.configs[el.dataset.i].slots[el.dataset.j].archers = parseInt(el.value, 10) || 0; });
    all('.rg-slot-del', 'click', el => { d.configs[el.dataset.i].slots.splice(el.dataset.j, 1); render(); });
    all('.rg-slot-add', 'click', el => {
      const c = d.configs[el.dataset.i];
      c.slots.push({ face: c.slots[0].face, archers: 1 });
      render();
    });
    all('.rg-layout', 'input', el => {
      const ses = el.dataset.ses, n = parseInt(el.value, 10);
      if (!d.layout[ses]) d.layout[ses] = {};
      if (n > 0) d.layout[ses][el.dataset.cfg] = n; else delete d.layout[ses][el.dataset.cfg];
    });
    all('.rg-layout', 'change', () => render());

    // image of the places left
    on('rg-img-public', 'change', e => { d.image.public = e.target.checked; });
    on('rg-img-lang', 'change', e => { d.image.lang = e.target.value; });
    on('rg-img-divisions', 'change', e => { d.image.divisions = e.target.checked; });
    on('rg-img-couples', 'change', e => { d.image.couples = e.target.checked; });
    all('.rg-img-ses', 'change', el => {
      const n = parseInt(el.value, 10);
      d.image.hidden = el.checked ? d.image.hidden.filter(x => x !== n) : d.image.hidden.concat(n);
    });
    on('rg-img-format', 'change', e => { state.imgFormat = e.target.value; render(); });

    // settings
    all('.rg-source', 'change', el => { d.source = el.value; render(); });
    on('rg-direct', 'change', e => { d.directImport = e.target.checked; });
    on('rg-waitlist', 'change', e => { d.waitlist = e.target.checked; });
    on('rg-proposal-days', 'input', e => { d.proposalDays = parseInt(e.target.value, 10) || 3; });
    all('.rg-mail', 'change', el => { d.mails[el.value] = el.checked; });
    all('.rg-quota', 'input', el => {
      const ses = el.dataset.ses, n = parseInt(el.value, 10);
      if (!d.quotas[ses]) d.quotas[ses] = {};
      if (n > 0) d.quotas[ses][el.dataset.div] = n; else delete d.quotas[ses][el.dataset.div];
    });
    on('rg-save', 'click', saveSettings);
    // online form
    on('rg-form-open', 'change', e => { d.form.open = e.target.checked; });
    on('rg-form-deadline', 'change', e => { d.form.deadline = e.target.value; });
    on('rg-form-face', 'change', e => { d.form.allowFace = e.target.checked; });
    const toggle = (list, v, on) => { const i = list.indexOf(v); if (on && i < 0) list.push(v); if (!on && i >= 0) list.splice(i, 1); };
    all('.rg-form-ses', 'change', el => toggle(d.form.sessions, parseInt(el.value, 10), el.checked));
    all('.rg-form-div', 'change', el => toggle(d.form.divisions, el.value, el.checked));
    on('rg-form-copy', 'click', () => {
      const url = $('rg-form-url-public');
      (navigator.clipboard ? navigator.clipboard.writeText(url.value) : Promise.reject())
        .then(() => { flash(t('form.copied')); render(); }, () => { url.select(); document.execCommand('copy'); });
    });
    on('rg-formurl', 'input', e => { state.formUrl = e.target.value; });
    on('rg-formurl-save', 'click', () => run(async () => {
      const res = await api('formUrl', { url: state.formUrl });
      state.formUrl = res.form.formUrl || '';
      return res;
    }, t('admin.saved')));
    on('rg-ts-site', 'input', e => { state.ts.site = e.target.value; });
    on('rg-ts-secret', 'input', e => { state.ts.secret = e.target.value; });
    on('rg-ts-cf', 'change', e => { state.ts.trustCf = e.target.checked; });
    on('rg-ts-save', 'click', () => run(async () => {
      const res = await api('turnstile', state.ts);
      state.ts.secret = '';
      return res;
    }, t('admin.saved')));

    on('rg-channel', 'change', e => setChannel(e.target.value));
    on('rg-update-check', 'click', () => checkUpdate(true));
    on('rg-update', 'click', installUpdate);
  }

  render();
  if (ctx.isAdmin) checkUpdate(false);
})();
