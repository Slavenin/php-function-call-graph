# PHP Call Graph for PhpStorm

The **PHP Call Graph** tool window opens below the PHP editor by default.
If PhpStorm restores a previous position, right-click the tool window header
and choose a bottom position under **Move to**.
It uses the same index, API, and 3D view as the browser.

## Install

Build the ZIP with Bash, a JDK 25, and a local PhpStorm 2026.3 installation.
Run this from the repository root.

```bash
bash phpstorm-plugin/build.sh /path/to/PhpStorm
```

In PhpStorm, open **Settings → Plugins**, use the gear menu to choose
**Install Plugin from Disk**, and select `phpstorm-plugin/build/php-call-graph-phpstorm.zip`.

## Use

Build the SQLite index for the open project and start the web service as shown
in the [Docker quick start](../README.md#quick-start-with-docker). The plugin
uses `http://127.0.0.1:8094/`. If you map the container to another host port,
set it with **Port…** in the tool window. PhpStorm stores the port per project.

Place the caret inside a named PHP method or function and choose
**Show in PHP Call Graph** from the editor context menu. Click **Закрепить**
beside **Поиск** and **Детали графа** to keep the graph in view while moving
through source. Click **Закреплено** to follow the current method again.
If the index associates the method with exactly one application, the
explorer selects it and highlights routes from its entry points. Otherwise
the explorer opens the general graph.
Use **Поиск → Приложение** to choose a context manually.

Hiding the tool window releases the embedded browser and the 3D graph.
Reopening it restores the graph address and lock state. When unlocked, the
graph follows the current method.

Click a node for details. Double-click a method or named function to open its
declaration in the editor. Open the same project in PhpStorm that you indexed,
so the file paths relative to its root match. If a declaration has moved to
another file, rebuild the index.

**Reload Page** reloads the current explorer URL without using the browser cache.
It keeps the method and filters in the URL. It does not rebuild the index.
Use **Open in Browser** if the embedded browser is unavailable or cannot render
the graph.

## Code and checks

`ShowGraphAction` reads PHP PSI to find the enclosing definition.
`GraphTarget` formats the method ID and encodes the explorer link.
`GraphToolWindow` creates the JCEF browser while the panel is visible and
waits for caret movement to stop before navigating. `IdeSourceNavigation`
passes the lock state between the explorer and tool window. It also handles
double-clicks by looking up the named declaration in the indexed file with
PHP PSI.
The build script checks URL generation and source path handling before packaging.
