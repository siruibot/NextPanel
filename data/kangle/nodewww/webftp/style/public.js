function show_sync()
{
	// 历史实现：弹出 artDialog「正在执行中,请稍后...」，再向 #script 注入
	// `?c=index&a=sync`。该后端动作已是空实现，管理端甚至没有 sync 动作，
	// 注入的脚本不会关闭弹窗，于是每次保存 / 开关后都会残留一个模态框，
	// 用户必须手动点关闭。现在各操作成功后都会自行 reload，这里保持空实现，
	// 以兼容大量既有的 `complete: show_sync()` 调用点。
	return;
}

/* 关闭 art.dialog 弹层：动态拼的「关闭」按钮不再写 onclick="art.dialog.get('x').close()"，
   改成 data-ep-call="ep_dialog_close" data-ep-arg0="弹层 id"。 */
function ep_dialog_close(id)
{
	if (!window.art || !art.dialog || typeof art.dialog.get !== 'function') {
		return;
	}

	var dlog = art.dialog.get(id);

	if (dlog && typeof dlog.close === 'function') {
		dlog.close();
	}
}

/* 按 name 提交表单：下拉框「选完即提交」这类动作不再把 submit() 写进内联事件。
   csrf.js 重写了 prototype.submit，原生提交前会注入 _csrf，因此这里直接调用即可。 */
function ep_form_submit(name)
{
	var f = document.forms[name];

	var formBusy = f && f.__epSubmitBusy;
	if (f && !formBusy) {
		f.__epSubmitBusy = true;
		f.submit();
	}
}

function ep_reset_submit_busy()
{
	var forms = document.querySelectorAll('form');

	for (var i = 0; i < forms.length; i++) {
		var form = forms[i];
		form.__epSubmitBusy = false;
	}
	window.__epPostBusy = false;
	window.__epPostGoBusy = false;
	window.__epPostJsonBusy = false;
}

/* 返回上一页：替代历史上的 history.go(-1) 伪协议链接。 */
function ep_back()
{
	window.history.back();
}

/* 敏感操作的二次确认（reauth.js 提供 epReauthGo(opts, url)）：模板改用数据属性后，
   title / message / url 三个参数按顺序传入，不再把对象字面量写进 href。 */
function ep_reauth_go(title, message, url)
{
	if (typeof window.epReauthGo !== 'function') {
		return;
	}

	window.epReauthGo({title: title, message: message}, url);
}

/* 把源输入框的值复制到目标输入框：替代内联 `onclick="a.value=b.value"` 这类赋值表达式。 */
function ep_copy_value(srcId, dstId)
{
	var src = document.getElementById(srcId);
	var dst = document.getElementById(dstId);

	if (src && dst) {
		dst.value = src.value;
	}
}

/* 安装向导期间锁定复选框：公共分发器已取消 click 默认行为，这里再显式回写
   defaultChecked 到 DOM 属性，等价于旧的 onclick="this.checked=!this.checked"。 */
function ep_keep_checked()
{
	this.checked = this.defaultChecked;
}

/* 重新加载当前页：替代内联 window.location.reload()。 */
function ep_reload()
{
	window.location.reload();
}

/* 刷新验证码：this 指向被点击的 <img>，替代 onclick="this.src='…'+Math.random()"。 */
function ep_captcha_refresh()
{
	if (this && this.nodeName === 'IMG') {
		this.src = '?c=session&a=initImg&action=init&r=' + Math.random();
	}
}

/* 点输入框即勾选表单里的同名单选：data-ep-arg0=单选 name，data-ep-arg1=下标。 */
function ep_check_radio(name, idx)
{
	if (!this || !this.form) {
		return;
	}

	var list = this.form.elements[name];

	if (!list) {
		return;
	}

	if (list.length === undefined) {
		list.checked = true;
		return;
	}

	if (list[idx]) {
		list[idx].checked = true;
	}
}

/* 取同表单里某个字段的值，转交给另一个函数：替代 onclick='fn(this.form.x.value)'。 */
function ep_call_field(fnName, fieldName)
{
	var fn = window[fnName];

	if (typeof fn !== 'function') {
		return;
	}

	var field = (this && this.form) ? this.form.elements[fieldName] : null;

	fn.call(this, field ? field.value : '');
}

/* 按顺序调用多个无参函数：替代 onchange="a();b()"。 */
function ep_call_multi()
{
	for (var i = 0; i < arguments.length; i++) {
		var fn = window[arguments[i]];

		if (typeof fn === 'function') {
			fn.call(this, this ? this.value : undefined);
		}
	}
}

