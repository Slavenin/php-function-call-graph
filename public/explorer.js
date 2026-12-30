"use strict";

const $ = id => document.getElementById(id);
const field = $("target");
const results = $("target-results");
const frame = $("frame");
const stage = document.querySelector("main");
const searchToggle = $("search-toggle");
const detailsToggle = $("details-toggle");
const diffToggle = $("diff-toggle");
const components = $("diff-component");
const diffGroups = $("diff-group");
const short = name => name.split("\\").at(-1);
const scope = () => ({ app: $("app").value, vendor: $("vendor").checked ? 1 : 0 });
const kindLabels = { queue: "Очередь", command: "Команда", controller: "Контроллер", listener: "Событие", candidate: "Возможный вход" };
let target = null;
let focusedMethod = null;
let searchTimer;
let searchController;
let graphController;
let searchRevision = 0;
let graphRevision = 0;
let graphView = null;
let panel = null;
let diffMode = false;
let component = 0;
let diffMethod = null;
let warnings = [];
let warningScope;

$("warnings-toggle").onclick = () => $("warnings-dialog").showModal();

window.pcgInitialGraphView = graphDocument => graphDocument === frame.contentDocument ? graphView : null;

window.pcgInitLock = (locked, send) => {
  const lock = $("lock-toggle");
  const label = lock.querySelector("span");
  const render = () => {
    lock.setAttribute("aria-pressed", String(locked));
    lock.title = locked ? "Продолжить слежение за курсором" : "Зафиксировать текущий граф";
    label.textContent = locked ? "Закреплено" : "Закрепить";
  };
  lock.onclick = () => {
    locked = !locked;
    render();
    send(locked);
  };
  render();
  lock.hidden = false;
  frame.contentDocument?.dispatchEvent(new Event("pcg-ide-ready"));
};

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

function showPanel(next, syncFrame = true) {
  panel = next;
  const searchOpen = panel === "search";
  const detailsOpen = panel === "details";
  document.body.classList.toggle("search-open", searchOpen);
  $("search-panel").hidden = !searchOpen;
  searchToggle.setAttribute("aria-expanded", String(searchOpen));
  detailsToggle.setAttribute("aria-expanded", String(detailsOpen));
  if (syncFrame && !detailsToggle.disabled) frame.contentWindow.showDetails(detailsOpen);
}

function showError(message) {
  showPanel("search");
  status(message);
}

function updateScopeHint() {
  const app = $("app").value;
  $("app-hint").hidden = diffMode || $("app").options.length === 1 || app !== "";
  if (app !== warningScope) {
    warningScope = app;
    renderWarnings(app, warnings);
  }
}

function renderWarnings(app, warnings) {
  const visible = warnings.filter(warning => !app || !warning.app || warning.app === app);
  const toggle = $("warnings-toggle");
  toggle.hidden = !visible.length;
  toggle.textContent = "Проверьте XML (" + visible.length + ")";
  $("warnings-list").replaceChildren(...visible.map(warning => {
    const item = document.createElement("li");
    item.textContent = (warning.app ? warning.app + " · " : "") + warning.message;
    return item;
  }));
  if (!visible.length && $("warnings-dialog").open) $("warnings-dialog").close();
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
  graphView = null;
  graphController?.abort();
  frame.onload = null;
  detailsToggle.disabled = true;
  if (panel === "details") showPanel(null);
  frame.hidden = true;
  $("graph-count").replaceChildren();
  $("graph-find").replaceChildren();
  frame.removeAttribute("srcdoc");
  $("empty").hidden = false;
  setLoading(stage, "graph-loading", false);
  $("entries").hidden = true;
  $("entry-results").replaceChildren();
}

