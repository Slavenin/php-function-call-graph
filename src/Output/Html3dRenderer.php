<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PhpCallGraph\Graph\GraphSlice;

final class Html3dRenderer
{
    /** @param array{entries: list<array>, highlighted: list<int>, truncated: bool, diff?: array, changed?: list<string>}|null $overview */
    public function render(GraphSlice $slice, string $mode = 'slice', ?array $overview = null): string
    {
        $json = (new JsonRenderer())->render($slice);

        return strtr(<<<'HTML'
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Граф вызовов · 3D</title>
<style>
* { box-sizing: border-box; }
body { margin: 0; color: #e5f1fc; font: 14px system-ui, sans-serif; background: #08121f; }
#app { display: grid; grid-template-columns: minmax(295px, 320px) minmax(0, 1fr); height: 100dvh; overflow: hidden; }
aside { background: #101f30; border-right: 1px solid #253951; padding: 18px; overflow: auto; min-height: 0; z-index: 1; }
h1 { font-size: 19px; margin: 0 0 15px; }
h1 b { color: #67d2ee; }
h2 { font-size: 15px; overflow-wrap: anywhere; margin: 12px 0 5px; }
small, #meta { display: block; color: #a9bed4; overflow-wrap: anywhere; line-height: 1.55; font-size: 12px; }
#meta, #edgeDetails { white-space: pre-wrap; overflow-wrap: anywhere; }
button, input[type=search] { background: #172d44; border: 1px solid #314861; border-radius: 7px; color: inherit; padding: 8px; font: inherit; cursor: pointer; min-width: 0; }
button:hover, button.active { background: #215670; border-color: #6dd9ef; }
button:disabled { opacity: .48; cursor: default; }
button:focus-visible, input:focus-visible { outline: 2px solid #6dd9ef; outline-offset: 2px; }
input[type=search] { width: 100%; margin-bottom: 8px; cursor: text; }
.toolbar { display: flex; gap: 6px; margin: 5px 0 8px; }
.toolbar button { flex: 1; font-size: 13px; }
fieldset { margin: 12px 0 0; padding: 0; border: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 5px 8px; }
legend { padding: 0; margin-bottom: 5px; font-size: 12px; font-weight: 650; }
fieldset label { font-size: 11px; display: flex; align-items: center; gap: 4px; }
fieldset label[hidden] { display: none; }
fieldset input { margin: 0; accent-color: var(--color); }
#vendorFilter { display: block; margin-top: 12px; font-size: 12px; }
#vendorFilter[hidden] { display: none; }
#vendor { accent-color: #9fb0c6; vertical-align: middle; }
#list button, #matches button { width: 100%; margin: 2px 0; overflow-wrap: anywhere; text-align: left; font-size: 12px; padding: 7px; background: transparent; border: 0; border-left: 3px solid var(--color); }
#list button:hover, #matches button:hover { background: #22405c; }
#matches { max-height: 156px; overflow: auto; }
#stage { min-width: 0; min-height: 0; position: relative; overflow: hidden; }
#app.embedded:not(.showDetails) { grid-template: 1fr / minmax(0, 1fr); }
#app.embedded:not(.showDetails) aside, #app:not(.embedded) #panelToggle { display: none; }
#graphTools { position: absolute; top: 8px; right: 8px; z-index: 2; display: flex; flex-direction: column;
  align-items: flex-end; gap: 5px; max-width: calc(100% - 16px); max-height: calc(100% - 16px); pointer-events: none; }
#graphTools > * { pointer-events: auto; }
#graphLegend { overflow: auto; max-width: 100%; color: #e5f1fc; background: #101f30;
  border: 1px solid #314861; border-radius: 7px; font-size: 12px; }
#graphLegend summary { cursor: pointer; padding: 6px 9px; font-weight: 600; }
#graphLegend summary:focus-visible { outline: 2px solid #6dd9ef; outline-offset: -2px; }
#graphLegend .key { padding: 0 10px 8px; }
#graphLegend h2 { font-size: 12px; margin: 4px 0; }
#graphLegend ul { list-style: none; padding: 0; margin: 0 0 6px; }
#graphLegend li { display: flex; align-items: center; gap: 7px; min-height: 19px; }
#graphLegend li::before { content: ""; flex: 0 0 9px; height: 9px; border-radius: 50%; background: var(--color); }
#graphLegend #linkKey li::before { flex-basis: 18px; height: 3px; border-radius: 1px; }
#graphLegend p { max-width: 26ch; margin: 4px 0; color: #b3cde4; }
#layoutControls { margin: 14px 0; font-size: 13px; }
#layout { display: flex; flex-wrap: wrap; }
#layout label { font-size: inherit; padding: 5px 2px; cursor: pointer; }
.spacing { display: flex; align-items: center; flex-wrap: wrap; gap: 5px; margin-top: 9px; }
.spacing button { padding: 3px 8px; }
#spacing { flex: 1 1 60px; min-width: 40px; accent-color: #67d2ee; }
#spacingValue { min-width: 3ch; text-align: right; font-variant-numeric: tabular-nums; }
#graph, #labels { position: absolute; inset: 0; }
#counter { position: absolute; top: 12px; left: 16px; pointer-events: none; color: #b3cde4; font-size: 12px; background: #08121fcc; padding: 7px; border-radius: 7px; }
#labels { pointer-events: none; }
#labels span { position: absolute; color: #ecf5ff; white-space: nowrap; transform: translateX(-50%); font-size: 12px; padding: 3px 6px; border-radius: 5px; background: #0d1d30ed; }
#labels .route { color: #ffb66c; }
#labels .vendor { color: #b6c4d6; }
#labels .context { color: #a0a8b2; background: #111921ed; }
#labels .highlighted { color: #9ef4e7; }
#labels .entry { color: #c3d7ff; }
#labels .candidate { color: #e6cfff; }
#labels .goal { color: #ffdf8a; }
#labels .diff-focus { color: #ff8585; box-shadow: inset 0 -2px currentColor; }
#labels .main { font-size: 14px; font-weight: 650; }
#tooltip {
  position: absolute; z-index: 3; pointer-events: none; box-sizing: border-box;
  width: max-content; max-width: min(460px, calc(100% - 20px)); max-height: calc(100% - 20px);
  overflow: hidden; overflow-wrap: anywhere; white-space: pre-line;
  padding: 12px 15px; border: 1px solid #506985; border-radius: 9px;
  background: #112439; color: #f0f6ff; box-shadow: 0 6px 24px #0006; font: 14px/1.55 system-ui, sans-serif;
}
#tooltip strong { display: block; color: #ffb66c; font-size: 12px; }
#tooltip strong:not(:first-child) { margin-top: 7px; }
hr { border: 0; border-top: 1px solid #30445a; margin: 13px 0; }
#list, #edgeDetails { margin-top: 8px; }
#err { color: #ff997f; line-height: 1.4; }
@media (max-width: 680px) { #app { grid-template-columns: 1fr; grid-template-rows: 36dvh minmax(0, 1fr); } aside { padding: 10px; border-right: 0; border-bottom: 1px solid #253951; } }
</style>
</head>
<body>
<div id="app" class="/* graph class */">
<aside id="details">
  <h1>Граф вызовов <b>3D</b></h1>
  <p id="err" role="status" hidden></p>
  <div id="controls">
    <input id="q" type="search" placeholder="Найти класс, метод или очередь" aria-label="Найти класс, метод или очередь" autocomplete="off">
    <div id="matches" aria-live="polite"></div>
    <div class="toolbar">
      <button id="near" type="button">Соседи</button>
      <button id="all" type="button" title="Все узлы в пределах глубины, заданной через --depth">Весь срез</button>
    </div>
    <div class="toolbar"><button id="back" type="button">← Назад</button><button id="reset" type="button">К началу</button></div>
    <div id="layoutControls" hidden>
      <fieldset id="layout">
        <legend>Раскладка</legend>
        <label><input id="flowLayout" type="radio" name="layout" value="flow" checked>Слева направо</label>
        <label><input id="freeLayout" type="radio" name="layout" value="free">Свободная</label>
      </fieldset>
      <div class="spacing">
        <label for="spacing">Шаг веток</label>
        <button id="lessSpacing" type="button" aria-label="Уменьшить шаг веток">−</button>
        <input id="spacing" type="range" min="60" max="240" step="15" value="120">
        <button id="moreSpacing" type="button" aria-label="Увеличить шаг веток">+</button>
        <output id="spacingValue" for="spacing">120</output>
      </div>
    </div>
    <fieldset id="filters">
      <legend>Связи</legend>
      <label style="--color:#98b0cc"><input type="checkbox" value="static" checked>Статические</label>
      <label style="--color:#56dbad"><input type="checkbox" value="confirmed" checked>Подтверждённые</label>
      <label style="--color:#c6a9ff"><input type="checkbox" value="runtime" checked>Только в тестах</label>
      <label style="--color:#fb923c"><input type="checkbox" value="async" checked>Асинхронные</label>
      <label id="implementsFilter" hidden style="--color:#f090bc"><input type="checkbox" value="implements" checked>Реализации контрактов</label>
    </fieldset>
    <label id="vendorFilter" hidden><input id="vendor" type="checkbox"> Показать vendor</label>
    <hr>
    <h2 id="title"></h2>
    <small id="meta"></small>
    <small id="edgeDetails"></small>
    <hr>
    <small><b style="color:#75c5fa">← Вызывают</b>　<b style="color:#5ce1c4">→ Вызывает</b>　<b style="color:#ffb66c">◇ Маршрут</b></small>
    <div id="list"></div>
  </div>
</aside>
<main id="stage" tabindex="0" aria-label="Граф вызовов. Стрелки сдвигают граф">
  <div id="graph" aria-label="Трёхмерный граф вызовов"></div>
  <div id="labels" aria-hidden="true"></div>
  <div id="tooltip" role="tooltip" hidden></div>
  <div id="counter"></div>
  <div id="graphTools">
    <button id="panelToggle" type="button" aria-controls="details" aria-expanded="false">Детали графа</button>
    <details id="graphLegend" hidden>
      <summary>Легенда</summary>
      <div class="key">
        <h2>Узлы</h2><ul id="nodeKey"></ul>
        <p id="vendorKey" hidden>Узлы vendor показаны темнее.</p>
        <h2>Связи</h2><ul id="linkKey"></ul>
        <p id="noLinks">В этом виде связей нет.</p>
        <p id="routeKey" hidden></p>
        <p id="contextKey" hidden>Приглушённые линии — связи вне выделенного пути.</p>
        <h2>Управление</h2>
        <p>Стрелки — сдвиг, с Shift — быстрее.</p>
        <p>Перетаскивание — вращение.</p>
        <p>Колесо мыши — масштаб.</p>
        <p id="nodeClickKey">Клик по узлу — переход к соседям.</p>
      </div>
    </details>
  </div>
</main>
</div>
<script src="https://cdn.jsdelivr.net/npm/3d-force-graph@1.80.3/dist/3d-force-graph.min.js"></script>
<script>
const data = /* graph data */;
const mode = /* graph mode */;
const overview = /* graph overview */;
const isPath = mode === "path";
const isOverview = mode === "overview";
if (isOverview) window.graphOverview = overview;
const highlightedEdges = new Set(overview?.highlighted);
const goalIds = new Set(overview?.changed ?? [data.target]);
const diffFocus = overview?.diff ? data.target : null;
const entryIds = new Set((overview?.entries ?? []).map(entry => entry.name));
const candidateIds = new Set((overview?.entries ?? []).filter(entry => entry.kind === "candidate").map(entry => entry.name));
const $ = id => document.getElementById(id);
const counter = $("counter");
const stage = $("stage");
const colors = {
  focus: "#ff8585",
  incoming: "#75c5fa", outgoing: "#5ce1c4", both: "#bd9aff", selected: "#ffdf8a", neutral: "#607c9f",
  static: "#98b0cc", confirmed: "#56dbad", runtime: "#c6a9ff", async: "#fb923c", implements: "#f090bc",
  context: "#636e7b", highlight: "#45e2c6", entry: "#94b8ff", candidate: "#ce9bff",
};
const evidenceNames = { static: "Статическая связь", confirmed: "Подтверждена тестами", runtime: "Только в тестах", async: "Асинхронный переход" };
const short = id => id.split("\\").at(-1);

function showDetails(open) {
  const classes = $("app").classList;
  if (classes.contains("showDetails") === open) return;
  classes.toggle("showDetails", open);
  $("panelToggle").setAttribute("aria-expanded", String(open));
  $("panelToggle").textContent = open ? "Скрыть детали" : "Детали графа";
  document.dispatchEvent(new CustomEvent("graph-details", { detail: open }));
}

$("panelToggle").onclick = () => showDetails(!$("app").classList.contains("showDetails"));

function createModel(slice, showVendor = true) {
  const nodes = new Map();
  for (const node of slice.nodes) {
    if (!showVendor && node.vendor && node.id !== slice.target) continue;
    nodes.set(node.id, { ...node, name: (node.vendor ? "📦 " : "") + short(node.id), kind: "method" });
  }
  const routes = new Map();
  const edges = [];
  for (const [index, edge] of slice.edges.entries()) {
    if (!nodes.has(edge.from) || !nodes.has(edge.to)) continue;
    const highlighted = highlightedEdges.has(index);
    if (edge.kind !== "async") {
      edges.push({ ...edge, type: edge.kind === "implements" ? "implements" : edge.evidence, highlighted });
      continue;
    }
    const route = edge.route ?? edge.label;
    const queue = edge.queue ?? null;
    const key = JSON.stringify([route, queue, edge.to]);
    if (!routes.has(key)) {
      const node = {
        id: "@route:" + key,
        name: "◇ " + route,
        route,
        queue,
        handler: edge.to,
        kind: "route",
        publications: [],
      };
      routes.set(key, node);
      nodes.set(node.id, node);
    }
    const node = routes.get(key);
    const publication = { ...edge, type: "async", routeId: node.id, route, queue, highlighted };
    edges.push(publication);
    node.publications.push(publication);
  }
  return { nodes, edges };
}

function neighborhood(model, selected, full, statuses, goals = []) {
  const edges = model.edges.filter(edge => statuses.has(edge.type)
    && (full || edge.from === selected || edge.to === selected || edge.routeId === selected));
  const ids = new Set([selected, ...(full ? goals : [])]);
  const directions = new Map();
  const contracts = new Map();
  const groupedLinks = new Map();
  const pairs = new Map();
  const highlightedNodes = new Set();
  function direction(id, flag) {
    if (id !== selected) directions.set(id, (directions.get(id) || 0) | flag);
  }
  function link(source, target, type, edge) {
    const key = JSON.stringify([source, target, type]);
    if (!groupedLinks.has(key)) {
      const pair = JSON.stringify([source, target].sort());
      const item = { source, target, type, sites: [], near: source === selected || target === selected, curvature: 0, highlighted: false };
      groupedLinks.set(key, item);
      if (!pairs.has(pair)) pairs.set(pair, []);
      pairs.get(pair).push(item);
    }
    const item = groupedLinks.get(key);
    item.sites.push(edge);
    if (edge.highlighted) {
      item.highlighted = true;
      highlightedNodes.add(source);
      highlightedNodes.add(target);
    }
  }
  for (const edge of edges) {
    const {from, to, type, routeId} = edge;
    ids.add(from);
    ids.add(to);
    if (routeId !== undefined) {
      ids.add(routeId);
      link(from, routeId, type, edge);
      link(routeId, to, type, edge);
    } else {
      link(from, to, type, edge);
    }

    if (type === "implements") {
      if (selected === from) contracts.set(to, "Контракт · ");
      if (selected === to) contracts.set(from, "Реализация · ");
      continue;
    }
    if (selected === from || selected === routeId) direction(to, 2);
    if (selected === to || selected === routeId) direction(from, 1);
    if (selected === from && routeId !== undefined) direction(routeId, 2);
    if (selected === to && routeId !== undefined) direction(routeId, 1);
  }
  for (const group of pairs.values()) {
    if (group.length > 1 || group[0].source === group[0].target) {
      group.forEach((item, index) => { item.curvature = 0.18 + index * 0.13; });
    }
  }
  return { ids, edges, directions, contracts, highlightedNodes, links: [...groupedLinks.values()] };
}

function point(node, x, y, z) {
  return { ...node, x, y, z, fx: x, fy: y, fz: z };
}

function routePositions(model, view, goals = [data.target], spacing = 120) {
  const incoming = new Map();
  for (const link of view.links) {
    if (!link.highlighted) continue;
    if (!incoming.has(link.target)) incoming.set(link.target, []);
    incoming.get(link.target).push(link.source);
  }
  const layers = [[...goals]];
  const visited = new Set(layers[0]);
  for (const layer of layers) {
    const previous = [];
    for (const id of layer) {
      for (const caller of incoming.get(id) ?? []) {
        if (visited.has(caller)) continue;
        visited.add(caller);
        previous.push(caller);
      }
    }
    if (previous.length) layers.push(previous);
  }
  const positions = new Map();
  const maxDistance = layers.length - 1;
  const step = Math.min(185, 1650 / Math.max(1, maxDistance));
  layers.forEach((layer, distance) => {
    const spread = Math.min(140, 760 / Math.max(1, layer.length - 1));
    layer.forEach((id, index) => {
      const x = (maxDistance / 2 - distance) * step;
      const node = model.nodes.get(id);
      const y = (index - (layer.length - 1) / 2) * spread + (node.kind === "route" ? 60 : 0);
      positions.set(id, point(node, x * spacing / 120, y * spacing / 120, 0));
    });
  });
  return positions;
}

// Keep the route fixed. Only constrain the longitudinal axis of the surrounding calls.
function flowPositions(model, view, positions, spacing) {
  const next = new Map(), previous = new Map();
  for (const {source, target} of view.links) {
    if (!next.has(source)) next.set(source, []);
    if (!previous.has(target)) previous.set(target, []);
    next.get(source).push(target);
    previous.get(target).push(source);
  }
  const origin = positions.get(data.target).x;
  function expand(adjacency, direction) {
    const queue = [data.target];
    const depth = new Map([[data.target, 0]]);
    for (const id of queue) {
      for (const other of adjacency.get(id) ?? []) {
        if (depth.has(other)) continue;
        const level = depth.get(id) + 1;
        depth.set(other, level);
        queue.push(other);
        if (positions.has(other)) continue;
        const fx = origin + direction * level * spacing;
        positions.set(other, { ...model.nodes.get(other), fx });
      }
    }
  }
  expand(next, 1);
  expand(previous, -1);
}

function placeNodes(model, view, selected, full) {
  if (isOverview && full) {
    if (!$("flowLayout").checked) return [...view.ids].map(id => ({ ...model.nodes.get(id) }));
    const spacing = $("spacing").valueAsNumber;
    const positions = routePositions(model, view, overview?.diff ? [data.target] : goalIds, spacing);
    flowPositions(model, view, positions, spacing);
    return [...view.ids].map(id => positions.get(id) ?? { ...model.nodes.get(id) });
  }
  const placement = new Map([[selected, point(model.nodes.get(selected), 0, 0, 0)]]);
  const ids = [...view.ids].filter(id => id !== selected);
  if (isPath && full) {
    const order = new Map(data.nodes.map((node, index) => [node.id, index]));
    const center = (order.size - 1) / 2;
    return [...view.ids].map(id => {
      const node = model.nodes.get(id);
      const at = node.kind === "route" ? order.get(node.handler) - 0.5 : order.get(id);
      return point(node, (at - center) * 102, node.kind === "route" ? 16 : 0, 0);
    });
  }
  if (full) return [placement.get(selected), ...ids.map(id => ({ ...model.nodes.get(id) }))];

  const methods = ids.filter(id => model.nodes.get(id).kind === "method");
  const routes = ids.filter(id => model.nodes.get(id).kind === "route");
  const starts = new Map();
  for (const edge of view.edges) {
    if (edge.routeId === undefined) continue;
    if (!starts.has(edge.routeId)) starts.set(edge.routeId, new Set());
    starts.get(edge.routeId).add(edge.from);
  }
  const incoming = routes.filter(id => model.nodes.get(id).handler === selected && [...starts.get(id)].some(sender => sender !== selected));
  if (incoming.some(id => starts.get(id).size > 1)) {
    // Keep publishers of the same route together so their midpoint cannot fall on the handler.
    const groups = incoming.sort((a, b) => starts.get(b).size - starts.get(a).size);
    const grouped = new Set(groups.flatMap(id => [...starts.get(id)]));
    const solo = methods.filter(id => !grouped.has(id));
    const sector = Math.PI * 2 / (groups.length + solo.length);
    const angularSpread = Math.min(Math.PI / 2, sector * 0.8);
    const onRing = (id, angle, radius, depth = 0) => {
      placement.set(id, point(model.nodes.get(id), radius * Math.cos(angle), radius * Math.sin(angle), depth));
    };
    groups.forEach((id, index) => {
      const direction = Math.PI + index * sector;
      onRing(id, direction, 84);
      const senders = [...starts.get(id)].filter(sender => !placement.has(sender));
      senders.forEach((sender, at) => {
        const offset = (at - (senders.length - 1) / 2) * angularSpread / Math.max(1, senders.length - 1);
        onRing(sender, direction + offset, 178);
      });
    });
    solo.forEach((id, index) => onRing(id, Math.PI + (groups.length + index) * sector, 164, 44 * Math.cos(index * 1.7)));
  } else {
    methods.forEach((id, index) => {
      const i = index + 1;
      const angle = i * 2.3999632;
      const radius = 65 + 116 * Math.sqrt(i / Math.max(1, methods.length));
      placement.set(id, point(model.nodes.get(id), radius * Math.cos(angle), radius * Math.sin(angle), 70 * Math.cos(1.7 * i)));
    });
  }
  const routeOffsets = new Map();
  for (const id of routes) {
    if (placement.has(id)) continue;
    const route = model.nodes.get(id);
    const senders = [...starts.get(id)].map(sender => placement.get(sender));
    const handler = placement.get(route.handler);
    const sender = senders.reduce((sum, node) => ({x: sum.x + node.x, y: sum.y + node.y, z: sum.z + node.z}), {x: 0, y: 0, z: 0});
    const key = JSON.stringify([route.handler, [...senders.map(node => node.id)].sort()]);
    const offset = routeOffsets.get(key) || 0;
    routeOffsets.set(key, offset + 1);
    const stagger = offset % 2 === 0 ? 13 + offset * 9 : -13 - offset * 9;
    placement.set(id, point(route, (sender.x / senders.length + handler.x) / 2,
      (sender.y / senders.length + handler.y) / 2 + stagger, (sender.z / senders.length + handler.z) / 2));
  }
  return [...placement.values()];
}

function siteDetails(edge) {
  return (edge.file ? edge.file + ":" + edge.line : "Место вызова неизвестно")
    + (edge.hits ? " · Выполнений: " + edge.hits : "");
}

function routeDetails(node) {
  return ["Очередь: " + (node.queue ?? "имя не указано"), "Маршрут: " + node.route, "Обработчик: " + node.handler].join("\n");
}

function routeLabel(route) {
  const suffix = route.length > 32 ? (route.match(/[^.:/]+[.:/]+[^.:/]+$/)?.[0] ?? route) : route;
  return "◇ " + (suffix.length > 42 ? "…" + suffix.slice(-41) : suffix);
}

function linkDetails(link) {
  const first = link.sites[0];
  if (first.type === "implements") {
    return "Реализация контракта\n" + first.from + "\nКонтракт · " + first.to + "\n" + first.file + ":" + first.line;
  }
  let overview = evidenceNames[link.type];
  if (first.type === "async") {
    overview = "Очередь: " + (first.queue ?? "имя не указано");
    if (first.route !== first.queue) overview += "\nМаршрут: " + first.route;
  }
  return [overview, ...link.sites.map(edge => edge.from + " → " + edge.to + " · " + siteDetails(edge))].join("\n");
}

// Three.js uses a vertical FOV. Limit the horizontal angle in wide IDE panes.
function verticalFov(aspect, defaultFov) {
  const halfAngle = Math.PI / 360;
  return Math.min(defaultFov, Math.atan(Math.tan(40 * halfAngle) / aspect) / halfAngle);
}

function sourceNavigation() {
  try {
    return typeof window.parent.pcgOpenSource === "function" ? window.parent.pcgOpenSource : null;
  } catch {
    return null;
  }
}

function nodeClicks(select, source = sourceNavigation) {
  let pending = null;
  return node => {
    const openSource = node.kind === "method" && node.file ? source() : null;
    if (pending) {
      clearTimeout(pending.timer);
      const previous = pending.node;
      pending = null;
      if (openSource && previous.id === node.id) {
        openSource(node.file, node.line, node.id);
        return;
      }
    }
    if (!openSource) {
      select(node);
      return;
    }
    // Opening details can resize the canvas before a second click hits the node.
    const timer = setTimeout(() => {
      pending = null;
      select(node);
    }, 350);
    pending = { node, timer };
  };
}

function renderOnDemand(render) {
  const frameInterval = 1000 / 30;
  const idleDelay = 200;
  let nextFrameAt = performance.now() + frameInterval;
  let activeUntil = 0;
  let timer = null;

  function scheduleFrame() {
    timer = setTimeout(drawFrame, Math.max(0, Math.ceil(nextFrameAt - performance.now())));
  }

  function drawFrame() {
    const now = performance.now();
    if (document.hidden) {
      timer = null;
      return;
    }
    if (now < nextFrameAt) {
      scheduleFrame();
      return;
    }
    nextFrameAt = now + frameInterval;
    try {
      render();
    } finally {
      if (nextFrameAt < activeUntil && !document.hidden) scheduleFrame();
      else timer = null;
    }
  }

  function wake() {
    if (document.hidden) return;
    activeUntil = performance.now() + idleDelay;
    if (timer === null) scheduleFrame();
  }

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      clearTimeout(timer);
      timer = null;
    } else {
      wake();
    }
  });

  return wake;
}

function renderGraph(model) {
  let selected = data.target;
  let full = mode !== "slice";
  let history = [];
  const measure = document.createElement("canvas").getContext("2d");
  const tip = $("tooltip");
  let pointerX = 0, pointerY = 0;
  let display = [];
  let displayById;
  let view;
  let labelsDirty = true;
  let fitDistance = 0;
  let fitOnStop = true;

  const graph = new ForceGraph3D($("graph"), { controlType: "orbit" })
    .backgroundColor("#08121f")
    .showNavInfo(false)
    .enableNodeDrag(false)
    .nodeResolution(12)
    .nodeVal(nodeValue)
    .nodeColor(node => nodeColor(node.id))
    .nodeOpacity(1)
    .nodeLabel(() => "")
    .linkColor(link => colors[link.type] + (isOverview && !link.highlighted ? "73" : ""))
    .linkOpacity(isOverview ? 0.96 : 0.62)
    .linkWidth(link => link.type === "implements" ? 1.5 : isOverview ? (link.highlighted ? 3 : 0) : (isPath || link.near || link.type === "async" ? 0.85 : 0))
    .linkDirectionalArrowLength(link => link.type === "implements" ? 0 : isOverview ? (link.highlighted ? 13 : 0) : (isPath || link.near || link.type === "async" ? 5 : 0))
    .linkDirectionalArrowRelPos(0.73)
    .linkCurvature("curvature")
    .linkLabel(() => "")
    .onNodeClick(nodeClicks(node => {
      go(node.id);
      if (isOverview) showDetails(true);
    }))
    .onNodeHover(node => showTip(node))
    .onLinkHover(link => showTip(link))
    .onLinkClick(link => {
      $("edgeDetails").textContent = linkDetails(link);
      if (mode !== "slice") showDetails(true);
    })
    .onEngineStop(() => { if (full && fitOnStop) fitWholeGraph(); scheduleLabels(); });

  graph.pauseAnimation();
  const wakeRender = renderOnDemand(() => {
    // Resuming draws one frame synchronously. Cancel the library's next frame.
    graph.resumeAnimation().pauseAnimation();
    if (labelsDirty) drawLabels();
  });
  for (const event of ["pointermove", "pointerdown", "pointerup", "pointerleave", "wheel"]) {
    stage.addEventListener(event, wakeRender, { passive: true });
  }
  graph.controls().addEventListener("start", wakeRender);
  graph.controls().addEventListener("end", wakeRender);

  const defaultFov = graph.camera().fov;
  const defaultTangent = Math.tan(defaultFov * Math.PI / 360);

  function positionTip() {
    if (tip.hidden) return;
    const place = (at, size, limit) => Math.max(10, Math.min(limit - size - 10,
      at + 18 + size <= limit - 10 ? at + 18 : at - size - 18));
    tip.style.left = place(pointerX, tip.offsetWidth, stage.clientWidth) + "px";
    tip.style.top = (pointerY >= tip.offsetHeight + 70 ? pointerY - tip.offsetHeight - 60
      : Math.min(pointerY + 60, stage.clientHeight - tip.offsetHeight - 10)) + "px";
  }

  function appendName(value) {
    for (const part of value.split(/(?<=\\|\.|::)/)) {
      tip.append(part, document.createElement("wbr"));
    }
  }

  function showTip(item) {
    tip.hidden = !item;
    tip.replaceChildren();
    if (!item) return;
    if (item.kind === "route") {
      for (const [label, value] of [["Очередь", item.queue], ["Маршрут", item.route], ["Обработчик", item.handler]]) {
        if (!value || (label === "Маршрут" && value === item.queue)) continue;
        const heading = document.createElement("strong");
        heading.textContent = label;
        tip.append(heading);
        appendName(value);
      }
    } else if (item.sites) {
      tip.textContent = linkDetails(item);
    } else {
      if (candidateIds.has(item.id)) {
        const heading = document.createElement("strong");
        heading.textContent = "Возможный вход";
        tip.append(heading);
      }
      appendName(item.id);
    }
    positionTip();
  }

  stage.addEventListener("pointermove", event => {
    const rect = stage.getBoundingClientRect();
    pointerX = event.clientX - rect.left;
    pointerY = event.clientY - rect.top;
    positionTip();
  });
  stage.addEventListener("pointerleave", () => showTip(null));

  function nodeValue(node) {
    if (isOverview) {
      if (goalIds.has(node.id)) return 36;
      if (node.kind === "route") return view.highlightedNodes.has(node.id) ? 30 : 2;
      if (entryIds.has(node.id)) return 25;
      return view.highlightedNodes.has(node.id) ? 18 : 0.9;
    }
    return node.kind === "route" ? (node.id === selected ? 33 : 15) : node.id === selected ? 22 : full && !isPath ? 0.9 : 4;
  }

  function nodeRole(id) {
    const node = model.nodes.get(id);
    if (isOverview) {
      if (id === diffFocus) return "focus";
      if (goalIds.has(id)) return "selected";
      if (candidateIds.has(id)) return "candidate";
      if (entryIds.has(id)) return "entry";
      if (node.kind === "route") return "async";
      return view.highlightedNodes.has(id) ? "highlight" : "context";
    }
    if (node.kind === "route") return "async";
    return id === selected ? "selected" : ["neutral", "incoming", "outgoing", "both"][view.directions.get(id) || 0];
  }

  function nodeColor(id) {
    const color = colors[nodeRole(id)];
    return !isOverview && model.nodes.get(id).vendor ? color.replace(/[0-9a-f]{2}/g,
      channel => Math.round(parseInt(channel, 16) * 0.65).toString(16).padStart(2, "0")) : color;
  }

  function legendRows(list, labels, roles) {
    list.replaceChildren();
    for (const [role, text] of Object.entries(labels)) {
      if (!roles.has(role)) continue;
      const item = document.createElement("li");
      item.style.setProperty("--color", colors[role]);
      item.textContent = text;
      list.append(item);
    }
  }

  function updateLegend() {
    const roles = new Set(display.map(node => nodeRole(node.id)));
    legendRows($("nodeKey"), {
      focus: "Выбранный метод", selected: diffFocus ? "Другой изменённый метод" : isOverview ? "Целевой метод" : "Выбранный метод",
      entry: "Точка входа", candidate: "Возможная точка входа", highlight: "Метод на пути к цели",
      incoming: "Вызывает выбранный метод", outgoing: "Вызывается выбранным методом", both: "Вызовы в обе стороны",
      async: "Маршрут очереди", context: "Другой метод", neutral: "Другой метод",
    }, roles);
    $("vendorKey").hidden = isOverview || !display.some(node => node.vendor);
    legendRows($("linkKey"), {
      static: "Статический вызов", confirmed: "Подтверждён тестами", runtime: "Только в тестах",
      async: "Через очередь", implements: "Реализация контракта",
    }, new Set(view.links.map(link => link.type)));
    $("noLinks").hidden = view.links.length > 0;
    $("routeKey").hidden = !isOverview || !view.links.some(link => link.highlighted && link.type !== "implements");
    $("contextKey").hidden = !isOverview || !view.links.some(link => !link.highlighted);
  }

  function go(id) {
    if (id !== selected) history.push(selected);
    selected = id;
    const keepLayout = isOverview && full;
    full = isPath || isOverview;
    $("q").value = "";
    $("matches").replaceChildren();
    draw(keepLayout);
  }

  function row(parent, id, label, color) {
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = label;
    button.style.setProperty("--color", color);
    button.title = model.nodes.get(id).kind === "route" ? routeDetails(model.nodes.get(id)) : id;
    button.onclick = () => go(id);
    parent.append(button);
  }

  function scheduleLabels() {
    labelsDirty = true;
    wakeRender();
  }

  function drawLabels() {
    labelsDirty = false;
    const root = $("labels");
    const boxes = [];
    const elements = document.createDocumentFragment();
    const camera = graph.camera();
    const hasRoutes = isOverview && view.highlightedNodes.size > 0;
    const showContextLabels = !hasRoutes || !full || camera.position.distanceTo(graph.controls().target) < fitDistance * 0.57;
    const queues = isOverview ? [...view.highlightedNodes].filter(id => model.nodes.get(id).kind === "route") : [];
    const candidates = isOverview
      ? new Set([diffFocus ?? selected, selected, ...goalIds, ...entryIds, ...queues, ...view.highlightedNodes, ...(showContextLabels ? displayById.keys() : [])])
      : new Set([selected, ...displayById.keys()]);
    const protectedPoints = [];
    if (hasRoutes) {
      for (const id of view.highlightedNodes) {
        const node = displayById.get(id);
        if (node) protectedPoints.push({id, ...graph.graph2ScreenCoords(node.x, node.y, node.z)});
      }
    }
    const direction = camera.getWorldDirection(camera.position.clone());
    for (const id of candidates) {
      if (boxes.length >= 40) break;
      const node = displayById.get(id);
      if (!node) continue;
      let {x, y} = graph.graph2ScreenCoords(node.x, node.y, node.z);
      const ahead = direction.dot(camera.position.clone().set(node.x, node.y, node.z).sub(camera.position));
      if (!Number.isFinite(x + y + ahead) || ahead <= 0 || x < 0 || x > stage.clientWidth || y < 0 || y > stage.clientHeight) continue;
      let name = node.kind === "route" ? routeLabel(node.route) : node.name;
      const onRoute = hasRoutes && view.highlightedNodes.has(id);
      measure.font = id === selected ? "650 14px system-ui" : "12px system-ui";
      const limit = Math.min(520, stage.clientWidth - 12);
      let width = measure.measureText(name).width + 16;
      if (width > limit) {
        const keep = Math.max(2, Math.floor(name.length * (limit - 32) / width));
        name = name.slice(0, Math.max(node.vendor ? 3 : 1, Math.floor(keep / 3))) + "…" + name.slice(-Math.ceil(keep * 2 / 3));
        width = measure.measureText(name).width + 16;
      }
      x = Math.max(width / 2, Math.min(stage.clientWidth - width / 2, x));
      const gap = id === selected || node.kind === "route" || onRoute ? 15 : 9;
      const positions = [y + gap, y - gap - 24];
      if (onRoute) positions.push(y + gap + 27, y - gap - 51);
      const top = positions.find(t => t >= 0 && t + 26 <= stage.clientHeight
        && (id === diffFocus || !protectedPoints.some(p => p.id !== id && Math.abs(p.x - x) < width / 2 + 9 && p.y > t - 9 && p.y < t + 33))
        && !boxes.some(box => Math.abs(box.x - x) < (box.width + width) / 2 && Math.abs(box.top - t) < 27));
      if (top === undefined) continue;
      boxes.push({x, top, width});
      const label = document.createElement("span");
      label.textContent = name;
      label.style.left = x + "px";
      label.style.top = top + "px";
      label.classList.toggle("main", id === selected || (isOverview && goalIds.has(id)));
      label.classList.toggle("route", node.kind === "route");
      label.classList.toggle("vendor", node.vendor === true);
      if (isOverview) {
        label.classList.toggle("context", !goalIds.has(id) && !entryIds.has(id) && !view.highlightedNodes.has(id));
        label.classList.toggle("highlighted", node.kind !== "route" && view.highlightedNodes.has(id));
        label.classList.toggle("entry", entryIds.has(id));
        label.classList.toggle("candidate", candidateIds.has(id));
        label.classList.toggle("goal", goalIds.has(id));
        label.classList.toggle("diff-focus", id === diffFocus);
      }
      elements.append(label);
    }
    root.replaceChildren(elements);
  }

  function fitWholeGraph() {
    const tangent = Math.tan(graph.camera().fov * Math.PI / 360);
    const ratio = stage.clientHeight / Math.max(stage.clientWidth, 1);
    let center = 0;
    if (isOverview && $("flowLayout").checked) {
      const xs = display.map(node => node.x);
      center = (Math.min(...xs) + Math.max(...xs)) / 2;
    }
    let distance = 90;
    for (const node of display) {
      distance = Math.max(distance, node.z + Math.max(Math.abs(node.y) + 22, (Math.abs(node.x - center) + 22) * ratio) * 1.12 / tangent);
    }
    fitDistance = distance;
    graph.cameraPosition({ x: center, y: 0, z: distance }, { x: center, y: 0, z: 0 }, 0);
  }

  function draw(keepLayout = false, keepCamera = false) {
    showTip(null);
    const statuses = new Set([...document.querySelectorAll("#filters input:checked")].map(input => input.value));
    const selectable = id => model.nodes.has(id) && (model.nodes.get(id).kind !== "route" || statuses.has("async"));
    history = history.filter(selectable);
    if (!selectable(selected)) selected = history.pop() ?? data.target;
    view = neighborhood(model, selected, full, statuses, overview?.changed);
    if (!keepLayout) {
      display = placeNodes(model, view, selected, full);
      displayById = new Map(display.map(node => [node.id, node]));
    }

    updateLegend();
    const node = model.nodes.get(selected);
    $("title").textContent = node.name;
    $("meta").textContent = node.kind === "route"
      ? routeDetails(node) + "\n\nПубликации\n" + node.publications.map(edge => edge.from + " · " + siteDetails(edge)).join("\n")
      : [node.id, candidateIds.has(node.id) ? "Возможный вход" : "", node.file + ":" + node.line,
        node.returnType ? "Возвращает " + node.returnType : ""].filter(Boolean).join("\n");
    $("edgeDetails").textContent = "";
    $("list").replaceChildren();
    for (const [id, flag] of [...view.directions].sort((a, b) => a[1] - b[1])) {
      row($("list"), id, ["", "← ", "→ ", "↔ "][flag] + model.nodes.get(id).name, nodeColor(id));
    }
    for (const [id, label] of view.contracts) {
      row($("list"), id, label + model.nodes.get(id).name, colors.implements);
    }
    $("back").disabled = !history.length;
    $("near").classList.toggle("active", !full);
    $("all").classList.toggle("active", full);
    $("near").setAttribute("aria-pressed", String(!full));
    $("all").setAttribute("aria-pressed", String(full));
    counter.textContent = display.length + " из " + model.nodes.size + " узлов · " + view.edges.length + " из " + model.edges.length + " связей";
    if (keepLayout) {
      scheduleLabels();
      return;
    }
    fitOnStop = !keepCamera;
    graph.warmupTicks(full && !isPath ? 65 : 0).cooldownTicks(0).graphData({ nodes: display, links: view.links });
    if (keepCamera) {
      scheduleLabels();
      return;
    }
    const distance = full ? Math.max(540, Math.sqrt(display.length) * 53)
      : Math.max(520, 485 * stage.clientHeight / Math.max(stage.clientWidth, 1));
    const z = distance * defaultTangent / Math.tan(graph.camera().fov * Math.PI / 360);
    graph.cameraPosition({ x: 0, y: 0, z }, { x: 0, y: 0, z: 0 }, 0);
    if (isPath && full) fitWholeGraph();
    scheduleLabels();
  }

  function resize() {
    if (stage.clientWidth < 1 || stage.clientHeight < 1) return;
    graph.width(stage.clientWidth).height(stage.clientHeight);
    const camera = graph.camera();
    const previous = Math.tan(camera.fov * Math.PI / 360);
    camera.fov = verticalFov(stage.clientWidth / stage.clientHeight, defaultFov);
    camera.updateProjectionMatrix();
    if (!full && display.length) {
      const controls = graph.controls();
      const scale = previous / Math.tan(camera.fov * Math.PI / 360);
      camera.position.sub(controls.target).multiplyScalar(scale).add(controls.target);
      controls.update();
    }
    if (full && display.length) fitWholeGraph();
    positionTip();
    scheduleLabels();
  }

  graph.controls().addEventListener("change", scheduleLabels);
  function pan(event) {
    if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey ||
        event.target.closest?.("input, select, textarea, #graphLegend, [contenteditable]")) return;
    const direction = { ArrowLeft: [0, -1], ArrowRight: [0, 1], ArrowUp: [1, 1], ArrowDown: [1, -1] }[event.key];
    if (!direction || !stage.clientHeight) return;
    event.preventDefault();
    const camera = graph.camera(), controls = graph.controls();
    const height = 2 * camera.position.distanceTo(controls.target) * Math.tan(camera.fov * Math.PI / 360);
    const offset = camera.position.clone().setFromMatrixColumn(camera.matrixWorld, direction[0])
      .multiplyScalar(direction[1] * height * (event.shiftKey ? 90 : 30) / stage.clientHeight);
    camera.position.add(offset);
    controls.target.add(offset);
    controls.update();
    showTip(null);
    scheduleLabels();
  }
  document.addEventListener("keydown", pan);
  stage.addEventListener("pointerdown", event => {
    if (!event.target.closest("button, #graphLegend")) stage.focus({ preventScroll: true });
  });
  if (isOverview) {
    if (overview?.diff) $("freeLayout").checked = true;
    $("implementsFilter").hidden = !model.edges.some(edge => edge.type === "implements");
    $("layoutControls").hidden = false;
    const spacing = $("spacing");
    const linkForce = graph.d3Force("link");
    const chargeForce = graph.d3Force("charge");
    const defaultDistance = linkForce.distance();
    const defaultCharge = chargeForce.strength();
    let distanceScale = 1;
    linkForce.distance((link, index, links) => defaultDistance(link, index, links) * distanceScale);
    // Scale repulsion with distance so dense groups spread with their links.
    chargeForce.strength((node, index, nodes) => defaultCharge(node, index, nodes) * distanceScale ** 2);
    function updateSpacingControls() {
      $("spacingValue").value = spacing.value;
      $("lessSpacing").disabled = spacing.valueAsNumber <= Number(spacing.min);
      $("moreSpacing").disabled = spacing.valueAsNumber >= Number(spacing.max);
    }
    function applyLayout(keepCamera) {
      updateSpacingControls();
      distanceScale = $("freeLayout").checked ? spacing.valueAsNumber / 120 : 1;
      full = true;
      draw(false, keepCamera);
    }
    $("layout").onchange = () => applyLayout(false);
    spacing.oninput = updateSpacingControls;
    spacing.onchange = () => applyLayout(true);
    $("lessSpacing").onclick = () => { spacing.stepDown(); applyLayout(true); };
    $("moreSpacing").onclick = () => { spacing.stepUp(); applyLayout(true); };
  }
  new ResizeObserver(resize).observe(stage);
  resize();
  $("reset").onclick = () => { go(data.target); history = []; $("back").disabled = true; };
  $("back").onclick = () => {
    if (!history.length) return;
    selected = history.pop();
    const keepLayout = isOverview && full;
    full = isPath || isOverview;
    draw(keepLayout);
  };
  $("all").onclick = () => { full = true; draw(); };
  $("near").onclick = () => { full = false; draw(); };
  $("vendorFilter").hidden = mode !== "slice" || !data.nodes.some(node => node.vendor && node.id !== data.target);
  if (mode !== "slice") {
    $("q").hidden = true;
    $("nodeClickKey").textContent = "Клик по узлу — детали.";
  }
  if (isPath) {
    $("all").textContent = "Весь путь";
    $("all").title = "Показать путь целиком";
  }
  $("vendor").addEventListener("change", event => {
    model = createModel(data, event.target.checked);
    draw();
    updateSearch();
  });
  $("filters").addEventListener("change", () => { draw(); updateSearch(); });
  $("q").addEventListener("input", updateSearch);
  $("q").addEventListener("keydown", event => {
    if (event.key === "Enter") $("matches").querySelector("button")?.click();
  });

  function updateSearch() {
    const query = $("q").value.trim().toLowerCase();
    $("matches").replaceChildren();
    if (!query) return;
    const async = $("filters").querySelector('[value="async"]').checked;
    const matches = [...model.nodes.values()].filter(node => (node.kind !== "route" || async)
      && [node.id, node.route, node.queue].some(value => value?.toLowerCase().includes(query)));
    matches.slice(0, 20).forEach(node => row($("matches"), node.id, node.name, node.kind === "route" ? colors.async : colors.incoming));
    if (!matches.length) $("matches").textContent = "Совпадений нет";
    else if (matches.length > 20) $("matches").append("Уточните запрос · найдено " + matches.length);
  }

  $("routeKey").textContent = diffFocus ? "Толстые стрелки — цепочки вызовов выбранного метода."
    : "Толстые стрелки — пути от точек входа к цели.";
  draw();
  $("graphLegend").open = stage.clientWidth >= 900 && stage.clientHeight >= 450;
  $("graphLegend").hidden = false;
}

try {
  const model = createModel(data, mode !== "slice" || $("vendor").checked);
  if (!model.nodes.has(data.target)) throw new Error("Метод не найден: " + data.target);
  if (typeof ForceGraph3D !== "function") throw new Error("Не загрузилась библиотека 3D-графа. Проверьте доступ к jsDelivr.");
  renderGraph(model);
} catch (error) {
  $("err").textContent = error.message.includes("WebGL")
    ? "Браузер не смог открыть WebGL. Проверьте аппаратное ускорение или используйте формат html."
    : error.message;
  $("err").hidden = false;
  if (mode !== "slice") showDetails(true);
  $("controls").hidden = true;
}
</script>
</body>
</html>
HTML, [
            '/* graph data */' => $json,
            '/* graph mode */' => json_encode($mode, JSON_HEX_TAG | JSON_THROW_ON_ERROR),
            '/* graph overview */' => json_encode($mode === 'overview' ? $overview : null, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            '/* graph class */' => $mode === 'slice' ? '' : 'embedded',
        ]);
    }
}
