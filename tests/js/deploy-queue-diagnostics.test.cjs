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
    const requests = path.join(temp, 'requests.txt');
    fs.writeFileSync(fixture, typeof body === 'string' ? body : JSON.stringify(body));
    // Replace only the HTTP boundary. The real shell script and JSON parser run unchanged.
    const result = spawnSync(bash, ['-c', `${shellSetup}
curl() { printf '%s\\n' "$@" >> "$REQUEST_LOG"; cat -- "$QUEUE_FIXTURE"; }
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
            REQUEST_LOG: shellPath(requests),
            GITHUB_STEP_SUMMARY: shellPath(summary),
            ...(pythonOverride ? {DEPLOY_DIAGNOSTICS_PYTHON: shellPath(pythonOverride)} : {}),
        },
    });
    assert.equal(result.status, 0, `${result.error || ''}\n${result.stderr}\n${result.stdout}`);
    assert.deepEqual(fs.readFileSync(requests, 'utf8').trim().split('\n').filter(value => value.startsWith('https://')),
        ['https://fixture.invalid/build-version'], 'The script must only request the public build endpoint, never private diagnostics.');
    return {stdout: result.stdout, summary: fs.existsSync(summary) ? fs.readFileSync(summary, 'utf8') : ''};
}

function assertNoUnsupportedDiagnosis(output) {
    assert.doesNotMatch(output, /큐 일꾼이 멈춤|큐 일꾼이 돌고 있지 않습니다|문서 AI 분석이 전부 멈|Scale to Zero|그 문서들은 다시 돌리지 않으면/);
}

function assertUnknownDiagnostics(output) {
    assert.match(output.stdout, /::warning title=운영 진단 확인 불가::/);
    assert.match(output.summary, /상세 운영 상태를 검증하지 못했습니다/);
    assert.match(output.summary, /공개 커밋 배포 확인은 별도 단계/);
    assert.match(output.stdout + output.summary, /관리자 로그인 후.*\/system\/diagnostics/);
    assert.doesNotMatch(output.stdout + output.summary,
        /스케줄러 정상|스케줄러 멈춤|정상 동작 중|\*\*멈춤\*\*|받는 사람이 없음|수신자가 0명|매분 깨우지 않습니다|title=큐 처리 지연|title=실패 기록 누적|title=메일 준비 안 됨/);
    assertNoUnsupportedDiagnosis(output.stdout + output.summary);
}

test('the public minimal build response explicitly leaves detailed health unverified', t => {
    const output = runCheck(t, {
        commit: 'a'.repeat(40), commit_short: 'aaaaaaa',
        built_at: '2026-12-05T15:00:00Z', checked_at: '2026-12-05T15:01:00Z',
        diagnostics: {restricted: true, path: '/system/diagnostics'},
    });
    assert.match(output.stdout, /diagnostics=restricted\b/);
    assert.match(output.stdout, /진단이 제한되어 확인 불가/);
    assertUnknownDiagnostics(output);
});

test('restricted diagnostics never consume or disclose stale detailed fields', t => {
    const body = buildVersion({...emptyQueue(), working: false, failed: 218});
    body.diagnostics = {restricted: true, path: '/system/diagnostics'};
    body.scheduler = {running: false, message: 'PRIVATE_SCHEDULER_DETAIL'};
    body.mail = {ready: true, daily_report_recipients: 0};
    const output = runCheck(t, body);
    assertUnknownDiagnostics(output);
    assert.doesNotMatch(output.stdout + output.summary, /PRIVATE_SCHEDULER_DETAIL|218/);
});

for (const [label, body] of [
    ['empty response', ''],
    ['JSON null', 'null'],
    ['JSON array', []],
    ['missing scheduler', {}],
    ['missing scheduler.running', {scheduler: {message: 'unavailable'}}],
    ['null scheduler.running', {scheduler: {running: null}}],
    ['string scheduler.running', {scheduler: {running: 'false'}}],
    ['numeric scheduler.running', {scheduler: {running: 1}}],
    ['unrelated running field', {unrelated: {running: true}}],
]) {
    test(`${label} cannot be interpreted as healthy or stopped`, t => {
        const output = runCheck(t, body);
        assert.match(output.stdout, /diagnostics=unknown\b/);
        assertUnknownDiagnostics(output);
    });
}

test('scheduler diagnosis follows its exact JSON path in a detailed response', t => {
    const body = buildVersion(emptyQueue());
    body.scheduler = {running: false, message: 'The scheduler heartbeat is stale.'};
    body.unrelated = {running: true, message: 'WRONG_DIAGNOSIS'};
    const output = runCheck(t, body);
    assert.match(output.stdout, /title=스케줄러 멈춤/);
    assert.match(output.stdout + output.summary, /The scheduler heartbeat is stale\./);
    assert.doesNotMatch(output.stdout + output.summary, /WRONG_DIAGNOSIS|MAIL_MESSAGE/);
});

test('missing optional cache and mail diagnostics do not imply healthy cache or zero recipients', t => {
    const body = buildVersion(emptyQueue());
    delete body.cache;
    delete body.mail;
    const output = runCheck(t, body);
    assert.match(output.summary, /캐시 상태: 확인 불가/);
    assert.match(output.stdout, /mail_ready=\? mail_recipients=\?/);
    assert.doesNotMatch(output.stdout + output.summary, /받는 사람이 없음|수신자가 0명|매분 깨우지 않습니다/);
});

test('a verified mail configuration with explicit zero recipients still produces its warning', t => {
    const body = buildVersion(emptyQueue());
    body.mail.daily_report_recipients = 0;
    const output = runCheck(t, body);
    assert.match(output.stdout, /title=받는 사람이 없음/);
});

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
    assertUnknownDiagnostics(output);
    assertNoUnsupportedDiagnosis(output.stdout + output.summary);
});
