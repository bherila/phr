const assert = require('node:assert/strict');
const { mkdtempSync, rmSync, writeFileSync } = require('node:fs');
const { createRequire } = require('node:module');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const test = require('node:test');

test('Jest uses the audited glob patch and retains its synchronous ignore API', () => {
    const jestRequire = createRequire(require.resolve('jest/package.json'));
    const coreRequire = createRequire(jestRequire.resolve('@jest/core/package.json'));
    const runtimeRequire = createRequire(coreRequire.resolve('jest-runtime/package.json'));
    const { version } = runtimeRequire('glob/package.json');
    const [major, minor, patch] = version.split('.').map(Number);
    // GHSA-qxr8-q827-836c and GHSA-c6wh-w8c3-cv3g are fixed in 14.0.6.
    assert.ok(major > 14 || (major === 14 && (minor > 0 || patch >= 6)), `glob ${version} predates the audited fix`);

    const cwd = mkdtempSync(join(tmpdir(), 'synthetic-glob-contract-'));
    try {
        writeFileSync(join(cwd, 'keep.txt'), 'synthetic');
        writeFileSync(join(cwd, 'skip.txt'), 'synthetic');
        const { globSync } = runtimeRequire('glob');
        assert.deepEqual(globSync('*.txt', { cwd, ignore: 'skip.txt' }), ['keep.txt']);
    } finally {
        rmSync(cwd, { recursive: true, force: true });
    }
});
