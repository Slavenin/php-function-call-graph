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
