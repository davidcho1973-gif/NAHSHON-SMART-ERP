const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../public/js/assistant-workspace-dialog.js'), 'utf8');

function harness(present = true) {
    const handlers = {};
    const draft = { value: 'Prepared entry that has not been saved' };
    const dialog = { open: false, draft, showModal() { this.open = true; }, close() { this.open = false; handlers.close(); },
        addEventListener(event, fn) { handlers[event] = fn; } };
    const opener = { focused: false, focus() { this.focused = true; }, addEventListener(event, fn) { handlers.open = fn; } };
    const closer = { addEventListener(event, fn) { handlers.return = fn; } };
    const elements = { 'assistant-workspace-dialog': dialog, 'assistant-workspace-open': opener, 'assistant-workspace-close': closer };
    vm.runInNewContext(source, { document: { getElementById(id) { return present ? elements[id] : null; } } });
    return { handlers, dialog, opener, draft };
}

test('closing and reopening preserves the same editable form and restores focus', () => {
    const { handlers, dialog, opener, draft } = harness();
    handlers.open();
    assert.equal(dialog.open, true);
    handlers.return();
    assert.equal(dialog.open, false);
    assert.equal(opener.focused, true);
    handlers.open();
    assert.equal(dialog.draft, draft);
    assert.equal(dialog.draft.value, 'Prepared entry that has not been saved');
});

test('native Escape close restores focus and shared chat has no workspace initialization', () => {
    const { handlers, dialog, opener } = harness();
    handlers.open();
    dialog.close();
    assert.equal(opener.focused, true);
    assert.deepEqual(Object.keys(harness(false).handlers), []);
});
