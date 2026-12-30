<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Поиск по графу вызовов</title>
  <link rel="stylesheet" href="explorer.css">
  <script src="explorer.js" defer></script>
</head>
<body>
<header class="panel-buttons" aria-label="Панели графа">
  <button id="search-toggle" type="button" aria-controls="search-panel" aria-expanded="false">Поиск</button>
  <button id="diff-toggle" type="button" aria-pressed="false" disabled>Изменения ветки</button>
  <button id="details-toggle" type="button" aria-expanded="false" disabled>Детали графа</button>
  <button id="lock-toggle" type="button" aria-label="Закрепить граф" aria-pressed="false" hidden>
    <svg viewBox="0 0 16 16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
      <rect x="3" y="7" width="10" height="7" rx="1.5"/>
      <path class="lock-open" d="M5 7V5a3 3 0 0 1 6 0"/>
      <path class="lock-closed" d="M5 7V5a3 3 0 0 1 6 0v2"/>
    </svg>
    <span>Закрепить</span>
  </button>
  <div id="graph-find"></div>
  <select id="diff-group" aria-label="Группа изменений" hidden></select>
  <select id="diff-component" aria-label="Изменённые методы по классам" hidden></select>
  <div id="graph-count"></div>
  <button id="warnings-toggle" type="button" aria-controls="warnings-dialog" aria-haspopup="dialog" hidden></button>
  <div id="index-status" hidden>
    <span id="index-message" role="status"></span>
    <button id="index-reload" type="button" hidden>Обновить</button>
  </div>
</header>
<dialog id="warnings-dialog" aria-labelledby="warnings-title">
  <h2 id="warnings-title">Контейнер Symfony может быть устаревшим</h2>
  <p>Проверьте, что XML собран из текущей версии исходников.</p>
  <ul id="warnings-list"></ul>
  <form method="dialog"><button>Закрыть</button></form>
</dialog>
<aside id="search-panel" aria-label="Поиск по графу вызовов" hidden>
  <p id="diff-summary" role="status"></p>
  <div id="app-scope" hidden>
    <label for="app">Приложение</label>
    <select id="app" disabled><option value="">Общий граф</option></select>
    <p id="app-hint" hidden>Общий граф показывает точки входа всех приложений.</p>
  </div>
  <label class="check"><input id="vendor" type="checkbox"> Показать vendor</label>
  <label for="target">Целевой метод</label>
  <input id="target" type="search" maxlength="500" autocomplete="off" placeholder="Класс или метод" aria-controls="target-results" disabled>
  <div id="target-results" class="results" aria-live="polite" aria-busy="false"></div>
  <label for="depth">Глубина <input id="depth" type="number" min="-1" value="-1" aria-describedby="depth-hint" required></label>
  <p id="depth-hint">−1 — без ограничения глубины</p>
  <p id="status" role="status"></p>
  <section id="entries" hidden>
    <h2 id="entry-title">Точки входа</h2>
    <ul id="entry-results" class="results" aria-live="polite"></ul>
  </section>
</aside>
<main aria-busy="false">
  <p id="empty" role="status">Выберите метод, чтобы открыть граф вызовов.</p>
  <p id="search-loading" class="loading" role="status" hidden>Ищем методы…</p>
  <p id="graph-loading" class="loading" role="status" hidden>Загружаем граф…</p>
  <iframe id="frame" title="Трёхмерный граф вызовов" hidden></iframe>
</main>
</body>
</html>
