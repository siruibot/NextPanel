'use strict';
// Run with node --test tests/domain-ui.test.cjs. No browser or network required.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../data/kangle/nodewww/webftp/vhost/view/default/js/domain.js'), 'utf8');

function setup() {
    const requests = [], notices = [], results = [], fields = new Map();
    function $(key) {
        if (fields.has(key)) return fields.get(key);
        const state = { length: 1, disabled: false, value: '', message: '',
            prop(k, v) { if (arguments.length === 1) return this[k]; this[k] = v; return this; },
            val(v) { if (!arguments.length) return this.value; this.value = typeof v === 'function' ? '' : v; return this; },
            text(s) { this.message = s; return this; },
            html() { return this.message; }, hide() {}, show() {} };
        fields.set(key, state);
        return state;
    }
    $.ajax = options => {
        const req = {options, done(cb) { this.ok = cb; return this; },
            fail(cb) { this.bad = cb; return this; }, always(cb) { this.end = cb; return this; }};
        requests.push(req);
        return req;
    };
    const context = { $, window:{epToast: msg => notices.push(msg)},
        document:{nodeform:{scrollIntoView() {}}}, art:{dialog: value => results.push(value)} };
    vm.runInNewContext(source, context, {filename:'domain.js'});
    return {context, $, requests, notices, results};
}

test('editing: a late response cannot overwrite a newer selection or cancel', () => {
    const {context, $, requests} = setup();
    context.domain_edit('a.test');
    context.domain_edit('b.test');
    requests[1].options.success({code:0,subdir:'b',proto:'https'});
    requests[0].options.success({code:0,subdir:'a',proto:'http'});
    assert.equal($('#domain').val(), 'b.test');
    assert.equal($('#subdir').val(), 'b');
    context.domain_edit('c.test');
    context.cancel_edit();
    requests[2].options.success({code:0,subdir:'c',proto:'http'});
    assert.equal($('#domain').val(), '');
    assert.equal($('#domain').disabled, false);
    assert.equal(context.replace, 0);
});

test('editing: repeated clicks share only the current read, never a completed one', () => {
    const {context, $, requests} = setup();
    context.domain_edit('a.test');
    for (let i = 0; i < 9; i++) context.domain_edit('A.TEST');
    assert.equal(requests.length, 1);
    requests[0].options.success({code:0,subdir:'first',proto:'http'});
    assert.equal($('#domain').val(), 'a.test');
    context.domain_edit('a.test');
    assert.equal(requests.length, 2);
    requests[1].options.success({code:0,subdir:'updated',proto:'https'});
    assert.equal($('#subdir').val(), 'updated');
});

test('editing: a change to any draft field while loading prevents the entire fill', () => {
    for (const [field, value] of [['#domain','typed.test'], ['#subdir','draft'], ['#proto','follow']]) {
        const {context, $, requests} = setup();
        let scrolls = 0;
        context.document.nodeform.scrollIntoView = () => scrolls++;
        const values = () => [$('#domain').val(), $('#subdir').val(), $('#proto').val()];
        context.domain_edit('a.test');
        $(field).val(value);
        const draft = values();
        requests[0].options.success({code:0,subdir:'server',proto:'https'});
        assert.deepEqual(values(), draft, field);
        assert.equal($('#domain').disabled, false);
        assert.equal(context.replace, 0);
        assert.equal(scrolls, 0);
        context.domain_edit('a.test');
        requests[1].options.success({code:0,subdir:'server',proto:'https'});
        assert.deepEqual(values(), ['a.test','server','https']);
        assert.equal(scrolls, 1);
    }
});

test('editing: continuing to type on the current row keeps the original save target', () => {
    const {context, $, requests} = setup();
    context.domain_edit('a.test');
    requests[0].options.success({code:0,subdir:'first',proto:'http'});
    context.domain_edit('b.test');
    $('#subdir').val('changed');
    requests[1].options.success({code:0,subdir:'second',proto:'https'});
    context.domain_add();
    const data = requests[2].options.data;
    assert.deepEqual([data.domain,data.subdir,data.proto,data.replace], ['a.test','changed','http',1]);
});

