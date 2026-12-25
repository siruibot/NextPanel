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