function showEntries(entries) {
  const hasCandidates = entries.some(entry => entry.kind === "candidate");
  const onlyCandidates = hasCandidates && entries.every(entry => entry.kind === "candidate");
  const title = onlyCandidates ? "Возможные точки входа" : "Точки входа";
  $("entry-title").textContent = entries.length ? title + " · " + entries.length : title;
  $("entries").hidden = false;
  const items = $("entry-results");
  if (!entries.length) {
    const empty = document.createElement("li");
    empty.textContent = "Точки входа не найдены в пределах обхода.";
    items.append(empty);
    return;
  }
  for (const entry of entries) {
    const item = document.createElement("li");
    item.title = entry.name;
    item.textContent = short(entry.name);
    const detail = document.createElement("small");
    const distance = (entry.apps?.length > 1 ? "мин. связей " : "связей ") + entry.distance;
    detail.textContent = [kindLabels[entry.kind] ?? entry.kind, entry.label, entry.apps?.join(", "), distance].filter(Boolean).join(" · ");
    item.append(detail);
    items.append(item);
  }
}

function setDiffMode(active) {
  diffMode = active;
  updateScopeHint();
  component = 0;
  diffMethod = null;
  diffToggle.setAttribute("aria-pressed", String(active));
  components.hidden = true;
  diffGroups.hidden = true;
  $("diff-summary").textContent = "";
  $("empty").textContent = active ? "В выбранном графе нет изменённых методов." : "Выберите метод, чтобы открыть граф вызовов.";
}

const nodePlural = new Intl.PluralRules("ru");
const nodeUnits = {one: "узел", few: "узла", many: "узлов"};

function listChangedMethods(groups, nodeCounts) {
  const classes = new Map();
  const shortNames = new Map();
  for (const group of groups) {
    for (const name of group.methods) {
      const separator = name.indexOf("::");
      const className = separator < 0 ? "" : name.slice(0, separator);
      if (!classes.has(className)) {
        classes.set(className, []);
        shortNames.set(short(className), (shortNames.get(short(className)) ?? 0) + 1);
      }
      classes.get(className).push({ name, label: separator < 0 ? name : name.slice(separator + 2) });
    }
  }
  const labelFor = name => name ? (shortNames.get(short(name)) > 1 ? name : short(name)) : "Функции";
  const sections = document.createDocumentFragment();
  for (const name of [...classes.keys()].sort((a, b) => labelFor(a).localeCompare(labelFor(b)))) {
    const section = document.createElement("optgroup");
    section.label = labelFor(name);
    section.title = name;
    for (const method of classes.get(name).sort((a, b) => a.label.localeCompare(b.label))) {
      const count = nodeCounts?.[method.name];
      const label = count === undefined ? method.label : `${method.label} · ${count} ${nodeUnits[nodePlural.select(count)]}`;
      const option = new Option(label, method.name);
      option.title = method.name;
      section.append(option);
    }
    sections.append(section);
  }
  components.replaceChildren(sections);
}

function showDiff(info, truncated) {
  component = info.selected;
  const missingMethod = info.missingMethod;
  diffMethod = info.method ?? missingMethod ?? null;
  listChangedMethods(info.components, info.nodeCounts);
  const methodCount = components.options.length;
  if (missingMethod && methodCount) {
    const placeholder = new Option("Выберите изменённый метод", "");
    placeholder.disabled = true;
    components.add(placeholder, 0);
  }
  if (methodCount > 1) {
    // Keep the last group above the PhpStorm status bar when the native menu opens downwards.
    for (let index = 0; index < 2; index++) {
      const padding = new Option("\u00a0", "");
      padding.disabled = true;
      components.add(padding);
    }
  }
  const group = info.method ? info.components[component] : null;
  components.value = info.method ?? "";
  components.hidden = !methodCount;
  const choices = info.components.map(({ name, changed, nodes }, index) => {
    const option = new Option(`Группа ${index + 1} · ${changed} из ${info.count}`, String(index));
    option.title = `${name} · ${nodes} ${nodeUnits[nodePlural.select(nodes)]}`;
    return option;
  });
  if (!group && choices.length > 1) {
    const placeholder = new Option("Выберите группу изменений", "");
    placeholder.disabled = true;
    choices.unshift(placeholder);
  }
  diffGroups.replaceChildren(...choices);
  diffGroups.value = group ? String(component) : "";
  diffGroups.hidden = info.components.length < 2;
  const summary = [];
  if (info.base) summary.push(`${info.baseRef} (${info.base.slice(0, 9)})`);
  if (group) summary.push(`Группа ${component + 1} из ${info.components.length} · Изменено методов в группе: ${group.changed} из ${info.count}`);
  if (info.removed) summary.push(`Удалено объявлений ${info.removed}`);
  if (info.status === "partial") summary.push("Часть PHP-файлов не удалось разобрать");
  if (truncated) summary.push("Достигнут предел обхода");
  else if (info.catalogTruncated) summary.push("Состав групп ограничен обходом");
  $("diff-summary").textContent = summary.join(" · ");
  if (!info.method) {
    $("empty").textContent = {
      "old-index": "Пересоберите SQLite-индекс, чтобы добавить сведения об изменениях ветки.",
      "no-base": "Нет общей базы с master или main. Проверьте Git и пересоберите индекс.",
      unavailable: "Не удалось прочитать Git diff при сборке индекса.",
    }[info.status] ?? (missingMethod
      ? "Метод " + missingMethod + " отсутствует среди изменений для выбранных фильтров."
      : "В выбранном графе нет изменённых методов.");
  }
}