test('editing: timeout permits a retry and late callbacks cannot settle it', () => {
    const {context, $, requests, notices} = setup();
    context.domain_edit('a.test');
    const first = requests[0].options;
    assert.ok(first.timeout > 0 && first.timeout <= 120000);
    first.error({}, 'timeout');
    assert.equal(notices.length, 1);
    context.domain_edit('a.test');
    first.success({code:0,subdir:'old'});
    first.error();
    context.domain_edit('a.test');
    assert.equal(requests.length, 2);
    assert.equal(notices.length, 1);
    assert.equal($('#domain').val(), '');
    requests[1].options.success({code:0,subdir:'current'});
    assert.equal($('#subdir').val(), 'current');
});

test('editing: transport startup and malformed replies each allow immediate retry', () => {
    const {context, $, requests, notices} = setup();
    const submit = $.ajax;
    $.ajax = () => { throw new Error('no transport'); };
    assert.doesNotThrow(() => context.domain_edit('a.test'));
    $.ajax = submit;
    context.domain_edit('a.test');
    requests[0].options.success({code:0,subdir:null});
    context.domain_edit('a.test');
    requests[1].options.success({code:0,subdir:'ready'});
    assert.equal($('#subdir').val(), 'ready');
    assert.equal(notices.length, 2);
});

test('batch: repeated activation sends one request, then failure allows retry', () => {
    const {context, $, requests} = setup();
    $('#domain_import_value').val('a.test www');
    context.domain_import();
    context.domain_import();
    assert.equal(requests.length, 1);
    requests[0].bad();
    requests[0].end();
    assert.match($('#domain_import_error').message,/重试/);
    context.domain_import();
    assert.equal(requests.length, 2);
});

test('batch: malformed result keeps input and shows an error, valid mixed results remain visible', () => {
    const {context, $, requests, results} = setup();
    $('#domain_import_value').val('a.test www\nb.test www');
    context.domain_import();
    requests[0].ok({code:200,items:[null]});
    requests[0].end();
    assert.ok($('#domain_import_error').message);
    assert.equal(results.length, 0);
    context.domain_import();
    requests[1].ok({code:200,items:[{ok:true,domain:'a.test',msg:'成功'},{ok:false,domain:'b.test',msg:'冲突'}]});
    requests[1].end();
    assert.equal(results.length, 1);
    assert.match(results[0].content,/a\.test/);
    assert.match(results[0].content,/b\.test/);
});

test('single: a network failure releases the button and reports an unknown outcome', () => {
    const {context, $, requests, notices} = setup();
    $('#domain').val('a.test'); $('#subdir').val('www'); $('#proto').length = 0;
    context.domain_add();
    assert.equal($('#button_import').disabled, true);
    requests[0].options.error();
    assert.equal($('#button_import').disabled, false);
    assert.match(notices.join(' '), /核对/);
});


test('batch: never dismiss input for missing, extra, swapped or empty results', () => {
    const a = {domain:'a.test', ok:true, msg:'成功'};
    const b = {domain:'b.test', ok:false, msg:'冲突'};
    for (const items of [[a], [a,b,a], [b,a], [a,a], [a,{...b,msg:''}]]) {
        const {context, $, requests, results} = setup();
        const input = ' A.TEST www\r\n\t\r\nb.test\tother ';
        let closed = 0;
        context.domain_import_dlg = {close(){closed++;}};
        $('#domain_import_value').val(input);
        context.domain_import();
        requests[0].ok({code:200,items});
        requests[0].end();
        assert.equal(closed, 0);
        assert.equal(results.length, 0);
        assert.match($('#domain_import_error').message, /核对/);
        assert.equal($('#domain_import_value').val(), input);
        context.domain_import();
        requests[1].ok({code:200,items:[a,b]});
        requests[1].end();
        assert.equal(closed, 1);
        assert.equal(results.length, 1);
    }
});

