<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PhpCallGraph\Graph\GraphSlice;

final class HtmlRenderer
{
    public function render(GraphSlice $slice): string
    {
        $json = (new JsonRenderer())->render($slice);

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PHP Call Graph</title>
<style>
html, body { margin: 0; height: 100%; font-family: Arial, sans-serif; color: #111827; background: #f8fafc; }
#app { display: grid; grid-template-columns: 320px 1fr; height: 100%; }
aside { border-right: 1px solid #d1d5db; padding: 16px; overflow: auto; background: #fff; }
main { position: relative; overflow: hidden; }
h1 { font-size: 18px; line-height: 1.25; margin: 0 0 12px; }
.metric { display: grid; grid-template-columns: 1fr auto; gap: 8px; font-size: 13px; margin: 8px 0; }
.legend { display: grid; gap: 8px; margin: 14px 0; font-size: 12px; }
.legend-item { position: relative; display: inline-flex; align-items: center; gap: 7px; width: fit-content; cursor: help; }
.legend-item:hover::after { content: attr(data-hint); position: absolute; left: 0; top: 22px; z-index: 10; width: 250px; padding: 8px 9px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; color: #111827; box-shadow: 0 8px 24px rgba(15,23,42,.14); line-height: 1.35; }
.swatch { width: 22px; height: 3px; display: inline-block; border-radius: 2px; }
.swatch.dashed { background: repeating-linear-gradient(90deg, #64748b 0 7px, transparent 7px 11px); }
input { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; }
button { padding: 7px 10px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; cursor: pointer; }
svg { width: 100%; height: 100%; display: block; }
.node circle { stroke: #fff; stroke-width: 2px; }
.node text { font-size: 9px; text-anchor: middle; paint-order: stroke; stroke: #fff; stroke-width: 2.5px; stroke-linejoin: round; }
.link { stroke-width: 1.8px; }
.link.incoming { stroke: #16a34a; }
.link.outgoing { stroke: #dc2626; }
.link.internal { stroke: #64748b; stroke-dasharray: 5 4; }
.target circle { fill: #d97706; }
.infra circle { fill: #94a3b8; }
.app circle { fill: #2563eb; }
.selected circle { stroke: #111827; stroke-width: 3px; }
#details { margin-top: 16px; font-size: 13px; word-break: break-word; }
@media (max-width: 760px) { #app { grid-template-columns: 1fr; grid-template-rows: 220px 1fr; } aside { border-right: 0; border-bottom: 1px solid #d1d5db; } }
</style>
</head>
<body>
<div id="app">
  <aside>
    <h1>PHP Call Graph</h1>
    <div class="metric"><span>Target</span><strong id="target"></strong></div>
    <div class="metric"><span>Nodes</span><strong id="nodeCount"></strong></div>
    <div class="metric"><span>Edges</span><strong id="edgeCount"></strong></div>
    <div class="legend">
      <span class="legend-item" data-hint="A method or function that directly calls the selected target method."><i class="swatch" style="background:#16a34a"></i>Incoming to target</span>
      <span class="legend-item" data-hint="A method or function called directly by the selected target method."><i class="swatch" style="background:#dc2626"></i>Outgoing from target</span>
      <span class="legend-item" data-hint="A continuation inside the expanded slice: it is not a direct call to or from the target, but it shows the next hop after an incoming or outgoing node."><i class="swatch dashed"></i>Expanded continuation</span>
    </div>
    <input id="search" placeholder="Search method">
    <div id="details"></div>
  </aside>
  <main><svg id="graph"></svg></main>
</div>
<script src="https://cdn.jsdelivr.net/npm/d3@7"></script>
<script>
const data = $json;
const targetClass = data.target.includes("::") ? data.target.slice(0, data.target.lastIndexOf("::")) : null;
document.getElementById("target").textContent = data.target;
document.getElementById("nodeCount").textContent = data.nodes.length;
document.getElementById("edgeCount").textContent = data.edges.length;

const svg = d3.select("#graph");
const root = svg.node();
const g = svg.append("g");
svg.call(d3.zoom().scaleExtent([0.1, 4]).on("zoom", event => g.attr("transform", event.transform)));

const arrowLength = 10;
const defs = svg.append("defs");
addArrow("arrow-incoming", "#16a34a");
addArrow("arrow-outgoing", "#dc2626");
addArrow("arrow-internal", "#64748b");

const links = data.edges.map(d => ({...d}));
const nodes = data.nodes.map(d => ({...d}));
const byId = new Map(nodes.map(n => [n.id, n]));
links.forEach(l => { l.source = byId.get(l.visualFrom || l.from) || byId.get(l.from); l.target = byId.get(l.to); });

const link = g.append("g").selectAll("line").data(links).join("line").attr("class", d => "link " + d.direction);
const node = g.append("g").selectAll("g").data(nodes).join("g")
  .attr("class", d => "node " + (d.id === data.target ? "target" : d.infrastructure ? "infra" : "app"))
  .call(d3.drag()
    .on("start", dragstarted)
    .on("drag", dragged)
    .on("end", dragended));

node.append("circle").attr("r", d => radius(d));
node.append("text").attr("x", 0).attr("y", d => -(radius(d) + 8)).text(d => shortName(d.id));
node.on("click", (_, d) => selectNode(d));

const simulation = d3.forceSimulation(nodes)
  .force("link", d3.forceLink(links).id(d => d.id).distance(105).strength(0.65))
  .force("charge", d3.forceManyBody().strength(-360))
  .force("center", d3.forceCenter(root.clientWidth / 2, root.clientHeight / 2))
  .force("collide", d3.forceCollide(35))
  .on("tick", () => {
    link
      .attr("x1", d => endpoint(d.source, d.target, radius(d.source) + 2).x)
      .attr("y1", d => endpoint(d.source, d.target, radius(d.source) + 2).y)
      .attr("x2", d => endpoint(d.target, d.source, radius(d.target) + 2 + arrowLength).x)
      .attr("y2", d => endpoint(d.target, d.source, radius(d.target) + 2 + arrowLength).y)
      .attr("marker-end", d => "url(#arrow-" + d.direction + ")");
    node.attr("transform", d => "translate(" + d.x + "," + d.y + ")");
  });

document.getElementById("search").addEventListener("input", event => {
  const q = event.target.value.toLowerCase();
  node.classed("selected", d => q !== "" && d.id.toLowerCase().includes(q));
});

function selectNode(d) {
  node.classed("selected", n => n.id === d.id);
  const incoming = links.filter(l => l.to === d.id).length;
  const outgoing = links.filter(l => l.from === d.id).length;
  document.getElementById("details").innerHTML =
    "<strong>" + escapeHtml(d.id) + "</strong><br>" + escapeHtml(d.file) + ":" + d.line + "<br>Incoming: " + incoming + "<br>Outgoing: " + outgoing;
}
function shortName(id) {
  const sep = id.lastIndexOf("::");
  if (sep === -1) { const parts = id.split("\\\\"); return parts[parts.length - 1]; }
  const cls = id.slice(0, sep);
  const method = id.slice(sep + 2);
  if (cls === targetClass) { return method; }
  const parts = cls.split("\\\\");
  return parts[parts.length - 1] + "::" + method;
}
function radius(d) { return d.id === data.target ? 9 : 6; }
function endpoint(from, to, offset) {
  const dx = to.x - from.x;
  const dy = to.y - from.y;
  const length = Math.sqrt(dx * dx + dy * dy) || 1;
  return { x: from.x + dx / length * offset, y: from.y + dy / length * offset };
}
function addArrow(id, color) {
  defs.append("marker")
    .attr("id", id).attr("viewBox", "0 -5 10 10").attr("refX", 0).attr("refY", 0)
    .attr("markerUnits", "userSpaceOnUse").attr("markerWidth", arrowLength).attr("markerHeight", arrowLength).attr("orient", "auto")
    .append("path").attr("d", "M0,-5L10,0L0,5").attr("fill", color);
}
function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, c => {
    if (c === "&") return "&amp;";
    if (c === "<") return "&lt;";
    if (c === ">") return "&gt;";
    if (c === "\"") return "&quot;";
    return "&#039;";
  });
}
function dragstarted(event, d) { if (!event.active) simulation.alphaTarget(0.3).restart(); d.fx = d.x; d.fy = d.y; }
function dragged(event, d) { d.fx = event.x; d.fy = event.y; }
function dragended(event, d) { if (!event.active) simulation.alphaTarget(0); d.fx = null; d.fy = null; }
</script>
</body>
</html>
HTML;
    }
}