function readGraphView(hash) {
  const raw = new URLSearchParams(hash.slice(1)).get("view");
  if (!raw) return null;
  try {
    const { v, settings } = JSON.parse(raw);
    return v === 1 && settings && typeof settings === "object" && !Array.isArray(settings) ? settings : null;
  } catch {
    return null;
  }
}

function graphViewFragment(view) {
  return view ? "#" + new URLSearchParams({ view: JSON.stringify({ v: 1, settings: view }) }) : "";
}

function remember(depth = $("depth").value, selectedScope = scope()) {
  const share = new URLSearchParams({ ...selectedScope, depth });
  if (diffMode) {
    share.set("mode", "diff");
    share.set("component", component);
    if (diffMethod) share.set("diffMethod", diffMethod);
    if (focusedMethod) share.set("target", focusedMethod);
  } else {
    share.set("target", target.name);
  }
  const address = "?" + share + graphViewFragment(graphView);
  if (address !== location.search + location.hash) history.replaceState(null, "", address);
}

async function showGraph({ suggestCurrent = false, initialView = null } = {}) {
  clearGraph();
  status();
  if (!diffMode && target === null) return;
  if (!$("depth").validity.valid) {
    showPanel("search");
    $("depth").reportValidity();
    return;
  }
  if (!diffMode && target.vendor && !$("vendor").checked) {
    showError("Целевой метод находится в скрытом vendor.");
    return;
  }
  const current = graphRevision;
  const depth = $("depth").value;
  const selectedScope = scope();
  graphView = initialView;
  remember(depth, selectedScope);
  graphController = new AbortController();
  const { signal } = graphController;
  $("empty").hidden = true;
  setLoading(stage, "graph-loading", true);

  try {
    const query = diffMode ? { component } : { target: target.id, targetName: target.name };
    if (diffMode && diffMethod) query.diffMethod = diffMethod;
    const loadGraph = () => request(diffMode ? "diff" : "overview", { ...selectedScope, ...query, depth, view: "3d" }, signal);
    const isDiffJson = response => diffMode && response.headers.get("Content-Type")?.startsWith("application/json");
    let response = await loadGraph();
    let emptyDiff = isDiffJson(response) ? await response.json() : null;
    if (graphRevision !== current) return;
    if (suggestCurrent && emptyDiff?.diff.missingMethod && emptyDiff.diff.components.length) {
      delete query.diffMethod;
      response = await loadGraph();
      emptyDiff = isDiffJson(response) ? await response.json() : null;
    }
    if (graphRevision !== current) return;
    if (emptyDiff) {
      setLoading(stage, "graph-loading", false);
      $("empty").hidden = false;
      showDiff(emptyDiff.diff, emptyDiff.truncated);
      remember(depth, selectedScope);
      return;
    }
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
        showError("Не удалось открыть 3D-граф.");
        return;
      }
      const graphDocument = frame.contentDocument;
      const readView = () => {
        if (graphRevision !== current || frame.contentDocument !== graphDocument) return;
        graphView = frame.contentWindow.readGraphView?.() ?? null;
        const fragment = graphViewFragment(graphView);
        if (fragment !== location.hash) history.replaceState(null, "", location.search + fragment);
      };
      graphDocument.addEventListener("graph-view", readView);
      $("graph-count").replaceChildren(graphDocument.getElementById("counter"));
      $("graph-find").replaceChildren(graphDocument.getElementById("graphFind"));
      const innerToggle = graphDocument.getElementById("panelToggle");
      innerToggle.hidden = true;
      detailsToggle.disabled = false;
      graphDocument.addEventListener("graph-details", event => {
        if (graphRevision !== current) return;
        if (event.detail) showPanel("details", false);
        else if (panel === "details") showPanel(null, false);
      });
      if (innerToggle.getAttribute("aria-expanded") === "true") showPanel("details", false);
      showEntries(overview.entries);
      if (overview.diff) showDiff(overview.diff, overview.truncated);
      readView();
      if (document.activeElement === document.body) frame.focus({ preventScroll: true });
      status(overview.truncated
        ? (Number(depth) === -1 ? "Достигнут предел размера графа." : "Граф ограничен глубиной или размером среза.")
        : "");
      remember(depth, selectedScope);
    };
    frame.srcdoc = html;
    frame.hidden = false;
  } catch (error) {
    if (graphRevision !== current || error.name === "AbortError") return;
    setLoading(stage, "graph-loading", false);
    $("empty").hidden = false;
    showError(error.message);
  }
}

