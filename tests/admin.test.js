// Admin page smoke test: runs admin.js on a minimal fake DOM with a context taken from the dev IANSEO
// (tests/fixtures), renders every tab and filter, and goes through a manual addition. node --test tests/*.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ctx = require('./fixtures/context.json');
const offer = require('./fixtures/offer.json');
const I = require('../Registrations/i18n.js');
const src = fs.readFileSync(path.join(__dirname, '../Registrations/admin.js'), 'utf8');

// Elements parsed from the last innerHTML: tag attributes, dataset, listeners.
function fakeDom() {
  let elements = [];
  const app = {
    _html: '',
    get innerHTML() { return this._html; },
    set innerHTML(h) {
      this._html = h;
      elements = [...h.matchAll(/<(\w+)((?:\s+[\w-]+(?:="[^"]*")?)*)\s*>/g)].map(m => {
        const attrs = {};
        for (const a of m[2].matchAll(/([\w-]+)(?:="([^"]*)")?/g)) attrs[a[1]] = a[2] == null ? '' : a[2].replace(/&quot;/g, '"').replace(/&amp;/g, '&');
        const dataset = {};
        for (const k in attrs) if (k.startsWith('data-')) dataset[k.slice(5).replace(/-(\w)/g, (_, c) => c.toUpperCase())] = attrs[k];
        return { tag: m[1], attrs, id: attrs.id, dataset, value: attrs.value || '', checked: 'checked' in attrs, listeners: {},
          addEventListener(ev, fn) { this.listeners[ev] = fn; }, focus() {}, select() {} };
      });
    },
    querySelectorAll(sel) {
      if (sel.startsWith('.')) return elements.filter(e => (e.attrs.class || '').split(/\s+/).includes(sel.slice(1)));
      const m = /^\[([\w-]+)\]$/.exec(sel);
      if (m) return elements.filter(e => m[1] in e.attrs);
      throw new Error('selector not supported: ' + sel);
    },
  };
  const byId = id => (id === 'rg-admin' ? app : elements.find(e => e.id === id) || null);
  return { app, byId, find: pred => elements.find(pred), all: () => elements };
}

async function setup(fetchImpl, initial) {
  const dom = fakeDom();
  const calls = [];
  const window = {
    RG_CONTEXT: initial || JSON.parse(JSON.stringify(ctx)), RGi18n: I,
    confirm: () => true, open: () => null, addEventListener() {}, removeEventListener() {},
  };
  const sandbox = {
    window, document: { getElementById: dom.byId, activeElement: null, createElement: () => ({ append() {}, submit() {}, remove() {}, style: {} }), body: { appendChild() {} } },
    fetch: async (url, opts) => {
      const body = JSON.parse(opts.body);
      calls.push(body);
      return { status: 200, json: async () => fetchImpl(body) };
    },
    setTimeout, clearTimeout, console,
  };
  vm.runInNewContext(src, sandbox);
  const tick = () => new Promise(r => setTimeout(r, 0));
  const click = async el => { assert.ok(el, 'element to click'); el.listeners.click({ target: el }); await tick(); await tick(); };
  const change = async (el, value, checked) => {
    assert.ok(el, 'element to change');
    if (value !== undefined) el.value = value;
    if (checked !== undefined) el.checked = checked;
    for (const ev of ['input', 'change']) if (el.listeners[ev]) el.listeners[ev]({ target: el, key: '' });
    await tick(); await tick();
  };
  return { dom, calls, click, change, html: () => dom.app.innerHTML };
}

const ctxAnswer = () => JSON.parse(JSON.stringify(ctx));

test('every tab and filter renders', async () => {
  const p = await setup(() => ctxAnswer());
  assert.match(p.html(), /Requests|Demandes/);
  for (const f of ['todo', 'waitlist', 'proposals', 'validated', 'refused', 'all']) {
    await p.click(p.dom.find(e => e.dataset.filter === f));
    assert.ok(p.html().includes('rg-filter on" data-filter="' + f), f);
  }
  assert.match(p.html(), /MARTIN/);
  for (const tab of ['add', 'places', 'settings', 'requests']) {
    await p.click(p.dom.find(e => e.dataset.tab === tab));
    assert.ok(p.html().includes('rg-tab on" data-tab="' + tab), tab);
  }
});

test('file source: issues shown, a row fixed, File and SportRegions tabs', async () => {
  // the fixture's file rows, shown with the file source whatever the fixture's own source
  const fileCtx = () => { const c = ctxAnswer(); c.settings.source = 'file'; return c; };
  const p = await setup(() => fileCtx(), fileCtx());
  await p.click(p.dom.find(e => e.dataset.filter === 'all'));
  // a file row with a problem shows it, and can be fixed
  const req = ctx.requests.find(r => r.data && r.data.issues.warnings.length);
  assert.ok(req, 'a file row with a warning in the fixture');
  await p.click(p.dom.find(e => e.dataset.fix === String(req.id)));
  assert.match(p.html(), /rg-fix-save/);
  await p.change(p.dom.byId('rg-fix-ack'), undefined, true);
  await p.click(p.dom.byId('rg-fix-save'));
  const fix = p.calls.find(c => c.action === 'file-fix');
  assert.equal(fix.id, req.id);
  assert.equal(fix.ack, true);
  for (const tab of ['file', 'report']) {
    await p.click(p.dom.find(e => e.dataset.tab === tab));
    assert.ok(p.html().includes('rg-tab on" data-tab="' + tab), tab);
  }
  assert.match(p.html(), /SportRegions/);
});

test('places tab shows the target layout and suggests configurations', async () => {
  const p = await setup(() => ctxAnswer());
  await p.click(p.dom.find(e => e.dataset.tab === 'places'));
  assert.match(p.html(), /18 m · /);
  const count = () => (p.html().match(/rg-cfg-del"/g) || []).length;
  const before = count();
  await p.click(p.dom.byId('rg-cfg-suggest'));
  const after = count();
  // one configuration per distance and face of the archers already there, none for a distance nobody shoots at
  const used = ctx.couples.filter(c => c.used).length;
  assert.ok(after > before && after - before <= used, `${after - before} suggested for ${used} couples in use`);
  assert.doesNotMatch(p.html(), /value="1[05] m · /);
  await p.click(p.dom.byId('rg-cfg-add'));
  assert.equal(count(), after + 1);
});

test('places tab: target layout deduced from IANSEO', async () => {
  const p = await setup(() => ctxAnswer());
  await p.click(p.dom.find(e => e.dataset.tab === 'places'));
  await p.change(p.dom.byId('rg-deduce'), 'on', true);
  assert.equal(p.dom.byId('rg-cfg-add'), null, 'configurations hidden');
  await p.click(p.dom.byId('rg-save'));
  const save = p.calls.find(c => c.action === 'settings');
  assert.equal(save.settings.deduceLayout, true);
});

test('manual addition: search, pick, choose sessions, submit', async () => {
  const p = await setup(body => {
    if (body.action === 'search') return { archers: [offer.archer] };
    if (body.action === 'offer') return offer;
    if (body.action === 'add') return Object.assign(ctxAnswer(), { id: 999 });
    return ctxAnswer();
  });
  await p.click(p.dom.find(e => e.dataset.tab === 'add'));
  await p.change(p.dom.byId('rg-add-q'), offer.archer.code);
  await p.click(p.dom.byId('rg-add-search'));
  assert.match(p.html(), new RegExp(offer.archer.lastName));
  await p.click(p.dom.find(e => 'data-pick' in e.attrs));
  assert.match(p.html(), /rg-add-ses/);
  const free = p.dom.all().find(e => (e.attrs.class || '') === 'rg-add-ses' && !('disabled' in e.attrs));
  await p.change(free, free.value, true);
  await p.change(p.dom.byId('rg-add-email'), 'test@club.fr');
  await p.click(p.dom.byId('rg-add-submit'));
  const add = p.calls.find(c => c.action === 'add');
  assert.ok(add, 'add sent');
  assert.equal(add.code, offer.archer.code);
  assert.deepEqual(add.sessions, [parseInt(free.value, 10)]);
  assert.equal(add.email, 'test@club.fr');
});