test('batch: limit is 200 nonblank lines, duplicates are significant', () => {
    const {context, $, requests, results} = setup();
    const input = 'a.test www\n\n'.repeat(200);
    $('#domain_import_value').val(input + 'b.test other');
    context.domain_import();
    assert.equal(requests.length, 0);
    assert.match($('#domain_import_error').message, /200/);
    $('#domain_import_value').val(input);
    context.domain_import();
    assert.equal(requests.length, 1);
    requests[0].ok({code:200,items:Array.from({length:200}, () => ({domain:'a.test',ok:true,msg:'成功'}))});
    requests[0].end();
    assert.equal(results.length, 1);
});

test('a malformed edit response preserves the previous selection', () => {
    const {context, $, requests, notices} = setup();
    $('#domain').val('previous.test');
    context.domain_edit('broken.test');
    requests[0].options.success({code:0,subdir:null});
    assert.equal($('#domain').val(),'previous.test');
    assert.equal(context.replace,0);
    assert.equal(notices.length,1);
});


test('delete: only one in-flight request per domain; cancellation and failure allow retry', () => {
    const {context, requests, notices} = setup();
    let prompts = 0;
    context.confirm = () => ++prompts !== 1;
    context.domain_del('a.test', 1);
    assert.equal(requests.length, 0);
    context.domain_del('a.test', 1);
    context.domain_del('A.TEST', 1);
    context.domain_del('b.test', 2);
    assert.equal(requests.length, 2);
    assert.equal(prompts, 3);
    assert.equal(requests[1].options.data.domain, 'b.test');
    requests[0].options.error();
    context.domain_del('a.test', 1);
    requests[2].options.success('删除失败');
    context.domain_del('a.test', 1);
    assert.equal(requests.length, 4);
    assert.equal(notices.length, 2);
});

test('delete: a late edit must not repopulate a row being removed', () => {
    const {context, $, requests} = setup();
    context.confirm = () => true;
    context.domain_edit('a.test');
    context.domain_del('a.test', 1);
    requests[0].options.success({code:0,subdir:'obsolete'});
    assert.equal($('#domain').val(), '');
    assert.equal(context.replace, 0);
});

test('delete: cancelling or removing another domain preserves a current edit request', () => {
    const {context, $, requests} = setup();
    context.confirm = () => false;
    context.domain_edit('a.test');
    context.domain_del('a.test', 1);
    context.confirm = () => true;
    context.domain_del('b.test', 2);
    requests[0].options.success({code:0,subdir:'current'});
    assert.equal($('#domain').val(), 'a.test');
    assert.equal($('#subdir').val(), 'current');
});


test('save: the same domain cannot be deleted until the write settles', () => {
    const {context, $, requests} = setup();
    context.confirm = () => true;
    $('#domain').val(' A.TEST '); $('#subdir').val('www');
    context.domain_add();
    context.domain_del('a.test');
    context.domain_edit('a.test');
    assert.equal(requests.length, 1);
    requests[0].options.error();
    context.domain_del('a.test');
    assert.equal(requests.length, 2);
});

test('delete: block a conflicting save but allow a different domain', () => {
    const {context, $, requests} = setup();
    context.confirm = () => true;
    context.domain_del('A.TEST');
    $('#domain').val(' a.test '); $('#subdir').val('www');
    context.domain_add();
    assert.equal(requests.length, 1);
    $('#domain').val('b.test'); context.domain_add();
    assert.equal(requests[1].options.data.domain, 'b.test');
});

test('save: late edit cannot replace submitted values even after a business error', () => {
    const {context, $, requests} = setup();
    context.domain_edit('old.test');
    $('#domain').val('new.test'); $('#subdir').val('typed');
    context.domain_add();
    requests[1].options.success('失败');
    requests[0].options.success({code:0,subdir:'stale'});
    assert.equal($('#domain').val(), 'new.test');
    assert.equal($('#subdir').val(), 'typed');
    assert.equal(context.replace, 0);
});

