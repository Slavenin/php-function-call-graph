# Graph visualization libraries

These are unmodified JavaScript files from the npm distributions. Adjacent
`.LICENSE` files come from the same packages. The `.NOTICES` files accompany
bundles that contain third-party code. The list for 3d-force-graph comes from
the distribution's `dist/3d-force-graph.js.map`.

| npm package | Distribution file |
|---|---|
| `3d-force-graph@1.80.3` | `dist/3d-force-graph.min.js` |
| `cytoscape@3.35.0` | `dist/cytoscape.min.js` |
| `dagre@0.8.5` | `dist/dagre.min.js` |
| `cytoscape-dagre@2.5.0` | `cytoscape-dagre.js` |

Versioned names are listed in `src/Output/GraphScripts.php`. The explorer
serves the 3D bundle through `graph-script.php`, with browser caching tied
to the versioned file name. HTML exports embed the bundles and licenses for
use offline. To update a version, use `npm pack --ignore-scripts` with the
desired package version, copy the new distribution file and license, and
update the versioned file name and the bundled dependency notices.
