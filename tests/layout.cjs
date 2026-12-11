// Run with node tests/layout.cjs. Exercise the embedded layout without WebGL.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const template = fs.readFileSync(__dirname + '/../src/Output/Html3dRenderer.php', 'utf8');
const modelStart = template.indexOf('function createModel(');
const modelEnd = template.indexOf('function point(', modelStart);
const script = template.slice(template.indexOf('function point('), template.indexOf('function placeNodes('));
const context = { data: { target: 'target' } };
vm.runInNewContext(template.slice(modelStart, modelEnd), context);
vm.runInNewContext(script, context);

context.short = id => id;
context.highlightedEdges = new Set([0]);
const contractModel = context.createModel({
  target: 'contract',
  nodes: [{ id: 'contract' }, { id: 'implementation' }],
  edges: [{ from: 'implementation', to: 'contract', kind: 'implements', evidence: 'structural', file: 'Rates.php', line: 7 }],
});
const contractView = context.neighborhood(contractModel, 'contract', true, new Set(['implements']));
assert.equal(contractView.links[0].type, 'implements');
assert.equal(contractView.contracts.get('implementation'), 'Реализация · ');
assert.equal(contractView.directions.size, 0);
assert.equal(context.neighborhood(contractModel, 'contract', true, new Set(['static'])).links.length, 0);

vm.runInNewContext(template.slice(template.indexOf('function linkDetails('), template.indexOf('function verticalFov(')), context);
assert.equal(context.linkDetails(contractView.links[0]), 'Реализация контракта\nimplementation\nКонтракт · contract\nRates.php:7');

const nodes = new Map(['entry', 'caller', 'target', 'queue', 'handler', 'leaf'].map(id => [id, { id }]));
const view = { links: [
  { source: 'entry', target: 'target', highlighted: true },
  { source: 'caller', target: 'target' },
  { source: 'target', target: 'queue' },
  { source: 'queue', target: 'handler' },
  { source: 'handler', target: 'queue' },
  { source: 'handler', target: 'leaf' },
  { source: 'target', target: 'leaf' },
] };
const positions = context.routePositions({ nodes }, view);
const entry = positions.get('entry');
const origin = positions.get('target').fx;
context.flowPositions({ nodes }, view, positions, 75);
assert.equal(positions.get('entry'), entry);
assert.ok(entry.fx < origin);
assert.equal(positions.get('caller').fx, origin - 75);
assert.equal(positions.get('queue').fx, origin + 75);
assert.equal(positions.get('handler').fx, origin + 150);
assert.equal(positions.get('leaf').fx, origin + 75);

vm.runInNewContext(template.slice(template.indexOf('function placeNodes('), template.indexOf('function siteDetails(')), context);
context.isOverview = true;
context.overview = null;
context.goalIds = new Set(['target']);
const flowLayout = { checked: false };
const spacing = { valueAsNumber: 75 };
context.$ = id => id === 'flowLayout' ? flowLayout : spacing;
view.ids = new Set(nodes.keys());
const place = () => context.placeNodes({ nodes }, view, 'target', true);
assert.ok(place().every(node => node.fx == null && node.fy == null && node.fz == null),
  'Free layout releases highlighted nodes as well as their neighbors.');
flowLayout.checked = true;
const routeWidth = () => {
  const placed = place();
  return placed.find(node => node.id === 'target').fx - placed.find(node => node.id === 'entry').fx;
};
const width = routeWidth();
assert.ok(width > 0);
spacing.valueAsNumber *= 2;
assert.equal(routeWidth(), 2 * width, 'Spacing also changes the distance along highlighted routes.');
context.overview = { diff: {} };
context.goalIds.add('entry');
assert.equal(routeWidth(), 2 * width, 'A changed caller still precedes the selected diff method in the flow layout.');

vm.runInNewContext(template.slice(template.indexOf('function verticalFov('), template.indexOf('function renderGraph(')), context);
assert.equal(context.verticalFov(0.5, 50), 50);
for (const aspect of [1, 1810 / 546, 1600 / 349]) {
  const vertical = context.verticalFov(aspect, 50);
  const horizontal = 2 * Math.atan(aspect * Math.tan(vertical * Math.PI / 360));
  assert.ok(Math.abs(horizontal * 180 / Math.PI - 40) < 1e-8);
}
