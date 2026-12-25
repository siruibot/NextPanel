var replace = 0;
var domain_import_dlg = null;
var domain_import_first_err = null;
var domain_import_pending = false;
var domain_edit_revision = 0;
var domain_edit_target = null;
var domain_deleting = Object.create(null);
var domain_saving = null;
function domain_key(val) {
	return String(val == null ? '' : val).trim().toLowerCase();
}
function ep_domain_alert(msg) {
	if (typeof show_sync == 'function') {
		/* 部分页面定义 show_sync 打开同步进度层，提示类错误统一走 toast */
	}
	if (window.epToast) {
		window.epToast(String(msg), 'danger');
	}
	return false;
}
function domain_add()
{
	var domain = $("#domain").val();
	var subdir = $("#subdir").val();
	var proto = $("#proto").val();
	var key = domain_key(domain);
	if (!key) {
		return ep_domain_alert('域名不能为空');
	}
	if($("#proto").length>0 && subdir==''){
		return ep_domain_alert('源站IP不能为空');
	}
	var $btn = $("#button_import");
	if (domain_saving !== null || ($btn.length && $btn.prop('disabled'))) {
		return false;
	}
	if (domain_deleting[key]) {
		return ep_domain_alert('该域名正在删除，请稍后再试');
	}
	// 保存已使用当前表单内容，先前发出的编辑读取不应再覆盖它。
	++domain_edit_revision;
	domain_edit_target = null;
	domain_saving = key;
	$btn.prop('disabled', true);
	// error 和 complete 可能先后到达；旧请求不得释放重试请求的锁。
	var released = false;
	function release() {
		if (released) return;
		released = true;
		domain_saving = null;
		$btn.prop('disabled', false);
	}
	$.ajax({
		type:'POST',
		url: '?c=domain&a=add',
		timeout: 120000,
		data: {domain: domain, subdir: subdir, proto: proto, replace: replace},
		success:function(msg){
			if (typeof msg !== 'string' || msg.trim() !== '成功') {
				release();
				return ep_domain_alert(typeof msg === 'string' && msg.trim() ? msg : '未收到完整结果，请先核对域名绑定情况再重试');
			}
			show_sync();
			window.location = window.location;
		},
		error:function() {
			release();
			ep_domain_alert('未收到完整结果，请先核对域名绑定情况再重试');
		},
		complete:function(jqXHR) {
			if (jqXHR && jqXHR.status === 0 && domain_saving === key) {
				release();
			}
		}
	});
}
function ep_domain_import()
{
	var html = '<div class="ep-form">';
		html += '<div class="form-group"><label>覆盖</label><div class="controls"><input id="replace" name="replace" type="checkbox" value="1" checked> 覆盖同名记录</div></div>';
		html += '<div class="form-group"><label>批量内容</label><div class="controls"><textarea id="domain_import_value" rows="10" cols="60" placeholder="www.cdn.com 192.168.1.2"></textarea><span class="form-hint">每次最多 200 行，域名和 IP（或目录）用空格分隔</span><div id="domain_import_error" role="alert" class="text-danger"></div></div></div>';
		html += '<div class="ep-flex ep-gap-2 ep-mt-4"><input type="button" class="btn btn-primary" value="导入" data-ep-call="domain_import"></div>';
		html += '</div>';
	domain_import_dlg = art.dialog({id:'domain_import', title:'批量添加域名绑定', content: html, icon: 'face-smile'});
}
function domain_import()
{
	if (domain_import_pending) {
		return false;
	}
	var values = $("#domain_import_value").val();
	var replace = $("#replace").prop('checked');
	var dialog = domain_import_dlg;
	var error = $('#domain_import_error').text('');
	var controls = $('#domain_import_value, #replace, [data-ep-call="domain_import"]');
	if (!values || !values.trim()) {
		error.text('请输入要导入的域名');
		return false;
	}
	// Match the controller's nonblank lines and preserve duplicate domains in order.
	var expected = [];
	var lines = /[^\r\n]+/g;
	var line;
	while ((line = lines.exec(values)) !== null) {
		var text = line[0].replace(/^[ \t\v\0]+/, '');
		if (!text) continue;
		if (expected.length === 200) {
			error.text('每次最多导入 200 行，请分批提交');
			return false;
		}
		var name = text.split(/[ \t]/, 1)[0].replace(/[\v\0]+$/, '');
		expected.push(name.replace(/[A-Z]/g, function(c) { return c.toLowerCase(); }));
	}
	domain_import_pending = true;
	controls.prop('disabled', true);
	if (window.epToast) {
		window.epToast('正在批量导入，请稍候...', 'info');
	}
	domain_import_first_err = null;
	// 一次提交全部行，服务端批量处理并逐行返回结果，避免逐行串行 AJAX。
	$.ajax({
		type: 'POST',
		url: '?c=domain&a=addBatch',
		data: {rows: values, replace: replace ? 1 : 0},
		dataType: 'json',
		timeout: 120000
	}).done(function(ret) {
		var addmsg = '';
		if (!ret || ret.code !== 200 || !Array.isArray(ret.items) || !ret.items.length) {
			error.text((ret && ret.msg) || '批量导入没有可处理的域名');
			return;
		}
		if (ret.items.length !== expected.length || !ret.items.every(function(item, index) {
			return item && typeof item.ok === 'boolean' && item.domain === expected[index]
				&& typeof item.msg === 'string' && item.msg.trim() !== '';
		})) {
			error.text('未收到完整结果，请先核对域名绑定情况再重试');
			return;
		}
		if (dialog && dialog === domain_import_dlg) {
			dialog.close();
		}
		var items = ret.items;
		items.forEach(function(it) {
			var ok = !!it.ok;
			var text = String(it.domain || '') + String(it.msg || '');
			addmsg += '<div class="' + (ok ? 'text-success' : 'text-danger') + '">' + $('<div>').text(text).html() + '</div>';
			if (!ok && domain_import_first_err === null) {
				domain_import_first_err = text;
			}
		});
		if (!addmsg) {
			domain_import_first_err = '批量导入没有可处理的域名';
		}
		if (domain_import_first_err !== null && window.epToast) {
			window.epToast('部分或全部域名导入失败', 'danger');
		}
		if (!addmsg) {
			return;
		}
		addmsg += '<div class="ep-flex ep-gap-2 ep-mt-4"><input type="button" class="btn btn-primary" value="关闭" data-ep-call="ep_reload"></div>';
		art.dialog({id:'domain_import_msg', title:'批量导入', content: addmsg, icon: 'face-smile', esc:false});
	}).fail(function() {
		error.text('未收到完整结果，请先核对域名绑定情况再重试');
	}).always(function() {
		domain_import_pending = false;
		controls.prop('disabled', false);
	});
}
function domain_del(val, id)
{
	var key = domain_key(val);
	if (key === domain_saving) {
		return ep_domain_alert('该域名正在保存，请稍后再试');
	}
	if (!key || domain_deleting[key] || !confirm("确定要删除?")) {
		return;
	}
	domain_deleting[key] = true;
	// Only invalidate a pending read for this domain, not another row's edit.
	if (domain_edit_target === key) {
		++domain_edit_revision;
		domain_edit_target = null;
	}
	$.ajax({
		type:'POST',
		url: '?c=domain&a=del',
		timeout: 120000,
		data: {domain: val},
		success:function(msg){
			if (typeof msg !== 'string' || msg.trim() !== '成功') {
				delete domain_deleting[key];
				return ep_domain_alert(typeof msg === 'string' && msg.trim() ? msg : '未收到完整结果，请先核对域名绑定情况再重试');
			}
			show_sync();
			window.location.reload();
		},
		error:function() {
			delete domain_deleting[key];
			ep_domain_alert('删除失败：网络或服务器错误');
		}
	});
}
function domain_edit(val)
{
	// 仅最后一次编辑操作可以回填表单。取消编辑也会让未返回的读取失效。
	var key = domain_key(val);
	if (!key || domain_saving !== null || domain_deleting[key]) return;
	domain_edit_target = key;
	var revision = ++domain_edit_revision;
	$.ajax({
		type:'GET',
		url: '?c=domain&a=info&domain=' + encodeURIComponent(val),
		dataType: "json",
		success:function(data){
			if (revision !== domain_edit_revision) return;
			if (data && (data.code === 0 || data.code === '0') && typeof data.subdir === 'string') {
				$("#domain").val(val);
				$("#domain").prop("disabled", true);
				$("#subdir").val(data.subdir);
				$("#proto").val(data.proto);
				$("#button_import").hide();
				$("#button_cancel").show();
				replace = 1;
				document.nodeform.scrollIntoView({block: 'center'});
			}else{
				ep_domain_alert(data && data.msg ? data.msg : '读取域名信息失败');
			}
		},
		error:function() {
			if (revision === domain_edit_revision) ep_domain_alert('读取域名信息失败：网络或服务器错误');
		}
	});
}
function cancel_edit(val)
{
	domain_edit_target = null;
	++domain_edit_revision;
	$("#domain").val("");
	$("#domain").prop("disabled", false);
	$("#subdir").val(function(){ return this.defaultValue; });
	$("#proto").val('http');
	$("#button_import").show();
	$("#button_cancel").hide();
	replace = 0;
}
/* 回源协议提示：选 https 或协议跟随时，源站必须先配好 SSL 证书。
   由 data-ep-change="proto_notice" 调用，选中值作为参数传入。 */
function proto_notice(proto)
{
	if (proto === 'https' || proto === 'follow') {
		if (window.epToast) {
			window.epToast('选择此项必须先在源站配置好SSL证书', 'warn');
		}
	}
}
