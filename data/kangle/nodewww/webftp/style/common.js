/* 公共请求 / DOM 辅助。
   注意：这里不再定义全局 $，避免覆盖 jQuery；需要按 id 取元素请用 ep_id()。
   异步接口一律 JSON：只读用 fetch，写操作用 ep_post_json()（带 CSRF token），
   需要在整页跳转后展示结果时才用 ep_post_go() 提交表单。 */

function xxkf_obj(id)
{
	return document.getElementById(id);
}

function ep_id(id)
{
	return xxkf_obj(id);
}

/**
 * 把对象序列化成 application/x-www-form-urlencoded。
 * 数组按 PHP 约定展开为 name[]，供批量文件操作使用。
 */
function ep_serialize_fields(fields)
{
	var parts = [];
	if (!fields) {
		return '';
	}
	for (var k in fields) {
		if (!Object.prototype.hasOwnProperty.call(fields, k)) {
			continue;
		}
		var v = fields[k];
		if (Object.prototype.toString.call(v) === '[object Array]') {
			for (var i = 0; i < v.length; i++) {
				parts.push(encodeURIComponent(k + '[]') + '=' + encodeURIComponent(v[i] == null ? '' : v[i]));
			}
		} else {
			parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v == null ? '' : v));
		}
	}
	return parts.join('&');
}

/**
 * 以 POST 提交一个临时表单。
 * 写操作必须 POST：仅靠 GET 链接触发会被 CSRF 守卫（只校验 POST）放过。
 * _csrf 取当前页面 meta，和 csrf.js 同一来源。
 */
function ep_post_go(url, fields)
{
	if (window.__epPostGoBusy || window.__epPostBusy) {
		return;
	}
	window.__epPostGoBusy = true;
	window.__epPostBusy = true;
	var f = document.createElement('form');
	f.method = 'post';
	f.action = url;
	f.style.display = 'none';
	if (fields) {
		for (var k in fields) {
			if (!Object.prototype.hasOwnProperty.call(fields, k)) {
				continue;
			}
			var v = fields[k];
			if (Object.prototype.toString.call(v) === '[object Array]') {
				for (var i = 0; i < v.length; i++) {
					var ai = document.createElement('input');
					ai.type = 'hidden';
					ai.name = k + '[]';
					ai.value = (v[i] == null ? '' : v[i]);
					f.appendChild(ai);
				}
			} else {
				var el = document.createElement('input');
				el.type = 'hidden';
				el.name = k;
				el.value = (v == null ? '' : v);
				f.appendChild(el);
			}
		}
	}
	var token = (typeof window.epCsrfToken === 'function') ? window.epCsrfToken() : '';
	if (token) {
		var t = document.createElement('input');
		t.type = 'hidden';
		t.name = '_csrf';
		t.value = token;
		f.appendChild(t);
	}
	document.body.appendChild(f);
	f.submit();
}

/**
 * 以 fetch 发 POST 并解析 JSON，回调收到响应对象（失败时为 {code:0,msg}）。
 * fetch 不在 csrf.js 的 $.ajaxPrefilter 覆盖范围内，需手动带 token 头/字段。
 * 内置 15s 超时（AbortController）：网络挂起时保证回调必然触发，UI 不永久等待。
 */
function ep_post_json(url, fields, done)
{
	if (window.__epPostJsonBusy || window.__epPostBusy) {
		return;
	}
	window.__epPostJsonBusy = true;
	window.__epPostBusy = true;
	var body = ep_serialize_fields(fields);
	var token = (typeof window.epCsrfToken === 'function') ? window.epCsrfToken() : '';
	if (token) {
		body += (body ? '&' : '') + '_csrf=' + encodeURIComponent(token);
	}
	var headers = {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'};
	if (token) {
		headers['X-CSRF-Token'] = token;
	}
	var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
	var timer = null;
	if (controller) {
		timer = setTimeout(function () {
			controller.abort();
		}, 15000);
	}
	var finished = false;
	function finish(ret) {
		if (finished) {
			return;
		}
		finished = true;
		window.__epPostJsonBusy = false;
		window.__epPostBusy = false;
		if (timer) {
			clearTimeout(timer);
		}
		if (typeof done === 'function') {
			done(ret);
		}
	}
	fetch(url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: headers,
		body: body,
		signal: controller ? controller.signal : undefined
	}).then(function(resp) {
		return resp.json();
	}).then(function(ret) {
		finish(ret);
	}).catch(function(err) {
		var aborted = controller && err && (err.name === 'AbortError' || (err instanceof DOMException && err.code === 20));
		finish({code: 0, msg: aborted ? '请求超时，请刷新后重试' : '请求失败，请刷新后重试'});
	});
}

function show_div(div_name, flag)
{
	var el = xxkf_obj(div_name);
	if (!el) {
		return;
	}
	el.style.display = flag ? '' : 'none';
}
