import sqlite3
from collections import defaultdict
from itertools import count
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
    transport: str | None = None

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
        self._diff_stats = {}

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

        transport_column = "transport" if cursor.execute("SELECT 1 FROM pragma_table_info('async') WHERE name = 'transport'").fetchone() else "NULL"
        for app, src, dst, file, line, route, queue, transport in cursor.execute(
            f"SELECT app, src, dst, file, line, route, queue, {transport_column} FROM async ORDER BY app, rowid"
        ):
            self._add_edge(Edge(src, dst, intern(file), line, "static", 0, "async", route, queue, transport), intern(app))

        if cursor.execute("SELECT 1 FROM sqlite_schema WHERE type = 'table' AND name = 'bus_calls'").fetchone():
            for app, src, dst, file, line in cursor.execute("SELECT app, src, dst, file, line FROM bus_calls"):
                self._add_edge(Edge(src, dst, intern(file), line, "static", 0, "call"), intern(app))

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
        if action not in {"entries", "path", "neighbors", "overview"} or depth < -1:
            raise ValueError("Недопустимый запрос.")
        if app and app not in self.apps:
            raise LookupError("Приложение отсутствует в индексе.")
        hidden = self.unavailable.get(app, ()) if app else ()
        for method in (target, start) if action == "path" else (target,):
            if method not in self.graph or method in hidden or (not vendor and method in self.vendors):
                raise LookupError("Метод отсутствует в выбранном графе.")

        scope = (app, vendor, hidden)
        if not app and self.apps and action in {"entries", "overview"}:
            scopes = [(name, vendor, self.unavailable.get(name, ())) for name in sorted(self.apps)
                      if target not in self.unavailable.get(name, ())]
            if action == "entries":
                return self._all_entries(target, depth, scopes)
            if scopes:
                return self._all_overview(target, depth, scope, scopes)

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
            entries = self._entries_within(primary, app) if app or not self.apps else []
            result.update(entries=entries, highlighted=self._highlight(entries, first_edges, edges, target, primary, depth))
        return result

    def _all_entries(self, target, depth, scopes):
        merged = {}
        truncated = False
        for scope in scopes:
            distance, _, limited = self._walk(target, depth, scope, reverse=True)
            self._merge_entries(merged, self._entries_within(distance, scope[0]), scope[0])
            truncated = truncated or limited
        entries = self._sort_entries(merged.values())
        return {"entries": entries[:ENTRY_LIMIT], "truncated": truncated or len(entries) > ENTRY_LIMIT}

    def _all_overview(self, target, depth, general, scopes):
        ids = {target: None}
        edges = {}
        merged = {}
        by_app = []
        truncated = False
        for scope in scopes:
            _, incoming, limited = self._walk(target, depth, scope, reverse=True, limits=OVERVIEW_LIMIT)
            to_target, retained, clipped = self._retain_paths(target, incoming, reverse=True, union=(ids, edges))
            entries = self._entries_within(to_target, scope[0])
            self._merge_entries(merged, entries, scope[0])
            by_app.append((scope, retained, self._highlight(entries, retained, retained, target, to_target, depth)))
            truncated = truncated or limited or clipped

        _, general_incoming, limited = self._walk(target, depth, general, reverse=True, limits=OVERVIEW_LIMIT)
        fits = self._merge(ids, edges, general_incoming, OVERVIEW_LIMIT)
        truncated = truncated or limited or not fits
        _, outgoing, limited = self._walk(target, depth, general, reverse=False, limits=OVERVIEW_LIMIT)
        fits = self._merge(ids, edges, outgoing, OVERVIEW_LIMIT)
        result = self._slice(target, ids, edges, True, truncated or limited or not fits)
        indices = {edge: index for index, edge in enumerate(edges)}
        memberships = []
        highlighted = set()
        for scope, incoming, local_highlights in by_app:
            ordered_incoming = list(incoming)
            _, outgoing, _ = self._walk(target, depth, scope, reverse=False, limits=OVERVIEW_LIMIT)
            _, retained, _ = self._retain_paths(target, (edge for edge in outgoing if edge in indices), reverse=False)
            local = sorted(indices[ordered_incoming[index]] for index in local_highlights)
            highlighted.update(local)
            memberships.append(dict(app=scope[0], edges=sorted({indices[edge] for edge in [*incoming, *retained]}),
                                    highlighted=local))
        return result | dict(entries=self._sort_entries(merged.values()), highlighted=sorted(highlighted), scopes=memberships)

    @staticmethod
    def _retain_paths(target, rows, *, reverse, union=None):
        distance = {target: 0}
        retained = {}
        clipped = False
        for edge in rows:
            method, neighbor = (edge.src, edge.dst) if reverse else (edge.dst, edge.src)
            if neighbor not in distance or (union is not None and not Graph._merge(*union, [edge], OVERVIEW_LIMIT)):
                clipped = True
                continue
            distance.setdefault(method, distance[neighbor] + 1)
            retained[edge] = None
        return distance, retained, clipped

    def diff(self, depth: int, app: str, vendor: bool, component: int, diff_method: str = "") -> dict:
        if depth < -1:
            raise ValueError("Invalid depth")
        if app and app not in self.apps:
            raise LookupError("Приложение отсутствует в индексе.")
        hidden = self.unavailable.get(app, ()) if app else ()
        seeds = [method for method in self.changed_methods if method not in hidden and (vendor or method not in self.vendors)]
        info = dict(self.branch_diff, count=len(seeds), components=[], selected=0, method=None,
                    catalogTruncated=False, classLinks=[])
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

        count_scope = (depth, app, vendor)
        if self._count_scope != count_scope:
            self._diff_stats.clear()
            self._count_scope = count_scope
        for seed in changed_seeds:
            if seed not in self._diff_stats:
                nodes, links, _ = self._diff_callers([seed], depth, scope)
                self._diff_stats[seed] = (self._visual_node_count(nodes, links), bool(links))
        info["nodeCounts"] = {self.method_name(seed): self._diff_stats[seed][0] for seed in changed_seeds}

        graph = nx.Graph()
        graph.add_nodes_from(catalog_nodes)
        graph.add_edges_from((edge.src, edge.dst) for edge in catalog_edges)
        class_links = self._diff_class_links(graph, changed_seeds, catalog_truncated)
        graph.add_edges_from(class_links)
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

        if diff_method and requested is None:
            info["missingMethod"] = diff_method
            return self._slice(None, [], [], False, False) | dict(entries=[], highlighted=[], changed=[], diff=info)

        selected_group = order[info["selected"]]
        roots = changed[selected_group]
        focus = requested if requested is not None else roots[0]
        info["method"] = self.method_name(focus)
        info["classLinks"] = [
            [self.method_name(src), self.method_name(dst)] for src, dst in class_links if owner[src] == selected_group
        ]
        # The catalog walk may have spent its budget on other groups.
        distance, edges, truncated = self._diff_callers(roots, depth, scope)
        result = self._slice(focus, distance, edges, True, truncated)
        return result | dict(
            entries=self._entries_within(distance, app),
            highlighted=list(range(len(edges))),
            changed=[self.method_name(method) for method in seeds if method in distance],
            diff=info,
        )

    def _diff_class_links(self, graph, seeds, catalog_truncated):
        classes = defaultdict(list)
        for seed in seeds:
            class_name, separator, _ = self.method_name(seed).rpartition("::")
            if separator:
                classes[class_name].append(seed)

        pairs = []
        for methods in classes.values():
            connected = []
            isolated = []
            for method in sorted(methods, key=self.method_name):
                if graph.degree(method) or (catalog_truncated and self._diff_stats[method][1]):
                    connected.append(method)
                else:
                    isolated.append(method)
            if isolated:
                peer = (connected or isolated)[0]
                pairs.extend((method, peer) for method in isolated if method != peer)
        return pairs

    @staticmethod
    def _visual_node_count(nodes, edges):
        # The 3D view inserts one queue node per route, queue and handler.
        routes = {(edge.route, edge.queue, edge.dst, edge.transport) for edge in edges if edge.kind == "async"}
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
                    if source_app and source_app != app:
                        continue
                    if edge.kind == "async" or source_app or edge.evidence != "static" or (
                        edge[:4] not in common_excluded and edge[:4] not in app_excluded
                    ):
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
        levels = count() if depth == -1 else range(depth + 1)
        for level in levels:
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
        return self._sort_entries(entries)

    @staticmethod
    def _sort_entries(entries):
        return sorted(entries, key=lambda entry: (entry["distance"], entry["name"], entry["kind"], entry["label"]))

    @staticmethod
    def _merge_entries(merged, entries, app):
        for entry in entries:
            key = entry["id"], entry["kind"], entry["label"]
            match = merged.setdefault(key, dict(entry, apps=[]))
            match["distance"] = min(match["distance"], entry["distance"])
            match["apps"].append(app)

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
        from_entry = {}
        for steps, layer in enumerate(nx.bfs_layers(routes, sources)):
            if depth != -1 and steps > depth:
                break
            from_entry.update(dict.fromkeys(layer, steps))
        return [
            offset for offset, edge in enumerate(edges)
            if edge in incoming and edge.src != target and edge.src != edge.dst and edge.src in from_entry
            and (depth == -1 or from_entry[edge.src] + 1 + to_target[edge.dst] <= depth)
        ]

    def _slice(self, target, ids, edges, found, truncated):
        return {
            "target": self.method_name(target) if target is not None else "",
            "methods": [self.graph.nodes[method] for method in ids],
            "edges": [edge._asdict() for edge in edges],
            "found": found,
            "truncated": truncated,
        }
