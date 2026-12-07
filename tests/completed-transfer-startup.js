/* Retained CLI results stay quiet; active jobs and live UI results remain visible. */
const assert = require('node:assert/strict'), fs = require('node:fs'), vm = require('node:vm');
const code = fs.readFileSync(__dirname + '/../assets/admin.js', 'utf8');
const nodes = {};
const $ = id => nodes[id] ??= {hidden:true, value:'', href:'https://local.test/backups'};
const loadCode = code.slice(code.indexOf('    async function load('), code.indexOf('    function renderSkippedFolders('));
const finishCode = code.slice(code.indexOf('    async function finishTransfer('), code.indexOf('    let previewItems'));
const noop = () => {};
async function check(status, visible, recover = false) {
    let finished = 0, recovered = 0;
    const route = {id:'cli-result', direction:'push', remote_id:'peer', destination:'https://remote.test'};
    const c = {$, URL, session:route, transferView:visible, summary:null, sites:null,
        renderEndpoints:noop, renderPreview:noop, message:noop, feedback:noop,
        transferMeter:{finish:noop}, diagnosticRoute:null,
        api:async op => {
            if (op === 'status') return {status};
            assert.equal(op, 'finish'); finished++; return {};
        },
        transferRequest:async () => {recovered++; assert(c.transferView); return {status:'restored'};}
    };
    vm.createContext(c);
    vm.runInContext(loadCode + finishCode, c);
    const load = c.load;
    c.load = async () => {};
    if (recover) await load();
    else if (visible) await c.finishTransfer({status}, route);
    else await load();
    assert.equal(finished, 1, 'Completed retained state is released');
    assert.equal(c.session, null);
    assert.equal($('completion').hidden, !c.transferView);
    assert.equal(c.transferView, visible || recover);
    assert.equal(recovered, recover ? 1 : 0);
}
(async () => {
    // Initial rendering must not open a retained session before reading its status.
    assert.match(code, /let transferView = false, diagnosticRoute/);
    for (const status of ['applied', 'restored']) {
        await check(status, false);
        await check(status, true);
    }
    await check('applying', false, true);
    await check('restoring', false, true);
    const c = {$, session:{id:'unfinished'}, transferView:false, sites:null,
        api:async () => ({status:'staging'}), renderEndpoints:noop,
        showSummary(){ assert(c.transferView, 'Unfinished transfer opens after status is known'); throw sentinel; }};
    const sentinel = new Error('summary reached');
    vm.createContext(c); vm.runInContext(loadCode, c);
    await assert.rejects(c.load(), error => error === sentinel);
    console.log('PASS Completed CLI sessions stay quiet; live results and unfinished recovery remain visible.');
})().catch(error => { console.error(error); process.exitCode = 1; });
