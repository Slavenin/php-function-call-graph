<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PhpCallGraph\Graph\GraphSlice;

final class HtmlRenderer
{
    public function render(GraphSlice $slice): string
    {
        $json = (new JsonRenderer())->render($slice);

        return str_replace('/* graph data */', $json, <<<'HTML'
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PHP Call Graph</title>
<style>
:root { color-scheme: light; font-family: system-ui, sans-serif; color: #17243b; background: #f5f7fb; }
* { box-sizing: border-box; }
[hidden] { display: none !important; }
body { margin: 0; min-height: 100dvh; }
#app { display: grid; grid-template-columns: minmax(270px, 320px) minmax(0, 1fr); height: 100dvh; }
aside { min-height: 0; padding: 18px; overflow: auto; background: #fff; border-right: 1px solid #dce5ef; z-index: 1; }
h1 { margin: 0; font-size: 19px; }
h2, legend { margin: 0 0 8px; padding: 0; font-weight: 650; font-size: 13px; }
.metrics { display: flex; gap: 12px; margin: 5px 0 15px; color: #475569; font-size: 12px; }
.metrics strong { color: #17243b; }
#settings, #details { display: grid; gap: 9px; }
#details { margin-top: 16px; padding-top: 13px; border-top: 1px solid #dce5ef; font-size: 13px; }
#symbol { overflow-wrap: anywhere; }
#metadata { color: #475569; white-space: pre-wrap; overflow-wrap: anywhere; }
#edgeDetails { white-space: pre-wrap; overflow-wrap: anywhere; }
button, select, input[type=search] { min-height: 32px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; color: inherit; font: inherit; }
button { padding: 5px 8px; cursor: pointer; }
button:hover { background: #eff5fb; }
button:disabled { opacity: .48; cursor: default; }
button:focus-visible, select:focus-visible, input:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
select, input[type=search] { width: 100%; padding: 5px 8px; }
.controls { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; font-size: 12px; }
fieldset { margin: 4px 0 0; padding: 0; border: 0; }
fieldset label { display: flex; align-items: center; gap: 6px; margin-bottom: 5px; font-size: 12px; }
fieldset input { margin: 0; }
.swatch { width: 15px; flex: 0 0 15px; border-top: 2px solid var(--ink); }
.swatch.async { border-top-style: dashed; }
#searchResults { display: grid; gap: 4px; max-height: 145px; overflow: auto; font-size: 12px; }
#searchResults:empty { display: none; }
#searchResults button { text-align: left; overflow-wrap: anywhere; }
main { position: relative; min-height: 0; background-color: #f5f7fb; background-image: radial-gradient(#cfd9e6 .8px, transparent .8px); background-size: 18px 18px; }
#graph { position: absolute; inset: 0; }
#empty { position: absolute; inset: 18px auto auto 18px; margin: 0; padding: 10px 12px; border-radius: 6px; background: #fff; }
#tip { position: fixed; z-index: 2; pointer-events: none; max-width: min(460px, 86vw); max-height: 45vh; overflow: hidden; white-space: pre-wrap; overflow-wrap: anywhere; padding: 7px 10px; border-radius: 6px; background: #17243b; color: #fff; font-size: 12px; }
@media (max-width: 700px) { #app { grid-template-columns: 1fr; grid-template-rows: minmax(180px, 38dvh) minmax(0, 1fr); } aside { border-right: 0; border-bottom: 1px solid #dce5ef; } }
</style>
</head>
<body>
<div id="app">
  <aside>
    <h1>Граф вызовов</h1>
    <div class="metrics"><span>Узлы <strong id="nodeCount"></strong></span><span>Связи <strong id="edgeCount"></strong></span></div>
    <div id="settings">
      <input id="search" type="search" placeholder="Поиск класса или метода" aria-label="Поиск класса или метода" autocomplete="off">
      <div id="searchResults" aria-live="polite"></div>
      <select id="namespace" aria-label="Подсветить пространство имён"><option value="">Все пространства имён</option></select>
      <div class="controls">
        <button id="expandAll" type="button">Развернуть всё</button>
        <button id="collapseAll" type="button">Свернуть до цели</button>
        <button id="fit" type="button">Вместить граф</button>
        <button id="center" type="button">К выбранному узлу</button>
      </div>
      <fieldset id="status">
        <legend>Связи</legend>
        <label><input type="checkbox" value="confirmed" checked><i class="swatch" style="--ink:#16824b"></i>Подтверждена тестами</label>
        <label><input type="checkbox" value="runtime" checked><i class="swatch" style="--ink:#7e22ce"></i>Только в тестах</label>
        <label><input type="checkbox" value="static" checked><i class="swatch" style="--ink:#64748b"></i>Статическая</label>
        <label><input type="checkbox" value="async" checked><i class="swatch async" style="--ink:#b45309"></i>Асинхронный переход из карты</label>
      </fieldset>
      <fieldset>
        <legend>Вид</legend>
        <label><input type="checkbox" id="focus"> Фокус на выбранном узле</label>
        <label><input type="checkbox" id="hideInfra"> Скрыть инфраструктуру</label>
        <label><input type="checkbox" id="hideLabels"> Скрыть подписи</label>
      </fieldset>
    </div>
    <section id="details" aria-label="Выбранный узел">
      <strong id="symbol"></strong>
      <div id="metadata"></div>
      <button id="toggleBranch" type="button" hidden>Развернуть соседей</button>
      <div id="edgeDetails"></div>
    </section>
  </aside>
  <main>
    <div id="graph" aria-label="Связи методов"></div>
    <p id="empty" role="status" hidden></p>
  </main>
  <div id="tip" role="tooltip" hidden></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/cytoscape@3.35.0/dist/cytoscape.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/dagre@0.8.5/dist/dagre.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/cytoscape-dagre@2.5.0/cytoscape-dagre.js"></script>
<script>
const data = /* graph data */;

const $ = id => document.getElementById(id);
const byId = new Map(data.nodes.map(node => [node.id, node]));
const tip = $("tip");

if (typeof cytoscape !== "function" || !byId.has(data.target)) {
  $("empty").hidden = false;
  $("empty").textContent = byId.has(data.target)
    ? "Не загрузился Cytoscape.js. Проверьте доступ к CDN и обновите страницу."
    : "Метод не найден: " + data.target;
  $("settings").inert = true;
  $("details").hidden = true;
} else {
  renderGraph();
}

function renderGraph() {
  const edgeColors = { static: "#64748b", confirmed: "#16824b", runtime: "#7e22ce", async: "#b45309" };
  const labels = { static: "Статическая связь", confirmed: "Подтверждена тестами", runtime: "Только в тестах", async: "Асинхронный переход" };
  const statusFields = [...document.querySelectorAll("#status input")];
  const expanded = new Set([data.target]);
  const groups = new Map();
  const namespaces = new Map();
  const labelCanvas = document.createElement("canvas").getContext("2d");
  labelCanvas.font = "600 12px system-ui, sans-serif";
  let selected = data.target;
  let hovered = null;
  let autoFocused = false;
  let visible = new Set();
  let links = [];
  let adjacent = new Map();
  let paths = new Map();

  function shorten(label) {
    if (labelCanvas.measureText(label).width <= 174) return label;
    while (labelCanvas.measureText(label + "…").width > 174) label = label.slice(0, -1);
    return label + "…";
  }

  for (const node of data.nodes) {
    const sep = node.id.lastIndexOf("::");
    const className = sep < 0 ? "" : node.id.slice(0, sep);
    const namespace = className.split("\\").slice(0, -1).join("\\");
    node.namespace = namespace;
    node.shortLabel = sep < 0
      ? shorten(node.id.split("\\").at(-1))
      : shorten(className.split("\\").at(-1)) + "\n" + shorten(node.id.slice(sep + 2));
    namespaces.set(namespace, (namespaces.get(namespace) || 0) + 1);
  }
  for (const [ns, count] of [...namespaces].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]))) {
    $("namespace").add(new Option((ns || "(глобальное)") + " (" + count + ")", ns || "(global)"));
  }
  for (const edge of data.edges) {
    if (!byId.has(edge.from) || !byId.has(edge.to)) continue;
    const type = edge.kind === "async" ? "async" : edge.evidence;
    const key = JSON.stringify([edge.from, edge.to, type, edge.route, edge.queue]);
    if (!groups.has(key)) {
      groups.set(key, { id: "edge-" + groups.size, source: edge.from, target: edge.to, type, route: edge.route, queue: edge.queue, sites: [] });
    }
    groups.get(key).sites.push(edge);
  }

  function namespaceColor(ns) {
    let hash = 2166136261;
    for (const ch of ns) hash = Math.imul(hash ^ ch.charCodeAt(0), 16777619);
    return ns === "" ? "#64748b" : "hsl(" + ((hash >>> 0) % 360) + ", 60%, 40%)";
  }

  const cy = cytoscape({
    container: $("graph"),
    minZoom: 0.002,
    maxZoom: 2.7,
    selectionType: "single",
    autounselectify: true,
    layout: { name: "preset" },
    style: [
      { selector: "node", style: {
        shape: "round-rectangle",
        width: 194,
        height: 40,
        "background-color": "#ffffff",
        "border-color": "data(color)",
        "border-width": 1.6,
        color: "#17243b",
        label: "data(label)",
        "font-family": "system-ui, sans-serif",
        "font-size": 12,
        "font-weight": 600,
        "text-wrap": "wrap",
        "text-max-width": 179,
        "text-valign": "center",
        "text-halign": "center",
        "z-index": 1,
      } },
      { selector: "node.infra", style: { "border-style": "dashed", "background-color": "#f8fafc" } },
      { selector: "node.target", style: { "border-width": 3, "background-color": "#eef6ff" } },
      { selector: "node.chosen", style: { "border-width": 3, "border-color": "#2563eb" } },
      { selector: "node.match", style: { "background-color": "#fef3c7" } },
      { selector: "node.unlabelled", style: { label: "" } },
      { selector: "edge", style: {
        width: 1.5,
        "curve-style": "bezier",
        "control-point-step-size": 60,
        "line-color": "data(color)",
        "target-arrow-shape": "triangle",
        "target-arrow-color": "data(color)",
        "arrow-scale": 0.85,
        opacity: 0.78,
      } },
      { selector: "edge.async", style: { "line-style": "dashed" } },
      { selector: "edge.taxi", style: { "curve-style": "taxi", "taxi-direction": "horizontal", "taxi-turn": "24px" } },
      { selector: "edge.highlighted", style: { width: 2.5, opacity: 1 } },
      { selector: ".dim", style: { opacity: 0.13 } },
      { selector: "edge.dim", style: { opacity: 0.075 } },
    ],
  });

  function filterGraph() {
    const types = new Set(statusFields.filter(field => field.checked).map(field => field.value));
    const show = id => id === data.target || !$("hideInfra").checked || !byId.get(id).infrastructure;
    links = [...groups.values()].filter(link => types.has(link.type) && show(link.source) && show(link.target));
    adjacent = new Map();
    for (const {source, target} of links) {
      if (!adjacent.has(source)) adjacent.set(source, new Set());
      if (!adjacent.has(target)) adjacent.set(target, new Set());
      adjacent.get(source).add(target);
      adjacent.get(target).add(source);
    }
    paths = new Map([[data.target, null]]);
    const queue = [data.target];
    for (let i = 0; i < queue.length; ++i) {
      for (const next of adjacent.get(queue[i]) || []) {
        if (paths.has(next)) continue;
        paths.set(next, queue[i]);
        queue.push(next);
      }
    }
  }

  function visibleFrom(blocked = null) {
    const seen = new Set([data.target]);
    const queue = [data.target];
    for (let i = 0; i < queue.length; ++i) {
      const current = queue[i];
      if (!expanded.has(current) || blocked === current) continue;
      for (const neighbor of adjacent.get(current) || []) {
        if (seen.has(neighbor)) continue;
        seen.add(neighbor);
        queue.push(neighbor);
      }
    }
    return seen;
  }

  function layout(edges) {
    if (cy.nodes().length <= 200 && edges.length <= 600 && typeof cytoscapeDagre === "function") {
      cy.layout({
        name: "dagre",
        rankDir: "LR",
        ranker: "tight-tree",
        nodeSep: 14,
        rankSep: 72,
        fit: false,
      }).run();
      return;
    }
    // Dagre is synchronous. Keep very large slices usable with linear-time columns.
    const forward = new Map();
    const backward = new Map();
    for (const {source, target} of edges) {
      if (!forward.has(source)) forward.set(source, []);
      if (!backward.has(target)) backward.set(target, []);
      forward.get(source).push(target);
      backward.get(target).push(source);
    }
    function distances(neighbors) {
      const depth = new Map([[data.target, 0]]);
      const queue = [data.target];
      for (let i = 0; i < queue.length; ++i) {
        for (const next of neighbors.get(queue[i]) || []) {
          if (depth.has(next)) continue;
          depth.set(next, depth.get(queue[i]) + 1);
          queue.push(next);
        }
      }
      return depth;
    }
    const outgoing = distances(forward);
    const incoming = distances(backward);
    const nearby = distances(adjacent);
    const columns = new Map();
    for (const node of cy.nodes()) {
      const id = node.id();
      const rank = outgoing.get(id) ?? -(incoming.get(id) ?? -nearby.get(id));
      if (!columns.has(rank)) columns.set(rank, []);
      columns.get(rank).push(node);
    }
    cy.batch(() => {
      for (const [rank, nodes] of columns) {
        nodes.forEach((node, at) => node.position({ x: rank * 256, y: (at - (nodes.length - 1) / 2) * 55 }));
      }
    });
  }

  function redraw(anchor = selected) {
    const anchorNode = cy.getElementById(anchor);
    const before = anchorNode.empty() ? null : anchorNode.renderedPosition();
    visible = visibleFrom();
    if (!visible.has(selected)) selected = data.target;
    const edges = links.filter(link => visible.has(link.source) && visible.has(link.target));
    const next = new Set([...visible, ...edges.map(link => link.id)]);
    cy.batch(() => {
      cy.elements().filter(element => !next.has(element.id())).remove();
      const right = cy.nodes().empty() ? 0 : cy.nodes().boundingBox({includeLabels: false}).x2;
      cy.add([...visible].filter(id => cy.getElementById(id).empty()).map((id, i) => ({
        data: { id, label: byId.get(id).shortLabel, color: namespaceColor(byId.get(id).namespace) },
        position: { x: right + 240 + 240 * (i % 20), y: 64 * Math.floor(i / 20) },
        classes: id === data.target ? "target" : byId.get(id).infrastructure ? "infra" : "",
      })));
      cy.add(edges.filter(edge => cy.getElementById(edge.id).empty()).map(edge => ({
        data: {...edge, color: edgeColors[edge.type]},
        classes: edge.type,
      })));
    });
    layout(edges);
    const pairCounts = new Map();
    const pairOf = (left, right) => JSON.stringify([left, right].sort());
    for (const {source, target} of edges) {
      const key = pairOf(source, target);
      pairCounts.set(key, (pairCounts.get(key) || 0) + 1);
    }
    cy.batch(() => {
      for (const edge of cy.edges()) {
        const source = edge.source();
        const target = edge.target();
        edge.toggleClass("taxi", target.position("x") - source.position("x") > 400
          && pairCounts.get(pairOf(source.id(), target.id())) === 1);
      }
    });
    if (before && visible.has(anchor)) {
      const after = cy.getElementById(anchor).renderedPosition();
      cy.panBy({ x: before.x - after.x, y: before.y - after.y });
    } else {
      cy.fit(cy.elements(), 32);
      if (cy.zoom() < 0.8) {
        cy.zoom(0.9);
        cy.center(cy.getElementById(selected));
      }
    }

    $("nodeCount").textContent = visible.size + " / " + data.nodes.length;
    $("edgeCount").textContent = edges.reduce((total, link) => total + link.sites.length, 0) + " / " + data.edges.length;
    hovered = null;
    tip.hidden = true;
    selectNode(selected);
    updateSearch();
  }

  function applyHighlight() {
    const search = $("search").value.trim().toLowerCase();
    const ns = $("namespace").value;
    const active = hovered ?? ($("focus").checked ? selected : null);
    const matches = id => (!search || id.toLowerCase().includes(search))
      && (!ns || byId.get(id).namespace === (ns === "(global)" ? "" : ns));
    const focused = id => active === null || id === active || adjacent.get(active)?.has(id);
    cy.batch(() => {
      for (const node of cy.nodes()) {
        const id = node.id();
        node.toggleClass("chosen", id === selected);
        node.toggleClass("dim", !focused(id) || (id !== selected && !matches(id)));
        node.toggleClass("match", Boolean(search || ns) && matches(id));
        node.toggleClass("unlabelled", $("hideLabels").checked && id !== selected && id !== hovered);
      }
      for (const edge of cy.edges()) {
        const {source, target} = edge.data();
        const touches = active !== null && (source === active || target === active);
        edge.toggleClass("highlighted", touches);
        edge.toggleClass("dim", (active !== null && !touches) || (!matches(source) && !matches(target)));
      }
    });
  }

  function selectNode(id) {
    selected = id;
    const node = byId.get(id);
    const hidden = [...(adjacent.get(id) || [])].filter(neighbor => !visible.has(neighbor)).length;
    const collapse = expanded.has(id) && visibleFrom(id).size < visible.size;
    const edges = cy.getElementById(id).connectedEdges();
    let incoming = 0;
    let outgoing = 0;
    for (const edge of edges) {
      const count = edge.data("sites").length;
      if (edge.data("target") === id) incoming += count;
      if (edge.data("source") === id) outgoing += count;
    }
    $("symbol").textContent = node.id;
    $("metadata").textContent = [
      node.file + ":" + node.line,
      node.returnType ? "Возвращает " + node.returnType : "",
      "Видимых входящих: " + incoming + " · исходящих: " + outgoing,
    ].filter(Boolean).join("\n");
    $("toggleBranch").hidden = !hidden && !collapse;
    $("toggleBranch").textContent = hidden ? "Развернуть соседей (+" + hidden + ")" : "Свернуть соседей";
    $("edgeDetails").textContent = "";
    applyHighlight();
  }

  function edgeDetails(edge) {
    const {source, target, type, route, queue, sites} = edge.data();
    return [source + " → " + target, labels[type] + (route ? " · " + route : ""), ...(queue ? ["Очередь: " + queue] : []), ...sites.map(site =>
      (site.file ? site.file + ":" + site.line : "Место вызова неизвестно")
      + (site.hits ? " · Выполнений: " + site.hits : "")
    )].join("\n");
  }

  function showTip(event, content) {
    const pointer = event.originalEvent;
    if (!pointer || !Number.isFinite(pointer.clientX)) return;
    tip.textContent = content;
    tip.hidden = false;
    tip.style.left = Math.max(6, Math.min(pointer.clientX + 13, innerWidth - tip.offsetWidth - 8)) + "px";
    tip.style.top = Math.max(6, Math.min(pointer.clientY + 13, innerHeight - tip.offsetHeight - 8)) + "px";
  }

  function updateSearch() {
    const query = $("search").value.trim().toLowerCase();
    const results = $("searchResults");
    results.replaceChildren();
    if (!query) return;
    const hits = data.nodes.filter(node => node.id.toLowerCase().includes(query) && paths.has(node.id));
    for (const node of hits.slice(0, 16)) {
      const button = document.createElement("button");
      button.type = "button";
      button.textContent = node.id;
      button.addEventListener("click", () => reveal(node.id));
      results.append(button);
    }
    if (!hits.length) results.textContent = "Нет совпадений при текущих фильтрах";
    else if (hits.length > 16) results.append("Уточните запрос · найдено " + hits.length);
  }

  function reveal(id) {
    if (!visible.has(id)) {
      if (!paths.has(id)) return;
      for (let parent = paths.get(id); parent !== null; parent = paths.get(parent)) expanded.add(parent);
      selected = id;
      redraw();
    }
    selectNode(id);
    if (cy.zoom() < 0.8) cy.zoom(0.9);
    cy.center(cy.getElementById(id));
  }

  cy.on("tap", "node", event => selectNode(event.target.id()));
  cy.on("tap", "edge", event => { $("edgeDetails").textContent = edgeDetails(event.target); });
  cy.on("mouseover", "node", event => {
    hovered = event.target.id();
    const node = byId.get(hovered);
    applyHighlight();
    showTip(event, node.id + (node.returnType ? "\nВозвращает " + node.returnType : ""));
  });
  cy.on("mouseover", "edge", event => showTip(event, edgeDetails(event.target)));
  cy.on("mouseout", "node, edge", () => {
    tip.hidden = true;
    if (hovered !== null) {
      hovered = null;
      applyHighlight();
    }
  });

  $("toggleBranch").addEventListener("click", () => {
    if ([...(adjacent.get(selected) || [])].some(id => !visible.has(id))) expanded.add(selected);
    else expanded.delete(selected);
    redraw();
  });
  $("expandAll").addEventListener("click", () => {
    for (const node of data.nodes) expanded.add(node.id);
    if (!autoFocused && paths.size > 200) {
      $("focus").checked = true;
      autoFocused = true;
    }
    redraw();
  });
  $("collapseAll").addEventListener("click", () => {
    expanded.clear();
    expanded.add(data.target);
    selected = data.target;
    redraw(data.target);
  });
  $("fit").addEventListener("click", () => cy.fit(cy.elements(), 32));
  $("center").addEventListener("click", () => reveal(selected));
  for (const input of [$("hideInfra"), ...statusFields]) {
    input.addEventListener("change", () => { filterGraph(); redraw(); });
  }
  for (const input of [$("focus"), $("hideLabels"), $("namespace")]) {
    input.addEventListener("change", applyHighlight);
  }
  $("search").addEventListener("input", () => { applyHighlight(); updateSearch(); });
  $("search").addEventListener("keydown", event => {
    if (event.key === "Enter") $("searchResults").querySelector("button")?.click();
  });

  filterGraph();
  redraw();
}
</script>
</body>
</html>
HTML);
    }
}
