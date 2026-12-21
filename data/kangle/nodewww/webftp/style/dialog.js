/*!
 * NextPanel 弹层（dialog.js）
 *
 * 替代 artDialog 4.1.7（2011 年、IE6 时代实现、依赖 jQuery 与 filter/expression
 * 补丁）。改为原生 <dialog>：顶层渲染（不受父级 overflow / z-index 影响）、
 * 模态焦点圈定、Esc 关闭都由浏览器保证，不再自绘遮罩与拖拽层。
 *
 * 保留既有调用契约（模板与业务脚本共 60 余处）：
 *   art.dialog({id,title,content,icon,time,lock,esc,show,width,height,left,top})
 *   .content(html) / .title(text) / .time(sec) / .show(bool) / .position(l,t) / .close()
 * 内容容器为 .epdlg-content，关闭按钮为 .epdlg-close。
 *
 * lock:true 走 showModal()（带遮罩、背景不可交互）；未设 lock 时走 show()，
 * 行为与原 artDialog 默认（非模态、可同时操作页面）一致。
 */
(function (global, doc) {
	'use strict';

	var ICONS = {
		'face-smile': '<circle cx="12" cy="12" r="9"/><path d="M8.6 14.4c1.7 1.5 5.1 1.5 6.8 0"/><path d="M9.2 9.6h.01M14.8 9.6h.01"/>',
		'succeed': '<circle cx="12" cy="12" r="9"/><path d="m8.4 12.3 2.5 2.4 4.7-5"/>',
		'error': '<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6M15 9l-6 6"/>',
		'warning': '<path d="M12 3.7 21 19H3z"/><path d="M12 9.6v4.1"/><path d="M12 16.6h.01"/>',
		'question': '<circle cx="12" cy="12" r="9"/><path d="M9.7 9.5a2.4 2.4 0 1 1 3.4 2.2c-.8.4-1.1 1-1.1 1.8"/><path d="M12 16.6h.01"/>'
	};

	var seq = 0;
	var dialogs = {};

	function px(value) {
		return typeof value === 'number' ? value + 'px' : String(value);
	}

	function Dialog(cfg) {
		var self = this;

		this.id = cfg.id ? String(cfg.id) : 'epdlg' + (++seq);
		this.esc = cfg.esc !== false;
		this.modal = !!cfg.lock;
		this.timer = null;

		this.el = doc.createElement('dialog');
		this.el.className = 'epdlg' + (this.modal ? ' epdlg-modal' : '');
		this.anchor = null;
		this.anchorHandler = null;
		this._returnFocus = null;
		this.el.innerHTML =
			'<div class="epdlg-bar">' +
				'<span class="epdlg-icon" hidden></span>' +
				'<span class="epdlg-title"></span>' +
				'<button type="button" class="epdlg-close" aria-label="关闭">' +
					'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" ' +
					'stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>' +
				'</button>' +
			'</div>' +
			'<div class="epdlg-body"><div class="epdlg-content"></div></div>';

		this.iconEl = this.el.querySelector('.epdlg-icon');
		this.titleEl = this.el.querySelector('.epdlg-title');
		this.bodyEl = this.el.querySelector('.epdlg-body');
		this.contentEl = this.el.querySelector('.epdlg-content');
		/* 标题与弹层关联，读屏器进入弹层即可播报标题；标题为空时回退 aria-label。 */
		this.titleId = this.id + '-title';
		this.titleEl.id = this.titleId;
		this.el.setAttribute('aria-labelledby', this.titleId);

		this.el.querySelector('.epdlg-close').addEventListener('click', function () {
			self.close();
		});
		/* 模态弹层按 Esc 触发 cancel；非模态不触发，两条路径都要照顾 */
		this.el.addEventListener('cancel', function (event) {
			if (!self.esc) {
				event.preventDefault();
			}
		});
		this.el.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && self.esc) {
				self.close();
			}
		});
		/* close 事件在 el.close() 之后异步派发，统一在这里回收节点 */
		this.el.addEventListener('close', function () {
			self.destroy();
		});

		(doc.body || doc.documentElement).appendChild(this.el);

		this.title(cfg.title === undefined ? '消息' : cfg.title);
		this.icon(cfg.icon);
		this.content(cfg.content);

		if (cfg.width && cfg.width !== 'auto') {
			this.el.style.width = px(cfg.width);
		}
		if (cfg.height && cfg.height !== 'auto') {
			this.bodyEl.style.height = px(cfg.height);
		}
	}

	Dialog.prototype.title = function (text) {
		if (text === undefined) {
			return this.titleEl.textContent;
		}

		this.titleEl.textContent = text === null || text === '' ? '' : String(text);
		/* 标题留空时只收起文字，关闭按钮仍需可见 */
		this.titleEl.hidden = this.titleEl.textContent === '';
		if (this.titleEl.hidden) {
			this.el.removeAttribute('aria-labelledby');
			this.el.setAttribute('aria-label', '消息');
		} else {
			this.el.removeAttribute('aria-label');
			this.el.setAttribute('aria-labelledby', this.titleId);
		}

		return this;
	};

	Dialog.prototype.icon = function (name) {
		if (name === undefined) {
			return this.iconEl.getAttribute('data-kind') || '';
		}

		if (!name || !ICONS[name]) {
			this.iconEl.hidden = true;
			this.iconEl.innerHTML = '';
			this.iconEl.removeAttribute('data-kind');

			return this;
		}

		this.iconEl.hidden = false;
		this.iconEl.setAttribute('data-kind', name);
		this.iconEl.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
			'stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
			ICONS[name] + '</svg>';

		return this;
	};

	/* 唯一把字符串当 HTML 解析的入口，供受信任模板显式调用。
	   用 <template> 惰性解析 + 深度清理：去掉 script/style/link/iframe 等危险元素、
	   所有 on* 事件属性与 javascript:/data:text/html 协议，最后克隆进弹层。 */
	function sanitizeHtml(markup) {
		var s = String(markup == null ? '' : markup);
		var tpl = doc.createElement('template');
		tpl.innerHTML = s;

		function walk(node) {
			var child = node.firstChild;
			while (child) {
				if (child.nodeType === 1) {
					var tag = String(child.tagName || '').toLowerCase();
					if (tag === 'script' || tag === 'style' || tag === 'iframe' || tag === 'object'
						|| tag === 'embed' || tag === 'link' || tag === 'meta' || tag === 'base') {
						var next = child.nextSibling;
						child.parentNode && child.parentNode.removeChild(child);
						child = next;
						continue;
					}
					var attrs = child.attributes;
					for (var i = attrs.length - 1; i >= 0; i--) {
						var name = String(attrs[i].name || '').toLowerCase();
						var value = String(attrs[i].value || '');
						if (name.indexOf('on') === 0
							|| /^\s*(?:javascript|vbscript|data\s*:\s*text\/html)\s*:/i.test(value)) {
							child.removeAttribute(attrs[i].name);
						}
					}
					walk(child);
				}
				child = child.nextSibling;
			}
		}
		walk(tpl.content);
		return tpl.content;
	}

	Dialog.prototype.content = function (html) {
		if (html === undefined) {
			return this.contentEl.innerHTML;
		}

		if (html && (html.nodeType === 1 || html.nodeType === 11)) {
			/* DOM 节点/片段：调用方自行构造，直接挂载。 */
			this.contentEl.textContent = '';
			this.contentEl.appendChild(html);
		} else if (html !== null && html !== undefined && String(html) !== '') {
			/* 字符串按 HTML 展示：保留既有 `.content('<b>…</b>')` 契约，
			   但经 <template> 惰性解析并清理脚本/事件/危险协议，避免 XSS。
			   纯文本场景请用 .text()。 */
			try {
				this.contentEl.textContent = '';
				this.contentEl.appendChild(doc.importNode(sanitizeHtml(html), true));
			} catch (e) {
				this.contentEl.textContent = String(html);
			}
		} else {
			this.contentEl.textContent = '';
		}

		/* 内容变化会改变尺寸，跟随锚点的弹层需要重新贴合 */
		if (this.anchor) {
			this.place();
		}

		return this;
	};

	/* 显式 HTML 入口（同 content 的字符串分支）。 */
	Dialog.prototype.html = function (html) {
		return this.content(html);
	};

	/* 纯文本入口：强制 textContent，彻底不解析标记。 */
	Dialog.prototype.text = function (text) {
		if (text === undefined) {
			return this.contentEl.textContent;
		}
		this.contentEl.textContent = text === null || text === undefined ? '' : String(text);
		if (this.anchor) {
			this.place();
		}
		return this;
	};

	Dialog.prototype.time = function (seconds) {
		var self = this;

		if (this.timer) {
			clearTimeout(this.timer);
			this.timer = null;
		}

		if (seconds > 0) {
			this.timer = setTimeout(function () {
				self.close();
			}, seconds * 1000);
		}

		return this;
	};

	Dialog.prototype.position = function (left, top) {
		if (left !== undefined && left !== null && left !== '') {
			/* 百分比左侧沿用「水平居中于该比例」的语义 */
			var byPercent = typeof left === 'string' && left.indexOf('%') > -1;
			this.el.style.left = px(left);
			this.el.style.transform = byPercent ? 'translateX(-50%)' : 'none';
			if (this.anchor) {
				this.follow(null);
			}
		}
		if (top !== undefined && top !== null && top !== '') {
			this.el.style.top = px(top);
			if (this.anchor) {
				this.follow(null);
			}
		}

		return this;
	};

	/* 合帧定位：滚动/尺寸事件可能一帧内触发多次，合并到下一个动画帧再读
	   锚点矩形，避免每个事件都触发布局读取与定位写入。 */
	Dialog.prototype.schedulePlace = function () {
		var self = this;

		if (this._placeFrame) {
			return;
		}

		var raf = window.requestAnimationFrame || function (fn) {
			return window.setTimeout(fn, 16);
		};
		this._placeFrame = raf(function () {
			self._placeFrame = 0;
			self.place();
		});
	};

	/* 贴合锚点元素：旧 artDialog 的 .follow() 在快捷操作里用于把弹层挂在按钮下方。
	   原生 dialog 没有这个概念，这里按锚点矩形计算并夹取到视口内，
	   窗口尺寸变化或页面滚动时重新贴合。 */
	Dialog.prototype.follow = function (selector) {
		var self = this;

		if (selector === undefined) {
			return this.anchor || '';
		}

		if (this.anchorHandler) {
			window.removeEventListener('resize', this.anchorHandler);
			window.removeEventListener('scroll', this.anchorHandler, true);
			this.anchorHandler = null;
		}

		this.anchor = selector || null;

		if (!this.anchor) {
			return this;
		}

		this.anchorHandler = function () {
			self.schedulePlace();
		};
		window.addEventListener('resize', this.anchorHandler, { passive: true });
		window.addEventListener('scroll', this.anchorHandler, { passive: true, capture: true });

		return this.place();
	};

	Dialog.prototype.place = function () {
		var target = this.anchor
			? (typeof this.anchor === 'string' ? doc.querySelector(this.anchor) : this.anchor)
			: null;

		if (!target || !target.getBoundingClientRect) {
			return this;
		}

		var rect = target.getBoundingClientRect();
		var vw = doc.documentElement.clientWidth || window.innerWidth;
		var vh = doc.documentElement.clientHeight || window.innerHeight;
		var gap = 8;
		var width = this.el.offsetWidth || 260;
		var height = this.el.offsetHeight;

		var left = rect.left + (rect.width - width) / 2;
		left = Math.max(12, Math.min(left, vw - width - 12));

		var top = rect.bottom + gap;
		if (height && top + height > vh - 12) {
			var above = rect.top - gap - height;
			top = above >= 12 ? above : Math.max(12, vh - height - 12);
		}

		this.el.style.left = left + 'px';
		this.el.style.top = top + 'px';
		this.el.style.transform = 'none';

		return this;
	};

	Dialog.prototype.show = function (flag) {
		if (flag === false) {
			if (this.el.open) {
				this.el.close();
			}

			return this;
		}

		if (!this.el.open) {
			/* 记录打开前的焦点元素，关闭/销毁后归还，键盘与读屏用户不丢操作位置。 */
			var opener = doc.activeElement;

			if (opener && opener !== doc.body && opener !== doc.documentElement && opener !== this.el) {
				this._returnFocus = opener;
			}

			if (this.modal && typeof this.el.showModal === 'function') {
				/* 模态弹层打开时锁住底层页面滚动，避免滚轮/触摸穿透到背景。
				   showModal 在弹层已在顶层/浏览器受限环境可能抛错，失败时
				   必须撤回滚动锁，否则页面永久无法滚动。 */
				doc.documentElement.classList.add('ep-dialog-open');

				try {
					this.el.showModal();
				} catch (e) {
					doc.documentElement.classList.remove('ep-dialog-open');

					if (typeof this.el.show === 'function') {
						this.el.show();
					}
				}
			} else {
				this.el.show();
			}
			this.focus();
			/* 打开后尺寸才可测量，跟随锚点的弹层此时再定位一次 */
			if (this.anchor) {
				this.place();
			}
		}

		return this;
	};

	Dialog.prototype.focus = function () {
		var target = this.contentEl.querySelector(
			'input:not([type=hidden]):not([disabled]),select,textarea,button,a[href]'
		) || this.el.querySelector('.epdlg-close');

		if (target) {
			try {
				target.focus();
			} catch (e) {
				/* 隐藏或不可聚焦元素：保持默认焦点即可 */
			}
		}

		return this;
	};

	Dialog.prototype.close = function () {
		if (this.timer) {
			clearTimeout(this.timer);
			this.timer = null;
		}

		if (this.el.open) {
			this.el.close();
		} else {
			this.destroy();
		}

		return this;
	};

	Dialog.prototype.destroy = function () {
		var returnFocus = this._returnFocus;
		var active = doc.activeElement;
		var canRestore = !active || active === doc.body || active === doc.documentElement || this.el.contains(active);
		this._returnFocus = null;

		if (this.anchorHandler) {
			window.removeEventListener('resize', this.anchorHandler);
			window.removeEventListener('scroll', this.anchorHandler, true);
			this.anchorHandler = null;
		}
		if (this._placeFrame) {
			var cancelFrame = window.cancelAnimationFrame || window.clearTimeout;
			cancelFrame(this._placeFrame);
			this._placeFrame = 0;
		}
		if (this.el.parentNode) {
			this.el.parentNode.removeChild(this.el);
		}
		if (this.modal) {
			/* 其它模态弹层仍在时保留滚动锁，全部关闭后恢复页面滚动。 */
			if (!doc.querySelector('dialog.epdlg.epdlg-modal[open]')) {
				doc.documentElement.classList.remove('ep-dialog-open');
			}
		}
		if (dialogs[this.id] === this) {
			delete dialogs[this.id];
		}
		if (canRestore && returnFocus && typeof returnFocus.focus === 'function'
			&& doc.documentElement.contains(returnFocus)) {
			try {
				returnFocus.focus({ preventScroll: true });
			} catch (e) {
				try {
					returnFocus.focus();
				} catch (e2) {
					/* 不可聚焦元素：保持当前焦点 */
				}
			}
		}
	};

	function dialog(cfg) {
		var instance;

		if (typeof cfg === 'string' || (cfg && cfg.nodeType === 1)) {
			cfg = { content: cfg };
		}
		cfg = cfg || {};

		instance = cfg.id ? dialogs[String(cfg.id)] : null;

		/* 同 id 再次调用：更新内容并重新聚焦，而不是叠出第二个弹层 */
		if (instance) {
			/* 上一次可能挂在某个按钮下方，新一次调用默认回到居中定位，
			   需要贴合锚点的调用方会在之后重新 .follow() */
			instance.follow(null);
			if (cfg.title !== undefined) {
				instance.title(cfg.title);
			}
			if (cfg.icon !== undefined) {
				instance.icon(cfg.icon);
			}
			if (cfg.content !== undefined) {
				instance.content(cfg.content);
			}
			instance.esc = cfg.esc !== false;
			instance.time(cfg.time);
			instance.position(cfg.left, cfg.top);
			instance.show(cfg.show);

			return instance;
		}

		instance = new Dialog(cfg);
		dialogs[instance.id] = instance;
		instance.position(
			cfg.left === undefined ? '50%' : cfg.left,
			cfg.top === undefined ? '38.2%' : cfg.top
		);
		instance.time(cfg.time);
		instance.show(cfg.show);

		return instance;
	}

	dialog.get = function (id) {
		return dialogs[String(id)];
	};

	dialog.list = dialogs;

	global.art = global.art || {};
	global.art.dialog = dialog;
	/* 旧模板里还有少量 artDialog(...) 直接调用写法，保留同名入口 */
	global.artDialog = dialog;
})(window, document);
