// Run with node tests/layout.cjs. Exercise the embedded layout without WebGL.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const template = fs.readFileSync(__dirname + '/../src/Output/Html3dRenderer.php', 'utf8');
const modelStart = template.indexOf('function matchingNodes(');
const modelEnd = template.indexOf('function point(', modelStart);
const script = template.slice(template.indexOf('function point('), template.indexOf('function placeNodes('));
const context = { data: { target: 'target' } };
vm.runInNewContext(template.slice(modelStart, modelEnd), context);
vm.runInNewContext(script, context);

context.short = id => id;
{
  const methods = ['App\\Order::save', 'Other\\Order::save', 'Other\\Order::getId'];
  const route = { id: '@route:internal', kind: 'route', route: 'Order.Created', queue: 'billing.jobs', transport: 'async_mail' };
  const visible = [...methods.map(id => ({ id, kind: 'method' })), route];
  const find = (term, display = visible) => [...context.matchingNodes(display, term)];
  assert.deepEqual(find('OrDeR::sAvE'), methods.slice(0, 2));
  assert.deepEqual(find('\\APP\\Order'), [methods[0]]);
  assert.deepEqual(find('billing'), [route.id]);
  assert.deepEqual(find('created'), [route.id]);
  assert.deepEqual(find('async_mail'), [route.id]);
  assert.deepEqual(find('internal'), [], 'Internal route IDs are not searchable labels.');
  assert.deepEqual(find('save', visible.slice(2)), [], 'Filtered-out nodes are not counted.');
  const folded = { kind: 'group', id: '@class:Other\\Order', groupName: 'Other\\Order', members: methods.slice(1) };
  assert.deepEqual(find('getid', [folded]), [folded.id], 'A matching member highlights its visible group.');
  assert.deepEqual(find('order', [folded]), [folded.id], 'Each visible group counts once.');
  assert.deepEqual(find(''), []);
}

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
{
  const model = context.createModel({
    target: 'handler',
    nodes: [{ id: 'publisher' }, { id: 'handler' }],
    edges: ['red', 'blue'].map(transport => ({ from: 'publisher', to: 'handler', kind: 'async',
      route: 'order.created', queue: 'orders', transport })),
  });
  const routes = [...model.nodes.values()].filter(node => node.kind === 'route');
  assert.equal(routes.length, 2);
  assert.match(context.routeDetails(routes[0]), /Транспорт: red/);
  assert.match(context.routeDetails({route:'session', handler:'checkout'}), /Отложенный переход: session/);
}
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
  const toQueue = context.pickedPath(view.links, target, asyncRoute);
  assert.deepEqual([...toQueue.nodes].sort(), [target, a, asyncRoute].sort(),
    'Picking a queue stops at the queue, without including its publisher.');
  assert.equal(toQueue.keys.size, 2);
  const fromEntry = context.pickedPath(view.links, target, entry);
  assert.deepEqual([...fromEntry.nodes].sort(), [entry, b, target].sort(),
    'A caller is traced towards the target, omitting the longer queue route.');
  const filtered = context.neighborhood(model, target, true, new Set(['async', 'confirmed']));
  assert.equal(context.pickedPath(filtered.links, target, entry).keys.size, 3,
    'With the shorter path filtered out, both queue segments and the confirmed call are picked.');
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
  const groupedPath = context.pickedPath(view.links, target, entry, folded.representative);
  assert.deepEqual([...groupedPath.nodes].sort(), [target, group, entry].sort());
  assert.equal(groupView.links.filter(link => groupedPath.keys.has(link.key)).length, 2,
    'The chosen path maps back to visible links without picking unrelated sites in the group.');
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

{
  const calls = [
    ['target', 'left'], ['left', 'end'], ['target', 'right'], ['right', 'end'],
    ['left', 'target'], ['end', 'left'], ['target', 'shared'], ['other', 'shared'],
  ].map(([from, to]) => ({ from, to, type: 'static', highlighted: false }));
  const { links } = context.neighborhood({ edges: calls }, 'target', true, new Set(['static']));
  const pick = id => context.pickedPath(links, 'target', id);
  const path = pick('end');
  assert.deepEqual(links.filter(link => path.keys.has(link.key)), links.slice(0, 4),
    'All shortest paths are highlighted without cycle edges.');
  assert.equal(pick('target').keys.size, 0, 'Selecting the original target clears the path.');
  assert.equal(pick('other').nodes.size, 0, 'A shared callee does not form a call chain.');
  const collapsed = new Map([['left', 'group'], ['right', 'group']]);
  const disjoint = [links[0], links[3]];
  assert.equal(context.pickedPath(disjoint, 'target', 'end', collapsed).keys.size, 0,
    'Folding two unrelated methods cannot invent a path.');
}

