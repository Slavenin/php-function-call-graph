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
#app { position: relative; height: 100%; }
main { position: absolute; inset: 0; overflow: hidden; }
aside { position: absolute; top: 12px; left: 12px; width: 288px; max-height: calc(100% - 24px); box-sizing: border-box; overflow: auto; padding: 14px 16px; background: #fff; border: 1px solid #d1d5db; border-radius: 10px; box-shadow: 0 8px 24px rgba(15,23,42,.12); z-index: 5; }
h1 { font-size: 16px; line-height: 1.25; margin: 0 0 12px; }
.metric { display: grid; grid-template-columns: auto 1fr; gap: 8px; font-size: 13px; margin: 8px 0; }
.metric strong { text-align: right; word-break: break-all; }
#target { font-size: 11px; }
.legend { display: grid; gap: 8px; margin: 14px 0; font-size: 12px; }
.legend-item { position: relative; display: inline-flex; align-items: center; gap: 7px; width: fit-content; cursor: help; }
.legend-item:hover::after { content: attr(data-hint); position: absolute; left: 0; top: 22px; z-index: 10; width: 250px; padding: 8px 9px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; color: #111827; box-shadow: 0 8px 24px rgba(15,23,42,.14); line-height: 1.35; }
.swatch { width: 22px; height: 3px; display: inline-block; border-radius: 2px; }
.swatch.dashed { background: repeating-linear-gradient(90deg, #64748b 0 7px, transparent 7px 11px); }
.swatch.ring { width: 14px; height: 14px; border-radius: 50%; background: transparent; border: 1.5px dashed #f59e0b; }
.swatch.dot { width: 12px; height: 12px; border-radius: 50%; }
.swatch.hollow { width: 12px; height: 12px; border-radius: 50%; background: #fff; border: 2px solid #64748b; }
#nsLegend { max-height: 240px; overflow: auto; }
#nsLegend .legend-item { display: flex; align-items: flex-start; gap: 7px; width: auto; cursor: pointer; white-space: normal; word-break: break-all; line-height: 1.3; padding: 2px 4px; margin: 0 -4px; border-radius: 4px; }
#nsLegend .legend-item:hover { background: #f1f5f9; }
#nsLegend .legend-item.active { background: #e0e7ff; font-weight: bold; }
#nsLegend .legend-item .swatch.dot { flex: 0 0 auto; margin-top: 2px; }
#nsLegend .ns-name { flex: 1; }
#nsLegend .ns-count { flex: 0 0 auto; color: #64748b; font-variant-numeric: tabular-nums; }
#nsLegend .legend-item:hover::after { content: none; }
#search { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; }
.controls input[type=checkbox] { margin: 0; flex: 0 0 auto; }
.controls { display: flex; flex-direction: column; gap: 7px; margin: 10px 0; }
.controls .buttons { display: flex; gap: 6px; }
.controls .buttons button { flex: 1; }
.controls label { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; white-space: nowrap; cursor: pointer; }
button { padding: 7px 10px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; cursor: pointer; font-size: 12px; }
button:hover { background: #f1f5f9; }
svg { width: 100%; height: 100%; display: block; }
.node { cursor: pointer; }
.node .ring { fill: none; stroke: #f59e0b; stroke-width: 1.5px; stroke-dasharray: 2 3; opacity: 0; }
.node.expandable .ring { opacity: 1; }
.node .lbl { font-size: 9px; text-anchor: middle; paint-order: stroke; stroke: #fff; stroke-width: 2.5px; stroke-linejoin: round; opacity: 0; pointer-events: none; }
.node.labeled .lbl { opacity: 1; }
.node .lbl-sep { fill: #94a3b8; }
.node .lbl-mth { fill: #0f172a; font-weight: bold; }
.node .lbl-ret { font-style: italic; }
.node .toggle { cursor: pointer; }
.node .toggle-bg { fill: #f59e0b; stroke: #fff; stroke-width: 1.5px; }
.node .toggle.collapse .toggle-bg { fill: #64748b; }
.node .toggle-lbl { fill: #fff; font-size: 9px; font-weight: bold; text-anchor: middle; pointer-events: none; }
.node.dim { opacity: 0.32; }
.link { stroke-width: 1.8px; fill: none; }
.link.incoming { stroke: #16a34a; }
.link.outgoing { stroke: #dc2626; }
.link.internal { stroke: #64748b; stroke-dasharray: 5 4; }
.link.dim { opacity: 0.22; }
.link.hl { stroke-width: 3px; }
.selected .core, .match .core { stroke: #111827 !important; stroke-width: 3px !important; }
#details { margin-top: 16px; font-size: 13px; word-break: break-word; }
#tip { position: fixed; display: none; z-index: 20; pointer-events: none; max-width: 460px; padding: 6px 9px; border-radius: 6px; background: #111827; color: #f8fafc; font-size: 12px; line-height: 1.35; box-shadow: 0 8px 24px rgba(15,23,42,.28); word-break: break-all; }
@media (max-width: 760px) { aside { right: 12px; width: auto; } }
</style>
</head>
<body>
<div id="app">
  <aside>
    <h1>Граф вызовов</h1>
    <div class="metric"><span>Цель</span><strong id="target"></strong></div>
    <div class="metric"><span>Узлы</span><strong id="nodeCount"></strong></div>
    <div class="metric"><span>Рёбра</span><strong id="edgeCount"></strong></div>
    <div class="legend">
      <span class="legend-item" data-hint="Метод или функция, которая напрямую вызывает выбранный целевой метод."><i class="swatch" style="background:#16a34a"></i>Входящие в цель</span>
      <span class="legend-item" data-hint="Метод или функция, вызываемая напрямую из целевого метода."><i class="swatch" style="background:#dc2626"></i>Исходящие из цели</span>
      <span class="legend-item" data-hint="Продолжение внутри раскрытого среза: не прямой вызов к цели или из неё, а следующий шаг после входящего/исходящего узла."><i class="swatch dashed"></i>Раскрытое продолжение</span>
      <span class="legend-item" data-hint="У узла есть скрытые соседи. Кнопка «+N» рядом с узлом разворачивает их, «−» сворачивает. Клик по самому узлу только показывает информацию."><i class="swatch ring"></i>Есть скрытые соседи (+N)</span>
      <span class="legend-item" data-hint="Залитый кружок — метод приложения. Полый — инфраструктура/vendor (граница). Толстое тёмное кольцо — целевой метод. Цвет во всех случаях = неймспейс."><i class="swatch hollow"></i>Полый = infra, кольцо = цель</span>
    </div>
    <div id="nsLegend" class="legend"></div>
    <div class="controls">
      <div class="buttons">
        <button id="expandAll" type="button">Развернуть всё</button>
        <button id="collapseAll" type="button">Свернуть до цели</button>
      </div>
      <label><input type="checkbox" id="hideInfra"> Скрыть infra</label>
      <label><input type="checkbox" id="hideLabels"> Скрыть подписи</label>
    </div>
    <input id="search" placeholder="Поиск метода">
    <div id="details">Клик по узлу — информация о нём. Кнопка «+N» рядом с узлом разворачивает соседей, «−» сворачивает. Наведите курсор, чтобы увидеть FQCN и подсветить связи.</div>
  </aside>
  <main><svg id="graph"></svg><div id="tip"></div></main>
</div>
<script src="https://cdn.jsdelivr.net/npm/d3@7"></script>
<script>
const data = $json;
const targetClass = data.target.includes("::") ? data.target.slice(0, data.target.lastIndexOf("::")) : null;
document.getElementById("target").textContent = data.target;

const svg = d3.select("#graph");
const root = svg.node();
const g = svg.append("g");
svg.call(d3.zoom().scaleExtent([0.1, 4]).on("zoom", event => g.attr("transform", event.transform)));

const arrowLength = 10;
const defs = svg.append("defs");
addArrow("arrow-incoming", "#16a34a");
addArrow("arrow-outgoing", "#dc2626");
addArrow("arrow-internal", "#64748b");

// --- data model -----------------------------------------------------------
const nodes = data.nodes.map(d => ({...d}));
const byId = new Map(nodes.map(n => [n.id, n]));

// --- namespace colours -----------------------------------------------------
// Colour is a pure function of the namespace name (FNV-1a hash), so a namespace
// is always the same colour regardless of which call branch it appears in. To
// avoid the near-identical hues a raw hash->hue would produce, the hash is spread
// across a 3D HSL space (independent hue/saturation/lightness digits). The colour
// tints the node fill, the class part of the label, and object return types.
const NEUTRAL = "#94a3b8"; // free functions, builtins, no namespace
function namespaceOf(id) {
  const sep = id.lastIndexOf("::");
  if (sep === -1) { return null; } // free function
  const cls = id.slice(0, sep);
  const p = cls.lastIndexOf("\\\\");
  return p === -1 ? "" : cls.slice(0, p);
}
function typeNamespace(t) {
  if (!t) { return null; }
  const first = t.replace(/^\\?/, "").split(/[|&<>() ,]/)[0];
  if (!first || !first.includes("\\\\")) { return null; }
  return first.slice(0, first.lastIndexOf("\\\\"));
}
function hashCode(s) {
  let h = 2166136261;
  for (let i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 16777619); }
  return h >>> 0;
}
// Quantised HSL: hue snaps to one of 20 buckets, with 3 saturation and 4
// lightness steps. Bucketing avoids the confusing "almost identical" hues a
// continuous hash->hue produces — two namespaces are either clearly a different
// hue or clearly a different shade, never a 2° near-miss.
const NS_SATS = [50, 66, 82];
const NS_LIGHTS = [40, 48, 56, 62];
function nsColor(ns) {
  if (ns === null || ns === undefined) { return NEUTRAL; }
  const h = hashCode(ns);
  const hue = (h % 20) * 18;
  const sat = NS_SATS[Math.floor(h / 20) % 3];
  const light = NS_LIGHTS[Math.floor(h / 60) % 4];
  return "hsl(" + hue + ", " + sat + "%, " + light + "%)";
}
const nsCount = new Map();
nodes.forEach(n => { const ns = namespaceOf(n.id); if (ns !== null) { nsCount.set(ns, (nsCount.get(ns) || 0) + 1); } });
const nsList = [...nsCount.keys()].sort((a, b) => nsCount.get(b) - nsCount.get(a) || a.localeCompare(b));
function nodeColor(d) { return nsColor(namespaceOf(d.id)); }
function fillColor(d) { return (d.infrastructure && d.id !== data.target) ? "#ffffff" : nodeColor(d); }
function strokeColor(d) {
  if (d.id === data.target) { return "#111827"; }
  if (d.infrastructure) { return nodeColor(d); }
  return "#ffffff";
}

// Undirected adjacency (real call from/to) drives expand/collapse and hover.
const adj = new Map();
function link2(a, b) { if (!adj.has(a)) adj.set(a, new Set()); adj.get(a).add(b); }
data.edges.forEach(e => {
  if (byId.has(e.from) && byId.has(e.to) && e.from !== e.to) { link2(e.from, e.to); link2(e.to, e.from); }
});

// Aggregate multiple call sites between the same visual pair into one link.
const linkMap = new Map();
data.edges.forEach(e => {
  const s = byId.has(e.visualFrom) ? e.visualFrom : e.from;
  const t = e.to;
  if (!byId.has(s) || !byId.has(t) || s === t) { return; }
  const key = s + "|" + t;
  let l = linkMap.get(key);
  if (!l) { l = { a: s, b: t, direction: e.direction, count: 0 }; linkMap.set(key, l); }
  l.count++;
});
const allLinks = [...linkMap.values()];
allLinks.forEach(l => {
  const bidir = linkMap.has(l.b + "|" + l.a);
  l.curve = bidir ? (l.a < l.b ? 1 : -1) : 0; // opposite bows so a<->b don't overlap
});

// --- view state ------------------------------------------------------------
const expanded = new Set([data.target]); // nodes whose neighbours are shown
let hideInfra = false;
let hideLabels = false; // labels shown by default; the checkbox hides them
let searchQuery = "";   // active search filter (empty = none)

function shown(id) { return !hideInfra || !byId.get(id).infrastructure; }
function neighbours(id) {
  const set = adj.get(id) || new Set();
  return hideInfra ? [...set].filter(shown) : [...set];
}
// Visible set for a given expanded-set (pure; used to probe what a collapse hides).
function visibleFrom(expandedSet) {
  const V = new Set();
  if (shown(data.target)) { V.add(data.target); }
  let changed = true;
  while (changed) {
    changed = false;
    expandedSet.forEach(e => {
      if (!V.has(e)) { return; }
      neighbours(e).forEach(nb => { if (!V.has(nb)) { V.add(nb); changed = true; } });
    });
  }
  return V;
}
function computeVisible() {
  const V = visibleFrom(expanded);
  [...expanded].forEach(e => { if (!V.has(e)) { expanded.delete(e); } }); // prune orphaned
  return V;
}
function hiddenCount(id, V) {
  let c = 0;
  neighbours(id).forEach(nb => { if (!V.has(nb)) { c++; } });
  return c;
}

const linkLayer = g.append("g");
const nodeLayer = g.append("g");
let linkSel = linkLayer.selectAll("path");
let nodeSel = nodeLayer.selectAll("g.node");
const drag = d3.drag().on("start", dragstarted).on("drag", dragged).on("end", dragended);

const simulation = d3.forceSimulation()
  .force("link", d3.forceLink().id(d => d.id).distance(105).strength(0.6))
  .force("charge", d3.forceManyBody().strength(-360))
  .force("center", d3.forceCenter(root.clientWidth / 2, root.clientHeight / 2))
  .force("collide", d3.forceCollide(38))
  .on("tick", ticked);

function redraw() {
  const V = computeVisible();
  const visNodes = nodes.filter(n => V.has(n.id));
  // Hand d3.forceLink node object references (not id strings) so it never has
  // to resolve — a stray string source/target throws "cannot create vx".
  const visLinks = allLinks
    .filter(l => V.has(l.a) && V.has(l.b))
    .map(l => ({...l, source: byId.get(l.a), target: byId.get(l.b)}));

  linkSel = linkLayer.selectAll("path").data(visLinks, d => d.a + "|" + d.b)
    .join(enter => enter.append("path"));
  linkSel.attr("class", d => "link " + d.direction).attr("marker-end", d => "url(#arrow-" + d.direction + ")");

  nodeSel = nodeLayer.selectAll("g.node").data(visNodes, d => d.id).join(enter => {
    const gEnter = enter.append("g").attr("class", nodeClass).call(drag);
    gEnter.append("circle").attr("class", "ring").attr("r", d => radius(d) + 4);
    gEnter.append("circle").attr("class", "core").attr("r", radius)
      .attr("fill", fillColor).attr("stroke", strokeColor)
      .attr("stroke-width", d => d.id === data.target ? 3 : 2);
    gEnter.append("text").attr("class", "lbl").attr("y", d => -(radius(d) + 8)).each(setLabel);
    const toggle = gEnter.append("g").attr("class", "toggle")
      .attr("transform", d => "translate(" + (radius(d) + 9) + "," + (-(radius(d) + 2)) + ")")
      .on("click", onToggle);
    toggle.append("circle").attr("class", "toggle-bg").attr("r", 7.5);
    toggle.append("text").attr("class", "toggle-lbl").attr("y", 3);
    gEnter.on("click", onClick).on("mouseover", onOver).on("mousemove", onMove).on("mouseout", onOut);
    return gEnter;
  });
  // The "+N" / "−" button is the only expand/collapse affordance; a plain node
  // click just selects (see onClick), so it can never wipe out the view.
  // Collapse "−" appears only when collapsing actually hides something, so pure
  // leaves (whose neighbours stay anchored elsewhere) get no useless button.
  const canExpand = d => hiddenCount(d.id, V) > 0;
  const canCollapse = d => {
    if (!expanded.has(d.id)) { return false; }
    const probe = new Set(expanded);
    probe.delete(d.id);
    return visibleFrom(probe).size < V.size;
  };
  nodeSel.classed("expandable", canExpand);
  nodeSel.select(".toggle")
    .attr("display", d => (canExpand(d) || canCollapse(d)) ? null : "none")
    .classed("collapse", canCollapse);
  nodeSel.select(".toggle-lbl").text(d => canExpand(d) ? "+" + hiddenCount(d.id, V) : "−");
  applyLabels();
  applySearch();

  // Spread denser graphs: stronger repulsion and longer links as the view grows.
  // Set nodes() before links() so forceLink initialises against the live nodes.
  const n = visNodes.length;
  simulation.nodes(visNodes);
  simulation.force("charge").strength(-360 - n * 4);
  simulation.force("link").distance(105 + Math.min(n, 60)).links(visLinks);
  simulation.force("collide").radius(38 + Math.min(n, 80) * 0.15);
  simulation.alpha(0.6).restart();

  document.getElementById("nodeCount").textContent = visNodes.length + " / " + nodes.length;
  document.getElementById("edgeCount").textContent = visLinks.length;
}

// Labels shown by default; "Скрыть подписи" hides all but the target, and
// hovering re-lights a node and its neighbours (see onOver).
function applyLabels() {
  nodeSel.classed("labeled", d => !hideLabels || d.id === data.target);
}

// Search dims everything except matches and their edges (same focus effect as
// hover). Kept separate from click-selection so redraw/mouseout can restore it.
function applySearch() {
  const matches = d => searchQuery !== "" && d.id.toLowerCase().includes(searchQuery);
  nodeSel.classed("match", matches);
  if (searchQuery === "") {
    nodeSel.classed("dim", false);
    linkSel.classed("dim", false);
    return;
  }
  const hits = new Set(nodes.filter(matches).map(n => n.id));
  nodeSel.classed("dim", d => !hits.has(d.id));
  linkSel.classed("dim", l => !(hits.has(l.a) || hits.has(l.b)));
}

function ticked() {
  linkSel.attr("d", linkPath);
  nodeSel.attr("transform", d => "translate(" + d.x + "," + d.y + ")");
}

// --- interaction -----------------------------------------------------------
function onClick(event, d) { selectNode(d); } // plain click: info only, never collapse
function onToggle(event, d) {
  event.stopPropagation(); // don't also fire the node-body click
  if (expanded.has(d.id) && hiddenCount(d.id, computeVisible()) === 0) { expanded.delete(d.id); }
  else { expanded.add(d.id); }
  selectNode(d);
  redraw();
}
function onOver(event, d) {
  showTip(event, d.returnType ? d.id + " : " + d.returnType : d.id);
  const nb = new Set(neighbours(d.id));
  nodeSel.classed("dim", n => n.id !== d.id && !nb.has(n.id));
  nodeSel.classed("labeled", n => n.id === d.id || nb.has(n.id));
  linkSel.classed("dim", l => l.a !== d.id && l.b !== d.id).classed("hl", l => l.a === d.id || l.b === d.id);
}
function onMove(event) { moveTip(event); }
function onOut() {
  hideTip();
  linkSel.classed("hl", false);
  applyLabels();
  applySearch(); // restore any active search focus (or clear if none)
}

const tip = document.getElementById("tip");
function showTip(event, text) { tip.textContent = text; tip.style.display = "block"; moveTip(event); }
function moveTip(event) { tip.style.left = (event.clientX + 14) + "px"; tip.style.top = (event.clientY + 14) + "px"; }
function hideTip() { tip.style.display = "none"; }

document.getElementById("search").addEventListener("input", event => {
  searchQuery = event.target.value.toLowerCase().trim();
  document.querySelectorAll("#nsLegend .legend-item.active").forEach(el => el.classList.remove("active"));
  applySearch();
});
document.getElementById("expandAll").addEventListener("click", () => {
  nodes.forEach(n => expanded.add(n.id));
  redraw();
});
document.getElementById("collapseAll").addEventListener("click", () => {
  expanded.clear();
  expanded.add(data.target);
  redraw();
});
document.getElementById("hideInfra").addEventListener("change", event => {
  hideInfra = event.target.checked;
  redraw();
});
document.getElementById("hideLabels").addEventListener("change", event => {
  hideLabels = event.target.checked;
  applyLabels();
});

function selectNode(d) {
  nodeSel.classed("selected", n => n.id === d.id);
  const incoming = data.edges.filter(e => e.to === d.id).length;
  const outgoing = data.edges.filter(e => e.from === d.id).length;
  const hidden = hiddenCount(d.id, computeVisible());
  document.getElementById("details").innerHTML =
    "<strong>" + escapeHtml(d.id) + "</strong>" +
    (d.returnType ? "<br>Возвращает: <code>" + escapeHtml(d.returnType) + "</code>" : "") +
    "<br>" + escapeHtml(d.file) + ":" + d.line +
    "<br>Входящие: " + incoming + " &nbsp; Исходящие: " + outgoing +
    (hidden ? "<br>Скрытых соседей: " + hidden + " (кнопка «+N» разворачивает)" : "");
}

// --- geometry / helpers ----------------------------------------------------
function nodeClass(d) { return "node " + (d.id === data.target ? "target" : d.infrastructure ? "infra" : "app"); }
function labelParts(id) {
  const sep = id.lastIndexOf("::");
  if (sep === -1) { return { cls: null, method: id.split("\\\\").pop() }; }
  const cls = id.slice(0, sep);
  const method = id.slice(sep + 2);
  // A bare magic-method name ("__construct") is meaningless without its class,
  // so always qualify those even for the target's own class.
  if (cls === targetClass && !method.startsWith("__")) { return { cls: null, method }; }
  return { cls: cls.split("\\\\").pop(), method };
}
function shortType(t) { return t.replace(/[\\w\\\\]+/g, m => m.split("\\\\").pop()); }
// Build the node label as coloured tspans: class (muted) :: method (bold) : type.
function setLabel(d) {
  const p = labelParts(d.id);
  const t = d3.select(this);
  t.selectAll("*").remove();
  if (p.cls) {
    t.append("tspan").attr("class", "lbl-cls").attr("fill", nodeColor(d)).text(p.cls);
    t.append("tspan").attr("class", "lbl-sep").text("::");
  }
  t.append("tspan").attr("class", "lbl-mth").text(p.method);
  if (d.returnType && d.returnType !== "void") {
    t.append("tspan").attr("class", "lbl-ret").attr("fill", nsColor(typeNamespace(d.returnType))).text(": " + shortType(d.returnType));
  }
}
function radius(d) { return d.id === data.target ? 9 : 6; }
function linkPath(d) {
  const s = d.source, t = d.target;
  const dx = t.x - s.x, dy = t.y - s.y;
  const len = Math.sqrt(dx * dx + dy * dy) || 1;
  const ux = dx / len, uy = dy / len;
  const sx = s.x + ux * (radius(s) + 2), sy = s.y + uy * (radius(s) + 2);
  const ex = t.x - ux * (radius(t) + 2 + arrowLength), ey = t.y - uy * (radius(t) + 2 + arrowLength);
  if (!d.curve) { return "M" + sx + " " + sy + "L" + ex + " " + ey; }
  const off = 24 * d.curve;
  const cx = (sx + ex) / 2 - uy * off, cy = (sy + ey) / 2 + ux * off;
  return "M" + sx + " " + sy + "Q" + cx + " " + cy + " " + ex + " " + ey;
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

// Namespace colour legend (only namespaces actually present as nodes),
// showing the full namespace so it is clear what each colour maps to.
(function buildNsLegend() {
  const box = document.getElementById("nsLegend");
  nsList.forEach(ns => {
    const item = document.createElement("span");
    item.className = "legend-item";
    item.innerHTML = '<i class="swatch dot" style="background:' + nsColor(ns) + '"></i><span class="ns-name">' + escapeHtml(ns || "(global)") + '</span><span class="ns-count">' + nsCount.get(ns) + '</span>';
    // Click a namespace to filter the graph by it (toggles off if already active).
    item.addEventListener("click", () => {
      const active = searchQuery === ns.toLowerCase();
      const search = document.getElementById("search");
      search.value = active ? "" : ns;
      searchQuery = active ? "" : ns.toLowerCase();
      box.querySelectorAll(".legend-item").forEach(el => el.classList.remove("active"));
      if (!active) { item.classList.add("active"); }
      applySearch();
    });
    box.appendChild(item);
  });
})();

redraw();
</script>
</body>
</html>
HTML;
    }
}
