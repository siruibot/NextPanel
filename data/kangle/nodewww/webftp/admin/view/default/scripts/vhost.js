function _ep_checked_names() {
	var out = [];
	$(":checkbox:checked").filter(function() { return !!this.value; }).each(function() {
		out.push(this.value);
	});
	return out;
}
function _ep_batch_run(action, names, render, doneText) {
	var dlog = art.dialog({id:'id22',icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('请等待,正在执行中...<br>');
	var pending = 1;
	var results = [];
	function finish() {
		if (--pending > 0) {
			return;
		}
		results.forEach(function(r) {
			$(".epdlg-content").append($('<span>').text(r.text).addClass(r.ok ? '' : 'ep-text-danger')).append('<br>');
		});
		setTimeout(function() {
			dlog.close();
			window.location = window.location;
		}, 800);
	}
	names.forEach(function(name) {
		pending++;
		$.ajax({
			type : 'post',
			url : '?c=vhost&a=' + action,
			data : {name: name},
			dataType : 'json'
		}).always(function(ret) {
			var ok = ret && ret['code'] == 200;
			results.push(render(name, ok, ret));
			finish();
		});
	});
	finish();
}
function change_checked_status(status) {
	if (confirm("确定要对所有选中的主机进行操作吗?") === false) {
		return;
	}
	var status_name = status == 1 ? "暂停 " : '开通 ';
	var names = _ep_checked_names();
	if (names.length === 0) {
		return;
	}
	_ep_batch_run('setStatus', names, function(name, ok, ret) {
		return {
			ok: ok,
			text: ok ? status_name + name + ' 成功' : (ret && ret['msg'] ? ret['msg'] : status_name + name + ' 失败')
		};
	});
}
function del_checked() {
	if (confirm("确定要删除所有选中的主机吗?") === false) {
		return;
	}
	var names = _ep_checked_names();
	if (names.length === 0) {
		return;
	}
	_ep_batch_run('del', names, function(name, ok) {
		return {ok: ok, text: '删除 ' + name + (ok ? ' 成功' : ' 失败')};
	});
}
function changePw(name) {
	var r = confirm("确定要重设密码吗?");
	if (r == false)
		return;
	$.post("?c=vhost&a=randPassword", {name: name}, function(data) {
		var $r = $("#result");
		$r.text(data);
		// 一次性随机密码留在页面会被肩窥/截图或浏览器回退缓存看到，60 秒后自动清除。
		if ($r.data('_epPwTimer')) {
			clearTimeout($r.data('_epPwTimer'));
		}
		$r.data('_epPwTimer', setTimeout(function() { $r.text(''); }, 60000));
	});
}
function setStatus(name, status) {
	$.ajax({
		type : 'post',
		url : '?c=vhost&a=setStatus',
		data : {name: name, status: status},
		dataType : 'json',
		success : function(ret) {
			if (ret['code'] != 200) {
				var msg = ret['msg'] ? ret['msg'] : '操作失败';
				if (window.epToast) { window.epToast(msg, 'danger'); }
				return alert(msg);
			}
			window.location.reload();
		}
	});
}
function addMonth(name) {
	var r = prompt("需要延时多少个月?", '1');
	if (r == null) {
		return;
	}
	var dlog = art.dialog({id:'id22',icon: 'face-smile',left:'50%',top:'20%',show:false});
	$.post("?c=product&a=addExpireTime&name=" + encodeURIComponent(name) + "&month=" + encodeURIComponent(r), function(data) {
		dlog.show(true);
		dlog.content(data);
		setTimeout(function(){
			window.location = window.location;
		},2000);
	});
}
function sync_checked() {
	if (confirm("确定要重建所有选中的主机吗?") === false) {
		return;
	}
	var names = _ep_checked_names();
	if (names.length === 0) {
		return;
	}
	// resync 是写操作：改用 POST（旧实现 GET，可被预取/回放触发重建）。
	_ep_batch_run('resync', names, function(name, ok, ret) {
		return {
			ok: ok,
			text: ok ? '重建' + name + '成功' : (ret && ret['msg'] ? ret['msg'] : '重建' + name + '失败')
		};
	});
}
function select_all(checked) {
	if (checked == 1) {
		$(":checkbox").prop('checked', true);
	} else {
		$.each($(":checkbox"), function(key, val) {
			val.checked = !val.checked;
		});
	}
}
