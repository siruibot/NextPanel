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
