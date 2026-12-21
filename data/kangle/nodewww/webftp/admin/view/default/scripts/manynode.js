function sleep(n)
  {
     var   start=new   Date().getTime();
     while(true)
          if(new   Date().getTime()-start> n)
      break;
  } 
/* 节点批量检测：旧实现用 sleep(2) 忙等（阻塞 UI 线程 2 秒 × 节点数），且
   "#tr" + name 拼接选择器会被节点名中的 . / : 等字符干扰。改为异步队列 +
   $.ajax timeout + 以 data-node 属性定位，避免页面卡死与选择器异常。 */
var manynodeQueue = [];
var manynodeTimer = null;
var manynodeRunning = false;

function manynodeRow(name)
{
	return $('tr').filter(function () {
		return $(this).attr('data-node') === String(name);
	}).children('td').filter(function () {
		return typeof this.id === 'string' && this.id === 'tr' + name;
	});
}

function test_node()
{
	if (manynodeRunning) {
		return;
	}
	manynodeRunning = true;
	$.ajax({
		type: 'post',
		dataType: 'json',
		url: '?c=manynode&a=getNode',
		timeout: 15000,
		success: function (json) {
			if (json && json['status'] == 200 && json['count'] > 0) {
				manynodeQueue = [];
				for (var i = 0; i < json['count']; i++) {
					manynodeQueue.push(json['nodes'][i]['name']);
				}
				manynodeTimer = setTimeout(manynodeNext, 0);
			} else {
				manynodeRunning = false;
			}
		},
		error: function () {
			manynodeRunning = false;
		}
	});
}

function manynodeNext()
{
	manynodeTimer = null;
	if (!manynodeQueue.length) {
		manynodeRunning = false;
		return;
	}
	var name = manynodeQueue.shift();
	/* 检测进行中：保留「查询状态」按钮，在下一次结果回来前允许重查。 */
	manynodeRow(name).html("<span class='ep-status is-info'><span class='ep-loader ep-loader-sm'></span> 检测中…</span>");
	check_node(name);
	manynodeTimer = setTimeout(manynodeNext, 2000);
}

function check_node(name)
{
	$.ajax({
		timeout: 15000,
		type:'post',url:'?c=manynode&a=testNode',
		data: 'name=' + encodeURIComponent(name),
		success: function (status) {
			var ok = String(status).replace(/\s+$/, '') === '200';
			if (ok) {
				manynodeRow(name).html("<span class='ep-status is-success'>正常</span> <button type='button' class='ep-linklike' data-ep-call='check_node' data-ep-arg0='" + $('<div>').text(String(name)).html() + "'>重查</button>");
			} else {
				manynodeRow(name).html("<span class='ep-status is-error'>异常</span> <button type='button' class='ep-linklike' data-ep-call='check_node' data-ep-arg0='" + $('<div>').text(String(name)).html() + "'>重查</button>");
			}
		},
		error: function () {
			manynodeRow(name).html("<span class='ep-status is-error'>异常（请求超时或失败）</span>");
		}
	});
}
$(document).ready(function(){
	//test_node();
});
