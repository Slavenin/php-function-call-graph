# PHP Call Graph for PhpStorm

The **PHP Call Graph** tool window uses the same index, API and 3D view as the web
explorer. By default it opens below the PHP editor. PhpStorm remembers the panel
position. The **Move to** menu, available by right-clicking its header, includes
the bottom docking positions.

## Install

[Plugin 0.1.6 for PhpStorm 2026.3 (ZIP)](https://github.com/Slavenin/php-function-call-graph/releases/download/0.7.0/php-call-graph-phpstorm.zip)
is included in PHP Call Graph 0.7.0. In PhpStorm, **Install Plugin from Disk**
in the gear menu under **Settings → Plugins** installs the ZIP.

### Building from source

Building the plugin ZIP requires Bash, JDK 25 and a local PhpStorm 2026.3
installation. The build command runs from the repository root.

```bash
bash phpstorm-plugin/build.sh /path/to/PhpStorm
```

The build produces `phpstorm-plugin/build/php-call-graph-phpstorm.zip`.

## Use

The plugin requires a SQLite index for the open project and a running web service.
The [Docker quick start](../README.md#quick-start-with-docker) covers both.
The default service address is `http://127.0.0.1:8094/`. The **Port…** button
sets the host port when Docker uses a different mapping. PhpStorm stores it per project.

The editor context menu action **Show in PHP Call Graph** opens the graph for the
named PHP method or function at the caret. **Закрепить**, beside **Поиск** and
**Детали графа**, pins the current graph while the caret moves. **Закреплено**
releases the pin and resumes tracking the current method.
If the index associates the method with exactly one application, the
explorer selects it and highlights routes from its entry points. Otherwise
the explorer opens the general graph.
**Поиск → Приложение** provides manual context selection.

The tool window groups methods by class by default. **Детали графа → Группировка**
switches between methods, classes and namespaces.

**Изменения ветки** opens the [branch diff view](../README.md#branch-changes).
The menu lists changed methods by class. Selecting a method shows its direct and
indirect callers. The pin keeps the diff view open while the caret moves in the
editor. **Легенда** in the upper-right corner of the graph explains the visible
node and edge colors and lists the keyboard and mouse controls.

Hiding the tool window releases the embedded browser and the 3D graph.
Reopening it restores the graph address and lock state. When unlocked, the
graph follows the current method.

A single click shows node details. A double-click on a method or named function opens
its declaration in the editor. Navigation resolves file paths relative to the project root,
so the open project must match the indexed project. Moving a declaration to another file
requires an index rebuild.

**Open in Browser**, the first toolbar button, opens the current graph
in the default browser. It preserves the method or branch changes, application,
depth, visible edge types, grouping, layout, selected route and graph search.
The browser fits the graph to its window.

**Reload Page** reloads the explorer from its current URL without using the
browser cache. The URL preserves the graph settings across reloads.

## Code and checks

`ShowGraphAction` reads PHP PSI to find the enclosing definition.
`GraphTarget` formats the method ID and encodes the explorer link.
`GraphToolWindow` creates the JCEF browser while the panel is visible and
waits for caret movement to stop before navigating. `IdeSourceNavigation`
passes the lock state between the explorer and tool window. It also handles
double-clicks by looking up the named declaration in the indexed file with
PHP PSI.
The build script checks URL generation and source path handling before packaging.
