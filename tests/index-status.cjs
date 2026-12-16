const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

const source = fs.readFileSync(__dirname + "/../public/explorer.js", "utf8");

function explorer() {
  const elements = new Map();
  const timers = new Map();
  const events = {};
  const requests = [];
  let initCalls = 0;
  let reloadCalls = 0;
  let sequence = 0;
  const element = id => {
    if (!elements.has(id)) elements.set(id, {
      hidden: true, textContent: "", classList: {toggle() {}},
      addEventListener(event, callback) { events[id + event] = callback; },
    });
    return elements.get(id);
  };
  const document = {
    hidden: false,
    addEventListener(event, callback) { events[event] = callback; },
  };
  vm.runInNewContext(source.slice(source.indexOf("function watchIndex()")), {
    $: element, document, AbortController,
    init() { ++initCalls; },
    location: {reload() { ++reloadCalls; }},
    request(action) {
      assert.equal(action, "status");
      return new Promise((resolve, reject) => requests.push({resolve, reject}));
    },
    setTimeout(callback, delay) {
      const id = ++sequence;
      timers.set(id, {callback, delay});
      return id;
    },
    clearTimeout(id) { timers.delete(id); },
  });
  const flush = () => new Promise(setImmediate);
  return {
    element, requests, timers,
    get initCalls() { return initCalls; },
    get reloadCalls() { return reloadCalls; },
    async respond(version, building) {
      assert.equal(requests.length, 1);
      requests.shift().resolve({json: async () => ({version, building})});
      await flush();
    },
    async fail() {
      requests.shift().reject(new Error("Status unavailable"));
      await flush();
    },
    tick(expectedDelay) {
      assert.equal(timers.size, 1);
      const [[id, {delay, callback}]] = timers;
      assert.equal(delay, expectedDelay);
      timers.delete(id);
      callback();
    },
    reload() { events["index-reloadclick"](); },
    show(visible) {
      document.hidden = !visible;
      events.visibilitychange();
    },
  };
}

(async () => {
  const view = explorer();
  await view.respond(null, false);
  assert.equal(view.initCalls, 0);
  assert.match(view.element("index-message").textContent, /не создан/);
  view.tick(5000);
  await view.respond(null, true);
  assert.equal(view.initCalls, 0);
  assert.match(view.element("index-message").textContent, /расчёт/);
  view.tick(2000);
  await view.respond("v1", false);
  assert.equal(view.initCalls, 1);
  assert.equal(view.element("index-status").hidden, true);
  view.tick(5000);
  await view.respond("v1", true);
  assert.match(view.element("index-message").textContent, /пересчёт/);
  view.tick(2000);
  await view.respond("v1", false);
  assert.equal(view.element("index-reload").hidden, true);
  view.tick(5000);
  await view.respond("v2", false);
  assert.equal(view.element("index-reload").hidden, false);
  assert.equal(view.initCalls, 1);
  assert.equal(view.reloadCalls, 0);
  view.reload();
  assert.equal(view.reloadCalls, 1);
  view.show(false);
  assert.equal(view.timers.size, 0);
  view.show(true);
  view.show(true);
  await view.respond("v2", false);

  const fallback = explorer();
  await fallback.fail();
  assert.equal(fallback.initCalls, 1);
})();
