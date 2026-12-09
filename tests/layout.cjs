// Run with node tests/layout.cjs. Exercise the embedded layout without WebGL.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const template = fs.readFileSync(__dirname + '/../src/Output/Html3dRenderer.php', 'utf8');
const script = template.slice(template.indexOf('function point('), template.indexOf('function placeNodes('));
const context = { data: { target: 'target' } };
vm.runInNewContext(script, context);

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
