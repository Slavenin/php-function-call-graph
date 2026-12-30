const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const source = fs.readFileSync(__dirname + "/../public/explorer.js", "utf8");
const elements = {
  "warnings-toggle": {},
  "warnings-list": { replaceChildren(...items) {this.items = items;} },
  "warnings-dialog": { open: true, close() {this.open = false;} },
};
const context = {$: id => elements[id], document: {createElement: () => ({})}};
vm.runInNewContext(source.slice(source.indexOf("function renderWarnings("), source.indexOf("function setLoading(")), context);
const warnings = [
  { app: "one", message: "Missing <listener>" },
  { app: "two", message: "Changed signature" },
];
const items = () => elements["warnings-list"].items.map(item => item.textContent);
context.renderWarnings("one", warnings);
assert.deepEqual(items(), ["one · Missing <listener>"]);
assert.equal(elements["warnings-toggle"].hidden, false);
context.renderWarnings("", warnings);
assert.deepEqual(items(), ["one · Missing <listener>", "two · Changed signature"]);
context.renderWarnings("other", warnings);
assert.deepEqual(items(), []);
assert.equal(elements["warnings-toggle"].hidden, true);
assert.equal(elements["warnings-dialog"].open, false);
