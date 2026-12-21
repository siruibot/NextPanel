	var cur_file_id = 0;
	var last_upload_status = false;
	// 当前待解压文件名：避免把文件名拼进内联 onclick 字符串（含引号会截断/注入）
	var unzip_target = '';
	// 当前待重命名文件，同上
	var rename_target = '';
	var xxkf_ftlObj=[];
	function UrlEncode(str) {
		// encodeURIComponent 输出 UTF-8 百分号编码；旧的 escape 编码产生 %uXXXX，
		// 中文/日文文件名在服务端 urldecode 后无法还原。
		return encodeURIComponent(str == null ? '' : str);
	}
	/**
	 * 文件编辑
	 * @param file
	 */
	function editfrom(files)
	{
		var editurl = "?c=webftp&a=editfrom";
		var posturl = "file=" + UrlEncode(files);
		var msg = '<div class="main webftp"  id="editfile" >';
		msg += '<textarea name="content" id="content" >正在载入...</textarea>';
		msg += '<br><input align="center" class="btn btn-warning ep-w-160 ep-h-28" value="保存" data-ep-call="editsave" data-ep-arg0="on" type="button">';
		msg += '</div>';
		var dlog = art.dialog({id:'id22',content:'',title:'编辑'+files+'文件',width:'800px',height:'auto',lock:true,top:'0px'});
		//dlog.position("200px",0);
		dlog.content(msg);
		var div = jQuery("#editfile");
		jq.ajax({url:editurl,type:'get',dataType:"json",data:posturl,
			success:function(ret){
				if (ret['code'] != 200) {
					dlog.close();
					alert(ret['msg'] ? ret['msg'] : '编辑文件异常');
					return;
				}
				var filename = ret['filename'];
				var charset = ret['charset'];
				div.append('<input name="charset" type="hidden" id="charset">');
				div.find('#charset').val(charset);
				// 文件名通过 value 属性赋值，而不是拼进 HTML 字符串：
				// 含引号/尖括号的文件名不会破坏属性，也不会被当成标签解析。
				div.append('<input name="filecwd" id="filecwd" type="hidden">');
				div.find('#filecwd').val(filename);
				var content = ret['content'];
				var c = div.find("#content");
				//c.css('width',jQuery(window).width()-300).css('height',window.screen.height-400);
				c.css('width',"1000px").css('height',"760px");
				var ret = decodeURIComponent(content);
				c.val(ret);
			},
			error:function(e) {
				dlog.close();
				alert(e.responseText);
			}
		});
	}
	/**
	 * 文件保存
	 * @param sta
	 */
	function editsave(sta)
	{
		var jq = jQuery.noConflict();
		var content = jq("#content").val();
		var charset = jq("#charset").val();
		var filename = jq("#filecwd").val();
		var editurl = "?c=webftp&a=editsave";
		var posturl = "content=" + encodeURIComponent(content) + "&charset=" + encodeURIComponent(charset) + "&filename=" + encodeURIComponent(filename);
		jq.ajax({url:editurl,type:'post',dataType:'html',data:posturl,
			success:function(data){
				alert(data);
		}
		});
	}
	/**
	 * 远程下载
	 * @param dir
	 */
	function addwget(dir)
	{
		var msg = '<div id="wget">';
		msg += '<form name="wget" action="?c=shell&a=wget" method="post" target="_blank" >';
		msg += '下载地址:<input name="url" id="wgeturl" size=60><br><br>';
		msg += '新文件名:<input name="filename" size=46><br><br>';
		msg += '断点续传:<input name="-c" type="checkbox" value="1"><br><br>';
		msg += '<input name="dir" id="wgetdir" type="hidden">';
		msg += '<input type="submit" class="ep-w-100" value="提交">';
		msg += '</form></div>';
		var dlog = art.dialog({id:'id22',content:'',title:'下载文件',lock:true});
		dlog.content(msg);
		document.getElementById('wgetdir').value= cwd;
		document.getElementById('wgeturl').focus();
	}
	/**
	 * 创建目录
	 */
	function mkdir() 
	{
		var msg = '<form name="mkdir" data-ep-submit="addmkdir">';
			msg += '目录名: <input name="dir" id="mkdirvalue" size="20">';
		msg += '<input value="确定" class="ep-w-100"	data-ep-call="addmkdir" type="button">';
		msg += '</form>';
		var dlog = art.dialog({id:'id22',content:'',title:'创建目录',lock:true});
		dlog.content(msg);
		document.getElementById('mkdirvalue').focus();
	}
	/**
	 * 创建目录
	 */
	function addmkdir() 
	{
		var dirvalue = document.getElementById('mkdirvalue').value;
		if (dirvalue == '') {
			alert("目录名称不能为空");
			return ;
		}
		ep_post_go('?c=webftp&a=mkdir', {dir: dirvalue});
		return false;
	}
	/**
	 * 文件重命名
	 * @param oldfile
	 * @returns {Boolean}
	 */
	function addrename(oldfile)
	{
		if (typeof oldfile === 'undefined' || oldfile === null) {
			oldfile = rename_target;
		}
		var newfile = document.getElementById('renamefile').value;
		ep_post_go('?c=webftp&a=rename', {oldname: oldfile, newname: newfile});
		return false;
	}
	/**
	 * 文件件重命名
	 * @param file
	 */
	function rename(file) 
	{
		// 文件名走变量传递，避免含单引号时破坏内联 JS（如 it's.txt）
		rename_target = file;
		var msg = '<form name="rename" action="?">';
			msg += '新文件名:<input class="ep-input-rename" name="newname" id="renamefile" >';
			msg += '<input value="确定" class="ep-w-80 ep-h-32" data-ep-call="addrename" type="button">';
			msg += '</form>';
		var dlog = art.dialog({id:'id22',content:msg,title:'',lock:true});
		dlog.title('重命名文件' + file);
		document.getElementById('renamefile').focus();
		document.getElementById('renamefile').value = file;
		var leng = file.length;
		jQuery('#renamefile').css('width',leng*13+120);
	}
	function show_upload_msg()
	{
		var msg = "可将多个文件或目录压缩成zip或7z格式(rar不支持)上传<br>上传后在文件后面会提解压的按钮，点击解压即可.";
		art.dialog({id:'show_upload_msg',content:msg,title:'小纸条'});
	}
	/**
	 * 文件上传
	 */
	function upload() 
	{
		var msg = '<div id="upload" class="ep-pad-4-0">';
		msg += "<p class='ep-mb-10 ep-muted'><i>可以上传压缩包文件后解压，当前支持格式为<b>.7z</b>和<b>.zip</b></i></p>";
		// 未选择文件时拦截提交，避免后端返回“成功上传文件数:0”
		msg += '<form name="upform" enctype="multipart/form-data" action="?c=webftp&a=upsave" method="post" data-ep-submit="ep_upload_ok">';
		msg += '<div class="ep-mb-2 ep-flex ep-items-center ep-gap-2">';
		msg += '<label>本地文件：</label><input name="myfile" type="file" class="ep-flex-1">';
		msg += '</div>';
		msg += '<button type="submit" class="btn btn-primary ep-pad-6-20">上传</button>';
		msg += '</form></div>';
		var dlog = art.dialog({id:'id22',content:'',title:'上传文件',lock:true});
		dlog.content(msg);
	}
	/**
	 * 压缩文件
	 */
	function addzipfile() {
		var filename = document.getElementById('compressdst').value;
		if (filename == '') {
			alert("压缩文件名不能为空");
			return;
		}
		var url = '';
		var files = [];
		var aa = document.getElementsByName('files[]');
		for ( var i = 0; i < aa.length; i++) {
			if (aa[i].checked) {
				files.push(aa[i].value);
			}
		}
		if (files.length == 0) {
			alert('请选择你要操作的文件');
			return;
		}
		var password = document.getElementById('compresspassword').value;
		ep_post_json('?c=webftp&a=compress', {password: password, dst: filename, files: files}, zipop_result);
		return false;
	}
	/**
	 * 压缩文件
	 */
	function compress() 
	{
		var last_file = '';
		var url = '';
		var aa = document.getElementsByName('files[]');
		for ( var i = 0; i < aa.length; i++) {
			if (aa[i].checked) {
				last_file = aa[i].value;
				url += '&files[]=' + UrlEncode(aa[i].value);
			}
		}
		if (last_file == '') {
			alert('请选择你要操作的文件');
			return;
		}
		var zipfilename = last_file + ".zip";
		var msg = '<form name="compress" action="?">';
		msg += '文件:<input name="dst" id="compressdst"><br><br>';
		msg += '密码:<input name="password" id="compresspassword" ><br><br>';
		msg += '<input class="ep-w-100" value="压缩" data-ep-call="addzipfile" type="button">';
		msg += '</form>';
		art.dialog({id:'id22',content:msg,title:'压缩文件',lock:true});
		// 默认包名在弹层渲染后赋值：文件名含空格/引号时不会破坏 HTML 属性
		document.getElementById('compressdst').value = zipfilename;
		document.getElementById('compresspassword').focus();
		jQuery('#compressdst').css('width', Math.max(120, zipfilename.length * 12));
	}
	/**
	 * 文件解压
	 * @param file
	 */
	function decompress(file)
	{
		// 文件名走变量传递，不拼进 HTML 的 onclick 字符串：
		// 含单引号（如 it's.zip）会截断表达式，含标签还会被当作 HTML 解析。
		unzip_target = file;
		var msg = '<form name="decompress" data-ep-submit="addunzipfile">';
			msg += '<div >解压目录:<input name="dst" id="decompressdst"></div>';
			msg += '<div class="ep-mt-10">密&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;码:<input name="password" id="decompresspassword" placeholder="没有请留空"></div>';
			msg += '<div class="ep-mt-10"><input value="解压" class="ep-ml-60 ep-w-160" data-ep-call="addunzipfile" type="button">';
			msg += '</form>';
		art.dialog({id:'id22',content:msg,title:'',lock:true});
		document.getElementById('decompressdst').value = cwd ? cwd : '/'; 
		document.getElementById('decompresspassword').focus();
		jQuery("#decompressdst").css('width',(cwd.length*8)+120);
	}
	/**
	 * 文件解压
	 * @returns {Boolean}
	 */
	function addunzipfile() 
	{
		var file = unzip_target;
		var password = document.getElementById('decompresspassword').value;
		var dst = document.getElementById('decompressdst').value;
		ep_post_json('?c=webftp&a=decompress', {password: password, dst: dst, files: [file]}, zipop_result);
		return false;
	}
	/**
	 * 设置目录或文件属性
	 * @param file
	 * @param is_dir
	 * @param action
	 */
	function file_access(file,is_dir,action)
	{
		var msg = '<form name="file_access_form" action="?c=webftp&a=fileaccess" method="post">';
			msg += '<input type="hidden" name="file" id="accessfile" />';
			msg += '<input type="hidden" name="is_dir" id="is_dir" />';
			msg += '<p><input type="radio"	name="act" id="clear" value="clear"/>清除</p>';
			msg += '<p><input type="radio"	name="act" id="deny" value="deny"/>锁定</p>';
			msg += '<p><input type="radio"	name="act" id="static" value="static"/>静态</p>';
			msg += '<p><input type="radio"  name="act" id="authuser" value="auth"/>http认证';
			msg += '<input size=32 name="auth_user"  id="auth_user" data-ep-call="ep_check_radio" data-ep-arg0="act" data-ep-arg1="3">(允许用户,正则)</p>';
			msg += '<p><input type="radio" name="act" id="ip" value="ip" >允许ip段';
			msg += '<input size=32 name="ip" id="ip_value" data-ep-call="ep_check_radio" data-ep-arg0="act" data-ep-arg1="4">(cidr格式,多个由,分开)</p>';
			msg += '<p><input type="submit" value="设置" class="ep-w-100"></p>';
			msg += '</form>';
		art.dialog({id:'id22',content:msg,title:'设置文件或目录属性',lock:true});	
		document.getElementById('accessfile').value = file;
		document.getElementById('is_dir').value = is_dir;
		document.getElementById('auth_user').value = "";
		if (action=='') {
			document.getElementById('clear').checked = true;
		} else if (action=='deny'){
			document.getElementById('deny').checked = true;
		} else if (action=='static') {
			document.getElementById('static').checked = true;
		} else 	if (action.slice(0,5)=='auth:') {
			document.getElementById('authuser').checked = true;
			document.getElementById('auth_user').value = action.slice(5);
		} else 	if (action.slice(0,3)=='ip:') {
			document.getElementById('ip').checked = true;
			document.getElementById('ip_value').value = action.slice(3);
		}
		//show_div('file_access', true);
	}
	/**
	 * mysql导入
	 * @param file
	 */
	function mysqldumpin(file)
	{
		var msg = '<form name="mysqldumpin" action="?c=shell&a=mysqldumpin" method="post" target="_blank">';
			msg += '数据库密码: <input name="file" id="mysqldumpinfile" type="hidden"><input name="passwd" id="mysqldumpinpasswd" size="16" autocomplete="off"><input type="submit" value="导入">';
			msg += '</form>';
		art.dialog({id:'id22',content:msg,title:'导入数据库',lock:true});	
		document.getElementById('mysqldumpinfile').value = file;
		document.getElementById('mysqldumpinpasswd').focus();
	}
	//网站恢复
	function restoreweb(file)
	{
		var msg = '<form name="restoreweb" action="?c=shell&a=restoreweb" method="post"	target="_blank">';
		msg += "这将导致您现在的数据丢失<input name='file' id='restorewebfile' type='hidden'><br>";
		msg += "解压密码(如无则空):<input type='text' name='password' autocomplete='off'><input name='coverfile' type='checkbox' value='1'>覆盖文件";
		msg += "<input type='submit' value='恢复'></form>";
		art.dialog({id:'id22',content:msg,title:'恢复网站文件',lock:true});
		document.getElementById('restorewebfile').value = file;
	}
	//sta div开关，on是提交，off是取消
	function rmfile(file) 
	{
		if (confirm('你真得要删除该文件或目录吗?')) {
			ep_post_go('?c=webftp&a=rm', {files: [file]});
		}
	}
	
	// 压缩/解压结果：成功直接刷新目录，失败弹出后端给的 msg。
	function zipop_result(ret)
	{
		if (ret && ret.code == 200) {
			refresh();
			return;
		}
		var dlog = art.dialog({id:'id22',content:'',title:''});
		dlog.content(ret && ret.msg ? ret.msg : '操作失败');
		dlog.time(2);
	}
	// 剪切/复制结果：只是把文件登记到剪贴板，成功后再提示去目标目录粘贴。
	function opfile_result(ret) {
		var dlog = art.dialog({id:'id22',content:'',title:'',left:'65%'});
		if (ret && ret.code == 200) {
			dlog.content('操作成功，请选择相应目录后点粘贴完成操作!');
		} else {
			dlog.content(ret && ret.msg ? ret.msg : '操作失败');
		}
		dlog.time(2);
	}
	function getfile(file, dir) {
		window.location = '?c=webftp&a=getfile&dir=' + dir + '&file='
				+ UrlEncode(file);
	}
	
	function reversSelectAll() {
		var aa = document.getElementsByName('files[]');
		for ( var i = 0; i < aa.length; i++) {
			aa[i].checked = !aa[i].checked;
		}
	}
	function operator_all(op) 
	{
		var files = ep_selected_files();
		if (files.length == 0) {
			var dlog = art.dialog({id:'id22',content:'',time:2, title:'提示',icon: 'warning'});
			dlog.content('没有选择目录或文件');
			return;
		}
		ep_post_go('?c=webftp&a=' + op, {files: files});
	}
	function readonly(ro)
	{
		var files = ep_selected_files();
		if (files.length == 0) {
			var dlog = art.dialog({id:'id22',content:'',time:2,title:'提示',icon: 'warning'});
			dlog.content('没有选择目录或文件');
			dlog.time(2);
			return ;
		}
		ep_post_go('?c=webftp&a=readonly', {ro: ro, files: files});
	}
	function rmall() {
		if (confirm('确定要删除选定的文件或目录吗?')) {
			operator_all('rm');
		}
	}
	function ep_selected_files() {
		var files = [];
		var aa = document.getElementsByName('files[]');
		for ( var i = 0; i < aa.length; i++) {
			if (aa[i].checked) {
				files.push(aa[i].value);
			}
		}
		return files;
	}
	function cutall() 
	{
		var files = ep_selected_files();
		if (files.length == 0) {
			var dlog = art.dialog({id:'id22',content:'',time:2,title:'提示',icon: 'warning'});
			dlog.content('没有选择目录或文件');
			return;
		}
		ep_post_json('?c=webftp&a=cut', {files: files}, opfile_result);
	}
	function copyall() 
	{
		var files = ep_selected_files();
		if (files.length == 0) {
			var dlog = art.dialog({id:'id22',content:'',time:2,title:'提示',icon: 'warning'});
			dlog.content('没有选择目录或文件');
			return;
		}
		ep_post_json('?c=webftp&a=copy', {files: files}, opfile_result);
	}

	function refresh() {
		window.location = '?c=webftp&a=index';
	}
	var xxkf_oncaptured = false;
	var xxkf_moved=false;

	/* 上传前校验：未选择文件时拦截提交，避免后端返回“成功上传文件数:0”。
	   由 data-ep-submit="ep_upload_ok" 调用，this 指向表单。 */
	function ep_upload_ok()
	{
		var f = this && this.elements ? this.elements['myfile'] : null;

		if (!f || !f.value) {
			alert('请先选择要上传的文件');
			return false;
		}

		return true;
	}
	
	