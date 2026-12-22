var ddlog = null;
function domain_del(domain)
{
	if (confirm("确定要删除域名,这将删除该域名所有的解析?") === false) {
		return;
	}
	if (ddlog) {
		ddlog = null;
	}
	var dlog = art.dialog({id:domain,content:'', icon: 'face-smile',left:'50%',top:'20%'});
	ddlog = dlog;
	dlog.content('');
	$.ajax({
		type:'post',
		url: '?c=dnsdomain&a=domainDel',
		data:'domain=' + domain,
		dataType:'json',
		success:function(ret) {
			var isclose = false;
			if (ret['code'] != 200) {
				dlog.content(ret['msg'] ? ret['msg'] : '删除' + domain + '失败');
				return;
			}
			isclose = true;
			dlog.content("删除" + domain + '成功');
			if (window.epToast) {
				window.epToast("删除" + domain + '成功', 'success');
			}
			setTimeout(function(){
				window.location = window.location;
			},2000);
		},
		error:function() {
			dlog.content('删除' + domain + '失败：网络或服务器错误');
		}
	});
}
function getRandStr(len)
{
	var str = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
	var str_len = str.length;
	var sr = '';
	for (var i=0;i<len;i++) {
		var s = Math.floor(Math.random()*(str_len-1)+1);
		sr += str[s];
	}
	return sr;
}
function domain_init(domain)
{
	if (confirm("确定要重建该域名的解析?") === false) {
		return;
	}
	var dlog = art.dialog({content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	var closetime = 2000;
	$.ajax({
		type:'post',
		url: '?c=dnsdomain&a=domainInit',
		data:'domain=' + domain,
		dataType:'json',
		success:function(ret) {
			if (ret['code'] != 200) {
				dlog.content(ret['msg'] ? ret['msg'] : '重建' + domain + '失败');
				closetime = 4000;
				return;
			}
			dlog.content('重建' + domain + '成功');
		},
		error:function() {
			dlog.content('重建' + domain + '失败：网络或服务器错误');
			closetime = 4000;
		},
		complete:function() {
			setTimeout(function(){
				window.location = window.location;
			},closetime);
		}
	});
}
function ep_domain_add()
{
	var dlog = art.dialog({id:'id22', content:'', icon: 'face-smile', left:'50%', top:'20%'});
	dlog.content('');
	var msg = "<form name='domain' action='?' method='post' class='ep-form'>";
	msg += "<div class='form-group'><label>主域名</label><div class='controls'><input name='domain' id='domain'></div></div>";
	msg += "<div class='form-group'><label>域名密码</label><div class='controls'><input id='passwd' name='passwd'></div></div>";
	msg += "<div class='form-group'><label>解析条数</label><div class='controls'><input id='max_record' name='max_record'></div></div>";
	msg += "<div class='form-group'><label>随机值</label><div class='controls'><input id='salt' name='salt'></div></div>";
	msg += "<div class='form-group'><label>解析服务器</label><div class='controls'><span id='select_server'></span></div></div>";
	msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><button type='button' class='btn btn-primary' data-ep-call='domain_add'>提交</button></div>";
	msg += "</form>";
	dlog.content(msg);
	$.ajax({
		type: 'post',
		url : '?c=servers&a=getServers',
		dataType:'json',
		data: null,
		success:function(ret) {
			var count = ret['count'];
			var servers = ret['servers'];
			if (count <= 0) {
				dlog.content("错误:请先行添加域名服务器");
				return ;
			}
			// 服务器名同样来自后台录入，用 DOM 接口拼装而不是字符串拼接，
			// 避免名字里的引号截断属性或注入标签。
			var select = $('<select name="server" id="server">');
			for (var i=0;i<count;i++) {
				select.append($('<option>').val(servers[i]['server']).text(servers[i]['server']));
			}
			$("#select_server").empty().append(select);
			document.getElementById("salt").value = getRandStr(16);
		}
	});
}
function domain_add()
{
	var domain = $("#domain").val();
	var passwd = $("#passwd").val();
	var max_record = $("#max_record").val();
	var salt = null;
	var server = null;
	if(document.getElementById('salt') != null) {
		salt = $("#salt").val();
	}
	if(document.getElementById('server') != null) {
		server = $("#server").val();
	}
	if (domain == "" || passwd == "") {
		return alert('输入错误');
	}
	var data = 'domain=' + domain + '&passwd=' + passwd + '&max_record=' + max_record;
	if (salt != null && salt != undefined) {
		data += '&salt=' + salt;
	}
	if (server != null && server != undefined) {
		data += '&server=' + server;
	}
	var dlog = art.dialog({id:'id22', icon: 'face-smile',left:'50%',top:'20%'});
	//dlog.content('');
	$.ajax({
		type:'post',
		url: '?c=dnsdomain&a=domainAdd',
		data:data,
		dataType:'json',
		success:function(ret) {
			if (ret['code'] != 200) {
				dlog.content(ret['msg'] ? ret['msg'] : '增加' + domain + '失败');
				return ;
			}
			dlog.content('增加' + domain + '成功');
			setTimeout(function(){
				window.location = window.location;
			},2000);
		}
	});
	
	
}
