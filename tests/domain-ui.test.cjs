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
