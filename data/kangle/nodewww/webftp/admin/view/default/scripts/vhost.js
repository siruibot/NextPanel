function change_checked_status(status) {
	if (confirm("确定要对所有选中的主机进行操作吗?") === false) {
		return;
	}
	var status_name = status == 1 ? "暂停 " : '开通 ';
	var dlog = art.dialog({id:'id22',icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	var items = $(":checkbox:checked").filter(function() { return !!this.value; });
	if (items.length === 0) {
		dlog.close();
		return;
	}
	var pending = items.length;
	function finish() {
		if (--pending > 0) {
			return;
		}
		setTimeout(function() {
			dlog.close();
			window.location = window.location;
		}, 800);
	}
	items.each(function() {
		var name = this.value;
		$.ajax({
			type : 'post',
			url : '?c=vhost&a=setStatus',
			data : {name: name, status: status},
			dataType : 'json'
		}).done(function(ret) {
			if (ret['code'] != 200) {
				$(".epdlg-content").append($('<span class="ep-text-danger">').text(ret['msg'] ? ret['msg'] : status_name + name + ' 失败')).append('<br>');
			} else {
				$(".epdlg-content").append($('<span>').text(status_name + name + ' 成功')).append('<br>');
			}
		}).always(finish);
	});
}
function del_checked() {
	if (confirm("确定要删除所有选中的主机吗?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22',icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	var items = $(":checkbox:checked").filter(function() { return !!this.value; });
	if (items.length === 0) {
		dlog.close();
		return;
	}
	var pending = items.length;
	function finish() {
		if (--pending > 0) {
			return;
		}
		setTimeout(function() {
			dlog.close();
			window.location = window.location;
		}, 800);
	}
	items.each(function() {
		var name = this.value;
		$.ajax({
			type : 'post',
			url : '?c=vhost&a=del',
			data : {name: name},
			dataType : 'json'
		}).done(function(ret) {
			var ok = ret['code'] == 200;
			$(".epdlg-content").append($('<span>').text('删除 ' + name + (ok ? ' 成功' : ' 失败'))).append('<br>');
		}).always(finish);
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
				return alert(ret['msg'] ? ret['msg'] : '操作失败');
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
	var dlog = art.dialog({id:'id22',content:'请等待,正在执行中...<br>',icon: 'face-smile',left:'50%',top:'20%'});
	var items = $(":checkbox:checked").filter(function() { return !!this.value; });
	if (items.length === 0) {
		dlog.close();
		return;
	}
	var pending = items.length;
	function finish() {
		if (--pending > 0) {
			return;
		}
		setTimeout(function() {
			dlog.close();
			window.location = window.location;
		}, 800);
	}
	items.each(function() {
		var name = this.value;
		$.ajax({
			type : 'get',
			url : '?c=vhost&a=resync',
			data : {name: name},
			dataType : 'json'
		}).done(function(ret) {
			if (ret['code'] != 200) {
				$(".epdlg-content").append($('<span class="ep-text-danger">').text(ret['msg'] ? ret['msg'] : '重建' + name + '失败')).append('<br>');
			} else {
				$(".epdlg-content").append($('<span>').text('重建' + name + '成功')).append('<br>');
			}
		}).always(finish);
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
