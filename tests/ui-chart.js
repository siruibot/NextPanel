'use strict';
const assert = require('assert').strict;
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync(require.resolve('../data/kangle/nodewww/webftp/style/js/ep-chart.js'), 'utf8');

function fixture(observe, maxPoints = 2, data = [], live = true) {
  const listeners = new Map();
  const timers = new Set();
  const events = {
    addEventListener(type, fn) { listeners.set(type, fn); },
    removeEventListener(type, fn) { if (listeners.get(type) === fn) listeners.delete(type); }
  };
  const element = () => ({ style: {}, appendChild() {}, setAttribute() {}, addEventListener() {} });
  const box = { clientWidth: 640, clientHeight: 300, renders: 0, appendChild() { this.renders++; } };
  const document = { ...events, querySelector: () => box, createElement: element,
    createElementNS: element, createTextNode: element };
  const window = { ...events, document, getComputedStyle: () => ({ getPropertyValue: () => '' }),
    setTimeout(fn) { timers.add(fn); return fn; }, clearTimeout(fn) { timers.delete(fn); } };
  window.window = window;
  if (observe) {
    window.ResizeObserver = class {
      constructor(fn) { listeners.set('resize', fn); }
      observe() {}
      disconnect() { listeners.delete('resize'); }
    };
    window.IntersectionObserver = class {
      constructor(fn) { listeners.set('intersection', fn); }
      observe() {}
      disconnect() { listeners.delete('intersection'); }
    };
  }
  vm.runInNewContext(source, window);
  const chart = new window.EpChart('#chart', { live, maxPoints, series: [{ data }] });
  return { box, chart, document, listeners, timers,
    resize() { listeners.get('resize')(); },
    flush() { for (const fn of timers) fn(); timers.clear(); },
    show() { document.hidden = false; listeners.get('visibilitychange')?.(); }
  };
}

const history = Array.from({length: 10000}, (_, x) => ({x, y: x}));
const liveChart = fixture(true, '2', history).chart;
assert.equal(liveChart.series[0].data.length, 2);
assert.equal(liveChart.series[0].data[0].y, 9998);
liveChart.addPoint(5, 0);
assert.equal(liveChart.series[0].data[1].x, 0);
assert.equal(history.length, 10000);
assert.equal(fixture(false, 2, history.slice(0, 10), false).chart.series[0].data.length, 10);
for (const invalid of [-1, 0, 0.5, Infinity, 'bad']) {
  assert.equal(fixture(false, invalid).chart.maxPoints, 100);
}

for (const observe of [true, false]) {
  const { box, chart, document, listeners, timers, resize, flush, show } = fixture(observe);
  assert.equal(box.renders, 1);
  resize(); flush();
  assert.equal(box.renders, 1, '初始或同尺寸通知不应重绘');
  box.clientWidth += 10;
  resize(); resize(); flush();
  assert.equal(box.renders, 2);
  document.hidden = true;
  box.clientHeight += 10;
  resize(); flush();
  chart.addPoint(1); chart.addPoint(2); chart.addPoint(3);
  assert.equal(box.renders, 2, '隐藏页只更新数据');
  assert.deepEqual(Array.from(chart.series[0].data, p => p.y), [2, 3]);
  if (observe) listeners.get('intersection')([{ isIntersecting: false }]);
  show();
  if (observe) {
    assert.equal(box.renders, 2, '恢复页面时仍离屏');
    listeners.get('intersection')([{ isIntersecting: true }]);
  }
  assert.equal(box.renders, 3);
  chart.addPoint(4);
  assert.equal(box.renders, 4, '同尺寸数据变更需要重绘');
  box.clientHeight += 10;
  resize();
  chart.destroy();
  assert.equal(timers.size, 0);
  assert.equal(listeners.size, 0);
  chart.render();
  assert.equal(box.renders, 4, '销毁后不能重新挂载');
}
