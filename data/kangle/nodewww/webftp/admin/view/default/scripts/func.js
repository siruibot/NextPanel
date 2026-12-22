var ddlog;
/* 统一提示：优先走 toast，避免原生 alert 阻塞页面渲染。 */
function ep_alert(msg, type) {
	var m = String(msg == null ? '' : msg);
	if (window.epToast) {
		return window.epToast(m, type || 'info');
	}
	return null;
}
if (typeof jQuery !== 'undefined') {
	jQuery(document).ajaxError(function (event, xhr, settings, thrown) {
		if (!xhr || thrown === 'abort') {
			return;
		}
		if (xhr.status === 0) {
			window.epToast('请求未送达，请检查网络连接', 'danger');
		} else if (xhr.status >= 500) {
			window.epToast('服务器异常（' + xhr.status + '），请稍后重试', 'danger');
		}
	});
}
function ep_dialog_text(dlog, message) {
	var box = document.createElement('div');
	box.textContent = String(message == null ? '' : message);
	dlog.content(box);
}
function reset_cron() {
	if (confirm("确定要重新生成计划任务吗?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	ddlog = dlog;
	dlog.content('正在执行...');
	$.ajax({
		type : 'post',
		url : '?c=func&a=resetCrontab',
		dataType : 'json',
		success : function(ret) {
			var msg = ret['code']==200 ? "重置计划任务成功" : ret['msg'] ? ret['msg'] : "重置失败,请手动删除计划任务后再执行本操作";
			ep_dialog_text(dlog, msg);
			setTimeout(function(){
				dlog.close();
			},2000);
		}
	});
}
function del_cache()
{
	if (confirm("当NextPanel升级后或出现foot被重复执行的提示时可运行?") == false) {
		return;
	}
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	ddlog = dlog;
	dlog.content('正在执行...');
	$.ajax({
		type : 'post',
		url : '?c=func&a=delSmartyCache',
		dataType : 'json',
		success : function(ret) {
			var msg = ret['code'] == 200 ? "清理缓存成功" : ret['msg'] ? ret['msg'] : "清理失败,请手动清理";
			ep_dialog_text(dlog, msg);
			setTimeout(function(){
				dlog.close();
			},2000);
		}
	});
}
function ep_ftp_usl(obj)
{
	if (confirm("这将修改所有网站的设置,确定要继续吗?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	ddlog = dlog;
	dlog.follow("#"+obj.id);
	var html = "<form action='' method='post' class='ep-form'>";
		html += "<div class='form-group'><label>上传限制</label><div class='controls'><input name='ftpusl' size='5'> KB</div></div>";
		html += "<div class='ep-flex ep-gap-2 ep-mt-4'><input type='button' class='btn btn-primary' value='确定' data-ep-call='ep_call_field' data-ep-arg0='change_ftpusl' data-ep-arg1='ftpusl'></div>";
		html += "</form>";
	dlog.content(html);
}
function change_ftpusl(val)
{
	if (val != '') {
		$.ajax({
			type:'post',
			url :'?c=func&a=changeFtpusl',
			data:'ftp_usl=' + val,
			dataType:'json',
			success:function(ret){
				var m = ret['code'] == 200 ? "成功" : ret['msg'] ? ret['msg'] : "失败";
				ddlog.close();
				ep_alert(m, m === "成功" ? "success" : "danger");
			}
		});
	}
}
function ep_ftp_dsl(obj)
{
	if (confirm("这将修改所有网站的设置,确定要继续吗?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	ddlog = dlog;
	dlog.follow("#"+obj.id);
	var html = "<form action='' method='post' class='ep-form'>";
		html += "<div class='form-group'><label>下载限制</label><div class='controls'><input name='ftpdsl' size='5'> KB</div></div>";
		html += "<div class='ep-flex ep-gap-2 ep-mt-4'><input type='button' class='btn btn-primary' value='确定' data-ep-call='ep_call_field' data-ep-arg0='change_ftpdsl' data-ep-arg1='ftpdsl'></div>";
		html += "</form>";
	dlog.content(html);
}
function change_ftpdsl(val)
{
	if (val != '') {
		$.ajax({
			type:'post',
			url :'?c=func&a=changeFtpdsl',
			data:'ftp_dsl=' + val,
			dataType:'json',
			success:function(ret){
				var m = ret['code'] == 200 ? "成功" : ret['msg'] ? ret['msg'] : "失败";
				ddlog.close();
				ep_alert(m, m === "成功" ? "success" : "danger");
			}
		});
	}
}
function ep_htaccess_toggle(obj)
{
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	dlog.follow("#"+obj.id);
	ddlog = dlog;
	var html = "<ul class='epdlg-list'><li><a href='#' data-ep-call='change_htaccess' data-ep-arg0='1'>开启</a></li><li><a href='#' data-ep-call='change_htaccess' data-ep-arg0='0'>关闭</a></li></ul>";
	dlog.content(html);
}
function change_htaccess(val)
{
	var p = val == 1 ? '开启' : '关闭';
	if (confirm("给所有网站" + p + "htaccess(url重写)功能?") === false) {
		return;
	}
	$.ajax({
		type : 'post',
		url : '?c=func&a=changeHtaccess',
		data : 'htaccess=' + val,
		dataType : 'json',
		success : function(ret) {
			var m = ret['code'] == 200 ? p + "成功" : ret['msg'] ? ret['msg'] : p + "失败";
			ddlog.close();
			ep_alert(m, m === "成功" ? "success" : "danger");
		}
	});
}
function ep_ftp_connect(obj)
{
	if (confirm("这将修改所有网站的设置,确定要继续吗?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	dlog.follow("#"+obj.id);
	ddlog = dlog;
	var html = "<form action='' method='post' class='ep-form'>";
		html += "<div class='form-group'><label>连接数</label><div class='controls'><input name='ftpconnect' size='5'> 个</div></div>";
		html += "<div class='ep-flex ep-gap-2 ep-mt-4'><input type='button' class='btn btn-primary' value='确定' data-ep-call='ep_call_field' data-ep-arg0='change_ftpconnect' data-ep-arg1='ftpconnect'></div>";
		html += "</form>";
	dlog.content(html);
}
function change_ftpconnect(val)
{
	if (val != '') {
		$.ajax({
			type:'post',
			url :'?c=func&a=changeFtpconnect',
			data:'ftp_connect=' + val,
			dataType:'json',
			success:function(ret){
				var m = ret['code'] == 200 ? "成功" : ret['msg'] ? ret['msg'] : "失败";
				ddlog.close();
				ep_alert(m, m === "成功" ? "success" : "danger");
			}
		});
	}
}
function ep_ftp_toggle(obj)
{
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	dlog.follow("#"+obj.id);
	ddlog = dlog;
	var html = "<ul class='epdlg-list'><li><a href='#' data-ep-call='change_ftp' data-ep-arg0='1'>开启</a></li><li><a href='#' data-ep-call='change_ftp' data-ep-arg0='0'>关闭</a></li></ul>";
	dlog.content(html);
}
function change_ftp(val)
{
	var p = val == 1 ? '开启' : '关闭';
	if (confirm("给所有网站" + p + "ftp功能?") === false) {
		return;
	}
	$.ajax({
		type : 'post',
		url : '?c=func&a=changeFtp',
		data : 'ftp=' + val,
		dataType : 'json',
		success : function(ret) {
			var m = ret['code'] == 200 ? p + "成功" : ret['msg'] ? ret['msg'] : p + "失败";
			ddlog.close();
			ep_alert(m, m === "成功" ? "success" : "danger");
		}
	});
}
function ep_log_handle(obj)
{
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	dlog.follow("#"+obj.id);
	ddlog = dlog;
	var html = "<ul class='epdlg-list'><li><a href='#' data-ep-call='change_loghanle' data-ep-arg0='1'>开启</a></li><li><a href='#' data-ep-call='change_loghanle' data-ep-arg0='0'>关闭</a></li></ul>";
	dlog.content(html);
}
function change_loghanle(val) {
	var p = val == 1 ? '开启' : '关闭';
	if (confirm("给所有网站" + p + "日志分析功能?") === false) {
		return;
	}
	$.ajax({
		type : 'post',
		url : '?c=func&a=changeLoghandle',
		data : 'log_handle=' + val,
		dataType : 'json',
		success : function(ret) {
			var m = ret['code'] == 200 ? p + "成功" : ret['msg'] ? ret['msg'] : p
					+ "失败";
			ddlog.close();
			ep_alert(m, m === "成功" ? "success" : "danger");
		}
	});
}