/* 提交自己所在的表单：替代 onchange="this.form.submit()"。 */
function ep_submit_form()
{
	if (this && this.form && !this.form.__epSubmitBusy) {
		this.form.__epSubmitBusy = true;
		try {
			this.form.submit();
		} catch (e) {
			this.form.__epSubmitBusy = false;
			throw e;
		}
	}
}

/**
 * 以 POST 提交到指定 URL：把「删除 / 重置 / 开关」这类 GET 写操作改为 POST，
   显式携带 CSRF token。注意：form.submit() 不会触发 submit 事件，csrf.js 的
   捕获注入对它无效，必须在这里自己补 _csrf，否则 enforce 档会 403。
   data 为可选的对象字段，用于口令确认等附加参数（如 reauth_pass）。 */
function epPost(url, data)
{
	if (window.__epPostBusy) {
		return;
	}
	window.__epPostBusy = true;
	var f = document.createElement('form');
	f.method = 'POST';
	f.action = url;
	f.style.display = 'none';

	if (data && typeof data === 'object') {
		for (var k in data) {
			if (!Object.prototype.hasOwnProperty.call(data, k)) {
				continue;
			}

			var extra = document.createElement('input');
			extra.type = 'hidden';
			extra.name = k;
			extra.value = data[k] === undefined || data[k] === null ? '' : String(data[k]);
			f.appendChild(extra);
		}
	}

	var token = '';

	if (window.EP_CSRF_TOKEN) {
		token = String(window.EP_CSRF_TOKEN);
	} else if (typeof window.epCsrfToken === 'function') {
		token = window.epCsrfToken();
	} else {
		var meta = document.querySelector('meta[name="csrf-token"]');

		if (meta && meta.getAttribute('content')) {
			token = meta.getAttribute('content');
		}
	}

	if (token) {
		var input = document.createElement('input');
		input.type = 'hidden';
		input.name = window.EP_CSRF_FIELD_NAME || '_csrf';
		input.value = token;
		f.appendChild(input);
	}

	document.body.appendChild(f);
	f.submit();
}

/* 历史拼写错误的全局函数名保留为别名，新代码使用 function_checkon。
   旧实现：无超时、无失败回调、成功与失败都无条件 reload（失败也会刷新页面），
   complete 还调用并不存在的 show_sync() 导致控制台 TypeError。 */
function function_checkon(url, data)
{
	if (confirm("确认要执行操作?") !== true) {
		return;
	}
	var token = (window.EP_CSRF_TOKEN || '');
	var payload = data || {};
	if (typeof payload === 'object' && !Array.isArray(payload) && token && !payload[window.EP_CSRF_FIELD_NAME || '_csrf']) {
		payload[window.EP_CSRF_FIELD_NAME || '_csrf'] = token;
	}
	$.ajax({
		type: 'post',
		url: url,
		data: payload,
		timeout: 15000,
		success: function (msg) {
			if (msg === "成功" || msg === "1" || msg === 1 || (typeof msg === 'object' && msg && msg.success)) {
				window.location.reload();
				return;
			}
			var text = (typeof msg === 'object' && msg && msg.msg) ? msg.msg : msg;
			if (window.epToast) {
			window.epToast(text ? String(text) : '操作失败', 'danger');
		}
		},
		error: function (xhr, status) {
			if (window.epToast) {
				window.epToast(status === 'timeout' ? '请求超时，请稍后重试' : '请求失败，请检查网络或权限后重试', 'danger');
			}
		}
	});
}
function functoin_checkon(url, data)
{
	return function_checkon(url, data);
}
/* =========================================================================
   交互增强层（无第三方依赖，登录页同样加载）
   - epToast：非阻断轻提示，用于网络状态等全局反馈
   - 表单：提交中状态 + 防重复提交（AJAX 表单不受影响）
   - 弹层：Esc / 点击遮罩关闭、焦点锁定与归还、背景滚动锁定
   - 宽表：可键盘聚焦后横向滚动
   ========================================================================= */