{
  const target = 'target';
  const methods = [target, 'entry', 'join', 'relay', 'other', 'leaf', 'end'];
  const edges = [
    ['entry', 'join', 'static'], ['join', 'relay', 'static'], ['relay', target, 'confirmed'],
    ['other', 'join', 'static'], ['join', target, 'static'], [target, 'leaf', 'static'], ['leaf', 'end', 'static'],
  ].map(([from, to, evidence]) => ({ from, to, kind: 'call', evidence }));
  const registrations = [{ name: 'entry', apps: ['one'] }, { name: 'other', apps: ['two'] }];
  const scopes = [
    { app: 'one', edges: [0, 1, 2, 6], highlighted: [0, 1, 2] },
    { app: 'two', edges: [3, 4, 5], highlighted: [3, 4] },
  ];
  context.highlightedEdges = new Set([0, 1, 2, 3, 4]);
  const model = context.createModel({ target, nodes: methods.map(id => ({ id })), edges });
  const allStatuses = new Set(['static', 'confirmed']);
  const onlyStatic = new Set(['static']);
  assert.equal(context.isolateRoutes(model, target, onlyStatic, registrations.slice(0, 1), scopes).edges.length, 0,
    'Filtering an edge cannot reconnect the route through a different app.');
  assert.deepEqual(Array.from(context.isolateRoutes(model, target, onlyStatic, registrations, scopes).edges, edge => edge.from),
    ['other', 'join'], 'Each app contributes the highlighted paths still connected to its entry.');
  const { links } = context.neighborhood(model, target, true, allStatuses);
  const pick = selected => context.pickedPath(links, target, selected, undefined, scopes);
  assert.deepEqual([...pick('entry').nodes].sort(), ['entry', 'join', 'relay', target].sort(),
    'The shortest valid incoming path remains in one app.');
  assert.equal(pick('end').keys.size, 0, 'An outgoing path cannot stitch together edges from different apps.');
  assert.equal(pick('leaf').keys.size, 1, 'A complete outgoing path remains selectable.');
  const grouped = new Map([['join', 'group'], ['relay', 'group']]);
  assert.deepEqual([...context.pickedPath(links, target, 'entry', grouped, scopes).nodes].sort(),
    ['entry', 'group', target].sort(), 'The scope applies before visible paths are grouped.');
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

{
  const methods = ['base', 'helper', 'variant', 'saved'];
  const model = { nodes: new Map(['target', ...methods, 'deep'].map(id => [id, { id }])) };
  const links = [...methods, 'saved', 'target'].map(target => ({ source: 'target', target }));
  links.push({ source: 'helper', target: 'deep' });
  const layout = context.routePositions(model, { links });
  context.flowPositions(model, { links }, layout, 120);
  const direct = methods.map(id => layout.get(id));
  assert.ok(direct.every(node => node.fx === 120 && node.fz === 0));
  assert.deepEqual(direct.map(node => node.fy), [-90, -30, 30, 90],
    'Direct calls occupy distinct rows even with repeated calls and recursion.');
  assert.equal(layout.get('deep').fy, undefined, 'Deeper calls keep their force layout.');
  assert.equal(layout.get('target').fx, 0);
}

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

{
  const methods = ['Service::alpha', 'Service::beta', 'Service::orphan', 'Caller::a', 'Caller::b'];
  const [alpha, beta, orphan, a, b] = methods;
  const edges = [
    { from: a, to: alpha, kind: 'call', evidence: 'static' },
    { from: b, to: beta, kind: 'async', route: 'send', queue: 'work', evidence: 'static' },
  ];
  context.highlightedEdges = new Set([0, 1]);
  context.goalIds = new Set([alpha, beta, orphan]);
  const statuses = new Set(['static', 'async']);
  const model = context.createModel({ target: alpha, nodes: methods.map(id => ({ id })), edges });
  const component = context.neighborhood(model, alpha, true, statuses, context.goalIds);
  const pairs = [[orphan, alpha]];
  assert.equal(context.visibleClassLinks(pairs, component.ids).length, 1);
  assert.equal(context.pickedPath(component.links, alpha, orphan).keys.size, 0,
    'Membership of one class does not create a call path.');
  assert.equal(context.pickedPath(component.links, alpha, a).keys.size, 1);
  assert.equal(context.pickedPath(component.links, beta, b).keys.size, 2,
    'Changing focus uses the other branch and preserves the queue route.');
  const isolated = context.isolateRoutes(model, beta, statuses, []);
  assert.deepEqual([...isolated.nodes.keys()], [beta, b, model.edges[1].routeId]);
  assert.equal(context.visibleClassLinks(pairs, new Set(isolated.nodes.keys())).length, 0);

  const layout = focus => [...context.diffPositions(model,
    context.neighborhood(model, focus, true, statuses, context.goalIds), 120).values()];
  assert.deepEqual(layout(alpha), layout(beta), 'The group layout is independent of the focused change.');
  const placed = layout(alpha);
  const position = id => placed.find(node => node.id === id);
  assert.equal(new Set(placed.map(({fx, fy}) => `${fx}:${fy}`)).size, placed.length,
    'Changed methods, callers and queue nodes have distinct screen-plane positions.');
  assert.ok(position(a).fx < position(alpha).fx);
  assert.ok(position(b).fx < position(model.edges[1].routeId).fx);
  assert.ok(position(model.edges[1].routeId).fx < position(beta).fx);
}

vm.runInNewContext(template.slice(template.indexOf('function verticalFov('), template.indexOf('function renderGraph(')), context);
assert.equal(context.verticalFov(0.5, 50), 50);
for (const aspect of [1, 1810 / 546, 1600 / 349]) {
  const vertical = context.verticalFov(aspect, 50);
  const horizontal = 2 * Math.atan(aspect * Math.tan(vertical * Math.PI / 360));
  assert.ok(Math.abs(horizontal * 180 / Math.PI - 40) < 1e-8);
}
