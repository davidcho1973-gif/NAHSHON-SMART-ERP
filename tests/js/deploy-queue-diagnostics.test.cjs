const test = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const bash = process.env.DEPLOY_DIAGNOSTICS_BASH
    || (process.platform === 'win32' ? 'C:\\Program Files\\Git\\bin\\bash.exe' : 'bash');
const shellPath = value => value.replaceAll('\\', '/');
const pythonOverride = process.env.DEPLOY_DIAGNOSTICS_PYTHON;
const shellSetup = `
if [ -n "\${DEPLOY_DIAGNOSTICS_PYTHON:-}" ]; then
    python3() { "$DEPLOY_DIAGNOSTICS_PYTHON" "$@"; }
fi
`;

test.before(() => {
    const result = spawnSync(bash, ['-c', `${shellSetup}\npython3 -c 'print("python-ready")'`], {
        cwd: root,
        encoding: 'utf8',
        timeout: 10000,
        env: {...process.env, ...(pythonOverride ? {DEPLOY_DIAGNOSTICS_PYTHON: shellPath(pythonOverride)} : {})},
    });
    assert.equal(result.status, 0, `These deployment tests need Bash and Python 3. Set DEPLOY_DIAGNOSTICS_BASH/DEPLOY_DIAGNOSTICS_PYTHON if needed. ${result.error || result.stderr}`);
    assert.equal(result.stdout.trim(), 'python-ready');
});

function emptyQueue() {
    return {
        known: true,
        working: true,
        pending: 0,
        reserved: 0,
        failed: 0,
        oldest_pending_minutes: null,
        served: {queues: [], pending: 0, oldest_pending_minutes: null},
        unserved: {queues: [], pending: 0, oldest_pending_minutes: null},
        message: '큐가 비어 있습니다. 일꾼이 떠 있는지는 이것만으로 알 수 없습니다.',
    };
}

function buildVersion(queue) {
    return {
        scheduler: {running: true, minutes_ago: 1, last_beat_at: '2026-12-04T19:00:00Z', message: 'SCHEDULER_MESSAGE'},
        cache: {store: 'file', wakes_database_every_minute: false},
        domain: {app_url: 'https://fixture.invalid', matches: true},
        storage: {durable: true, document_hub: 's3'},
        uploads: {user_ini_applied: true, effective_per_file_mb: 50, post_max_size_mb: 72},
        migrations: {pending: 999},
        queue,
        mail: {ready: true, scheme_ok: true, mailer: 'smtp', daily_report_recipients: 1, message: 'MAIL_MESSAGE'},
    };
}

function runCheck(t, body) {
    const tempRoot = path.resolve(os.tmpdir());
    const temp = fs.mkdtempSync(path.join(tempRoot, 'erp-deploy-queue-'));
    t.after(() => {
        // Only remove the uniquely created fixture directory, including on Windows.
        assert.equal(path.dirname(path.resolve(temp)), tempRoot);
        assert.ok(path.basename(temp).startsWith('erp-deploy-queue-'));
        fs.rmSync(temp, {recursive: true, force: true});
    });
    const fixture = path.join(temp, 'build-version.json');
    const summary = path.join(temp, 'summary.md');
    fs.writeFileSync(fixture, typeof body === 'string' ? body : JSON.stringify(body));
    // Replace only the HTTP boundary. The real shell script and JSON parser run unchanged.
    const result = spawnSync(bash, ['-c', `${shellSetup}
curl() { cat -- "$QUEUE_FIXTURE"; }
source scripts/deploy/check-scheduler.sh
`], {
        cwd: root,
        encoding: 'utf8',
        timeout: 30000,
        env: {
            ...process.env,
            BASE: 'https://fixture.invalid',
            ENV_LABEL: 'fixture',
            QUEUE_FIXTURE: shellPath(fixture),
            GITHUB_STEP_SUMMARY: shellPath(summary),
            ...(pythonOverride ? {DEPLOY_DIAGNOSTICS_PYTHON: shellPath(pythonOverride)} : {}),
        },
    });
    assert.equal(result.status, 0, `${result.error || ''}\n${result.stderr}\n${result.stdout}`);
    return {stdout: result.stdout, summary: fs.existsSync(summary) ? fs.readFileSync(summary, 'utf8') : ''};
}

function assertNoUnsupportedDiagnosis(output) {
    assert.doesNotMatch(output, /큐 일꾼이 멈춤|큐 일꾼이 돌고 있지 않습니다|문서 AI 분석이 전부 멈|Scale to Zero|그 문서들은 다시 돌리지 않으면/);
}

