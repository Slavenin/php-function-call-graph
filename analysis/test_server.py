import json
import sqlite3
import tempfile
import threading
import unittest
from contextlib import closing
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import urlopen

from server import AnalysisServer, Snapshot


class ServerTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.file = Path(temporary.name) / "graph.sqlite"
        self.snapshot = Snapshot(self.file)
        server = AnalysisServer(("127.0.0.1", 0), self.snapshot)
        thread = threading.Thread(target=server.serve_forever, kwargs={"poll_interval": 0.03})
        thread.start()
        self.addCleanup(server.server_close)
        self.addCleanup(thread.join, 2)
        self.addCleanup(server.shutdown)
        self.base_url = f"http://127.0.0.1:{server.server_port}"

    def publish(self, name, *, bad_edge=False):
        staging = self.file.with_suffix(".new")
        with closing(sqlite3.connect(staging)) as db:
            db.executescript("""
                CREATE TABLE methods(id INTEGER PRIMARY KEY, name TEXT, file TEXT, line INT, vendor INT, infra INT);
                CREATE TABLE calls(src INT, dst INT, file TEXT, line INT, evidence TEXT, hits INT);
                CREATE TABLE async(app TEXT, src INT, dst INT, file TEXT, line INT, route TEXT, queue TEXT);
                CREATE TABLE apps(app TEXT PRIMARY KEY);
                CREATE TABLE entries(app TEXT, method INT, kind TEXT, label TEXT);
                CREATE TABLE excluded(app TEXT, src INT, dst INT, file TEXT, line INT);
                CREATE TABLE unavailable(app TEXT, method INT);
            """)
            db.execute("INSERT INTO methods VALUES (1, ?, 'example.php', 1, 0, 0)", (name,))
            if bad_edge:
                db.execute("INSERT INTO calls VALUES (1, 2, 'example.php', 2, 'static', 0)")
            db.commit()
        staging.replace(self.file)

    def get(self, path):
        try:
            response = urlopen(self.base_url + path, timeout=2)
        except HTTPError as error:
            response = error
        with response:
            self.assertEqual(response.headers.get_content_type(), "application/json")
            return response.code, json.load(response)

    def test_reloads_a_published_index_and_recovers_from_a_bad_replacement(self):
        self.assertEqual(self.get("/health")[0], 503)
        self.publish("Project\\Example::run")
        self.assertEqual(self.get("/health"), (200, {"status": "ok"}))
        status, diff = self.get("/query?action=diff&depth=8&component=0&" + urlencode({"diffMethod": "Project\\Example::run"}))
        self.assertEqual((status, diff["found"], diff["diff"]["status"]), (200, False, "old-index"))
        query = "/query?action=overview&depth=8&target=1"
        self.assertEqual(self.get(query)[1]["target"], "Project\\Example::run")
        for depth in (-1, 33, 9223372036854775807):
            self.assertEqual(self.get(f"/query?action=overview&depth={depth}&target=1")[0], 200)
        first = self.snapshot.current
        self.assertEqual(self.get(query)[0], 200)
        self.assertIs(self.snapshot.current, first)

        self.publish("Project\\Other::run")
        self.assertEqual(self.get(query)[1]["target"], "Project\\Other::run")
        stale = query + "&" + urlencode({"targetName": "Project\\Example::run"})
        self.assertEqual(self.get(stale)[0], 409)

        staging = self.file.with_suffix(".new")
        staging.write_text("invalid")
        staging.replace(self.file)
        self.assertEqual(self.get(query), (503, {"error": "Индекс графа недоступен."}))
        self.publish("Project\\Malformed::run", bad_edge=True)
        self.assertEqual(self.get("/health")[0], 503)
        self.assertEqual(self.get(query)[0], 503)
        self.publish("Project\\Recovered::run")
        self.assertEqual(self.get(query)[1]["target"], "Project\\Recovered::run")

    def test_validates_query_before_loading_index(self):
        for path in [
            "/query?action=overview&depth=-2&target=1",
            "/query?action=overview&depth=9223372036854775808&target=1",
            "/query?action=overview&depth=-1&target=-1",
            "/query?action=path&depth=8&target=1",
            "/query?action=overview&depth=8&target=1&target=2",
            "/query?action=overview&depth=8&target=9223372036854775808",
            "/query?action=diff&depth=8&target=1",
            "/query?action=diff&depth=8&component=-1",
            "/query?action=diff&depth=8&diffMethod=one&diffMethod=two",
            "/query?action=overview&depth=8&target=1&diffMethod=other",
        ]:
            with self.subTest(path=path):
                self.assertEqual(self.get(path)[0], 400)


if __name__ == "__main__":
    unittest.main()
