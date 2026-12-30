import json
import logging
import os
import resource
import sqlite3
from contextlib import closing
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from time import perf_counter
from urllib.parse import parse_qs, urlsplit

from graph import Graph


class Snapshot:
    def __init__(self, file: Path):
        self.file = file.absolute()
        self.uri = self.file.as_uri() + "?mode=ro"
        self.current: tuple[tuple[int, int, int, int], Graph] | None = None

    def fingerprint(self) -> tuple[int, int, int, int]:
        stat = self.file.stat()
        return stat.st_dev, stat.st_ino, stat.st_size, stat.st_mtime_ns

    def get(self) -> Graph:
        # The exporter publishes a complete SQLite file with rename().
        for _ in range(2):
            version = self.fingerprint()
            if self.current is not None and self.current[0] == version:
                return self.current[1]

            started = perf_counter()
            try:
                with closing(sqlite3.connect(self.uri, uri=True, timeout=1)) as db:
                    db.execute("BEGIN")
                    graph = Graph(db)
            except (sqlite3.Error, LookupError, ValueError, TypeError) as error:
                if self.fingerprint() != version:
                    continue
                raise RuntimeError(f"Could not load graph index: {error}") from error

            if self.fingerprint() == version:
                self.current = version, graph
                logging.info(
                    "Graph loaded in %.3fs, peak RSS %.1f MiB",
                    perf_counter() - started, resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024,
                )
                return graph

            del graph

        raise RuntimeError("Index changed while loading")


def number(value: str, minimum: int, maximum: int) -> int:
    if len(value) > 19 or not value.isascii() or not value.isdecimal():
        raise ValueError("Invalid integer")
    result = int(value)
    if not minimum <= result <= maximum:
        raise ValueError("Integer out of range")
    return result


class AnalysisServer(HTTPServer):
    # shortcut: requests are sequential, revisit if the web server gains concurrent workers.
    def __init__(self, address: tuple[str, int], snapshot: Snapshot):
        self.snapshot = snapshot
        super().__init__(address, Handler)

    def get_request(self):
        conn, address = super().get_request()
        conn.settimeout(10)
        return conn, address


class Handler(BaseHTTPRequestHandler):
    server: AnalysisServer

    def send_json(self, status: int, data: dict) -> None:
        payload = json.dumps(data, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Cache-Control", "no-store")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    def log_request(self, code="-", size="-") -> None:
        if isinstance(code, int) and code >= 400:
            super().log_request(code, size)

    def do_GET(self) -> None:
        try:
            status, data = self.query()
        except ValueError:
            status, data = 400, {"error": "Недопустимые параметры запроса."}
        except LookupError as error:
            status, data = 404, {"error": str(error)}
        except (OSError, RuntimeError) as error:
            logging.warning("Graph query failed: %s", error)
            status, data = 503, {"error": "Индекс графа недоступен."}
        except Exception:
            logging.exception("Graph query failed")
            status, data = 503, {"error": "Индекс графа недоступен."}

        try:
            self.send_json(status, data)
        except (TimeoutError, ConnectionError):
            pass  # The client can close the socket when it cancels a stale request.

    def query(self) -> tuple[int, dict]:
        if len(self.path) > 4096:
            raise ValueError("Request path too long")
        url = urlsplit(self.path)
        if url.path == "/health" and not url.query:
            self.server.snapshot.get()
            return 200, {"status": "ok"}
        if url.path != "/query":
            return 404, {"error": "Неизвестный запрос."}

        fields = parse_qs(url.query, keep_blank_values=True, strict_parsing=True, max_num_fields=7, errors="strict")
        if fields.keys() - {"action", "target", "depth", "app", "vendor", "start", "targetName", "component", "diffMethod"}:
            raise ValueError("Unknown field")
        if any(len(values) != 1 or len(values[0]) > 500 for values in fields.values()):
            raise ValueError("Repeated or oversized field")
        params = {key: values[0] for key, values in fields.items()}
        action = params.get("action", "")
        if action not in {"entries", "path", "neighbors", "overview", "diff"}:
            raise ValueError("Unknown action")
        if (action == "path") != ("start" in params):
            raise ValueError("Invalid start")
        max_id = (1 << 63) - 1
        depth_param = params.get("depth", "")
        depth = -1 if depth_param == "-1" else number(depth_param, 0, max_id)
        vendor = number(params.get("vendor", "1"), 0, 1) == 1
        app = params.get("app", "")
        if action == "diff":
            if params.keys() & {"target", "targetName"}:
                raise ValueError("Invalid target")
            component = number(params.get("component", "0"), 0, 2_000)
            return 200, self.server.snapshot.get().diff(depth, app, vendor, component, params.get("diffMethod", ""))
        if params.keys() & {"component", "diffMethod"}:
            raise ValueError("Unexpected diff parameter")

        target = number(params.get("target", ""), 1, max_id)
        start = number(params["start"], 1, max_id) if action == "path" else None
        graph = self.server.snapshot.get()
        name = params.get("targetName", "")
        if name and graph.method_name(target) != name:
            return 409, {"error": "Индекс обновился. Найдите метод заново."}
        return 200, graph.query(action=action, target=target, depth=depth, app=app, vendor=vendor, start=start)


def main() -> None:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    snapshot = Snapshot(Path(os.environ.get("PHP_CALL_GRAPH_DB", "/graph/graph.sqlite")))
    with AnalysisServer(("0.0.0.0", 8095), snapshot) as server:
        try:
            snapshot.get()
        except (OSError, RuntimeError) as error:
            logging.warning("Waiting for graph index: %s", error)
        server.serve_forever()


if __name__ == "__main__":
    main()