test('save: duplicate calls are suppressed even without the import button', () => {
    const {context, $, requests} = setup();
    $('#button_import').length = 0;
    $('#domain').val('a.test'); $('#subdir').val('www');
    context.domain_add(); context.domain_add();
    assert.equal(requests.length, 1);
    requests[0].options.success('失败');
    context.domain_add();
    assert.equal(requests.length, 2);
});

test('mutation: an array response cannot be coerced into a successful save or delete', () => {
    for (const action of ['domain_add', 'domain_del']) {
        const {context, $, requests, notices} = setup();
        context.confirm = () => true;
        let syncs = 0;
        context.show_sync = () => syncs++;
        context.window.location = {reload(){}};
        $('#domain').val('a.test'); $('#subdir').val('www');
        context[action]('a.test');
        requests[0].options.success(['成功']);
        assert.equal(syncs, 0);
        assert.match(notices.join(' '), /核对/);
        context[action]('a.test');
        assert.equal(requests.length, 2);
        requests[1].options.success('成功\r\n');
        assert.equal(syncs, 1);
    }
});

function setupWrite(action) {
    const ui = setup();
    const {context, $} = ui;
    const events = [];
    context.confirm = () => true;
    context.show_sync = () => events.push('sync');
    const location = {reload() { events.push('reload'); }};
    Object.defineProperty(context.window, 'location', {
        get: () => location,
        set: () => events.push('assign')
    });
    $('#domain').val('a.test'); $('#subdir').val('www');
    return {...ui, events, submit: () => context[action]('a.test')};
}

for (const [action, navigation] of [['domain_add', 'assign'], ['domain_del', 'reload']]) {
    test(`${action}: callbacks from a failed write cannot affect a retry`, () => {
        const {submit, requests, notices, events} = setupWrite(action);
        submit();
        const first = requests[0].options;
        first.error({}, 'timeout');
        assert.equal(notices.length, 1);
        submit();
        assert.equal(requests.length, 2);
        first.error();
        first.success('过期错误');
        first.success('成功');
        first.complete?.({status:0});
        submit();
        assert.equal(requests.length, 2);
        assert.deepEqual(events, []);
        assert.equal(notices.length, 1);
        requests[1].options.success('域名冲突');
        assert.equal(notices[1], '域名冲突');
        submit();
        assert.equal(requests.length, 3);
    });

    test(`${action}: success navigates once and stays locked until navigation`, () => {
        const {submit, requests, notices, events} = setupWrite(action);
        submit();
        const write = requests[0].options;
        write.success('成功');
        write.success('成功');
        write.error();
        write.complete?.({status:0});
        submit();
        assert.deepEqual(events, ['sync', navigation]);
        assert.deepEqual(notices, []);
        assert.equal(requests.length, 1);
    });
}

test('save: status zero alone permits retry and makes late success inert', () => {
    const {submit, requests, events, $} = setupWrite('domain_add');
    submit();
    const first = requests[0].options;
    first.complete({status:0});
    assert.equal($('#button_import').disabled, false);
    submit();
    first.success('成功');
    assert.deepEqual(events, []);
    assert.equal($('#button_import').disabled, true);
    assert.equal(requests.length, 2);
});

test('save: a previous completion cannot unlock an immediate retry for the same name', () => {
    const {context, $, requests} = setup();
    $('#domain').val('a.test'); $('#subdir').val('www');
    context.domain_add();
    requests[0].options.error();
    context.domain_add();
    requests[0].options.complete({status:0});
    context.domain_add();
    assert.equal(requests.length, 2);
    assert.equal($('#button_import').disabled, true);
    requests[1].options.error();
    assert.equal($('#button_import').disabled, false);
});


