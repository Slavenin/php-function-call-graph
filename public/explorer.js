"use strict";

const $ = id => document.getElementById(id);
const field = $("target");
const results = $("target-results");
const frame = $("frame");
const stage = document.querySelector("main");
const short = name => name.split("\\").at(-1);
const scope = () => ({ app: $("app").value, vendor: $("vendor").checked ? 1 : 0 });
const kindLabels = { queue: "Очередь", command: "Команда", controller: "Контроллер", listener: "Событие", candidate: "Возможный вход" };
let target = null;
let searchTimer;
let searchController;
let graphController;
let searchRevision = 0;
let graphRevision = 0;

async function request(action, args = {}, signal) {
  const response = await fetch("api.php?" + new URLSearchParams({ action, ...args }), { signal });
  if (!response.ok) {
    const error = await response.json().catch(() => null);
    throw new Error(error?.error || "Не удалось загрузить данные графа.");
  }
  return response;
}

function status(message = "") {
  $("status").textContent = message;
}

function updateScopeHint() {
  $("app-hint").hidden = $("app").options.length === 1 || $("app").value !== "";
}

function setLoading(region, loader, active) {
  region.setAttribute("aria-busy", String(active));
  $(loader).hidden = !active;
}

function cancelSearch() {
  ++searchRevision;
  clearTimeout(searchTimer);
  searchController?.abort();
  setLoading(results, "search-loading", false);
  results.replaceChildren();
}

function clearGraph() {
  ++graphRevision;
  graphController?.abort();
  frame.onload = null;
  frame.hidden = true;
  frame.removeAttribute("srcdoc");
  $("empty").hidden = false;
  setLoading(stage, "graph-loading", false);
  $("legend").hidden = true;
  $("entries").hidden = true;
  $("entry-results").replaceChildren();
}

function showEntries(entries) {
  const hasCandidates = entries.some(entry => entry.kind === "candidate");
  const onlyCandidates = hasCandidates && entries.every(entry => entry.kind === "candidate");
  $("legend").querySelector(".candidate").hidden = !hasCandidates;
  $("legend").querySelector(".entry").hidden = onlyCandidates;
  const title = onlyCandidates ? "Возможные точки входа" : "Точки входа";
  $("entry-title").textContent = entries.length ? title + " · " + entries.length : title;
  $("entries").hidden = false;
  const items = $("entry-results");
  if (!entries.length) {
    const empty = document.createElement("li");
    empty.textContent = $("app-hint").hidden ? "Точки входа не найдены в пределах обхода." : "Выберите приложение для поиска его точек входа.";
    items.append(empty);
    return;
  }
  for (const entry of entries) {
    const item = document.createElement("li");
    item.title = entry.name;
    item.textContent = short(entry.name);
    const detail = document.createElement("small");
    detail.textContent = [kindLabels[entry.kind] ?? entry.kind, entry.label, "связей " + entry.distance].join(" · ");
    item.append(detail);
    items.append(item);
  }
}

async function showGraph() {
  clearGraph();
  status();
  if (target === null || !$("depth").reportValidity()) return;
  if (target.vendor && !$("vendor").checked) {
    status("Целевой метод находится в скрытом vendor.");
    return;
  }
  const current = graphRevision;
  const depth = $("depth").value;
  const selectedScope = scope();
  graphController = new AbortController();
  $("empty").hidden = true;
  setLoading(stage, "graph-loading", true);

  try {
    const response = await request("overview", {
      ...selectedScope, target: target.id, targetName: target.name, depth, view: "3d",
    }, graphController.signal);
    const html = await response.text();
    if (graphRevision !== current) return;
    frame.onload = () => {
      if (graphRevision !== current || frame.contentDocument?.URL === "about:blank") return;
      frame.onload = null;
      const overview = frame.contentWindow?.graphOverview;
      setLoading(stage, "graph-loading", false);
      if (!overview) {
        frame.hidden = true;
        $("empty").hidden = false;
        status("Не удалось открыть 3D-граф.");
        return;
      }
      $("legend").hidden = false;
      showEntries(overview.entries);
      if (document.activeElement === document.body) frame.focus({ preventScroll: true });
      status(overview.truncated ? "Граф ограничен глубиной или числом связей." : "");
      const share = new URLSearchParams({ ...selectedScope, target: target.name, depth });
      history.replaceState(null, "", "?" + share);
    };
    frame.srcdoc = html;
    frame.hidden = false;
  } catch (error) {
    if (graphRevision !== current || error.name === "AbortError") return;
    setLoading(stage, "graph-loading", false);
    $("empty").hidden = false;
    status(error.message);
  }
}

function selectMethod(method) {
  cancelSearch();
  target = method;
  field.value = short(method.name);
  field.title = method.name;
  showGraph();
}

function search(q, selectExact = false) {
  cancelSearch();
  status();
  if (!q) return;
  const current = searchRevision;
  searchController = new AbortController();
  const signal = searchController.signal;
  setLoading(results, "search-loading", true);

  searchTimer = setTimeout(async () => {
    try {
      const response = await request("search", { ...scope(), q }, signal);
      const { methods } = await response.json();
      if (searchRevision !== current) return;
      if (selectExact) {
        const method = methods.find(item => item.name === q);
        if (!method) throw new Error("Метод из ссылки отсутствует в выбранном графе.");
        selectMethod(method);
        return;
      }
      for (const method of methods) {
        const match = document.createElement("button");
        match.type = "button";
        match.textContent = (method.vendor ? "📦 " : "") + short(method.name);
        match.title = method.name;
        const detail = document.createElement("small");
        detail.textContent = method.file + ":" + method.line;
        match.append(detail);
        match.addEventListener("click", () => selectMethod(method));
        results.append(match);
      }
      if (!methods.length) results.textContent = "Совпадений нет.";
    } catch (error) {
      if (searchRevision === current && error.name !== "AbortError") status(error.message);
    } finally {
      if (searchRevision === current) setLoading(results, "search-loading", false);
    }
  }, selectExact ? 0 : 180);
}

field.addEventListener("input", () => {
  target = null;
  field.removeAttribute("title");
  clearGraph();
  search(field.value.trim());
});

field.addEventListener("keydown", event => {
  if (event.key === "Enter") {
    event.preventDefault();
    results.querySelector("button")?.click();
  }
  if (event.key === "Escape") cancelSearch();
});

for (const id of ["app", "vendor"]) {
  $(id).addEventListener("change", () => {
    updateScopeHint();
    if (target) showGraph();
    else search(field.value.trim());
  });
}
$("depth").addEventListener("change", () => {
  if (target) showGraph();
});

async function init() {
  try {
    const response = await request("apps");
    const { apps } = await response.json();
    for (const app of apps) $("app").add(new Option(app, app));
    $("app-scope").hidden = apps.length === 0;
    const link = new URLSearchParams(location.search);
    const app = link.get("app");
    if (app && !apps.includes(app)) throw new Error("Приложение отсутствует в индексе.");
    $("app").value = app ?? apps[0] ?? "";
    updateScopeHint();
    $("vendor").checked = link.get("vendor") !== "0";
    if (link.has("depth")) $("depth").value = link.get("depth");
    const q = link.get("target");
    if (q) {
      field.value = q;
      search(q, true);
    }
  } catch (error) {
    status(error.message);
  } finally {
    $("app").disabled = false;
    field.disabled = false;
  }
}

init();
