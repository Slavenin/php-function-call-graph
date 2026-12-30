const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

const source = fs.readFileSync(__dirname + "/../public/explorer.js", "utf8");
const settings = {
  grouping: "namespace",
  expandedGroups: ["@namespace:Пример"],
  layout: "free",
  spacing: 180,
  filters: [],
  isolateRoute: false,
  routeEntry: JSON.stringify(["Пример\\Контроллер::index", "controller", "Вход", ["web"]]),
  selected: "Пример\\Чтение::метод",
  full: false,
  search: "Пример & #",
  legend: false,
};
const location = {search: "", hash: ""};
const addresses = [];
const context = {
  URLSearchParams,
  location,
  graphView: settings,
  diffMode: true,
  component: 3,
  diffMethod: settings.selected,
  focusedMethod: "Пример\\Чтение::вход",
  history: {replaceState(_state, _unused, address) {
    addresses.push(address);
    const url = new URL(address, "http://127.0.0.1:8094/");
    Object.assign(location, {search: url.search, hash: url.hash});
  }},
};
vm.runInNewContext(source.slice(source.indexOf("function readGraphView("), source.indexOf("async function showGraph(")), context);

context.remember("-1", {app: "web", vendor: 0});
context.remember("-1", {app: "web", vendor: 0});
assert.equal(addresses.length, 1, "The same view does not rewrite the URL");

const url = new URL(addresses[0], "http://127.0.0.1:8094/");
assert.deepEqual(Object.fromEntries(url.searchParams), {
  app: "web",
  vendor: "0",
  depth: "-1",
  mode: "diff",
  component: "3",
  diffMethod: settings.selected,
  target: context.focusedMethod,
});
assert.deepEqual(JSON.parse(JSON.stringify(context.readGraphView(url.hash))), settings);
for (const raw of ["", "{", "null", '{"v":1,"settings":[]}', '{"v":2,"settings":{}}']) {
  assert.equal(context.readGraphView("#" + new URLSearchParams({view: raw})), null);
}

context.graphView = null;
context.diffMode = false;
context.target = {name: "App\\Other::method"};
context.remember("0", {app: "", vendor: 1});
assert.equal(location.hash, "");
assert.deepEqual(Object.fromEntries(new URLSearchParams(location.search)), {
  app: "",
  vendor: "1",
  depth: "0",
  target: "App\\Other::method",
});
