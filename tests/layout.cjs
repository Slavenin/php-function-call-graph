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

vm.runInNewContext(template.slice(template.indexOf('function siteDetails('), template.indexOf('function verticalFov(')), context);
assert.equal(context.linkDetails(contractView.links[0]), 'Реализация контракта\nimplementation\nКонтракт · contract\nRates.php:7');

{
  const entry = 'App\\Controller::run';
  const otherEntry = 'App\\Job::run';
  const a = 'App\\Service::first';
  const b = 'App\\Service::second';
  const target = 'App\\Service::save';
  const foreign = 'Other\\Service::first';
  const foreignSecond = 'Other\\Service::second';
  const helper = 'App\\helper()';
  const leaf = 'App\\Service::validate';
  const edges = [
    { from: entry, to: a, kind: 'async', route: 'send', queue: 'work', evidence: 'static' },
    { from: a, to: target, kind: 'call', evidence: 'confirmed', file: 'Service.php', line: 42, hits: 9 },
    { from: entry, to: b, kind: 'call', evidence: 'static' },
    { from: b, to: target, kind: 'call', evidence: 'static' },
    { from: otherEntry, to: foreign, kind: 'call', evidence: 'static' },
    { from: foreign, to: target, kind: 'call', evidence: 'static' },
    { from: target, to: leaf, kind: 'call', evidence: 'confirmed' },
    { from: a, to: b, kind: 'call', evidence: 'static' },
    { from: helper, to: target, kind: 'call', evidence: 'runtime' },
    { from: leaf, to: target, kind: 'call', evidence: 'static' },
    { from: foreignSecond, to: target, kind: 'call', evidence: 'static' },
  ];
  context.highlightedEdges = new Set([0, 1, 2, 3, 4, 5, 6, 9]);
  // Only an incoming path can reach the target. A highlighted call leaving it
  // must not pull the downstream leaf into the selection.
  const model = context.createModel({ target, nodes: [entry, otherEntry, a, b, target, foreign, foreignSecond, helper, leaf].map(id => ({ id })), edges });
  const statuses = new Set(['async', 'confirmed', 'static', 'runtime']);
  const asyncRoute = model.edges[0].routeId;
  const isolated = context.isolateRoutes(model, target, new Set(['async', 'static']), [entry]);
  assert.deepEqual([...isolated.nodes.keys()], [target, entry, b], 'Filtering a call removes the whole disconnected route');
  const available = context.isolateRoutes(model, target, statuses, [entry, otherEntry]);
  assert.ok(available.nodes.has(asyncRoute), 'The isolated route retains its queue node');
  assert.ok(available.nodes.has(otherEntry), 'Both entry points contribute their routes');
  assert.equal(available.nodes.has(helper), false, 'Calls outside the highlighted routes are hidden');
  assert.deepEqual(
    Array.from(context.isolateRoutes(model, target, statuses, [entry]).edges, edge => [edge.from, edge.to]),
    [[entry, a], [a, target], [entry, b], [b, target]],
    'Isolation keeps both alternatives from the chosen entry');
  const view = context.neighborhood(model, target, true, statuses);
  const keep = new Set([entry, otherEntry, target]);
  const folded = context.groupedModel(model, view, 'class', new Set(), keep);
  const group = '@class:App\\Service';
  assert.deepEqual([...folded.nodes.get(group).members].sort(), [a, b, leaf].sort());
  assert.deepEqual([...folded.nodes.get('@class:Other\\Service').members], [foreign, foreignSecond], 'Classes use their full names as keys');
  assert.ok(folded.nodes.has(helper), 'Free functions keep their own identity in class grouping');
  assert.ok(folded.nodes.get(group).name.includes('App\\Service'), 'Group labels distinguish identical short names');
  assert.ok(folded.nodes.has(target) && folded.nodes.has(entry), 'Targets and entries remain methods');
  assert.equal(folded.nodes.get(asyncRoute).handler, a, 'The queue still shows its real handler');
  assert.equal(folded.nodes.get(asyncRoute).handlerId, group, 'The queue is placed relative to the folded handler');
  assert.equal(folded.edges.some(edge => edge.from === group && edge.to === group), false, 'Internal calls are hidden');
  const groupView = context.neighborhood(folded, target, true, statuses, folded.nodes.keys());
  const incoming = groupView.links.filter(link => link.source === group && link.target === target);
  assert.deepEqual(Array.from(incoming, link => link.type).sort(), ['confirmed', 'static']);
  assert.equal(incoming.find(link => link.type === 'confirmed').sites[0].from, a);
  assert.equal(incoming.find(link => link.type === 'confirmed').sites[0].hits, 9);
  assert.equal(groupView.links.filter(link => link.source === asyncRoute && link.target === group).length, 1);
  const unfolded = context.groupedModel(model, view, 'class', new Set([group]), keep);
  assert.equal(unfolded.nodes.has(group), false);
  assert.ok(unfolded.nodes.has(a) && unfolded.nodes.has(b));
  const byNamespace = context.groupedModel(model, view, 'namespace', new Set(), keep);
  assert.ok(byNamespace.nodes.get('@namespace:App').members.includes(helper), 'Namespaced functions take part in namespace grouping');
}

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
