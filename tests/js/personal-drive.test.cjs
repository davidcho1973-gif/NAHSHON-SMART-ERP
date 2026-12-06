const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function fixture({configured = true, options, documents = []} = {}) {
  const makeNode = () => ({value: '', dataset: {}, events: {}, children: [], disabled: false, hidden: false,
    textContent: '', addEventListener(name, action) { this.events[name] = action; },
    replaceChildren() { this.children = []; }, append(child) { this.children.push(child); }});
  const names = ['connection', 'status', 'folders', 'current', 'save-folder', 'back', 'root', 'reconnect-id', 'selected', 'disconnect'];
  const nodes = Object.fromEntries(names.map(name => ['personal-drive-' + name, makeNode()]));
  nodes['personal-drive'] = makeNode();
  nodes['personal-drive'].dataset.configured = configured ? '1' : '0';
  const select = nodes['personal-drive-connection'];
  select.options = options || [
    {value: '7', dataset: {status: 'active', folder: 'Originals', hasFolder: '1'}},
    {value: '8', dataset: {status: 'active', folder: 'Other originals', hasFolder: '1'}},
  ];
  select.value = select.options[0].value;
  Object.defineProperty(select, 'selectedOptions', {get: () => select.options.filter(option => option.value === select.value)});
  const cards = documents.map(item => {
    const card = makeNode();
    card.dataset = {document: '19', archiveStatus: '', archiveConnection: '', ...item};
    card.parts = Object.fromEntries(['archive-status', 'archive-button', 'archive-link'].map(name => [name, makeNode()]));
    card.querySelector = name => card.parts[name.slice(1)];
    return card;
  });
  const requests = [], intervals = [], cleared = [];
  let reloads = 0;
  const document = {hidden: false, getElementById: id => nodes[id], createElement: makeNode,
    querySelector: () => ({content: 'csrf'}), querySelectorAll: () => cards};
  vm.runInNewContext(fs.readFileSync('public/js/personal-drive.js', 'utf8'), {
    document, URL, window: {confirm: () => true}, location: {reload: () => reloads++},
    fetch: (url, requestOptions) => new Promise(resolve => requests.push({url, options: requestOptions, resolve})),
    setInterval: callback => { intervals.push(callback); return intervals.length; },
    clearInterval: id => cleared.push(id),
  });
  return {nodes, select, cards, requests, intervals, cleared, document, reloads: () => reloads,
    node: name => nodes['personal-drive-' + name],
    respond(index, data, ok = true) { requests[index].resolve({ok, json: async () => data}); },
    change(value) { select.value = value; select.events.change(); }};
}

test('failed folder lookup clears the previous destination before the request and cannot save it', async () => {
  const f = fixture();
  let pending = f.node('root').events.click();
  f.respond(0, {folder: {id: 'root', name: 'Root', root: {}}, items: [{id: 'first', name: 'First'}]});
  await pending;
  assert.equal(f.node('save-folder').hidden, true);
  pending = f.node('folders').children[0].events.click();
  f.respond(1, {folder: {id: 'first', name: 'First'}, items: [{id: 'denied', name: 'Denied'}]});
  await pending;
  assert.equal(f.node('save-folder').hidden, false);
  pending = f.node('folders').children[0].events.click();
  assert.equal(f.node('save-folder').hidden, true);
  assert.equal(f.node('current').textContent, '');
  assert.equal(f.node('folders').children.length, 0);
  await f.node('save-folder').events.click();
  assert.equal(f.requests.length, 3);
  f.respond(2, {message: 'Folder is unavailable'}, false);
  await pending;
  assert.equal(f.node('save-folder').hidden, true);
  assert.equal(f.node('back').hidden, true);
  assert.match(f.node('status').textContent, /unavailable/);
  await f.node('save-folder').events.click();
  assert.equal(f.requests.length, 3);
});

test('late folder results from a previously selected account never become selectable', async () => {
  const f = fixture();
  const pending = f.node('root').events.click();
  f.change('8');
  f.respond(0, {folder: {id: 'old', name: 'Wrong account'}, items: [{id: 'child', name: 'Wrong child'}]});
  await pending;
  assert.equal(f.node('folders').children.length, 0);
  assert.equal(f.node('current').textContent, '');
  assert.equal(f.node('save-folder').hidden, true);
  assert.equal(f.node('reconnect-id').value, '8');
  assert.match(f.node('selected').textContent, /Other originals/);
});

test('saving a folder binds its account, blocks concurrent writes, and enables new archives after success', async () => {
  const f = fixture({options: [{value: '7', dataset: {status: 'active', hasFolder: '0', folder: ''}}], documents: [{}]});
  const card = f.cards[0];
  assert.equal(card.parts['archive-button'].disabled, true);
  await card.parts['archive-button'].events.click();
  assert.equal(f.requests.length, 0);
  let pending = f.node('root').events.click();
  f.respond(0, {folder: {id: 'root', name: 'Root', root: {}}, items: [{id: 'new', name: 'New folder'}]});
  await pending;
  pending = f.node('folders').children[0].events.click();
  f.respond(1, {folder: {id: 'new', name: 'New folder'}, items: []});
  await pending;
  pending = f.node('save-folder').events.click();
  assert.equal(f.select.disabled, true);
  assert.equal(f.node('root').disabled, true);
  assert.equal(f.node('disconnect').disabled, true);
  assert.equal(f.requests[2].url, '/personal-drive/connections/7/folder');
  assert.deepEqual(JSON.parse(f.requests[2].options.body), {folder_id: 'new'});
  await f.node('save-folder').events.click();
  assert.equal(f.requests.length, 3);
  f.respond(2, {});
  await pending;
  assert.equal(f.select.disabled, false);
  assert.equal(f.select.selectedOptions[0].dataset.hasFolder, '1');
  assert.equal(card.parts['archive-button'].disabled, false);
  assert.match(f.node('selected').textContent, /New folder/);
});