function selectMethod(method, initialView = null) {
  cancelSearch();
  setDiffMode(false);
  showPanel(null);
  target = method;
  focusedMethod = method.name;
  field.value = short(method.name);
  field.title = method.name;
  showGraph({ initialView });
}

function search(q, selectExact = false, suggestApp = false, initialView = null) {
  cancelSearch();
  status();
  if (!q) return;
  const current = searchRevision;
  searchController = new AbortController();
  const signal = searchController.signal;
  setLoading(results, "search-loading", true);

  searchTimer = setTimeout(async () => {
    try {
      const args = { ...scope(), q };
      if (suggestApp) args.suggestApp = 1;
      const response = await request("search", args, signal);
      const { methods, suggestedApp } = await response.json();
      if (searchRevision !== current) return;
      if (selectExact) {
        const method = methods.find(item => item.name === q);
        if (!method) {
          throw new Error("Метод «" + q + "» не найден в выбранном графе. Проверьте приложение и фильтр vendor. Если метод добавлен недавно, обновите индекс и перезагрузите граф.");
        }
        if (suggestApp && suggestedApp && Array.from($("app").options).some(option => option.value === suggestedApp)) {
          $("app").value = suggestedApp;
          updateScopeHint();
        }
        selectMethod(method, initialView);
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
      if (searchRevision === current && error.name !== "AbortError") showError(error.message);
    } finally {
      if (searchRevision === current) setLoading(results, "search-loading", false);
    }
  }, selectExact ? 0 : 180);
}

searchToggle.addEventListener("click", () => {
  showPanel(panel === "search" ? null : "search");
  if (panel === "search") field.focus();
});
detailsToggle.addEventListener("click", () => showPanel(panel === "details" ? null : "details"));
diffToggle.addEventListener("click", () => {
  cancelSearch();
  setDiffMode(!diffMode);
  if (diffMode) diffMethod = focusedMethod;
  if (!diffMode && !target) {
    const url = new URL(location.href);
    url.searchParams.delete("mode");
    url.searchParams.delete("component");
    url.searchParams.delete("diffMethod");
    url.hash = "";
    history.replaceState(null, "", url);
    showPanel("search");
    if (focusedMethod) search(focusedMethod, true);
    else search(field.value.trim());
  }
  showGraph({ suggestCurrent: diffMode });
});
components.addEventListener("change", () => {
  const option = components.selectedOptions[0];
  if (!option || option.disabled) return;
  diffMethod = option.value;
  if (stage.getAttribute("aria-busy") !== "true" && !frame.hidden && frame.contentWindow?.focusDiffMethod?.(diffMethod)) {
    remember();
    return;
  }
  showGraph();
});
diffGroups.addEventListener("change", () => {
  const option = diffGroups.selectedOptions[0];
  if (!option || option.disabled) return;
  component = Number(option.value);
  diffMethod = null;
  showGraph();
});

field.addEventListener("input", () => {
  setDiffMode(false);
  target = null;
  focusedMethod = null;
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
    if (diffMode) component = 0;
    if (diffMode || target) showGraph();
    else search(field.value.trim());
  });
}
$("depth").addEventListener("change", () => {
  if (diffMode) component = 0;
  if (diffMode || target) showGraph();
});

