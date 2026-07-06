# PHP Call Graph

Static call graph explorer for PHP/Symfony projects.

## Usage

```bash
composer install
vendor/bin/php-call-graph 'App\Service\OrderService::checkout' \
  --project=/path/to/symfony/project \
  --out=call-graph.html \
  --format=html \
  --depth=8
```

Formats:

- `html`: interactive D3 graph.
- `dot`: Graphviz DOT output.
- `json`: machine-readable graph slice.

Symfony support:

- Reads compiled container XML from `var/cache`.
- Resolves constructor/property types, return types, `new`, static calls, method calls, and `$container->get(...)`.
- Hides vendor/Symfony/Doctrine/Psr/PHPUnit traversal by default while keeping boundary nodes visible.

For large projects, keep the default vendor exclusion and increase `--depth` gradually.
