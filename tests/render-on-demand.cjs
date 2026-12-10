const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const template = fs.readFileSync(__dirname + '/../src/Output/Html3dRenderer.php', 'utf8');
const document = {
  hidden: true,
  addEventListener(event, callback) {
    this[event] = callback;
  },
};
let now = 0;
const timers = new Map();
const frames = [];
const context = {
  document,
  performance: { now: () => now },
  setTimeout(callback, delay) {
    timers.set(callback, now + delay);
    return callback;
  },
  clearTimeout(callback) {
    timers.delete(callback);
  },
};
vm.runInNewContext(template.slice(template.indexOf('function renderOnDemand('), template.indexOf('function renderGraph(')), context);

const wake = context.renderOnDemand(() => {
  frames.push(now);
  // Graph layout callbacks can request another frame while rendering.
  if (frames.length === 1) wake();
});

function advance(target) {
  while (timers.size) {
    assert.equal(timers.size, 1, 'At most one frame may be pending');
    const [[callback, time]] = timers;
    if (time > target) break;
    now = time;
    timers.delete(callback);
    callback();
  }
  now = target;
}

wake();
advance(500);
assert.deepEqual(frames, [], 'Interaction cannot wake up a hidden document');

document.hidden = false;
document.visibilitychange();
for (let time = 500; time < 1500; time += 5) {
  advance(time);
  wake();
}
assert.ok(frames.length >= 25 && frames.length <= 30, 'Sustained interaction renders at up to 30 FPS');
assert.ok(frames.slice(1).every((time, i) => time - frames[i] >= 1000 / 30), 'Frame cap holds under repeated input');

advance(1700);
const count = frames.length;
advance(3000);
assert.equal(timers.size, 0);
assert.equal(frames.length, count, 'The renderer stops after 200 ms of inactivity');

wake();
advance(3010);
assert.equal(frames.length, count + 1, 'The first interaction after idle resumes rendering promptly');
document.hidden = true;
document.visibilitychange();
assert.equal(timers.size, 0, 'Hiding cancels pending frames immediately');
advance(3400);
assert.equal(frames.length, count + 1);

document.hidden = false;
document.visibilitychange();
advance(3410);
assert.equal(frames.length, count + 2, 'Showing the document refreshes the graph');

advance(3700);
const beforeStall = frames.length;
wake();
const [pendingFrame] = timers.keys();
timers.delete(pendingFrame);
now += 300;
pendingFrame();
assert.equal(frames.length, beforeStall + 1, 'A delayed invalidation still draws its final frame');
assert.equal(timers.size, 0, 'A delayed frame cannot restart idle rendering');
