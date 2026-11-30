// Translations and release versioning: node --test tests/*.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const I = require('../Registrations/i18n.js');
const { latestVersion } = require('../scripts/latest-version.js');

const read = f => fs.readFileSync(path.join(__dirname, '../Registrations', f), 'utf8');

test('French and English dictionaries have the same keys', () => {
  assert.deepEqual(Object.keys(I.DICTS.fr).sort(), Object.keys(I.DICTS.en).sort());
});

test('every message key used by the admin page exists', () => {
  const used = new Set();
  for (const m of read('admin.js').matchAll(/\b(?:th|t)\('([a-z]+\.[\w.]+)'/g)) used.add(m[1]);
  // keys built at runtime ('state.' + n…) end with a dot and are checked below
  const missing = [...used].filter(k => !k.endsWith('.') && !(k in I.DICTS.en));
  assert.deepEqual(missing, []);
});

test('keys built at runtime exist', () => {
  const keys = [];
  for (const n of [0, 1, 2, 3, 4, 5]) keys.push('state.' + n);
  for (const k of ['requests', 'add', 'places', 'settings']) keys.push('tab.' + k);
  for (const k of ['todo', 'waitlist', 'proposals', 'validated', 'refused', 'all']) keys.push('requests.' + k);
  for (const k of ['accept', 'acceptWait', 'refuseWait', 'refuse', 'cancel']) keys.push('answer.' + k);
  for (const k of ['propose', 'offer', 'text']) keys.push('act.' + k);
  for (const k of ['entered', 'missing', 'toDelete']) keys.push('ianseo.' + k);
  for (const k of ['already', 'full', 'quota', 'couple', 'noCouple']) keys.push('reason.' + k);
  for (const k of ['manual', 'file', 'form']) keys.push('source.' + k);
  for (const k of ['none', 'file', 'form']) keys.push('settings.source.' + k);
  for (const k of ['high', 'normal', 'low']) keys.push('priority.' + k);
  for (const k of ['wait', 'force']) keys.push('add.onFull.' + k);
  for (const k of ['stable', 'latest']) keys.push('update.channel.' + k);
  for (const k of ['deadline', 'over']) keys.push('form.closed.' + k);
  for (const k of ['file', 'report']) keys.push('tab.' + k);
  for (const k of ['fr', 'en']) keys.push('image.lang.' + k);
  for (const k of ['validated', 'promoted', 'refused', 'proposal', 'organiser']) keys.push('mails.' + k);
  for (const k of ['full', 'compact']) keys.push('image.format.' + k);
  for (const k of ['license', 'session', 'division', 'category', 'sex', 'lastName', 'firstName', 'club', 'birthDate', 'targetFace',
    'email', 'registeredAt', 'comment', 'state', 'refusalReason', 'face']) keys.push('field.' + k);
  for (const k of ['pending', 'accepted', 'refused']) keys.push('file.state.' + k);
  for (const k of ['excluded', 'refused', 'deleted']) keys.push('report.why.' + k);
  // every problem file.php reports is translated
  const fileSrc = read('file.php');
  for (const m of fileSrc.matchAll(/'((?:err|warn)\.\w+)'/g)) keys.push('issue.' + m[1]);
  assert.deepEqual(keys.filter(k => !(k in I.DICTS.en)), []);
});

test('public form: same keys in French and English, every key used exists', () => {
  const F = require('../Registrations/public/i18n.js');
  assert.deepEqual(Object.keys(F.DICTS.fr).sort(), Object.keys(F.DICTS.en).sort());
  const js = fs.readFileSync(path.join(__dirname, '../Registrations/public/register.js'), 'utf8');
  const used = [...js.matchAll(/\bt\('([a-z]+\.[\w.]+)'/g)].map(m => m[1]).filter(k => !k.endsWith('.'));
  assert.deepEqual(used.filter(k => !(k in F.DICTS.en)), []);
  // reasons of rg_unavailable() and states of register.php, built at runtime
  const runtime = ['full', 'quota', 'couple', 'noCouple', 'already'].map(r => 'session.' + r)
    .concat(['closed', 'deadline', 'over', 'unavailable'].map(s => 'state.' + s))
    .concat(['closed', 'deadline', 'over', 'unavailable', 'rate', 'busy', 'server', 'expired'].map(e => 'err.' + e));
  assert.deepEqual(runtime.filter(k => !(k in F.DICTS.en)), []);
});

test('server messages: same keys in French and English', () => {
  const src = read('lib.php');
  const block = lang => new Set([...src.split(`'${lang}' => array(`)[1].split('),')[0].matchAll(/'([\w.]+)' =>/g)].map(m => m[1]));
  assert.deepEqual([...block('fr')].sort(), [...block('en')].sort());
});

test('language follows IANSEO: French for fr*, English otherwise', () => {
  assert.equal(I.make('fr').lang, 'fr');
  assert.equal(I.make('fr-ca').lang, 'fr');
  assert.equal(I.make('it').lang, 'en');
  assert.equal(I.make('').lang, 'en');
});

test('placeholders are replaced, missing keys fall back to the key', () => {
  const fr = I.make('fr');
  assert.equal(fr.t('session.label', { n: 2 }), 'Départ 2');
  assert.equal(fr.t('face.tri', { w: 40 }), 'trispot 40 cm');
  assert.equal(fr.t('nope.key'), 'nope.key');
});

test('latest version follows the last stable tag', () => {
  assert.equal(latestVersion('v1.2.3', '202610041530', 'abc1234'), '1.2.4-latest.202610041530.abc1234');
  assert.equal(latestVersion('', '202610041530', 'abc1234'), '0.0.1-latest.202610041530.abc1234');
});
