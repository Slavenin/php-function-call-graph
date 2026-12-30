const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

const source = fs.readFileSync(__dirname + "/../public/explorer.js", "utf8");
const init = source.slice(source.indexOf("async function init()"), source.indexOf("function watchIndex()"));

(async () => {
  for (const [depth, defaultDepth, expected] of [
    [undefined, undefined, -1],
    [undefined, 45, 45],
    [undefined, 0, 0],
    ["0", 45, 0],
    ["-1", 45, -1],
  ]) {
    const params = new URLSearchParams({app: "", target: "Fixture::method"});
    if (depth !== undefined) params.set("depth", depth);
    const elements = new Map();
    const element = id => {
      if (!elements.has(id)) elements.set(id, {add() {}});
      return elements.get(id);
    };
    const vmContext = {$: element, URLSearchParams, Option: class {}, location: {search: params.toString(), hash: ""},
      field: {}, diffToggle: {}, focusedMethod: null, diffMode: false, warnings: [], warningScope: null,
      setDiffMode() {}, updateScopeHint() {}, readGraphView: () => null,
      request: async () => ({json: async () => ({apps: ["one"], defaultDepth})}),
      showError(message) { assert.fail(message); },
      search(target, exact, suggestApp) {
        assert.equal(target, "Fixture::method");
        assert.equal(exact, true);
        assert.equal(suggestApp, depth === undefined);
        assert.equal(Number(element("depth").value), expected);
      }};
    await vm.runInNewContext(init + "\ninit();", vmContext);
  }
})().catch(error => {
  process.exitCode = 1;
  console.error(error);
});
