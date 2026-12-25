'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const template = fs.readFileSync(path.join(__dirname,'../data/kangle/nodewww/webftp/admin/view/default/backup/index.html'),'utf8');
const script = template.match(/<script>([\s\S]*?)<\/script>/)[1];
function setup(confirm = true) {
    const view = {requests:0, title(t) {this.heading=t;}, content(node) {this.body=node;}};
    function $(tag) {
        return {tag, text(value){this.label=value; return this;}, add(button){this.button=button; return this;}};
    }
    $.post = (url,success,format) => {
        assert.equal(url,'?c=backup&a=backupNow');
        assert.equal(format,'json');
        view.requests++;
        view.receive=success;
        return {fail(fn){view.reject=fn;}};
    };
    $.ajax = options => {
        assert.equal(options.type, 'POST');
        view.timeout = options.timeout;
        $.post(options.url, options.success, options.dataType).fail(options.error);
    };
    view.failToStart = () => {
        $.ajax = $.post = () => { throw new Error('transport unavailable'); };
    };
    const api={$, confirm:()=>confirm,art:{dialog(options) {view.initial=options;return view;}}};
    vm.runInNewContext(script,api,{filename:'backup/index.html'});
    view.request = api.backup_now;
    api.backup_now();
    return view;
}
test('cancel leaves the endpoint alone',()=>assert.equal(setup(false).requests,0));
test('a generated command remains copyable and is not an execution receipt',()=>{
    const v=setup();
    assert.equal(v.requests,1);
    assert.match(v.initial.title,/生成.*命令/);
    const msg='请执行以下命令：\nphp -f "shell.php" backup all &';
    v.receive({result:true,code:'OK',msg});
    assert.equal(v.heading,'备份命令已生成，尚未执行');
    assert.equal(v.body.label,msg);
    assert.match(v.body.tag,/^<pre/);
    assert.doesNotMatch(v.body.tag, /\sstyle\s*=/i);
});
test('empty and error responses are never displayed as success',()=>{
    for (const ret of [null,{}, {result:false,code:'SHELL_UNAVAILABLE',msg:'CLI 配置缺失'}, {result:true,code:'OK',msg:''}]){
        const v=setup();v.receive(ret);assert.equal(v.heading,'生成备份命令失败');
        assert.ok(v.body.label);assert.equal(v.esc,true);
    }
});
test('network failure does not imply a failed backup operation',()=>{
    const v=setup();v.reject();assert.equal(v.heading,'生成备份命令失败');assert.equal(v.esc,true);
});

test('a late command or error cannot overwrite a newer backup dialog', () => {
    const v = setup();
    const lateSuccess = v.receive;
    const lateFailure = v.reject;
    v.request();
    v.receive({result:true, code:'OK', msg:'current command'});
    lateSuccess({result:true, code:'OK', msg:'obsolete command'});
    lateFailure();
    assert.equal(v.body.label,'current command');
    assert.equal(v.heading,'备份命令已生成，尚未执行');
});

function binlogView() {
    const requests = [];
    const field = {checked: true, prop() {return this.checked;}};
    const message = {value: '', html(s) {this.value=s;return this;}, text(s) {this.value=s;return this;}};
    function $(key) {return key === '#mm' ? field : message;}
    $.get = (url, done) => {
        assert.equal(url,'?c=backup&a=check_mysql');
        const req = {done, fail(fn) {this.reject=fn;return this;}};
        requests.push(req);
        return req;
    };
    const context = {$};
    vm.runInNewContext(script, context);
    return {requests,field,message,check:context.check_binlog};
}

test('binlog: disabling incremental backup invalidates pending replies', () => {
    const {requests, field, message, check} = binlogView();
    check();
    field.checked = false;
    check();
    requests[0].done('disabled');
    assert.equal(requests.length,1);
    assert.equal(message.value,'');
});

test('binlog: a fresh success clears the warning and older results are ignored', () => {
    const {requests, message, check} = binlogView();
    check(); requests[0].done('disabled');
    assert.match(message.value,/bin-log/);
    check(); check();
    requests[2].done('success');
    requests[1].done('disabled');
    assert.equal(message.value,'');
});

test('binlog: distinguish an unavailable probe from disabled logging', () => {
    const {requests, message, check} = binlogView();
    check(); check();
    requests[1].reject();
    assert.match(message.value,/未能确认/);
    check(); requests[2].done('success'); requests[0].reject();
    assert.equal(message.value,'');
});

test('binlog: an empty, malformed or legacy reply does not prove logging is disabled', () => {
    for (const value of ['', null, 'unknown', 'falied', 'failed', {}, 'unexpected']) {
        const {requests,message,check} = binlogView();
        check(); requests[0].done(value);
        assert.match(message.value, /未能确认/);
    }
});

test('binlog: tolerate line endings and preserve the explicit disabled status', () => {
    const {requests,message,check} = binlogView();
    check(); requests[0].done('disabled\r\n');
    assert.match(message.value, /未开启/);
    check(); requests[1].done('success\r\n');
    assert.equal(message.value, '');
});

test('backup: only a boolean success can confirm command creation', () => {
    for (const result of [0, 1, 'true', 'false', null, undefined, {}, []]) {
        const view = setup();
        view.receive({result,code:'OK',msg:'unexpected response'});
        assert.equal(view.heading,'生成备份命令失败');
    }
});

test('command: a stalled request is bounded and the user can retry after timeout', () => {
    const view = setup();
    assert.ok(Number.isFinite(view.timeout) && view.timeout > 0 && view.timeout <= 60000);
    view.reject({}, 'timeout');
    assert.equal(view.esc, true);
    assert.equal(view.heading, '生成备份命令失败');
    assert.match(view.body.label, /超时/);
    view.request();
    view.receive({result:true, code:'OK', msg:'current command'});
    assert.equal(view.body.label,'current command');
});

test('command: a request that cannot start must leave a closable dialog', () => {
    const view = setup();
    const obsolete = view.receive;
    view.failToStart();
    assert.doesNotThrow(() => view.request());
    assert.equal(view.heading,'生成备份命令失败');
    assert.equal(view.esc,true);
    assert.ok(view.body.label);
    obsolete({result:true, code:'OK', msg:'stale command'});
    assert.equal(view.heading,'生成备份命令失败');
});

test('command: preserve a final response when the same transport completes twice', () => {
    const view = setup();
    view.receive({result:true,code:'OK',msg:'current command'});
    view.reject({}, 'timeout');
    assert.equal(view.heading,'备份命令已生成，尚未执行');
    assert.equal(view.body.label,'current command');
});