(function (window, document) {
	'use strict';

	function each(list, fn) {
		for (var i = 0; i < list.length; i++) {
			fn(list[i], i);
		}
	}

	/* 无障碍辅助文案由 common/head.html 在 <html> 的 data-a11y-* 属性注入；未注入或为空时回退中文兜底。 */
	function epA11yLabel(attr, fallback) {
		var root = document.documentElement;
		var val = root && root.getAttribute ? root.getAttribute(attr) : '';
		return val ? val : fallback;
	}

	/* ---- 轻提示 ---- */
	var toastHost = null;

	function ensureToastHost() {
		if (toastHost && document.body && document.body.contains(toastHost)) {
			return toastHost;
		}
		toastHost = document.getElementById('epToastHost');
		if (!toastHost) {
			toastHost = document.createElement('div');
			toastHost.id = 'epToastHost';
			toastHost.className = 'ep-toast-host';
			toastHost.setAttribute('role', 'status');
			toastHost.setAttribute('aria-live', 'polite');
			document.body.appendChild(toastHost);
		}
		return toastHost;
	}

	function epToast(message, type, duration) {
		if (!message || !document.body) {
			return null;
		}
		var host = ensureToastHost();
		var el = document.createElement('div');
		el.className = 'ep-toast' + (type ? ' ep-toast-' + type : '');
		el.textContent = String(message);
		host.appendChild(el);
		window.setTimeout(function () {
			el.className += ' is-in';
		}, 10);
		var ttl = typeof duration === 'number' ? duration : (type === 'danger' ? 6000 : 4000);
		window.setTimeout(function () {
			el.className = el.className.replace(' is-in', '');
			window.setTimeout(function () {
				if (el.parentNode) {
					el.parentNode.removeChild(el);
				}
			}, 240);
		}, ttl);
		return el;
	}
	window.epToast = epToast;

	/* ---- 表单：提交中状态 + 防重复提交 ---- */
	function submitButton(form) {
		return form.querySelector('button[type="submit"], input[type="submit"], button:not([type])');
	}

	function resetFormBusy(form) {
		if (!form) {
			return;
		}
		form.removeAttribute('data-ep-busy');
		form.__epBusyToken = null;
		each(form.querySelectorAll('.is-loading'), function (btn) {
			btn.className = btn.className.replace(/(^|\s)is-loading(\s|$)/g, ' ');
			btn.removeAttribute('aria-busy');
		});
	}

	// 一个表单可能有多个提交按钮（如批量操作），优先标记真正触发提交的那个
	function activeSubmitButton(form, event) {
		if (event && event.submitter && form.contains(event.submitter)) {
			return event.submitter;
		}
		var focused = document.activeElement;
		if (focused && form.contains(focused) &&
			(focused.nodeName === 'BUTTON' || (focused.nodeName === 'INPUT' && focused.type === 'submit'))) {
			return focused;
		}
		return submitButton(form);
	}

	function resetAllBusy() {
		each(document.querySelectorAll('form[data-ep-busy]'), resetFormBusy);
		ep_reset_submit_busy();
	}

	// 冒泡阶段监听：让页面自身的 onsubmit / jQuery 处理器先执行。
	// 若它们已经 preventDefault（AJAX 表单），这里不再锁按钮。
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || form.nodeName !== 'FORM' || event.defaultPrevented) {
			return;
		}
		if ((form.getAttribute('target') || '').toLowerCase() === '_blank') {
			return;
		}
		if (form.getAttribute('data-ep-busy') === '1') {
			event.preventDefault();
			return;
		}
		form.setAttribute('data-ep-busy', '1');
		startProgress();
		var btn = activeSubmitButton(form, event);
		if (btn) {
			btn.className += ' is-loading';
			btn.setAttribute('aria-busy', 'true');
		}
		// 服务端返回同页或用户中止时自愈，避免按钮永久锁死。
		// token 保证旧定时器不会清掉下一次提交的状态。
		var busyToken = new Date().getTime() + Math.random();
		form.__epBusyToken = busyToken;
		window.setTimeout(function () {
			if (form.__epBusyToken === busyToken) {
				resetFormBusy(form);
			}
		}, 20000);
	});
	window.addEventListener('pageshow', resetAllBusy);

	/* ---- 原生校验：同步 aria-invalid，修正后立即恢复 ---- */
	document.addEventListener('invalid', function (event) {
		var field = event.target;
		if (field && field.setAttribute) {
			field.setAttribute('aria-invalid', 'true');
			field.classList.add('is-invalid');
		}
	}, true);

	function clearInvalid(field) {
		if (field && field.getAttribute && field.getAttribute('aria-invalid') === 'true' &&
			typeof field.checkValidity === 'function' && field.checkValidity()) {
			field.removeAttribute('aria-invalid');
			field.classList.remove('is-invalid');
		}
	}
	document.addEventListener('input', function (event) {
		clearInvalid(event.target);
	});
	document.addEventListener('change', function (event) {
		clearInvalid(event.target);
	});

	/* ---- 弹层：可见性 / 焦点 / Esc / 遮罩点击 ---- */
	var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

	function isDisplayed(el) {
		if (!el) {
			return false;
		}
		var cs = window.getComputedStyle(el);
		return cs.display !== 'none' && cs.visibility !== 'hidden' && cs.opacity !== '0';
	}

	function visibleModal() {
		var list = document.querySelectorAll('.modal-overlay');
		for (var i = list.length - 1; i >= 0; i--) {
			if (isDisplayed(list[i])) {
				return list[i];
			}
		}
		return null;
	}

	function focusables(root) {
		var out = [];
		each(root.querySelectorAll(FOCUSABLE), function (node) {
			if (isDisplayed(node) && node.getClientRects().length) {
				out.push(node);
			}
		});
		return out;
	}

	function syncModalLock() {
		if (!document.body) {
			return;
		}
		// 二次确认弹层（reauth.js）也是模态层，一并计入锁定判断
		var blocking = visibleModal() || document.querySelector('[data-ep-reauth="1"]');
		if (blocking) {
			document.body.classList.add('ep-modal-open');
		} else {
			document.body.classList.remove('ep-modal-open');
		}
	}
	window.epSyncModalLock = syncModalLock;

	function onModalShown(modal) {
		modal.__epReturnFocus = document.activeElement;
		if (!modal.hasAttribute('tabindex')) {
			modal.setAttribute('tabindex', '-1');
		}
		var content = modal.querySelector('.modal-content') || modal;
		var list = focusables(content);
		var target = content.querySelector('[autofocus]') || list[0] || content;
		window.setTimeout(function () {
			try {
				target.focus({ preventScroll: true });
			} catch (e) {
				target.focus();
			}
		}, 30);
	}

	function onModalHidden(modal) {
		var back = modal.__epReturnFocus;
		modal.__epReturnFocus = null;
		if (back && typeof back.focus === 'function' && document.documentElement.contains(back)) {
			try {
				back.focus({ preventScroll: true });
			} catch (e) {
				back.focus();
			}
		}
	}

	function hideModal(modal) {
		if (!modal) {
			return;
		}
		modal.style.display = 'none';
		modal.setAttribute('aria-hidden', 'true');
		onModalHidden(modal);
		syncModalLock();
	}
	window.epCloseModal = hideModal;

	function scanModals() {
		each(document.querySelectorAll('.modal-overlay'), function (modal) {
			watchModalAttributes(modal);
			if (!modal.hasAttribute('role')) {
				modal.setAttribute('role', 'dialog');
			}
			if (!modal.hasAttribute('aria-modal')) {
				modal.setAttribute('aria-modal', 'true');
			}
			var shown = isDisplayed(modal);
			if (shown) {
				// 页面脚本通过 style.display 重新打开时，清掉上次关闭写入的 aria-hidden
				if (modal.hasAttribute('aria-hidden')) {
					modal.removeAttribute('aria-hidden');
				}
			} else if (modal.getAttribute('aria-hidden') !== 'true') {
				modal.setAttribute('aria-hidden', 'true');
			}
			if (shown !== !!modal.__epVisible) {
				modal.__epVisible = shown;
				if (shown) {
					onModalShown(modal);
				} else {
					onModalHidden(modal);
				}
			}
		});
		syncModalLock();
	}

	var modalScanTimer = null;
	function scheduleModalScan() {
		if (modalScanTimer) {
			window.clearTimeout(modalScanTimer);
		}
		modalScanTimer = window.setTimeout(scanModals, 80);
	}

	// 只观察弹层自身的 style/class 变化：页面里进度条、骨架屏、动画会频繁改
	// style，全局观察整个 body 属性会让回调在每次样式变化时都触发。
	var modalObserver = null;
	function watchModalAttributes(modal) {
		if (!window.MutationObserver || modal.__epAttrWatched) {
			return;
		}
		if (!modalObserver) {
			modalObserver = new MutationObserver(scheduleModalScan);
		}
		modal.__epAttrWatched = true;
		modalObserver.observe(modal, {
			attributes: true,
			attributeFilter: ['style', 'class', 'aria-hidden']
		});
	}

	// 记录 mousedown / touchstart 的目标：从弹层内部拖到遮罩上松手时不应关闭
	var pressTarget = null;
	document.addEventListener('mousedown', function (event) {
		pressTarget = event.target;
	}, true);
	document.addEventListener('touchstart', function (event) {
		pressTarget = event.target;
	}, {capture: true, passive: true});

	document.addEventListener('click', function (event) {
		var el = event.target;
		if (el && el.classList && el.classList.contains('modal-overlay') &&
			el === pressTarget && isDisplayed(el)) {
			hideModal(el);
		}
		pressTarget = null;
	});

	document.addEventListener('keydown', function (event) {
		var modal = visibleModal();
		if (!modal) {
			// 平板 / 手机抽屉展开时，Tab 不应落到遮罩后的页面
			var sidebar = document.getElementById('epSidebar');
			if (event.key === 'Tab' && sidebar && sidebar.classList.contains('is-open') &&
				window.innerWidth <= 1024) {
				var sidebarList = focusables(sidebar);
				if (sidebarList.length) {
					var sFirst = sidebarList[0];
					var sLast = sidebarList[sidebarList.length - 1];
					if (!sidebar.contains(document.activeElement)) {
						event.preventDefault();
						(event.shiftKey ? sLast : sFirst).focus();
					} else if (event.shiftKey && document.activeElement === sFirst) {
						event.preventDefault();
						sLast.focus();
					} else if (!event.shiftKey && document.activeElement === sLast) {
						event.preventDefault();
						sFirst.focus();
					}
				}
			}
			return;
		}
		if (event.key === 'Escape') {
			event.preventDefault();
			hideModal(modal);
			return;
		}
		if (event.key !== 'Tab') {
			return;
		}
		var content = modal.querySelector('.modal-content') || modal;
		var list = focusables(content);
		if (!list.length) {
			event.preventDefault();
			content.focus();
			return;
		}
		var first = list[0];
		var last = list[list.length - 1];
		if (!content.contains(document.activeElement)) {
			event.preventDefault();
			(event.shiftKey ? last : first).focus();
		} else if (event.shiftKey && document.activeElement === first) {
			event.preventDefault();
			last.focus();
		} else if (!event.shiftKey && document.activeElement === last) {
			event.preventDefault();
			first.focus();
		}
	});

	/* ---- 宽表：可键盘聚焦后横向滚动 ---- */
	var tableResizeObserver = null;

	function watchTableResize(box) {
		if (!window.ResizeObserver || box.__epResizeWatched) {
			return;
		}
		if (!tableResizeObserver) {
			tableResizeObserver = new ResizeObserver(function () {
				scheduleTableScan();
			});
		}
		box.__epResizeWatched = true;
		tableResizeObserver.observe(box);
	}

	function scanTables() {
		each(document.querySelectorAll('.ep-table-responsive'), function (box) {
			watchTableResize(box);
			each(box.querySelectorAll('thead th'), function (th) {
				if (!th.hasAttribute('scope')) {
					th.setAttribute('scope', 'col');
				}
			});
			each(box.querySelectorAll('tbody th'), function (th) {
				if (!th.hasAttribute('scope')) {
					th.setAttribute('scope', 'row');
				}
			});
			var scrollable = box.scrollWidth > box.clientWidth + 2;
			// 仅在真正需要横向滚动时冻结首列，普通表格不产生多余描边
			if (scrollable) {
				box.classList.add('is-scrollable');
			} else {
				box.classList.remove('is-scrollable');
			}
			if (scrollable) {
				if (!box.__epTableA11y) {
					box.__epTableA11y = true;
					box.setAttribute('tabindex', '0');
					box.setAttribute('role', 'region');
					box.setAttribute('aria-label', epA11yLabel('data-a11y-table', '数据表格，可左右滚动查看'));
				}
			} else if (box.__epTableA11y) {
				box.__epTableA11y = false;
				box.removeAttribute('tabindex');
				box.removeAttribute('role');
				box.removeAttribute('aria-label');
			}
		});
	}

	var tableScanTimer = null;
	function scheduleTableScan() {
		if (tableScanTimer) {
			window.clearTimeout(tableScanTimer);
		}
		tableScanTimer = window.setTimeout(scanTables, 150);
	}

	if (!window.ResizeObserver) {
		window.addEventListener('resize', scheduleTableScan, { passive: true });
		window.addEventListener('orientationchange', scheduleTableScan, { passive: true });
	}
	window.addEventListener('load', scanTables);

	/* ---- 导航进度：原生应用式的顶部加载反馈 ---- */
	var progressEl = null;
	var progressRaf = null;
	var progressFallback = null;
	var progressValue = 0;

	function startProgress() {
		if (!document.body || document.hidden) {
			return;
		}
		if (!progressEl || !document.body.contains(progressEl)) {
			progressEl = document.createElement('div');
			progressEl.className = 'ep-progress';
			progressEl.setAttribute('aria-hidden', 'true');
			progressEl.appendChild(document.createElement('span'));
			document.body.appendChild(progressEl);
		}
		var bar = progressEl.firstChild;
		progressEl.classList.add('is-active');
		progressEl.classList.remove('is-done');
		progressValue = 8;
		bar.style.transform = 'scaleX(' + (progressValue / 100) + ')';
		if (progressRaf) {
			window.cancelAnimationFrame(progressRaf);
			progressRaf = null;
		}
		/* 进度条用 rAF 驱动并随帧合批：替代 180ms setInterval，避免后台标签页
		 * 无意义唤醒与主线程样式重算排队，页面切走自动暂停。 */
		var lastTick = window.performance && window.performance.now ? window.performance.now() : Date.now();
		function tick(now) {
			progressRaf = null;
			if (!progressEl || !document.body.contains(progressEl) || document.hidden) {
				progressRaf = window.requestAnimationFrame(tick);
				return;
			}
			var ts = typeof now === 'number' ? now : (window.performance && window.performance.now ? window.performance.now() : Date.now());
			if (ts - lastTick >= 120) {
				lastTick = ts;
				progressValue += (88 - progressValue) * 0.12;
				bar.style.transform = 'scaleX(' + (progressValue / 100) + ')';
			}
			progressRaf = window.requestAnimationFrame(tick);
		}
		progressRaf = window.requestAnimationFrame(tick);
		// 下载等不跳页的场景 10 秒后自动收尾，避免进度条卡住
		if (progressFallback) {
			window.clearTimeout(progressFallback);
		}
		progressFallback = window.setTimeout(finishProgress, 10000);
	}

	function finishProgress() {
		if (progressRaf) {
			window.cancelAnimationFrame(progressRaf);
			progressRaf = null;
		}
		if (progressFallback) {
			window.clearTimeout(progressFallback);
			progressFallback = null;
		}
		if (!progressEl || !progressEl.parentNode) {
			return;
		}
		var el = progressEl;
		var bar = el.firstChild;
		el.classList.add('is-done');
		bar.style.transform = 'scaleX(1)';
		window.setTimeout(function () {
			el.classList.remove('is-active');
			el.classList.remove('is-done');
			bar.style.transform = 'scaleX(0)';
		}, 240);
	}
	window.addEventListener('pageshow', finishProgress);
	window.addEventListener('pagehide', finishProgress);

	// 同源整页跳转时提前给出顶部进度；AJAX / 新窗口 / 下载不触发
	document.addEventListener('click', function (event) {
		if (event.defaultPrevented || event.button !== 0 ||
			event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
			return;
		}
		var link = event.target;
		while (link && link.nodeName !== 'A') {
			link = link.parentNode;
		}
		if (!link || !link.getAttribute) {
			return;
		}
		var href = link.getAttribute('href') || '';
		if (!href || href.charAt(0) === '#' || /^javascript:/i.test(href)) {
			return;
		}
		var target = link.getAttribute('target');
		if ((target && target !== '_self') || link.hasAttribute('download') ||
			link.hasAttribute('data-ep-no-progress')) {
			return;
		}
		var url;
		try {
			url = new URL(link.href, window.location.href);
		} catch (e) {
			return;
		}
		if (url.origin !== window.location.origin) {
			return;
		}
		if (url.pathname === window.location.pathname && url.search === window.location.search) {
			return;
		}
		startProgress();
	}, false);

	/* ---- 无障碍：跳到主内容 / 侧栏当前项定位 ---- */
	function initA11y() {
		// 危险提示自动作为 alert 朗读、成功提示作为 status 礼貌播报
		each(document.querySelectorAll('.ep-alert-danger:not([role]), .ep-alert-success:not([role])'), function (box) {
			box.setAttribute('role', box.classList.contains('ep-alert-danger') ? 'alert' : 'status');
		});
		var main = document.querySelector('.ep-content');
		if (main) {
			if (!main.id) {
				main.id = 'epMainContent';
			}
			if (!main.hasAttribute('tabindex')) {
				main.setAttribute('tabindex', '-1');
			}
			if (!main.hasAttribute('role')) {
				main.setAttribute('role', 'main');
			}
			if (!document.querySelector('.ep-skip-link')) {
				var skip = document.createElement('a');
				skip.className = 'ep-skip-link';
				skip.href = '#' + main.id;
				skip.textContent = epA11yLabel('data-a11y-skip', '跳到主要内容');
				document.body.insertBefore(skip, document.body.firstChild);
			}
		}
		var nav = document.querySelector('.ep-sidebar-nav');
		var active = nav ? nav.querySelector('a.active') : null;
		if (nav && active) {
			window.setTimeout(function () {
				if (nav.scrollHeight <= nav.clientHeight) {
					return;
				}
				var offset = active.getBoundingClientRect().top -
					nav.getBoundingClientRect().top + nav.scrollTop;
				nav.scrollTop = Math.max(0, offset - (nav.clientHeight - active.offsetHeight) / 2);
			}, 60);
		}
	}

	/* ---- 长页面返回顶部：IntersectionObserver 观察顶部哨兵，无滚动监听 ---- */
	function initBackTop() {
		if (document.querySelector('.ep-backtop')) {
			return;
		}
		var main = document.querySelector('.ep-content');
		if (!main || !document.body) {
			return;
		}
		var sentinel = document.createElement('div');
		sentinel.className = 'ep-top-sentinel';
		sentinel.setAttribute('aria-hidden', 'true');
		main.insertBefore(sentinel, main.firstChild);
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'ep-backtop';
		btn.tabIndex = -1;
		btn.setAttribute('aria-hidden', 'true');
		var backTopLabel = epA11yLabel('data-a11y-backtop', '返回顶部');
		btn.setAttribute('aria-label', backTopLabel);
		btn.setAttribute('title', backTopLabel);
		btn.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m18 15-6-6-6 6"/></svg>';
		document.body.appendChild(btn);
		function setVisible(visible) {
			btn.classList.toggle('is-visible', visible);
			btn.tabIndex = visible ? 0 : -1;
			btn.setAttribute('aria-hidden', visible ? 'false' : 'true');
		}
		btn.addEventListener('click', function () {
			var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
			try {
				window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
			} catch (e) {
				window.scrollTo(0, 0);
			}
			try {
				main.focus({ preventScroll: true });
			} catch (e2) {
				main.focus();
			}
		});
		if (window.IntersectionObserver) {
			var io = new IntersectionObserver(function (entries) {
				setVisible(!entries[0].isIntersecting);
			}, { threshold: 0 });
			io.observe(sentinel);
		} else {
			// 旧浏览器回退：被动滚动监听只切换显隐，不触发布局读取；
			// 用 rAF 合批，滚动事件每帧最多同步一次，降低长页面滚动开销。
			var syncQueued = false;
			var syncVisible = null;
			var applyScrollVisible = function () {
				var vis = (window.pageYOffset || 0) > 240;
				if (vis !== syncVisible) {
					syncVisible = vis;
					setVisible(vis);
				}
			};
			var sync = function () {
				if (syncQueued) {
					return;
				}
				syncQueued = true;
				if (typeof window.requestAnimationFrame === 'function') {
					window.requestAnimationFrame(function () {
						syncQueued = false;
						applyScrollVisible();
					});
				}
				else {
					syncQueued = false;
					applyScrollVisible();
				}
			};
			window.addEventListener('scroll', sync, { passive: true });
			sync();
		}
	}

	/* ---- 初始化：DOM 就绪后再挂观察器 ---- */
	function initInteraction() {
		initA11y();
		initBackTop();
		scanModals();
		scanTables();
		if (window.MutationObserver && document.body) {
			// 只观察新增节点；弹层显示/隐藏的属性变化由 watchModalAttributes
			// 逐弹层观察，避免进度条等高频 style 变化反复触发全局扫描。
			var observer = new MutationObserver(function (mutations) {
				var needModals = false;
				var needTables = false;
				for (var i = 0; i < mutations.length; i++) {
					var added = mutations[i].addedNodes;
					for (var j = 0; j < added.length; j++) {
						var node = added[j];
						if (node.nodeType !== 1) {
							continue;
						}
						if ((node.classList && node.classList.contains('modal-overlay')) ||
							(node.querySelector && node.querySelector('.modal-overlay'))) {
							needModals = true;
						}
						if ((node.classList && node.classList.contains('ep-table-responsive')) ||
							(node.querySelector && node.querySelector('.ep-table-responsive'))) {
							needTables = true;
						}
					}
				}
				if (needModals) {
					scheduleModalScan();
				}
				if (needTables) {
					scheduleTableScan();
				}
			});
			observer.observe(document.body, {
				subtree: true,
				childList: true
			});
		}
		window.addEventListener('offline', function () {
			epToast('网络已断开，操作可能无法提交', 'danger', 8000);
		});
		window.addEventListener('online', function () {
			epToast('网络已恢复', 'success', 3000);
		});
		// 兜底：页面只用 success 回调、没有 .fail 时，网络中断 / 5xx 不再静默。
		// 8 秒内只提示一次，避免轮询类请求连续弹提示；settings.epToast=false 可关闭。
		var lastAjaxToastAt = 0;
		if (window.jQuery) {
			window.jQuery(document).ajaxError(function (event, xhr, settings, thrown) {
				if (!xhr || (settings && settings.epToast === false) || thrown === 'abort') {
					return;
				}
				var now = new Date().getTime();
				if (now - lastAjaxToastAt < 8000) {
					return;
				}
				if (xhr.status === 0) {
					lastAjaxToastAt = now;
					epToast('请求未送达，请检查网络连接', 'danger');
				} else if (xhr.status >= 500) {
					lastAjaxToastAt = now;
					epToast('服务器异常（' + xhr.status + '），请稍后重试', 'danger');
				}
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initInteraction);
	} else {
		initInteraction();
	}
}(window, document));