test('retry keeps the original account after a selection change and duplicate clicks issue one archive request', async () => {
  const f = fixture({documents: [{archiveStatus: 'failed', archiveConnection: '7'}]});
  f.change('8');
  const card = f.cards[0], button = card.parts['archive-button'];
  const pending = button.events.click();
  await button.events.click();
  assert.equal(f.requests.length, 1);
  assert.equal(f.requests[0].options.method, 'POST');
  assert.equal(f.requests[0].options.headers['X-CSRF-TOKEN'], 'csrf');
  assert.equal(f.requests[0].options.credentials, 'same-origin');
  assert.deepEqual(JSON.parse(f.requests[0].options.body), {connection_id: 7});
  f.respond(0, {archive: {status: 'queued', connection_id: 7, folder_name: 'Originals'}});
  await pending;
  assert.equal(button.disabled, true);
  assert.equal(card.dataset.archiveStatus, 'queued');
});

test('disconnected original account blocks retry even when the currently selected account is active', async () => {
  const f = fixture({options: [
    {value: '7', dataset: {status: 'disconnected', hasFolder: '1'}},
    {value: '8', dataset: {status: 'active', hasFolder: '1'}},
  ], documents: [{archiveStatus: 'failed', archiveConnection: '7'}, {}]});
  assert.equal(f.node('root').disabled, true);
  assert.equal(f.node('disconnect').disabled, true);
  assert.equal(f.cards[1].parts['archive-button'].disabled, true);
  f.change('8');
  assert.equal(f.cards[0].parts['archive-button'].disabled, true);
  assert.equal(f.cards[1].parts['archive-button'].disabled, false);
  await f.cards[0].parts['archive-button'].events.click();
  assert.equal(f.requests.length, 0);
});

test('missing app configuration keeps archive and folder actions disabled after polling returns a failure', async () => {
  const f = fixture({configured: false, documents: [{archiveStatus: 'queued', archiveConnection: '7'}]});
  assert.equal(f.node('root').disabled, true);
  const pending = f.intervals[0]();
  f.respond(0, {archive: {status: 'failed', connection_id: 7}});
  await pending;
  assert.equal(f.cards[0].parts['archive-button'].disabled, true);
  await f.cards[0].parts['archive-button'].events.click();
  await f.node('root').events.click();
  assert.equal(f.requests.length, 1);
  assert.equal(f.requests[0].options.method, undefined);
});

test('polling cannot overlap slow reads, pauses in hidden tabs, and stops after its bounded window', async () => {
  const f = fixture({documents: [{archiveStatus: 'queued', archiveConnection: '7'}]});
  const pending = f.intervals[0]();
  await f.intervals[0]();
  assert.equal(f.requests.length, 1);
  f.respond(0, {archive: {status: 'saving', connection_id: 7}});
  await pending;
  f.document.hidden = true;
  await f.intervals[0]();
  assert.equal(f.requests.length, 1);
  f.document.hidden = false;
  const next = f.intervals[0]();
  f.respond(1, {archive: {status: 'verified', connection_id: 7, web_url: 'https://onedrive.live.com/?id=proof'}});
  await next;
  assert.equal(f.cards[0].parts['archive-link'].children[0].href, 'https://onedrive.live.com/?id=proof');
  assert.equal(f.cards[0].parts['archive-button'].disabled, true);
  for (let i = 0; i < 116; i++) await f.intervals[0]();
  assert.deepEqual(f.cleared, [1]);
  assert.equal(f.requests.length, 2);
  assert.ok(f.requests.every(request => request.options.method === undefined));
});

test('verified status treats provider names as text and rejects external or executable links', async () => {
  for (const url of ['javascript:alert(1)', 'https://onedrive.live.com.evil.test/file', 'http://onedrive.live.com/file']) {
    const f = fixture({documents: [{archiveStatus: 'queued', archiveConnection: '7'}]});
    const pending = f.intervals[0]();
    f.respond(0, {archive: {status: 'verified', connection_id: 7, folder_name: '<img src=x onerror=alert(1)>', web_url: url}});
    await pending;
    assert.equal(f.cards[0].parts['archive-link'].children.length, 0);
    assert.match(f.cards[0].parts['archive-status'].textContent, /<img/);
    assert.equal(f.cards[0].parts['archive-status'].children.length, 0);
  }
});

test('disconnect disables actions immediately and leaves saved receipts visible', async () => {
  const f = fixture({documents: [{archiveStatus: 'failed', archiveConnection: '7'}, {}]});
  const pending = f.node('disconnect').events.click();
  assert.equal(f.select.disabled, true);
  assert.equal(f.cards[1].parts['archive-button'].disabled, true);
  assert.equal(f.requests[0].url, '/personal-drive/connections/7');
  assert.equal(f.requests[0].options.method, 'DELETE');
  f.respond(0, {});
  await pending;
  assert.equal(f.reloads(), 1);
  assert.equal(f.select.selectedOptions[0].dataset.status, 'disconnected');
  assert.equal(f.cards[0].dataset.archiveConnection, '7');
  assert.equal(f.node('root').disabled, true);
  assert.equal(f.cards[0].parts['archive-button'].disabled, true);
});
