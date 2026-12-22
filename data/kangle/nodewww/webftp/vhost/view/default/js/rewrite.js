function rewrite_add()
{
	var code = $("#code").val();
	var dst = $("#dst").val();
	var host = $("#host").val();
	if (host == "") {
		return alert("域名不能为空");
	}
	if (dst == "") {
		return alert("跳转域名不能为空");
	}
	if (code == "") {
		code = 301;
	}
	$.ajax({
			type: 'POST',
			url:'?c=rewrite&a=rewriteAdd',
			data:'host=' + encodeURIComponent(host) + '&dst=' + encodeURIComponent(dst) + '&code=' + encodeURIComponent(code),
			success:function(msg) {
				if (msg != "成功") {
					if (window.epToast) { window.epToast(String(msg), 'danger'); }
					return;
				}
				window.location.reload();
			}

	});
}
function rewrite_del(id)
{
	if (confirm("确定要删除?") != true) {
		return;
	}
	$.ajax({
		type:'POST',
		url:'?c=rewrite&a=rewriteDel',
		data:'id=' + id,
		success:function(msg) {
			if (msg != "成功") {
				return alert(msg);
			}
			window.location.reload();
		}
	});
}

function help()
{
	var msg = "可以将一个域名做301,302跳转到另外一个域名<br><input type='button' data-ep-call='example' value='例子'>";
	var ddlog = art.dialog({id:'id22',content:msg,icon: 'face-smile',left:'50%',top:'20%'});
	ddlog.content(msg);
}
function example()
{
	document.getElementById('host').value = 'www.example.com';
	document.getElementById('dst').value = 'example.com';
}