/* 行内动作分发：模板给元素加 data-ep-call="函数名"（参数按顺序放 data-ep-arg0、data-ep-arg1…）即可替代 javascript: 伪协议——参数是数据属性而不是代码，文件名 / 记录 ID 里出现引号也不会破坏属性或变成可执行内容。data-ep-post="url" 表示提交一个空表单（粘贴、重建属性等），data-ep-confirm 可先弹确认。 */
(function () {
	'use strict';

	document.addEventListener('click', function (ev) {
		var target = ev.target;
		var el = target && target.closest ? target.closest('[data-ep-call],[data-ep-post]') : null;

		if (!el) {
			return;
		}

		var ask = el.getAttribute('data-ep-confirm');

		if (ask && !window.confirm(ask)) {
			ev.preventDefault();
			return;
		}

		var url = el.getAttribute('data-ep-post');

		if (url) {
			ev.preventDefault();

			/* common.js 只在部分页面加载，没有 ep_post_go 时退回同文件的 epPost。 */
			if (typeof ep_post_go === 'function') {
				ep_post_go(url, {});
			} else if (typeof epPost === 'function') {
				epPost(url);
			}

			return;
		}

		var fn = window[el.getAttribute('data-ep-call')];

		if (typeof fn !== 'function') {
			return;
		}

		var args = [];

		for (var i = 0; el.hasAttribute('data-ep-arg' + i); i++) {
			args.push(el.getAttribute('data-ep-arg' + i));
		}

		ev.preventDefault();
		fn.apply(el, args);
	});

	/* 下拉选择：data-ep-change="函数名"，data-ep-arg* 按顺序在前，元素当前值作为最后一个参数。 */
	document.addEventListener('change', function (ev) {
		var el = ev.target && ev.target.closest ? ev.target.closest('[data-ep-change]') : null;

		if (!el) {
			return;
		}

		var fn = window[el.getAttribute('data-ep-change')];

		if (typeof fn !== 'function') {
			return;
		}

		var args = [];

		for (var i = 0; el.hasAttribute('data-ep-arg' + i); i++) {
			args.push(el.getAttribute('data-ep-arg' + i));
		}

		args.push(el.value);
		fn.apply(el, args);
	});

	/* 失焦校验：blur 不冒泡，用捕获阶段。data-ep-blur="函数名"，元素当前值作为最后一个参数。 */
	document.addEventListener('blur', function (ev) {
		var el = ev.target && ev.target.closest ? ev.target.closest('[data-ep-blur]') : null;

		if (!el) {
			return;
		}

		var fn = window[el.getAttribute('data-ep-blur')];

		if (typeof fn !== 'function') {
			return;
		}

		/* blur 期间用户可能正在提交表单：先让 DOM 完成失焦相关处理，避免
		 * 校验弹窗打断点击流程。 */
		var value = el.value;

		window.setTimeout(function () {
			fn.call(el, value);
		}, 0);
	}, true);

	/* 表单提交前的校验与确认：
	     data-ep-submit="函数名"  —— 返回 false 则中止提交（等价 onsubmit="return fn()"）；
	     data-ep-confirm="文案"   —— 先弹确认，通过后才真正提交。
	   csrf.js 重写了 prototype.submit，原生提交前会注入 _csrf，这里直接调用即可。 */
	document.addEventListener('submit', function (ev) {
		var form = ev.target;

		if (!form || form.nodeName !== 'FORM' || form.getAttribute('data-ep-confirmed')) {
			return;
		}

		var fnName = form.getAttribute('data-ep-submit');

		if (fnName) {
			var fn = window[fnName];

			if (typeof fn === 'function' && fn.call(form, form) === false) {
				ev.preventDefault();
				return;
			}
		}

		var ask = form.getAttribute('data-ep-confirm');

		if (!ask) {
			return;
		}

		ev.preventDefault();

		if (!window.confirm(ask)) {
			return;
		}

		form.setAttribute('data-ep-confirmed', '1');
		form.submit();
	}, true);
})();
