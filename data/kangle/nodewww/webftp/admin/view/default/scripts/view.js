function view_sync()
{
	if (confirm("确定要同步吗") === false) {
		return ;
	}
	var dlog = art.dialog({id:'id22',content:'正在执行请等待...<br>', icon: 'face-smile',left:'50%',top:'20%'});
	$.ajax({
		type:'get',
		url :'?c=views&a=getViewVersion',
		dataType:'json'
	}).done(function(msg) {
		if (msg['code'] != 200) {
			$(".epdlg-content").append($('<span>').text(msg['error'] || '获取版本失败')).append('<br>');
			return;
		}
		var step = 1;
		function next() {
			if (step > 3) {
				return;
			}
			show_msg(step);
			var current = step;
			$.ajax({
				type: 'post',
				url : '?c=views&a=viewsSync',
				data: 'step=' + current
			}).done(function(out) {
				$(".epdlg-content").append($('<span class="text-danger">').text(out)).append('<br>');
				if (out != "成功") {
					return;
				}
				step++;
				next();
			}).fail(function() {
				$(".epdlg-content").append('<span class="text-danger">请求失败</span><br>');
			});
		}
		next();
	}).fail(function() {
		dlog.content('获取版本失败');
	});
}
function show_msg(step)
{
	switch(step) {
		case 1:
			$(".epdlg-content").append("正在更新线路...");
			break;
		case 2:
			$(".epdlg-content").append("正在重新初始化...");
			break;
		case 3:
			$(".epdlg-content").append("正在同步线路...");
			break;
		default:
			break;
	}
}