async function init() {
  const link = new URLSearchParams(location.search);
  const initialView = readGraphView(location.hash);
  const q = link.get("target");
  focusedMethod = q;
  field.value = q ?? "";
  setDiffMode(link.get("mode") === "diff");
  if (!q && !diffMode) showPanel("search");
  try {
    const response = await request("apps");
    const { apps, warnings: appWarnings, defaultDepth } = await response.json();
    warnings = appWarnings ?? [];
    warningScope = undefined;
    for (const app of apps) $("app").add(new Option(app, app));
    $("app-scope").hidden = apps.length === 0;
    const app = link.get("app");
    if (app && !apps.includes(app)) throw new Error("Приложение отсутствует в индексе.");
    $("app").value = app ?? apps[0] ?? "";
    updateScopeHint();
    $("vendor").checked = link.get("vendor") === "1";
    $("depth").value = link.get("depth") ?? defaultDepth ?? -1;
    // The PhpStorm plugin sends an empty app and omits the explorer's filters.
    const suggestApp = app === "" && !link.has("vendor") && !link.has("depth");
    if (diffMode) {
      diffMethod = link.get("diffMethod") ?? (link.has("component") ? null : focusedMethod);
      const requestedComponent = Number(link.get("component"));
      if (Number.isInteger(requestedComponent) && requestedComponent >= 0 && requestedComponent <= 2000) component = requestedComponent;
      showGraph({ suggestCurrent: !link.has("diffMethod"), initialView });
    } else if (q) search(q, true, suggestApp, initialView);
  } catch (error) {
    showError(error.message);
  } finally {
    $("app").disabled = false;
    field.disabled = false;
    diffToggle.disabled = false;
  }
}

function watchIndex() {
  const indicator = $("index-status");
  const message = $("index-message");
  const reload = $("index-reload");
  let versionAtLoad;
  let initialized = false;
  let statusReceived = false;
  let polling = false;
  let timer;

  reload.addEventListener("click", () => location.reload());

  function start() {
    initialized = true;
    init();
  }

  async function poll() {
    if (document.hidden || polling) return;
    polling = true;
    let delay = 5000;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 3000);
    try {
      const response = await request("status", {}, controller.signal);
      const {building, version} = await response.json();
      if (document.hidden) return;
      if (typeof building !== "boolean" || (version !== null && typeof version !== "string")) {
        throw new Error("Invalid index status");
      }

      statusReceived = true;
      delay = building ? 2000 : 5000;
      if (versionAtLoad === undefined && (version !== null || initialized)) versionAtLoad = version;
      if (!initialized && version !== null) start();
      if (!initialized) $("empty").textContent = "Поиск станет доступен после первой сборки индекса.";

      const hasUpdate = !building && version !== null && versionAtLoad !== version;
      let text = "";
      if (building) {
        text = version === null ? "Идёт расчёт графа…" : "Идёт пересчёт графа… Данные предыдущей сборки";
      } else if (version === null) {
        text = "Индекс графа ещё не создан";
      } else if (hasUpdate) {
        text = "Доступен новый индекс";
      }
      if (message.textContent !== text) message.textContent = text;
      message.classList.toggle("loading", building);
      reload.hidden = !hasUpdate;
      indicator.hidden = text === "";
    } catch {
      if (!document.hidden && !statusReceived && !initialized) start();
    } finally {
      clearTimeout(timeout);
      polling = false;
      if (!document.hidden) timer = setTimeout(poll, delay);
    }
  }

  document.addEventListener("visibilitychange", () => {
    clearTimeout(timer);
    if (!document.hidden) poll();
  });
  poll();
}

watchIndex();