test('batch: saves and deletes that can reload the page wait for the batch', () => {
    const {context, $, requests} = setup();
    context.confirm = () => true;
    $('#domain_import_value').val('A.TEST www');
    $('#domain').val('other.test'); $('#subdir').val('other');
    context.domain_import();
    context.domain_add(); context.domain_del('a.test'); context.domain_del('other.test');
    assert.equal(requests.length, 1);
    requests[0].bad(); requests[0].end();
    context.domain_add();
    assert.equal(requests[1].options.data.domain, 'other.test');
});

test('batch: a pending single write preserves the draft and prevents submission', () => {
    for (const op of ['domain_add', 'domain_del']) {
        const {context, $, requests} = setup();
        context.confirm = () => true;
        $('#domain').val('a.test'); $('#subdir').val('www');
        $('#domain_import_value').val('other.test www');
        context[op]('a.test'); context.domain_import();
        assert.equal(requests.length, 1);
        assert.match($('#domain_import_error').message,/等待/);
        requests[0].options.error(); context.domain_import();
        assert.equal(requests[1].options.data.rows, 'other.test www');
    }
});

test('batch: stale same-row reads are invalidated, other rows remain editable', () => {
    const {context, $, requests} = setup();
    context.domain_edit('a.test');
    $('#domain_import_value').val(' A.TEST www\r\n b.test other');
    context.domain_import();
    requests[0].options.success({code:0,subdir:'obsolete'});
    assert.equal($('#domain').val(),'');
    context.domain_edit(' B.TEST ');
    assert.equal(requests.length,2);
    context.domain_edit('c.test');
    requests[2].options.success({code:0,subdir:'current'});
    assert.equal($('#domain').val(),'c.test');
    requests[1].bad(); requests[1].end();
    context.domain_edit('a.test'); assert.equal(requests.length,4);
});

test('batch: empty success and malformed error replies keep input and report uncertainty', () => {
    for (const reply of [null, {}, {code:200,items:[]}, {code:400,msg:[]}, {code:500,msg:'error'}]) {
        const {context, $, requests, results} = setup();
        $('#domain_import_value').val('a.test www'); context.domain_import();
        requests[0].ok(reply); requests[0].end();
        assert.match($('#domain_import_error').message, /核对/);
        assert.equal($('#domain_import_value').val(), 'a.test www');
        assert.equal(results.length,0);
    }
});

test('batch: a rejected launch allows immediate retry without losing input', () => {
    const {context, $, requests} = setup();
    const submit = $.ajax;
    $('#domain_import_value').val('a.test www');
    $.ajax = () => {throw new Error('transport unavailable');};
    assert.doesNotThrow(() => context.domain_import());
    assert.match($('#domain_import_error').message,/核对/);
    $.ajax = submit; context.domain_import();
    assert.equal(requests[0].options.data.rows,'a.test www');
});

test('batch: an old completion cannot release a retry or replace the new error', () => {
    const {context, $, requests} = setup();
    $('#domain_import_value').val('a.test www'); context.domain_import();
    requests[0].bad(); requests[0].end(); context.domain_import();
    requests[1].ok({code:400,msg:'保留这条错误',items:[]});
    requests[0].bad(); requests[0].end(); context.domain_import();
    assert.equal(requests.length,2);
    assert.equal($('#domain_import_error').message,'保留这条错误');
    requests[1].end(); context.domain_import(); assert.equal(requests.length,3);
});

test('batch: reopening cannot replace a pending form and stale responses cannot close another', () => {
    const {context, $, requests, results, notices} = setup();
    let closed = 0;
    context.domain_import_dlg = {close(){closed++;}};
    $('#domain_import_value').val('a.test www'); context.domain_import();
    context.ep_domain_import(); assert.equal(results.length,0);
    context.domain_import_dlg = {close(){closed++;}};
    requests[0].ok({code:200,items:[{domain:'a.test',ok:true,msg:'成功'}]}); requests[0].end();
    assert.equal(closed,0);assert.equal(results.length,0);
    assert.match(notices.join(' '),/核对/);
});

