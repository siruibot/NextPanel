/*!
 * ep-chart.js — 轻量 SVG 折线图（替代 Highcharts，约 7KB）
 *
 * 只覆盖面板实际用到的两类图：
 *   1) 分类轴：流量 / 带宽的日、月汇总（categories + 多条 series）
 *   2) 实时轴：连接数 / 速率，每 5s 追加一个点（live + maxPoints）
 *
 * 设计取舍：不引入依赖、不做缩放/导出，仅保留网格、图例、悬停提示；
 * 所有文本用 textContent 写入，避免把服务端分类名当 HTML 解析。
 *
 * 渲染优化：
 *   - ResizeObserver 监听容器尺寸，不再只依赖 window.resize；
 *   - 悬停计算走 requestAnimationFrame 合帧，并用 offsetX 避免每次读取布局；
 *   - 每次 render 缓存主题色，避免网格/刻度循环里重复 getComputedStyle；
 *   - 渐变 id 使用递增序号，保证渲染结果确定可复现。
 */
(function (window, document) {
  'use strict';

  var PALETTE = ['#b8462a', '#5c6f5a', '#b98a3a', '#4a6478'];
  var chartSeq = 0;

  function cssColor(name, fallback) {
    try {
      var v = getComputedStyle(document.documentElement).getPropertyValue(name);
      return (v && v.trim()) || fallback;
    } catch (e) {
      return fallback;
    }
  }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }

  function svgEl(tag, attrs) {
    var n = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (var k in attrs) {
      if (Object.prototype.hasOwnProperty.call(attrs, k)) n.setAttribute(k, attrs[k]);
    }
    return n;
  }

  function niceMax(v) {
    if (!isFinite(v) || v <= 0) return 1;
    var exp = Math.floor(Math.log(v) / Math.LN10);
    var base = Math.pow(10, exp);
    var n = v / base;
    var step = n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10;
    return step * base;
  }

  function smoothPath(pts) {
    if (!pts.length) return '';
    if (pts.length < 3) {
      return 'M' + pts.map(function (p) { return p[0] + ',' + p[1]; }).join('L');
    }
    var d = 'M' + pts[0][0] + ',' + pts[0][1];
    for (var i = 0; i < pts.length - 1; i++) {
      var p0 = pts[i - 1] || pts[i];
      var p1 = pts[i];
      var p2 = pts[i + 1];
      var p3 = pts[i + 2] || p2;
      var c1x = p1[0] + (p2[0] - p0[0]) / 6;
      var c1y = p1[1] + (p2[1] - p0[1]) / 6;
      var c2x = p2[0] - (p3[0] - p1[0]) / 6;
      var c2y = p2[1] - (p3[1] - p1[1]) / 6;
      d += 'C' + c1x + ',' + c1y + ' ' + c2x + ',' + c2y + ' ' + p2[0] + ',' + p2[1];
    }
    return d;
  }

  function EpChart(target, options) {
    this.el = typeof target === 'string' ? document.querySelector(target) : target;
    if (!this.el) return;
    this.opts = options || {};
    this.uid = ++chartSeq;
    this.series = [];
    this.live = !!this.opts.live;
    var limit = Number(this.opts.maxPoints);
    this.maxPoints = Number.isSafeInteger(limit) && limit > 0 ? limit : 100;
    this.fmt = this.opts.valueFormatter || function (v) { return String(v); };
    this.colors = this.opts.colors || [
      cssColor('--color-brand', PALETTE[0]),
      PALETTE[1],
      PALETTE[2],
      PALETTE[3]
    ];
    this._resize = this._debounce(function () {
      if (!this.el) return;
      if (document.hidden || !this._visible) { this._dirty = true; return; }
      if (this.el.clientWidth !== this._width || this.el.clientHeight !== this._height) this.render();
    }, 120);
    this._onPage = function () {
      if (!document.hidden && this._visible && this._dirty) this.render();
    }.bind(this);
    document.addEventListener('visibilitychange', this._onPage);
    if (window.ResizeObserver) {
      /* 低负载：ResizeObserver 已覆盖容器尺寸变化，不再额外挂 window.resize 重复触发重绘。 */
      this._ro = new ResizeObserver(this._resize);
      this._ro.observe(this.el);
    } else {
      window.addEventListener('resize', this._resize, { passive: true });
    }
    this._visible = true;
    this._dirty = false;
    if (window.IntersectionObserver) {
      this._io = new IntersectionObserver(this._onVisibility.bind(this), { threshold: 0 });
      this._io.observe(this.el);
    }

    var list = this.opts.series || [];
    for (var i = 0; i < list.length; i++) {
      var s = list[i];
      this.series.push({
        name: s.name || ('系列 ' + (i + 1)),
        data: Array.isArray(s.data) ? s.data.slice(this.live ? -this.maxPoints : 0) : []
      });
    }
    this.render();
  }

  EpChart.prototype._debounce = function (fn, wait) {
    var self = this;
    return function () {
      if (!self.el) return;
      clearTimeout(self._timer);
      self._timer = setTimeout(function () { fn.call(self); }, wait);
    };
  };

  EpChart.prototype.addPoint = function (y, x) {
    if (!this.series.length) return;
    var s = this.series[0];
    s.data.push({ x: x == null ? Date.now() : x, y: Number(y) || 0 });
    if (s.data.length > this.maxPoints) s.data.splice(0, s.data.length - this.maxPoints);
    this.render();
  };

  EpChart.prototype._onVisibility = function (entries) {
    var visible = !!(entries && entries[0] && entries[0].isIntersecting);
    this._visible = visible;
    if (visible && this._dirty) {
      this._dirty = false;
      this.render();
    }
  };

  EpChart.prototype.render = function () {
    var box = this.el;
    if (!box) return;
    // 离屏时不重建 SVG：仅记录脏标记，等滚回视口后由 IntersectionObserver 补绘
    if (document.hidden || this._visible === false) {
      this._dirty = true;
      return;
    }
    this._dirty = false;
    this._width = box.clientWidth;
    this._height = box.clientHeight;
    var width = Math.max(this._width || 0, 320);
    var totalHeight = Math.max(this._height || 0, 220);
    var height = Math.max(totalHeight - 34, 180);
    var pad = { l: 58, r: 14, t: 14, b: 30 };
    var innerW = Math.max(width - pad.l - pad.r, 10);
    var innerH = Math.max(height - pad.t - pad.b, 10);

    /* 一次读取主题色，供网格/刻度/悬停复用，避免循环内重复计算样式 */
    var borderColor = cssColor('--color-border', '#e3d8c6');
    var mutedColor = cssColor('--color-font-muted', '#8a8176');
    var hoverColor = cssColor('--color-border-hover', '#b9a88f');

    box.textContent = '';
    var shell = el('div', 'ep-chart-shell');
    var head = el('div', 'ep-chart-head');
    if (this.opts.title) head.appendChild(el('div', 'ep-chart-title', this.opts.title));
    var legend = el('div', 'ep-chart-legend');
    this.series.forEach(function (s, i) {
      var item = el('span', 'ep-chart-legend-item');
      var dot = el('i');
      dot.style.background = this.colors[i % this.colors.length];
      item.appendChild(dot);
      item.appendChild(document.createTextNode(s.name));
      legend.appendChild(item);
    }, this);
    head.appendChild(legend);
    shell.appendChild(head);
    box.appendChild(shell);

    var stage = el('div', 'ep-chart-stage');
    stage.style.height = height + 'px';
    shell.appendChild(stage);

    var svg = svgEl('svg', {
      width: '100%', height: '100%', viewBox: '0 0 ' + width + ' ' + height,
      role: 'img', 'aria-label': this.opts.title || '图表'
    });
    svg.style.display = 'block';
    stage.appendChild(svg);

    // 归一化数据：分类轴为数字数组，实时轴为 {x,y}
    var self = this;
    var rows = this.series.map(function (s) {
      return s.data.map(function (p) {
        return self.live ? { x: p.x, y: Number(p.y) || 0 } : { x: null, y: Number(p) || 0 };
      });
    });
    var count = this.live
      ? rows.reduce(function (m, r) { return Math.max(m, r.length); }, 0)
      : (this.opts.categories || []).length || rows.reduce(function (m, r) { return Math.max(m, r.length); }, 0);
    // 无任何数据时不画空白坐标系（容易被误认为加载失败），给出明确空态
    if (count === 0) {
      stage.appendChild(el('div', 'ep-chart-empty', '暂无数据'));
      return;
    }
    var maxY = 1;
    rows.forEach(function (r) {
      r.forEach(function (p) { if (p.y > maxY) maxY = p.y; });
    });
    maxY = niceMax(maxY);

    var xAt = function (i) {
      if (count <= 1) return pad.l;
      return pad.l + (innerW * i) / (count - 1);
    };
    var yAt = function (v) {
      return pad.t + innerH - (innerH * v) / maxY;
    };

    // 网格 + Y 轴刻度
    for (var g = 0; g <= 4; g++) {
      var val = (maxY * g) / 4;
      var y = yAt(val);
      svg.appendChild(svgEl('line', {
        x1: pad.l, y1: y, x2: pad.l + innerW, y2: y,
        stroke: borderColor, 'stroke-width': 1,
        'stroke-dasharray': g === 0 ? '0' : '3 5'
      }));
      var label = svgEl('text', {
        x: pad.l - 10, y: y + 4, 'text-anchor': 'end',
        fill: mutedColor, 'font-size': '10.5',
        'font-family': 'inherit'
      });
      label.textContent = this.fmt(val, true);
      svg.appendChild(label);
    }

    // X 轴标签
    var cats = this.opts.categories || [];
    var ticks = Math.min(6, Math.max(2, Math.floor(innerW / 110)));
    for (var t = 0; t < ticks; t++) {
      var idx = count <= 1 ? 0 : Math.round((count - 1) * t / (ticks - 1));
      var text = '';
      if (this.live && rows[0] && rows[0][idx]) {
        var d = new Date(rows[0][idx].x);
        text = ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
      } else {
        text = cats[idx] != null ? String(cats[idx]) : '';
      }
      if (!text) continue;
      var xl = svgEl('text', {
        x: xAt(idx), y: height - 8, 'text-anchor': 'middle',
        fill: mutedColor, 'font-size': '10.5',
        'font-family': 'inherit'
      });
      xl.textContent = text;
      svg.appendChild(xl);
    }

    // 折线 / 面积
    rows.forEach(function (r, si) {
      if (!r.length) return;
      var color = self.colors[si % self.colors.length];
      var pts = r.map(function (p, i) { return [xAt(i), yAt(p.y)]; });
      var line = smoothPath(pts);

      if (si === 0) {
        var area = line + 'L' + pts[pts.length - 1][0] + ',' + (pad.t + innerH) +
          'L' + pts[0][0] + ',' + (pad.t + innerH) + 'Z';
        var gradId = 'epArea' + self.uid + '_0';
        var defs = svgEl('defs');
        var grad = svgEl('linearGradient', { id: gradId, x1: '0', y1: '0', x2: '0', y2: '1' });
        grad.appendChild(svgEl('stop', { offset: '0%', 'stop-color': color, 'stop-opacity': '.20' }));
        grad.appendChild(svgEl('stop', { offset: '100%', 'stop-color': color, 'stop-opacity': '0' }));
        defs.appendChild(grad);
        svg.appendChild(defs);
        svg.appendChild(svgEl('path', { d: area, fill: 'url(#' + gradId + ')', stroke: 'none' }));
      }

      svg.appendChild(svgEl('path', {
        d: line, fill: 'none', stroke: color, 'stroke-width': 2,
        'stroke-linecap': 'round', 'stroke-linejoin': 'round',
        'vector-effect': 'non-scaling-stroke'
      }));

      // 仅一个数据点时折线只有 moveto，看不到任何内容；补一个圆点表示该值
      if (pts.length === 1) {
        svg.appendChild(svgEl('circle', {
          cx: pts[0][0], cy: pts[0][1], r: 3, fill: color
        }));
      }
    });

    // 悬停：最近点 + 十字线（rAF 合帧，offsetX 避免每次读取 getBoundingClientRect）
    var tip = el('div', 'ep-chart-tip');
    tip.style.display = 'none';
    stage.appendChild(tip);
    var hoverLine = svgEl('line', {
      y1: pad.t, y2: pad.t + innerH, stroke: hoverColor,
      'stroke-width': 1, 'stroke-dasharray': '3 4', opacity: 0
    });
    svg.appendChild(hoverLine);

    var self2 = this;
    var tipRaf = 0;
    var tipPx = 0;
    var tipActive = false;

    function paintTip() {
      tipRaf = 0;
      if (!tipActive || count < 1) return;
      var px = tipPx;
      var ratio = (px - pad.l) / Math.max(innerW, 1);
      var idx2 = Math.max(0, Math.min(count - 1, Math.round(ratio * (count - 1))));
      hoverLine.setAttribute('x1', xAt(idx2));
      hoverLine.setAttribute('x2', xAt(idx2));
      hoverLine.setAttribute('opacity', '1');

      var lines = [];
      var title = '';
      if (self2.live && rows[0] && rows[0][idx2]) {
        var dd = new Date(rows[0][idx2].x);
        title = dd.getFullYear() + '-' + ('0' + (dd.getMonth() + 1)).slice(-2) + '-' +
          ('0' + dd.getDate()).slice(-2) + ' ' + ('0' + dd.getHours()).slice(-2) + ':' +
          ('0' + dd.getMinutes()).slice(-2) + ':' + ('0' + dd.getSeconds()).slice(-2);
      } else {
        title = cats[idx2] != null ? String(cats[idx2]) : '';
      }
      if (title) lines.push(title);
      rows.forEach(function (r, i) {
        if (r[idx2]) lines.push(self2.series[i].name + '  ' + self2.fmt(r[idx2].y));
      });
      tip.textContent = '';
      lines.forEach(function (lineText, i) {
        tip.appendChild(el('div', i === 0 ? 'tip-title' : 'tip-row', lineText));
      });
      tip.style.display = 'block';
      var tipWidth = tip.offsetWidth || 150;
      var left = Math.max(8, Math.min(px + 12, width - tipWidth - 8));
      tip.style.left = left + 'px';
      tip.style.top = '10px';
    }

    function onMove(ev) {
      if (count < 1) return;
      tipPx = typeof ev.offsetX === 'number'
        ? ev.offsetX
        : (ev.clientX - stage.getBoundingClientRect().left);
      tipActive = true;
      if (tipRaf) return;
      tipRaf = window.requestAnimationFrame
        ? window.requestAnimationFrame(paintTip)
        : window.setTimeout(paintTip, 16);
    }

    function onLeave() {
      tipActive = false;
      hoverLine.setAttribute('opacity', '0');
      tip.style.display = 'none';
    }

    if (window.PointerEvent) {
      stage.addEventListener('pointermove', onMove, { passive: true });
      stage.addEventListener('pointerleave', onLeave);
    } else {
      stage.addEventListener('mousemove', onMove);
      stage.addEventListener('mouseleave', onLeave);
    }
  };

  EpChart.prototype.destroy = function () {
    window.removeEventListener('resize', this._resize);
    if (this._ro) {
      this._ro.disconnect();
      this._ro = null;
    }
    if (this._io) {
      this._io.disconnect();
      this._io = null;
    }
    clearTimeout(this._timer);
    document.removeEventListener('visibilitychange', this._onPage);
    if (this.el) this.el.textContent = '';
    this.el = null;
  };

  window.EpChart = EpChart;
})(window, document);
