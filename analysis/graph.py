import sqlite3
from collections import defaultdict
from itertools import islice
from sys import intern
from typing import NamedTuple

import networkx as nx


BATCH = 250
ENTRY_LIMIT = 150
WALK_LIMIT = 20_000
SLICE_LIMIT = (250, 1_000)
OVERVIEW_LIMIT = (2_000, 6_000)


class Edge(NamedTuple):
    src: int
    dst: int
    file: str
    line: int
    evidence: str
    hits: int
    kind: str
    route: str | None = None
    queue: str | None = None

    def order(self):
        return self.src, self.dst, self.line, self.file, self.route is not None, self.route


class Graph:
    """In-memory call graph built from a single SQLite snapshot."""

    def __init__(self, db: sqlite3.Connection):
        cursor = db.cursor()
        cursor.row_factory = None
        self.graph = nx.DiGraph()
        self.apps = {app for app, in cursor.execute("SELECT app FROM apps WHERE app <> ''")}
        self.entries = defaultdict(lambda: defaultdict(set))
        self.excluded = defaultdict(set)
        self.unavailable = defaultdict(set)
        self.vendors = set()
        self.branch_diff = dict(status="old-index", baseRef="", base="", removed=0)
        self.changed_methods = []
        self.implementations = defaultdict(list)
        self._count_scope = None
        self._node_counts = {}

        for method, name, file, line, vendor, infra in cursor.execute(
            "SELECT id, name, file, line, vendor, infra FROM methods"
        ):
            self.graph.add_node(method, id=method, name=name, file=intern(file), line=line, vendor=vendor, infra=infra)
            if vendor:
                self.vendors.add(method)

        for src, dst, file, line, evidence, hits in cursor.execute(
            "SELECT src, dst, file, line, evidence, hits FROM calls ORDER BY rowid"
        ):
            self._add_edge(Edge(src, dst, intern(file), line, intern(evidence), hits, "call"))

        for app, src, dst, file, line, route, queue in cursor.execute(
            "SELECT app, src, dst, file, line, route, queue FROM async ORDER BY app, rowid"
        ):
            self._add_edge(Edge(src, dst, intern(file), line, "static", 0, "async", route, queue), intern(app))

        for app, method, kind, label in cursor.execute("SELECT app, method, kind, label FROM entries"):
            if method not in self.graph:
                raise ValueError("Entry references an unknown method")
            self.entries[app][method].add((kind, label))
        for app, src, dst, file, line in cursor.execute("SELECT app, src, dst, file, line FROM excluded"):
            self.excluded[app].add((src, dst, intern(file), line))
        for app, method in cursor.execute("SELECT app, method FROM unavailable"):
            self.unavailable[app].add(method)

        if cursor.execute("SELECT 1 FROM sqlite_schema WHERE type = 'table' AND name = 'diff_implements'").fetchone():
            status, ref, base, removed = cursor.execute("SELECT status, base_ref, base, removed FROM branch_diff").fetchone()
            self.branch_diff = dict(status=status, baseRef=ref, base=base, removed=removed)
            self.changed_methods = [method for method, in cursor.execute(
                "SELECT m.id FROM changed_methods c JOIN methods m ON m.id = c.method ORDER BY m.name"
            )]
            for contract, implementation in cursor.execute(
                "SELECT contract, implementation FROM diff_implements ORDER BY contract, implementation"
            ):
                if implementation not in self.graph or contract not in self.graph:
                    raise ValueError("Implementation references an unknown method")
                self.implementations[contract].append(implementation)

        if not self.apps and not self.entries:
            self.entries[""] = {
                method: {("candidate", "Нет входящих вызовов")}
                for method, data in self.graph.nodes(data=True)
                if not data["vendor"] and not data["infra"] and self.graph.in_degree(method) == 0
                and self.graph.out_degree(method) > 0
            }

    def _add_edge(self, edge: Edge, app: str = ""):
        if edge.src not in self.graph or edge.dst not in self.graph:
            raise ValueError("Call references an unknown method")
        if not self.graph.has_edge(edge.src, edge.dst):
            self.graph.add_edge(edge.src, edge.dst, sites=[])
        self.graph[edge.src][edge.dst]["sites"].append((app, edge))

    def method_name(self, method_id: int) -> str:
        try:
            return self.graph.nodes[method_id]["name"]
        except KeyError:
            raise LookupError("Метод отсутствует в выбранном графе.") from None

    def query(self, action: str, target: int, depth: int, app: str = "", vendor: bool = True, start: int | None = None) -> dict:
        if action not in {"entries", "path", "neighbors", "overview"} or not 0 <= depth <= 32:
            raise ValueError("Недопустимый запрос.")
        if app and app not in self.apps:
            raise LookupError("Приложение отсутствует в индексе.")
        hidden = self.unavailable.get(app, ()) if app else ()
        for method in (target, start) if action == "path" else (target,):
            if method not in self.graph or method in hidden or (not vendor and method in self.vendors):
                raise LookupError("Метод отсутствует в выбранном графе.")

        scope = (app, vendor, hidden)
        if action == "path":
            distance, edges, truncated = self._walk(target, depth, scope, reverse=True, stop=start)
            if start not in distance:
                return self._slice(target, [], [], False, truncated)
            ids = [start]
            path = []
            while ids[-1] != target:
                edge = edges[ids[-1]]
                path.append(edge)
                ids.append(edge.dst)
            return self._slice(target, ids, path, True, False)
        if action == "entries":
            distance, _, truncated = self._walk(target, depth, scope, reverse=True)
            entries = self._entries_within(distance, app)
            return {"entries": entries[:ENTRY_LIMIT], "truncated": truncated or len(entries) > ENTRY_LIMIT}

        overview = action == "overview"
        limits = OVERVIEW_LIMIT if overview else SLICE_LIMIT
        primary, first_edges, truncated = self._walk(target, depth, scope, reverse=overview, limits=limits)
        _, second_edges, limited = self._walk(target, depth, scope, reverse=not overview, limits=limits)
        ids = dict.fromkeys(primary)
        edges = dict(first_edges)
        fits = self._merge(ids, edges, second_edges, limits)
        result = self._slice(target, ids, edges, True, truncated or limited or not fits)
        if overview:
            entries = self._entries_within(primary, app)
            result.update(entries=entries, highlighted=self._highlight(entries, first_edges, edges, target, primary, depth))
        return result

    def diff(self, depth: int, app: str, vendor: bool, component: int, diff_method: str = "") -> dict:
        if app and app not in self.apps:
            raise LookupError("Приложение отсутствует в индексе.")
        hidden = self.unavailable.get(app, ()) if app else ()
        seeds = [method for method in self.changed_methods if method not in hidden and (vendor or method not in self.vendors)]
        info = dict(self.branch_diff, count=len(seeds), components=[], selected=0, method=None, catalogTruncated=False)
        if not seeds:
            if diff_method:
                info["missingMethod"] = diff_method
            return self._slice(None, [], [], False, False) | dict(entries=[], highlighted=[], changed=[], diff=info)

        scope = (app, vendor, hidden)
        requested = next((seed for seed in seeds if self.method_name(seed) == diff_method), None) if diff_method else None
        changed_seeds = seeds[:OVERVIEW_LIMIT[0]]
        if requested is not None and requested not in changed_seeds:
            changed_seeds[-1] = requested
        catalog_nodes, catalog_edges, catalog_truncated = self._diff_callers(changed_seeds, depth, scope)
        graph = nx.Graph()
        graph.add_nodes_from(catalog_nodes)
        graph.add_edges_from((edge.src, edge.dst) for edge in catalog_edges)
        groups = list(nx.connected_components(graph))
        owner = {method: index for index, group in enumerate(groups) for method in group}
        changed = defaultdict(list)
        for seed in changed_seeds:
            changed[owner[seed]].append(seed)
        order = sorted(changed, key=lambda group: (-len(changed[group]), self.method_name(changed[group][0])))
        if requested is not None:
            info["selected"] = order.index(owner[requested])
        elif component < len(order):
            info["selected"] = component
        info["catalogTruncated"] = catalog_truncated or len(seeds) > len(changed_seeds)
        for group in order:
            members = [self.method_name(method) for method in changed[group]]
            info["components"].append(dict(name=members[0], changed=len(members), nodes=len(groups[group]), methods=members))

        missing = bool(diff_method) and requested is None
        count_scope = (depth, app, vendor)
        if self._count_scope != count_scope:
            self._node_counts.clear()
            self._count_scope = count_scope
        if not missing:
            focus = requested if requested is not None else changed[order[info["selected"]]][0]
            info["method"] = self.method_name(focus)
            # A large branch-wide catalog must not consume the selected method's caller budget.
            distance, edges, truncated = self._diff_callers([focus], depth, scope)
            self._node_counts[focus] = self._visual_node_count(distance, edges)
        for seed in changed_seeds:
            if seed not in self._node_counts:
                nodes, links, _ = self._diff_callers([seed], depth, scope)
                self._node_counts[seed] = self._visual_node_count(nodes, links)
        info["nodeCounts"] = {self.method_name(seed): self._node_counts[seed] for seed in changed_seeds}

        if missing:
            info["missingMethod"] = diff_method
            return self._slice(None, [], [], False, False) | dict(entries=[], highlighted=[], changed=[], diff=info)

        result = self._slice(focus, distance, edges, True, truncated)
        return result | dict(
            entries=self._entries_within(distance, app),
            highlighted=list(range(len(edges))),
            changed=[self.method_name(method) for method in seeds if method in distance],
            diff=info,
        )

    @staticmethod
    def _visual_node_count(nodes, edges):
        # The 3D view inserts one queue node per route, queue and handler.
        routes = {(edge.route, edge.queue, edge.dst) for edge in edges if edge.kind == "async"}
        return len(nodes) + len(routes)

    def _diff_callers(self, roots, depth, scope):
        _, vendor, hidden = scope
        node_limit, edge_limit = OVERVIEW_LIMIT
        targets = dict.fromkeys(roots)
        relations = []
        limited = False
        for contract in roots:
            for method in self.implementations.get(contract, ()):
                if method in hidden or (not vendor and method in self.vendors):
                    continue
                if (method not in targets and len(targets) == node_limit) or len(relations) == edge_limit:
                    limited = True
                    continue
                targets[method] = None
                declaration = self.graph.nodes[method]
                relations.append(Edge(method, contract, declaration["file"], declaration["line"], "structural", 0, "implements"))

        remaining_edges = edge_limit - len(relations)
        if remaining_edges:
            distance, incoming, truncated = self._walk_from(
                list(targets), depth, scope, reverse=True, limits=(node_limit, remaining_edges)
            )
        else:
            distance, incoming, truncated = dict.fromkeys(targets, 0), {}, True
        return distance, [*incoming, *relations], truncated or limited

    def _incident(self, batch, reverse, scope):
        app, vendor, hidden = scope
        adjacency = self.graph.pred if reverse else self.graph.succ
        common_excluded = self.excluded.get("", ())
        app_excluded = self.excluded.get(app, ()) if app else ()
        for method in batch:
            for other, attributes in adjacency[method].items():
                if other in hidden or (other in self.vendors and (not vendor or method in self.vendors)):
                    continue
                for source_app, edge in attributes["sites"]:
                    if edge.kind == "async":
                        if not source_app or source_app == app:
                            yield edge
                    elif edge.evidence != "static" or edge[:4] not in common_excluded and edge[:4] not in app_excluded:
                        yield edge

    def _walk(self, target, depth, scope, *, reverse, stop=None, limits=None):
        return self._walk_from([target], depth, scope, reverse=reverse, stop=stop, limits=limits)

    def _walk_from(self, targets, depth, scope, *, reverse, stop=None, limits=None):
        ids = dict.fromkeys(targets, 0)
        frontier = targets
        edges = {}
        node_limit, edge_limit = limits or (WALK_LIMIT, None)
        endpoint = 0 if reverse else 1
        if stop in ids:
            return ids, edges, False

        # Match the PHP traversal's order when an equal-distance path or a cap needs a tie-break.
        for level in range(depth + 1):
            if not frontier:
                break
            following = []
            for offset in range(0, len(frontier), BATCH):
                batch = self._incident(frontier[offset:offset + BATCH], reverse, scope)
                if level == depth:
                    if any(edge[endpoint] not in ids for edge in batch):
                        return ids, edges, True
                    continue
                for edge in sorted(batch, key=Edge.order):
                    other = edge[endpoint]
                    if other not in ids:
                        if len(ids) == node_limit:
                            return ids, edges, True
                        ids[other] = level + 1
                        if stop is not None:
                            edges[other] = edge
                            if other == stop:
                                return ids, edges, False
                        following.append(other)
                    if edge_limit is not None:
                        edges[edge] = None
                        if len(edges) == edge_limit:
                            return ids, edges, True
            frontier = following
        return ids, edges, False

    def _entries_within(self, distance, app):
        registered = self.entries.get(app, {})
        shared = self.entries.get("", {}) if app else {}
        entries = []
        for method, steps in distance.items():
            labels = registered.get(method, set()) | shared.get(method, set())
            for kind, label in labels:
                data = self.graph.nodes[method]
                entries.append(dict(id=method, name=data["name"], vendor=data["vendor"], kind=kind, label=label, distance=steps))
        return sorted(entries, key=lambda entry: (entry["distance"], entry["name"], entry["kind"], entry["label"]))

    @staticmethod
    def _merge(ids, edges, rows, limits):
        node_limit, edge_limit = limits
        fits = True
        for edge in rows:
            if edge in edges:
                continue
            added = int(edge.src not in ids) + int(edge.dst != edge.src and edge.dst not in ids)
            if len(ids) + added > node_limit or len(edges) >= edge_limit:
                fits = False
                continue
            ids[edge.src] = ids[edge.dst] = None
            edges[edge] = None
        return fits

    @staticmethod
    def _highlight(entries, incoming, edges, target, to_target, depth):
        sources = {entry["id"] for entry in entries}
        if not sources:
            return []
        routes = nx.DiGraph()
        routes.add_nodes_from(sources)
        routes.add_edges_from((edge.src, edge.dst) for edge in incoming if edge.src != target)
        from_entry = {
            method: steps for steps, layer in enumerate(islice(nx.bfs_layers(routes, sources), depth + 1))
            for method in layer
        }
        return [
            offset for offset, edge in enumerate(edges)
            if edge in incoming and edge.src != target and edge.src != edge.dst and edge.src in from_entry
            and from_entry[edge.src] + 1 + to_target[edge.dst] <= depth
        ]

    def _slice(self, target, ids, edges, found, truncated):
        return {
            "target": self.method_name(target) if target is not None else "",
            "methods": [self.graph.nodes[method] for method in ids],
            "edges": [edge._asdict() for edge in edges],
            "found": found,
            "truncated": truncated,
        }
