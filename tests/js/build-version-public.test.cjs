const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

test('the actual static build publishes only the revision and build time', () => {
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'erp-public-build-'));
  try {
    const commit = 'b'.repeat(40);
    const result = spawnSync(process.execPath, [path.resolve(__dirname, '../../scripts/build-static.mjs')], {
      cwd: temp,
      env: { ...process.env, LARAVEL_CLOUD_COMMIT_SHA: commit, LARAVEL_CLOUD_BRANCH: 'private-development-context' },
      encoding: 'utf8',
    });
    assert.equal(result.status, 0, result.stderr);
    const version = JSON.parse(fs.readFileSync(path.join(temp, 'public/build/version.json'), 'utf8'));
    assert.deepEqual(Object.keys(version).sort(), ['built_at', 'commit']);
    assert.equal(version.commit, commit);
    assert.ok(Number.isFinite(Date.parse(version.built_at)));
    assert.doesNotMatch(result.stdout, /private-development-context/);
    assert.ok(fs.existsSync(path.join(temp, 'public/build/manifest.json')));
  } finally {
    assert.equal(path.resolve(path.dirname(temp)), path.resolve(os.tmpdir()));
    fs.rmSync(temp, { recursive: true, force: true });
  }
});
