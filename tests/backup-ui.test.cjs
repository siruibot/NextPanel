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
    $.ajax = options => {
        assert.equal(options.type, 'GET');
        const req = $.get(options.url, options.success).fail(options.error);
        req.timeout = options.timeout;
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


const restoreTemplate = fs.readFileSync(path.join(__dirname, '../data/kangle/nodewww/webftp/admin/view/default/backup/restore.html'), 'utf8');
const restoreScript = restoreTemplate.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/^var dir = .*;$/m, "var dir = '20260102.01';");
function wizard() {
    const requests = [], dialogs = [], button = {prop(k, v){this[k] = v;}}, status = {text(v){this.value=v;}};
    function $(key) {
        if (key === '#restore_pick_site') return button;
        if (key === '#restore_status') return status;
        return {text(value){this.value=value;return this;},html(){return this.value;}};
    }
    $.ajax = opts => requests.push(opts);
    const ctx = {$, confirm:()=>true, alert:()=>{}, art:{dialog(opts){dialogs.push(opts);return opts;}}};
    vm.runInNewContext(restoreScript,ctx);
    return {ctx,requests,dialogs,button,status,show:ctx.show_vhost};
}
const twoSites = {vhs:[{name:'shop-1.test'},{name:'2'}],count:2};

test('restore: cancellation and missing backup do not issue a lookup', () => {
    const {ctx,requests,show}=wizard();
    ctx.confirm=()=>false;show();ctx.confirm=()=>true;ctx.dir='';show();
    assert.equal(requests.length,0);
});

test('restore: one lookup, explicit single-site links and no stale completion', () => {
    const {show,requests,dialogs,button}=wizard();show();show();
    assert.equal(requests.length,1);assert.equal(button.disabled,true);
    assert.equal(requests[0].url,'?c=backup&a=getVhosts');
    requests[0].success(twoSites);requests[0].success(twoSites);
    assert.equal(button.disabled,false);assert.equal(dialogs.length,1);
    const hrefs=Array.from(dialogs[0].content.matchAll(/href="([^"]+)"/g), m=>m[1]);
    assert.deepEqual(hrefs,['shop-1.test','2'].map(n=>'?c=backup&a=restore&dir=20260102.01&vhost='+n));
});

test('restore: timeout can be retried; a late reply cannot replace the retry', () => {
    const {show,requests,dialogs,button,status}=wizard();show();
    assert.equal(requests[0].timeout,30000);requests[0].error({},'timeout');
    assert.equal(button.disabled,false);assert.match(status.value,/超时/);show();
    requests[0].success(twoSites);assert.equal(dialogs.length,0);assert.equal(button.disabled,true);
    requests[1].success(twoSites);assert.equal(dialogs.length,1);assert.equal(button.disabled,false);
});

test('restore: empty inventory and failed lookup are distinct', () => {
    const {show,requests,dialogs,status}=wizard();show();requests[0].success({count:0,vhs:[]});
    assert.match(status.value,/没有/);show();requests[1].success({error:'LIST_UNAVAILABLE',count:0,vhs:[]});
    assert.match(status.value,/失败/);assert.equal(dialogs.length,0);
});

test('restore: invalid responses never emit partial or full-site links', () => {
    for (const value of [null, {}, {vhs:[],count:5}, {vhs:[null],count:1}, {vhs:[{name:'0'}],count:1},
        {vhs:[{name:'a'},{name:'a'}],count:2}, {vhs:[{name:'a'},{}],count:2}]) {
        const {show,requests,dialogs,status,button}=wizard();show();
        assert.doesNotThrow(()=>requests[0].success(value));assert.equal(dialogs.length,0);
        assert.match(status.value,/重试|重新读取/);assert.equal(button.disabled,false);
    }
});

test('restore: startup errors, changed selection and dialog failure allow retry', () => {
    const {ctx,requests,dialogs,button,show,status}=wizard();const start=ctx.$.ajax;
    ctx.$.ajax=()=>{throw new Error('offline');};assert.doesNotThrow(show);assert.equal(button.disabled,false);
    ctx.$.ajax=start;show();ctx.dir='20260103f';requests[0].success(twoSites);
    assert.equal(dialogs.length,0);assert.match(status.value,/变化/);
    ctx.art.dialog=()=>{throw new Error('dialog');};show();requests[1].success(twoSites);
    assert.equal(button.disabled,false);assert.match(status.value,/重试/);
});


test('binlog: bound the request and ignore a second answer', () => {
    const {requests,message,check} = binlogView();
    check(); assert.equal(requests[0].timeout, 15000);
    requests[0].done('success'); requests[0].reject();
    assert.equal(message.value, '');
    check(); requests[1].reject(); requests[1].done('disabled');
    assert.match(message.value, /未能确认/);
});

function ftpProbe() {
    const fields = {host:'files.invalid',user:'fixture',passwd:'example',port:'21'};
    const alerts = [], requests = [];
    function $(key) { return {val:()=>fields[key.slice(1)]}; }
    $.post = (url,data,success) => requests.push({url,data,success});
    $.ajax = options => requests.push(options);
    const context = {$, alert:message=>alerts.push(message)};
    vm.runInNewContext(script,context);
    return {fields,alerts,requests,check:context.test_ftp,$};
}

test('FTP: only the latest request can report status, and only once', () => {
    const {requests,alerts,check}=ftpProbe();
    check(); check();
    requests[1].success('success\r\n'); requests[0].success('failed');
    assert.deepEqual(alerts,['连接可用']);
    requests[1].error(); assert.equal(alerts.length,1);
});

test('FTP: changes to any field invalidate an in-flight result', () => {
    for (const field of ['host','user','passwd','port']) {
        const {fields,requests,alerts,check}=ftpProbe(); check();
        fields[field]+='2'; requests[0].success('success');
        assert.equal(alerts.length,0,field);
        check(); requests[1].success('failed'); assert.deepEqual(alerts,['连接不可用']);
    }
});

test('FTP: timeout, ambiguous reply and failed launch allow retry', () => {
    const {fields,requests,alerts,check,$}=ftpProbe(); check();
    const req=requests[0];
    assert.equal(req.type,'POST'); assert.equal(req.url,'?c=backup&a=testFtp');
    assert.equal(req.timeout,30000); assert.deepEqual({...req.data},fields);
    req.error({},'timeout'); assert.match(alerts.pop(),/超时/);
    check(); requests[1].success(['success']); assert.match(alerts.pop(),/未能确认/);
    const submit=$.ajax; $.ajax=()=>{throw new Error('offline');};
    assert.doesNotThrow(check); assert.match(alerts.pop(),/未能确认/);
    $.ajax=submit; check(); requests[2].success('success'); assert.deepEqual(alerts,['连接可用']);
});
