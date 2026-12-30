const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const template = fs.readFileSync(__dirname + '/../src/Output/Html3dRenderer.php', 'utf8');
const timers = new Map();
let sequence = 0;
const context = {
  setTimeout(handler) {
    const timer = ++sequence;
    timers.set(timer, () => {
      timers.delete(timer);
      handler();
    });
    return timer;
  },
  clearTimeout(timer) {
    timers.delete(timer);
  },
};
vm.runInNewContext(template.slice(template.indexOf('function sourceNavigation('), template.indexOf('function renderGraph(')), context);

const explorer = fs.readFileSync(__dirname + '/../public/explorer.js', 'utf8');
function grouping(connected) {
  const document = new EventTarget();
  const elements = {
    groupClasses: {checked: false},
    grouping: {},
    'lock-toggle': {querySelector: () => ({}), setAttribute() {}},
  };
  const parent = {};
  const $ = id => elements[id];
  vm.runInNewContext(explorer.slice(explorer.indexOf('window.pcgInitLock ='), explorer.indexOf('async function request(')),
    {window: parent, $, frame: {contentDocument: document}, Event});
  const connect = () => {
    parent.pcgOpenSource = () => {};
    parent.pcgInitLock(false, () => {});
  };
  if (connected) connect();
  Object.assign(context, {window: {parent}, document, $});
  const draws = [];
  context.initGrouping(() => draws.push(elements.groupClasses.checked));
  return {elements, draws, connect};
}

const ide = grouping(true);
assert.equal(ide.elements.groupClasses.checked, true);
assert.deepEqual(ide.draws, [], 'The first IDE draw already uses class grouping');
ide.elements.groupClasses.checked = false;
ide.elements.grouping.onchange();
assert.deepEqual(ide.draws, [false], 'Manual grouping remains available');

const late = grouping(false);
assert.equal(late.elements.groupClasses.checked, false, 'The browser keeps method view');
late.connect();
late.connect();
assert.deepEqual(late.draws, [true], 'Late bridge attachment redraws only once');

const manual = grouping(false);
manual.elements.grouping.onchange();
manual.connect();
assert.deepEqual(manual.draws, [false], 'Late bridge attachment respects manual selection');

const node = { kind: 'method', id: 'App\\Task::run', file: 'src/Task.php', line: 42 };
const queue = { kind: 'route', id: 'queue', file: 'src/Task.php', line: 42 };
const selected = [];
const opened = [];
const click = context.nodeClicks(item => selected.push(item.id), () => (...args) => opened.push(args));

click(node);
assert.deepEqual(selected, []);
assert.deepEqual(opened, []);
click(node);
assert.deepEqual(opened, [[node.file, node.line, node.id]]);
assert.deepEqual(selected, []);
assert.equal(timers.size, 0);

click(node);
for (const trigger of timers.values()) trigger();
assert.deepEqual(selected, [node.id]);
assert.equal(opened.length, 1);

click(queue);
assert.deepEqual(selected, [node.id, queue.id]);
assert.equal(opened.length, 1);
assert.equal(timers.size, 0);

const standalone = context.nodeClicks(item => selected.push(item.id), () => null);
standalone(node);
assert.deepEqual(selected, [node.id, queue.id, node.id]);
assert.equal(timers.size, 0);
