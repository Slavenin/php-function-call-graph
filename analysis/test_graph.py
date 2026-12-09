import sqlite3
import unittest
from contextlib import closing

from graph import Graph


SCHEMA = """
CREATE TABLE methods(id INTEGER PRIMARY KEY, name TEXT, file TEXT, line INT, vendor INT, infra INT);
CREATE TABLE calls(src INT, dst INT, file TEXT, line INT, evidence TEXT, hits INT);
CREATE TABLE async(app TEXT, src INT, dst INT, file TEXT, line INT, route TEXT, queue TEXT);
CREATE TABLE entries(app TEXT, method INT, kind TEXT, label TEXT);
CREATE TABLE excluded(app TEXT, src INT, dst INT, file TEXT, line INT);
CREATE TABLE unavailable(app TEXT, method INT);
CREATE TABLE apps(app TEXT);
"""


def graph(sql):
    with closing(sqlite3.connect(":memory:")) as db:
        db.row_factory = sqlite3.Row
        db.executescript(SCHEMA + sql)
        return Graph(db)


class GraphTest(unittest.TestCase):
    def setUp(self):
        self.graph = graph("""
        INSERT INTO methods VALUES
            (1, 'Controller::execute', 'App.php', 1, 0, 0),
            (2, 'Handler::receive', 'App.php', 2, 0, 0),
            (3, 'Service::save', 'App.php', 3, 0, 0),
            (4, 'App::forward', 'App.php', 4, 0, 0),
            (5, 'Vendor::query', 'Vendor.php', 1, 1, 0),
            (6, 'Vendor::driver', 'Vendor.php', 2, 1, 0),
            (7, 'Foreign::run', 'Foreign.php', 1, 0, 0);
        INSERT INTO calls VALUES
            (1,2,'App.php',10,'static',0), (1,2,'App.php',10,'confirmed',2),
            (1,4,'App.php',11,'static',0), (4,2,'App.php',12,'static',0),
            (2,3,'App.php',20,'static',0), (2,3,'App.php',21,'static',0),
            (3,2,'App.php',22,'static',0), (3,5,'App.php',23,'static',0),
            (5,6,'Vendor.php',10,'static',0), (7,3,'Foreign.php',10,'static',0);
        INSERT INTO async VALUES
            ('one',1,2,'App.php',10,'event','queue-1'),
            ('one',1,2,'App.php',10,'event','queue-2'),
            ('two',1,2,'App.php',10,'foreign-event','queue-3'),
            ('',1,2,'App.php',9,'shared-event','queue-shared');
        INSERT INTO apps VALUES ('one'), ('two');
        INSERT INTO entries VALUES ('one',1,'controller','example'), ('two',7,'listener','foreign');
        INSERT INTO excluded VALUES ('one',1,2,'App.php',10);
        INSERT INTO unavailable VALUES ('one',7);
        """)

    def test_routes_include_longer_alternative_and_parallel_sites(self):
        result = self.graph.query("overview", 3, 8, "one")
        self.assertEqual([entry["id"] for entry in result["entries"]], [1])
        self.assertEqual([entry["kind"] for entry in result["entries"]], ["controller"])
        self.assertNotIn(7, {method["id"] for method in result["methods"]})
        highlighted = [result["edges"][offset] for offset in result["highlighted"]]
        self.assertCountEqual(
            [(edge["src"], edge["dst"], edge["line"], edge["queue"], edge["evidence"]) for edge in highlighted],
            [
                (1, 2, 9, "queue-shared", "static"),
                (1, 2, 10, "queue-1", "static"),
                (1, 2, 10, "queue-2", "static"),
                (1, 2, 10, None, "confirmed"),
                (1, 4, 11, None, "static"),
                (4, 2, 12, None, "static"),
                (2, 3, 20, None, "static"),
                (2, 3, 21, None, "static"),
            ],
        )
        context = [edge for index, edge in enumerate(result["edges"]) if index not in result["highlighted"]]
        self.assertCountEqual([(edge["src"], edge["dst"]) for edge in context], [(3, 2), (3, 5)])
        self.assertFalse(result["truncated"])

    def test_path_and_entry_limits(self):
        self.assertTrue(self.graph.query("entries", 3, 1, "one")["truncated"])
        path = self.graph.query("path", 3, 8, "one", start=1)
        self.assertTrue(path["found"])
        self.assertEqual([method["id"] for method in path["methods"]], [1, 2, 3])
        self.assertEqual([edge["route"] for edge in path["edges"]], ["shared-event", None])
        self.assertFalse(self.graph.query("path", 3, 8, "one", start=5)["found"])
        self.assertFalse(self.graph.query("path", 6, 8, "one", start=3)["found"])
        self.assertTrue(self.graph.query("path", 3, 0, "one", start=3)["found"])
        self.assertEqual(self.graph.query("entries", 3, 8, "two")["entries"][0]["id"], 7)
        self.assertEqual(self.graph.query("entries", 3, 8)["entries"], [])
        with self.assertRaises(LookupError):
            self.graph.query("path", 3, 8, "one", start=7)
        with self.assertRaises(LookupError):
            self.graph.query("neighbors", 5, 1, "one", vendor=False)

    def test_structural_entries_require_full_graph_in_degree(self):
        plain = graph("""
        INSERT INTO methods VALUES
            (1,'Root::start','Index.php',1,0,0), (2,'Service::run','Index.php',2,0,0),
            (3,'Service::finish','Index.php',3,0,0), (4,'Vendor::helper','Vendor.php',1,1,0),
            (5,'Infra::helper','Infra.php',1,0,1), (6,'Isolated::test','Test.php',1,0,0),
            (7,'Service::recur','Index.php',7,0,0), (8,'Service::recur2','Index.php',8,0,0);
        INSERT INTO calls VALUES
            (1,2,'Index.php',1,'static',0), (2,3,'Index.php',2,'static',0),
            (4,1,'Vendor.php',1,'static',0), (5,3,'Infra.php',1,'static',0),
            (7,8,'Index.php',7,'static',0), (8,7,'Index.php',8,'static',0),
            (8,3,'Index.php',9,'static',0);
        """)
        self.assertEqual(plain.query("entries", 3, 8, vendor=False)["entries"], [])
        self.assertEqual(plain.query("entries", 6, 8)["entries"], [])
        actual = graph("""
        INSERT INTO methods VALUES (1,'Root::start','Index.php',1,0,0), (2,'Service::run','Index.php',2,0,0);
        INSERT INTO calls VALUES (1,2,'Index.php',1,'static',0);
        """)
        self.assertEqual(actual.query("entries", 2, 0)["entries"], [])
        result = actual.query("overview", 2, 1)
        self.assertEqual([(entry["id"], entry["kind"], entry["distance"]) for entry in result["entries"]],
                         [(1, "candidate", 1)])
        self.assertEqual(result["highlighted"], [0])

    def test_bounded_neighborhood_and_entry_list(self):
        broad = graph("""
        WITH RECURSIVE ids(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM ids WHERE n<300)
        INSERT INTO methods SELECT n, 'Node::m' || n, 'Node.php', n, 0, 0 FROM ids;
        INSERT INTO calls SELECT id, 1, file, line, 'static', 0 FROM methods WHERE id>1;
        """)
        result = broad.query("neighbors", 1, 2)
        self.assertTrue(result["truncated"])
        self.assertEqual(len(result["methods"]), 250)
        self.assertEqual(len(result["edges"]), 249)
        entries = broad.query("entries", 1, 2)
        self.assertTrue(entries["truncated"])
        self.assertEqual(len(entries["entries"]), 150)

    def test_edge_limit_counts_parallel_call_sites(self):
        broad = graph("""
        INSERT INTO methods VALUES (1,'Root::start','Index.php',1,0,0), (2,'Service::run','Index.php',2,0,0);
        WITH RECURSIVE lines(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM lines WHERE n<1001)
        INSERT INTO calls SELECT 1, 2, 'Index.php', n, 'static', 0 FROM lines;
        """)
        result = broad.query("neighbors", 1, 1)
        self.assertTrue(result["truncated"])
        self.assertEqual(len(result["methods"]), 2)
        self.assertEqual([edge["line"] for edge in result["edges"]], list(range(1, 1001)))