for (const queues of [['mail-intake'], ['chat-analysis', 'chat-files']]) {
    test(`deploy output preserves the canonical diagnosis for ${queues.join(', ')}`, t => {
        const queue = {
            ...emptyQueue(),
            working: false,
            pending: 2,
            oldest_pending_minutes: 30,
            served: {queues, pending: 2, oldest_pending_minutes: 30},
            message: `${queues.join(', ')} 큐에 2건이 30분째 기다립니다 — 처리 지연입니다. 진행 중인 장시간 분석과 처리량을 확인하세요.`,
        };
        const output = runCheck(t, buildVersion(queue));
        assert.match(output.stdout, /::warning title=큐 처리 지연::/);
        assert.ok(output.stdout.includes(queue.message));
        assert.ok(output.summary.includes(queue.message));
        const log = output.stdout.split('\n').find(line => line.includes('queue_working='));
        assert.match(log, /queue_served_pending=2\b/);
        assert.match(log, /queue_served_oldest_min=30\b/);
        assert.ok(log.includes('queue_served_queues='));
        for (const name of queues) assert.ok(log.includes(name));
        assert.doesNotMatch(output.stdout + output.summary, /documents|queue_documents_|SCHEDULER_MESSAGE|MAIL_MESSAGE/);
        assertNoUnsupportedDiagnosis(output.stdout + output.summary);
    });
}

test('served delay and an unrelated legacy backlog keep separate counts', t => {
    const queue = {
        ...emptyQueue(),
        working: false,
        pending: 86,
        oldest_pending_minutes: 1000,
        served: {queues: ['meetings'], pending: 1, oldest_pending_minutes: 25},
        unserved: {queues: ['default'], pending: 85, oldest_pending_minutes: 1000},
        message: 'meetings 큐에 1건이 25분째 기다립니다 — 처리 지연입니다. default 큐에는 별도로 85건이 남아 있습니다.',
    };
    const output = runCheck(t, buildVersion(queue));
    assert.ok(output.stdout.includes(queue.message));
    assert.ok(output.summary.includes(queue.message));
    assert.match(output.stdout, /::notice title=아무도 듣지 않는 큐::[^\n]*85건/);
    assert.match(output.stdout, /queue_pending=86\b/);
    assert.match(output.stdout, /queue_served_pending=1\b/);
    assert.match(output.stdout, /queue_served_oldest_min=25\b/);
    assert.match(output.stdout, /queue_unserved_pending=85\b/);
    assertNoUnsupportedDiagnosis(output.stdout + output.summary);
});

test('historical failures are records, not a count of currently unprocessed documents', t => {
    const output = runCheck(t, buildVersion({...emptyQueue(), failed: 218}));
    assert.match(output.stdout, /::notice title=실패 기록 누적::[^\n]*218/);
    assert.match(output.stdout, /queue_failed=218\b/);
    assert.doesNotMatch(output.stdout, /::warning title=(?:큐 처리 지연|실패)/);
    assertNoUnsupportedDiagnosis(output.stdout + output.summary);
});

for (const reserved of [0, 2]) {
    test(`${reserved ? 'reserved-only' : 'empty'} queues do not produce a delay alarm`, t => {
        const output = runCheck(t, buildVersion({...emptyQueue(), reserved}));
        assert.match(output.stdout, /queue_working=true\b/);
        assert.match(output.stdout, /queue_pending=0\b/);
        assert.doesNotMatch(output.stdout, /title=큐 처리 지연|title=실패 기록 누적/);
        assertNoUnsupportedDiagnosis(output.stdout + output.summary);
    });
}

test('an unknown queue snapshot is not interpreted as a dead or healthy worker', t => {
    const output = runCheck(t, buildVersion({known: false, working: null, message: '큐 상태를 읽지 못했습니다.'}));
    assert.match(output.stdout, /queue_working=\?/);
    assert.doesNotMatch(output.stdout, /title=큐 처리 지연|queue_working=(?:true|false)/);
    assertNoUnsupportedDiagnosis(output.stdout + output.summary);
});

test('malformed JSON does not fail deployment or invent queue results', t => {
    const output = runCheck(t, '<html>upstream unavailable</html>');
    assert.match(output.stdout, /queue_working=\?/);
    assert.match(output.stdout, /queue_pending=\?/);
    assert.doesNotMatch(output.stdout, /title=큐 처리 지연|title=실패 기록 누적/);
    assertNoUnsupportedDiagnosis(output.stdout + output.summary);
});
