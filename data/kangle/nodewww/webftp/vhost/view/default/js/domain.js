var replace = 0;
var domain_import_dlg = null;
var domain_import_first_err = null;
// 每次导入持有自己的记录。旧回调不可释放新请求，也不可刷新新表单。
var domain_import_pending = null;
var domain_edit_pending = null;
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
// 同步启动失败时 jQuery 不保证触发 error，沿用同一条解锁路径。
function domain_request(options)
{
	try {
		$.ajax(options);
	} catch (err) {
		options.error();
	}
}
// 每次写入只处理第一个结果。失败先解锁再提示；成功保持锁直到页面跳转。
function domain_write(options)
{
	var settled = false;
	var uncertain = '未收到完整结果，请先核对域名绑定情况再重试';
	function finish() {
		if (settled) return false;
		settled = true;
		return true;
	}
	domain_request({
		type:'POST',
		url: options.url,
		timeout: 120000,
		data: options.data,
		success:function(msg) {
			if (!finish()) return;
			if (typeof msg !== 'string' || msg.trim() !== '成功') {
				options.release();
				return ep_domain_alert(typeof msg === 'string' && msg.trim() ? msg : uncertain);
			}
			show_sync();
			options.navigate();
		},
		error:function() {
			if (!finish()) return;
			options.release();
			ep_domain_alert(options.networkError || uncertain);
		},
		complete:function(jqXHR) {
			if (jqXHR && jqXHR.status === 0 && finish()) options.release();
		}
	});
}
function domain_add()
{
	if (domain_import_pending) {
		return ep_domain_alert('正在批量导入，请等待导入结果后再保存');
	}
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
	domain_edit_pending = null;
	domain_saving = key;
	$btn.prop('disabled', true);
	domain_write({
		url: '?c=domain&a=add',
		data: {domain: domain, subdir: subdir, proto: proto, replace: replace},
		release:function() {
			domain_saving = null;
			$btn.prop('disabled', false);
		},
		navigate:function() {
			window.location = window.location;
		}
	});
}
function ep_domain_import()
{
	if (domain_import_pending) {
		return ep_domain_alert('正在批量导入，请等待本次结果');
	}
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
	if (!expected.length) {
		error.text('请输入要导入的域名');
		return false;
	}
	// 单条保存或删除成功时会刷新整页，即使域名不同也会丢失批量回执。
	if (domain_saving !== null || Object.keys(domain_deleting).length) {
		error.text('正在保存或删除域名，请等待操作完成后再导入');
		return false;
	}
	var pending = {names: Object.create(null)};
	expected.forEach(function(name) { pending.names[domain_key(name)] = true; });
	if (domain_edit_pending && pending.names[domain_edit_pending.key]) {
		domain_edit_pending = null;
	}
	domain_import_pending = pending;
	controls.prop('disabled', true);
	if (window.epToast) {
		window.epToast('正在批量导入，请稍候...', 'info');
	}
	domain_import_first_err = null;
	function release() {
		if (domain_import_pending !== pending) return;
		domain_import_pending = null;
		controls.prop('disabled', false);
	}
	function report(message) {
		if (domain_import_pending !== pending) return;
		if (dialog !== domain_import_dlg || !error.length || (error[0] && error[0].isConnected === false)) {
			ep_domain_alert(message);
		} else {
			error.text(message);
		}
	}
	function uncertain() {
		report('未收到完整结果，请先核对域名绑定情况再重试');
	}
	function receive(ret) {
		if (domain_import_pending !== pending) return;
		if (ret && ret.code === 400 && (!('items' in ret) || (Array.isArray(ret.items) && !ret.items.length))
			&& typeof ret.msg === 'string' && ret.msg.trim()) {
			report(ret.msg);
			return;
		}
		if (!ret || ret.code !== 200 || !Array.isArray(ret.items) ||
			ret.items.length !== expected.length || !ret.items.every(function(item, index) {
			return item && typeof item.ok === 'boolean' && item.domain === expected[index]
				&& typeof item.msg === 'string' && item.msg.trim() !== '';
		})) {
			uncertain();
			return;
		}
		if (dialog !== domain_import_dlg) {
			return ep_domain_alert('上一批导入已返回，请先核对域名绑定情况');
		}
		var addmsg = '';
		ret.items.forEach(function(it) {
			var ok = !!it.ok;
			var text = String(it.domain || '') + String(it.msg || '');
			addmsg += '<div class="' + (ok ? 'text-success' : 'text-danger') + '">' + $('<div>').text(text).html() + '</div>';
			if (!ok && domain_import_first_err === null) {
				domain_import_first_err = text;
			}
		});
		if (domain_import_first_err !== null && window.epToast) {
			window.epToast('部分或全部域名导入失败', 'danger');
		}
		addmsg += '<div class="ep-flex ep-gap-2 ep-mt-4"><input type="button" class="btn btn-primary" value="关闭" data-ep-call="ep_reload"></div>';
		// 先展示结果；若弹窗创建失败，保留原表单供用户核对，避免盲目重试。
		var result = art.dialog({id:'domain_import_msg', title:'批量导入', content: addmsg, icon: 'face-smile', esc:false});
		if (!result) {
			report('导入结果展示失败，请先核对域名绑定情况');
			return;
		}
		if (dialog && dialog === domain_import_dlg && typeof dialog.close === 'function') {
			dialog.close();
		}
	}
	var request;
	try {
		request = $.ajax({
			type: 'POST',
			url: '?c=domain&a=addBatch',
			data: {rows: values, replace: replace ? 1 : 0},
			dataType: 'json',
			timeout: 120000
		});
	} catch (err) {
		uncertain();
		release();
		return false;
	}
	request.done(function(ret) {
		try {
			receive(ret);
		} catch (err) {
			// 结果展示失败不代表服务端未写入，也不能让页面一直处于提交中。
			var message = '导入结果展示失败，请先核对域名绑定情况';
			release();
			if (dialog === domain_import_dlg && error.length) error.text(message);
			ep_domain_alert(message);
		}
	}).fail(uncertain).always(release);
}
function domain_del(val, id)
{
	if (domain_import_pending) {
		return ep_domain_alert('正在批量导入，请等待导入结果后再删除');
	}
	var key = domain_key(val);
	if (key === domain_saving) {
		return ep_domain_alert('该域名正在保存，请稍后再试');
	}
	if (!key || domain_deleting[key] || !confirm("确定要删除?")) {
		return;
	}
	domain_deleting[key] = true;
	// Only invalidate a pending read for this domain, not another row's edit.
	if (domain_edit_pending && domain_edit_pending.key === key) {
		domain_edit_pending = null;
	}
	domain_write({
		url: '?c=domain&a=del',
		data: {domain: val},
		networkError: '删除失败：网络或服务器错误',
		release:function() {
			delete domain_deleting[key];
		},
		navigate:function() {
			window.location.reload();
		}
	});
}
function domain_edit(val)
{
	// 仅最后一次编辑操作可以回填表单。取消编辑也会让未返回的读取失效。
	var key = domain_key(val);
	if (!key || domain_saving !== null || domain_deleting[key]) return;
	if (domain_import_pending && domain_import_pending.names[key]) {
		return ep_domain_alert('该域名正在导入，请稍后再编辑');
	}
	if (domain_edit_pending && domain_edit_pending.key === key) return;
	var pending = {key:key, domain:$('#domain').val(), subdir:$('#subdir').val(), proto:$('#proto').val()};
	domain_edit_pending = pending;
	function finish() {
		if (domain_edit_pending !== pending) return false;
		domain_edit_pending = null;
		return true;
	}
	domain_request({
		type:'GET',
		timeout: 30000,
		url: '?c=domain&a=info&domain=' + encodeURIComponent(val),
		dataType: "json",
		success:function(data){
			if (!finish()) return;
			// 等待读取时可能已在新增域名或继续编辑上一行，不能只回填部分字段。
			if (pending.domain !== $('#domain').val() || pending.subdir !== $('#subdir').val() || pending.proto !== $('#proto').val()) {
				return ep_domain_alert('已保留当前输入。如需切换域名，请再次点击“修改”');
			}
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
			if (finish()) ep_domain_alert('读取域名信息失败：网络或服务器错误，请重试');
		}
	});
}
function cancel_edit(val)
{
	domain_edit_pending = null;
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