test('write: a synchronous transport error must not leave save or delete locked', () => {
    for (const action of ['domain_add','domain_del']) {
        const {context, $, requests, notices} = setup();
        context.confirm = () => true;
        $('#domain').val('a.test'); $('#subdir').val('www');
        const submit = $.ajax;
        $.ajax = () => { throw new Error('no transport'); };
        assert.doesNotThrow(() => context[action]('a.test'));
        assert.equal($('#button_import').disabled, false);
        assert.ok(notices.length);
        $.ajax = submit;
        context[action]('a.test');
        assert.equal(requests.length, 1);
        requests[0].options.error();
        $('#domain_import_value').val('a.test www'); context.domain_import();
        assert.equal(requests.length, 2);
    }
});

test('batch: a result-dialog exception does not strand subsequent operations', () => {
    const {context, $, requests, notices} = setup();
    context.art.dialog = () => { throw new Error('dialog unavailable'); };
    $('#domain_import_value').val('a.test www'); context.domain_import();
    assert.doesNotThrow(() => requests[0].ok({code:200,items:[{domain:'a.test',ok:true,msg:'成功'}]}));
    assert.match(notices.join(' '), /核对/);
    // Deferreds need not run their later callbacks when an earlier handler throws.
    $('#domain').val('a.test'); $('#subdir').val('www'); context.domain_add();
    assert.equal(requests.length, 2);
});

test('batch: a closed form sends the failure to the page, not a detached element', () => {
    const {context, $, requests, notices} = setup();
    $('#domain_import_value').val('a.test www');
    const field = $('#domain_import_error'); field[0] = {isConnected:true};
    context.domain_import();
    field[0].isConnected = false;
    requests[0].bad(); requests[0].end();
    assert.match(notices.join(' '), /核对/);
    assert.equal(field.message, '');
});


test('batch: never discard the only copy of the draft when the results dialog fails', () => {
    for (const mode of ['throw', 'no-dialog']) {
        const {context, $, requests} = setup();
        const draft = 'a.test www';
        let closed = 0;
        context.domain_import_dlg = {close(){closed++; $('#domain_import_value').val('');}};
        context.art.dialog = () => {
            if (mode === 'throw') throw new Error('cannot render');
            return null;
        };
        context.window.epToast = null;
        $('#domain_import_value').val(draft);
        context.domain_import();
        requests[0].ok({code:200,items:[{domain:'a.test',ok:true,msg:'成功'}]});
        requests[0].end();
        assert.equal(closed, 0);
        assert.equal($('#domain_import_value').val(), draft);
        assert.match($('#domain_import_error').message, /核对/);
        assert.equal(requests.length, 1);
        assert.equal($('#domain_import_value, #replace, [data-ep-call="domain_import"]').disabled, false);
    }
});

test('batch: display a complete mixed receipt before closing the editor', () => {
    const {context, $, requests} = setup();
    const steps = [];
    context.domain_import_dlg = {close(){steps.push('close');}};
    context.art.dialog = options => {steps.push(options.id); return {};};
    $('#domain_import_value').val('a.test www\nb.test www');
    context.domain_import();
    requests[0].ok({code:200,items:[{domain:'a.test',ok:true,msg:'成功'},
        {domain:'b.test',ok:false,msg:'冲突'}]});
    requests[0].end();
    assert.deepEqual(steps,['domain_import_msg','close']);
});

test('batch: contradictory rejection with row results is not a definite rejection', () => {
    const {context, $, requests} = setup();
    $('#domain_import_value').val('a.test www');
    context.domain_import();
    requests[0].ok({code:400,msg:'拒绝',items:[{domain:'a.test',ok:true,msg:'成功'}]});
    requests[0].end();
    assert.match($('#domain_import_error').message,/核对/);
    context.domain_import();
    requests[1].ok({code:400,msg:'拒绝',items:null});
    requests[1].end();
    assert.match($('#domain_import_error').message,/核对/);
    context.domain_import();
    requests[2].ok({code:400,msg:'超出行数',items:[]});
    requests[2].end();
    assert.equal($('#domain_import_error').message,'超出行数');
});
