import sqlite3
import unittest
from contextlib import closing
from unittest.mock import patch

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

DIFF_SCHEMA = """
CREATE TABLE branch_diff(status TEXT, base_ref TEXT, base TEXT, removed INT);
INSERT INTO branch_diff VALUES ('ready', 'origin/master', 'abcdef', 1);
CREATE TABLE changed_methods(method INT);
CREATE TABLE diff_implements(contract INT, implementation INT);
"""


def graph(sql):
    with closing(sqlite3.connect(":memory:")) as db:
        db.row_factory = sqlite3.Row
        db.executescript(SCHEMA + sql)
        return Graph(db)


class GraphTest(unittest.TestCase):
    def test_unlimited_depth_reaches_a_long_route_with_a_cycle(self):
        fixture = graph(DIFF_SCHEMA + """
        WITH RECURSIVE steps(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM steps WHERE n < 81)
        INSERT INTO methods SELECT n, 'hop' || n, 'chain.php', n, 0, 0 FROM steps;
        INSERT INTO calls SELECT id, id + 1, file, line, 'static', 0 FROM methods WHERE id < 81;
        INSERT INTO calls VALUES (81, 45, 'chain.php', 81, 'static', 0);
        INSERT INTO entries VALUES ('', 1, 'controller', 'route');
        INSERT INTO changed_methods VALUES (81);
        """)
        for depth in (-1, 80, 9223372036854775807):
            with self.subTest(depth=depth):
                result = fixture.query("overview", 81, depth)
                self.assertEqual(len(result["highlighted"]), 80)
                self.assertFalse(result["truncated"])
                self.assertEqual(len(fixture.query("path", 81, depth, start=1)["edges"]), 80)
                self.assertEqual(len(fixture.diff(depth, "", True, 0)["methods"]), 81)
        self.assertTrue(fixture.query("overview", 81, 32)["truncated"])
        self.assertFalse(fixture.query("path", 81, 32, start=1)["found"])
        self.assertEqual(len(fixture.diff(0, "", True, 0)["methods"]), 1)

    def test_equal_routes_keep_distinct_transports_in_the_general_graph(self):
        fixture = graph(DIFF_SCHEMA + """
        ALTER TABLE async ADD COLUMN transport TEXT;
        INSERT INTO apps VALUES ('first'), ('second');
        INSERT INTO methods VALUES (1, 'Controller::run', 'one.php', 1, 0, 0), (2, 'Handler::run', 'one.php', 5, 0, 0);
        INSERT INTO entries VALUES ('first', 1, 'controller', 'route'), ('second', 1, 'controller', 'route');
        INSERT INTO changed_methods VALUES (2);
        INSERT INTO async VALUES ('first', 1, 2, 'one.php', 3, 'logical', 'shared', 'red'),
          ('first', 1, 2, 'one.php', 3, 'logical', 'shared', 'green'),
          ('second', 1, 2, 'one.php', 3, 'logical', 'shared', 'blue');
        """)
        for app, transports in [("", ["blue", "green", "red"]), ("first", ["green", "red"]), ("second", ["blue"])]:
            with self.subTest(app=app):
                result = fixture.query('overview', 2, 4, app)
                self.assertEqual(sorted(edge['transport'] for edge in result['edges']), transports)
                if app:
                    diff = fixture.diff(4, app, True, 0)
                    self.assertEqual(diff['diff']['nodeCounts']['Handler::run'], 2 + len(transports))

    def test_synchronous_bus_calls_are_static_and_scoped(self):
        fixture = graph("""
        CREATE TABLE bus_calls(app TEXT, src INT, dst INT, file TEXT, line INT);
        INSERT INTO apps VALUES ('first'), ('second');
        INSERT INTO methods VALUES
          (1, 'Controller::run', 'one.php', 1, 0, 0), (2, 'Adapter::dispatch', 'one.php', 3, 0, 0),
          (3, 'SharedHandler::run', 'one.php', 5, 0, 0), (4, 'OtherHandler::run', 'one.php', 7, 0, 0);
        INSERT INTO entries VALUES ('first', 1, 'controller', 'route'), ('second', 1, 'controller', 'route');
        INSERT INTO calls VALUES (1, 2, 'one.php', 2, 'static', 0);
        INSERT INTO bus_calls VALUES ('first', 2, 3, 'one.php', 4), ('second', 2, 4, 'one.php', 4);
        """)
        for app, handler in [('first', 3), ('second', 4)]:
            with self.subTest(app=app):
                result = fixture.query('overview', handler, 4, app)
                self.assertEqual(len(result['entries']), 1)
                self.assertEqual(len(result['highlighted']), 2)
                edge = next(edge for edge in result['edges'] if edge['dst'] == handler)
                self.assertEqual((edge['src'], edge['kind'], edge['evidence'], edge['route'], edge['queue']),
                                 (2, 'call', 'static', None, None))
                foreign = 4 if handler == 3 else 3
                self.assertEqual(fixture.query('neighbors', foreign, 2, app)['edges'], [])

    def test_branch_diff_keeps_connected_routes_and_isolated_changes(self):
        fixture = graph(DIFF_SCHEMA + """
        INSERT INTO changed_methods VALUES (4), (5), (7), (8), (9);
        INSERT INTO methods VALUES
          (1, 'Controller::run', 'one.php', 1, 0, 0), (2, 'Handler::run', 'one.php', 1, 0, 0),
          (3, 'Internal::call', 'one.php', 1, 0, 0), (10, 'Helper::run', 'one.php', 1, 0, 0),
          (4, 'A::change', 'one.php', 1, 0, 0), (5, 'B::change', 'one.php', 1, 0, 0),
          (6, 'Other::run', 'two.php', 1, 0, 0), (7, 'C::change', 'two.php', 1, 0, 0),
          (8, 'Isolated::run', 'three.php', 1, 0, 0), (9, 'Vendor::run', 'vendor/test.php', 1, 1, 0);
        INSERT INTO apps VALUES ('app');
        INSERT INTO unavailable VALUES ('app', 8);
        INSERT INTO entries VALUES ('app', 1, 'controller', 'route'), ('app', 6, 'command', 'other');
        INSERT INTO calls VALUES
          (2,4,'one.php',3,'confirmed',1), (3,4,'one.php',4,'static',0), (4,5,'one.php',5,'static',0),
          (4,10,'one.php',6,'static',0), (6,7,'two.php',7,'static',0);
        INSERT INTO async VALUES ('app',1,2,'one.php',2,'publish','receive');
        """)
        result = fixture.diff(5, "app", False, 0)
        self.assertEqual(result["changed"], ["A::change", "B::change"])
        self.assertEqual([group["changed"] for group in result["diff"]["components"]], [2, 1])
        self.assertEqual([group["methods"] for group in result["diff"]["components"]], [["A::change", "B::change"], ["C::change"]])
        self.assertEqual(result["diff"]["removed"], 1)
        self.assertEqual(result["diff"]["nodeCounts"], {"A::change": 5, "B::change": 6, "C::change": 2})
        self.assertEqual({(edge["src"], edge["dst"]) for edge in result["edges"]}, {(1, 2), (2, 4), (3, 4), (4, 5)})
        self.assertEqual({method["id"] for method in result["methods"]}, {1, 2, 3, 4, 5})
        self.assertEqual(result["edges"][-1]["kind"], "async")
        focused = fixture.diff(5, "app", False, 1, "B::change")
        self.assertEqual(focused["diff"]["selected"], 0)
        self.assertEqual(focused["diff"]["method"], "B::change")
        self.assertEqual(focused["target"], "B::change")
        for field in ("changed", "edges", "methods", "entries", "highlighted", "truncated"):
            self.assertEqual(focused[field], result[field], field)
        other = fixture.diff(5, "app", False, 1)
        self.assertEqual(other["changed"], ["C::change"])
        self.assertEqual({method["id"] for method in other["methods"]}, {6, 7})

        shared = fixture.diff(1, "", True, 0)
        self.assertEqual(shared["diff"]["nodeCounts"]["A::change"], 3)
        self.assertEqual(shared["entries"], [])
        self.assertEqual(shared["changed"], ["A::change", "B::change"])
        self.assertEqual({(edge["src"], edge["dst"]) for edge in shared["edges"]}, {(2, 4), (3, 4), (4, 5)})
        self.assertEqual(fixture.diff(0, "app", False, 0, "A::change")["edges"], [])
        scoped_catalog = fixture.diff(1, "app", False, 0)["diff"]
        for absent in ["Isolated::run", "Vendor::run", "Controller::run", "Removed::method"]:
            with self.subTest(absent=absent):
                missing = fixture.diff(1, "app", False, 0, absent)
                self.assertFalse(missing["found"])
                self.assertEqual(missing["target"], "")
                self.assertEqual(missing["methods"], [])
                self.assertEqual(missing["edges"], [])
                self.assertEqual(missing["diff"]["missingMethod"], absent)
                self.assertIsNone(missing["diff"]["method"])
                self.assertEqual(missing["diff"]["components"], scoped_catalog["components"])
                self.assertEqual(missing["diff"]["nodeCounts"], scoped_catalog["nodeCounts"])
        self.assertEqual(fixture.diff(1, "", False, 0, "Isolated::run")["target"], "Isolated::run")
        isolated = fixture.diff(1, "", True, 2)
        self.assertEqual(isolated["changed"], ["Isolated::run"])
        self.assertEqual(isolated["edges"], [])

    def test_diff_attaches_only_isolated_methods_to_a_peer_of_their_class(self):
        fixture = graph(DIFF_SCHEMA + r"""
        INSERT INTO methods VALUES
          (1, 'App\Service::alpha', 'Service.php', 1, 0, 0),
          (2, 'App\Service::beta', 'Service.php', 2, 0, 0),
          (3, 'App\Service::orphan', 'Service.php', 3, 0, 0),
          (4, 'Caller::a', 'Caller.php', 1, 0, 0),
          (5, 'Caller::b', 'Caller.php', 2, 0, 0),
          (6, 'Other\Service::one', 'Other.php', 1, 0, 0),
          (7, 'Other\Service::two', 'Other.php', 2, 0, 0),
          (8, 'App\funcA', 'func.php', 1, 0, 0),
          (9, 'App\funcB', 'func.php', 2, 0, 0),
          (10, 'Other\Service::three', 'Other.php', 3, 0, 0);
        INSERT INTO changed_methods VALUES (1), (2), (3), (6), (7), (8), (9), (10);
        INSERT INTO calls VALUES (4,1,'Caller.php',1,'static',0), (5,2,'Caller.php',2,'static',0);
        """)
        focused = fixture.diff(1, "", False, 0, r"App\Service::orphan")
        self.assertEqual(focused["changed"], [r"App\Service::alpha", r"App\Service::orphan"])
        self.assertEqual(focused["diff"]["classLinks"], [[r"App\Service::orphan", r"App\Service::alpha"]])
        self.assertEqual([(edge["src"], edge["dst"]) for edge in focused["edges"]], [(4, 1)])
        self.assertEqual(focused["highlighted"], [0])
        self.assertEqual(focused["diff"]["nodeCounts"][r"App\Service::orphan"], 1)
        self.assertEqual([group["methods"] for group in focused["diff"]["components"]], [
            [r"Other\Service::one", r"Other\Service::three", r"Other\Service::two"],
            [r"App\Service::alpha", r"App\Service::orphan"],
            [r"App\Service::beta"], [r"App\funcA"], [r"App\funcB"],
        ])
        star = fixture.diff(1, "", False, 0)
        self.assertEqual(star["edges"], [])
        self.assertEqual(star["diff"]["classLinks"], [
            [r"Other\Service::three", r"Other\Service::one"], [r"Other\Service::two", r"Other\Service::one"],
        ])

    def test_clipped_diff_catalog_does_not_attach_changes_with_callers(self):
        fixture = graph(DIFF_SCHEMA + """
        INSERT INTO methods VALUES
          (1, 'A::alpha', 'A.php', 1, 0, 0), (2, 'A::beta', 'A.php', 2, 0, 0),
          (3, 'A::orphan', 'A.php', 3, 0, 0), (4, 'Caller::alpha', 'Caller.php', 1, 0, 0),
          (5, 'Caller::beta', 'Caller.php', 2, 0, 0);
        INSERT INTO changed_methods VALUES (1), (2), (3);
        INSERT INTO calls VALUES (4,1,'Caller.php',1,'static',0), (5,2,'Caller.php',2,'static',0);
        """)
        with patch("graph.OVERVIEW_LIMIT", (4, 6)):
            result = fixture.diff(1, "", False, 0, "A::beta")
        self.assertTrue(result["diff"]["catalogTruncated"])
        self.assertFalse(result["truncated"])
        self.assertEqual(result["changed"], ["A::beta"])
        self.assertEqual(result["diff"]["classLinks"], [])
        self.assertEqual([(edge["src"], edge["dst"]) for edge in result["edges"]], [(5, 2)])

    def test_explicit_diff_method_hidden_in_empty_scope(self):
        fixture = graph(DIFF_SCHEMA + """
        INSERT INTO methods VALUES (1, 'Vendor::change', 'vendor/test.php', 1, 1, 0);
        INSERT INTO changed_methods VALUES (1);
        """)
        hidden = fixture.diff(1, "", False, 0, "Vendor::change")
        self.assertFalse(hidden["found"])
        self.assertEqual(hidden["diff"]["missingMethod"], "Vendor::change")
        self.assertEqual(hidden["diff"]["components"], [])
        self.assertTrue(fixture.diff(1, "", True, 0, "Vendor::change")["found"])

    def test_diff_includes_implementation_routes_without_marking_the_methods_as_changed(self):
        fixture = graph(DIFF_SCHEMA + """
        INSERT INTO methods VALUES
          (1, 'Calculator::rate', 'Contract.php', 3, 0, 0),
          (2, 'Rates::rate', 'Rates.php', 7, 0, 0),
          (3, 'OtherCountry::rate', 'OtherCountry.php', 4, 0, 0),
          (4, 'Vendor::rate', 'vendor/Rates.php', 5, 1, 0),
          (5, 'Controller::route', 'Controller.php', 2, 0, 0),
          (6, 'Other::change', 'Other.php', 2, 0, 0);
        INSERT INTO changed_methods VALUES (1), (6);
        INSERT INTO diff_implements VALUES (1, 2), (1, 3), (1, 4);
        INSERT INTO apps VALUES ('app');
        INSERT INTO unavailable VALUES ('app', 3);
        INSERT INTO entries VALUES ('app', 5, 'controller', 'route');
        INSERT INTO calls VALUES (5,2,'Controller.php',8,'confirmed',1);
        """)
        scoped = fixture.diff(1, "app", False, 0)
        self.assertEqual(scoped["diff"]["count"], 2)
        self.assertEqual([group["nodes"] for group in scoped["diff"]["components"]], [3, 1])
        self.assertEqual(scoped["changed"], ["Calculator::rate"])
        self.assertEqual(
            {(edge["src"], edge["dst"], edge["kind"], edge["evidence"], edge["hits"]) for edge in scoped["edges"]},
            {(5, 2, "call", "confirmed", 1), (2, 1, "implements", "structural", 0)},
        )
        self.assertEqual([entry["id"] for entry in scoped["entries"]], [5])
        general = fixture.diff(0, "", True, 0)
        self.assertEqual({edge["src"] for edge in general["edges"]}, {2, 3, 4})
        self.assertFalse(fixture.query("path", 1, 5, start=2)["found"])

    def test_selected_diff_method_has_its_own_walk_budget(self):
        fixture = graph(DIFF_SCHEMA + """
        INSERT INTO methods VALUES
          (1, 'A::change', 'A.php', 1, 0, 0), (2, 'B::change', 'B.php', 1, 0, 0), (3, 'C::change', 'C.php', 1, 0, 0),
          (4, 'Caller::a', 'Caller.php', 1, 0, 0), (5, 'Caller::c', 'Caller.php', 2, 0, 0);
        INSERT INTO changed_methods VALUES (1), (2), (3);
        INSERT INTO calls VALUES (4,1,'Caller.php',1,'static',0), (5,3,'Caller.php',2,'static',0);
        """)
        with patch("graph.OVERVIEW_LIMIT", (2, 6)):
            result = fixture.diff(1, "", False, 0, "C::change")
        self.assertEqual(result["target"], "C::change")
        self.assertEqual({method["id"] for method in result["methods"]}, {3, 5})
        self.assertTrue(result["diff"]["catalogTruncated"])
        self.assertEqual(result["diff"]["nodeCounts"]["C::change"], 2)
        self.assertFalse(result["truncated"])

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
        self.assertEqual([(entry["id"], entry["apps"]) for entry in self.graph.query("entries", 3, 8)["entries"]],
                         [(7, ["two"]), (1, ["one"])])
        with self.assertRaises(LookupError):
            self.graph.query("path", 3, 8, "one", start=7)
        with self.assertRaises(LookupError):
            self.graph.query("neighbors", 5, 1, "one", vendor=False)

    def test_general_entries_merge_registrations_and_keep_routes_in_scope(self):
        fixture = graph("""
        INSERT INTO apps VALUES ('two'), ('one');
        INSERT INTO methods VALUES
          (1,'Target','a.php',1,0,0), (2,'Entry','a.php',2,0,0), (3,'Relay','a.php',3,0,0),
          (4,'Disconnected','a.php',4,0,0), (5,'Unavailable','a.php',5,0,0), (6,'Orphan','a.php',6,0,0),
          (7,'SecondRelay','a.php',7,0,0);
        INSERT INTO entries VALUES
          ('',2,'command','shared'), ('two',2,'command','shared'),
          ('two',2,'command','second label'), ('one',4,'controller','broken'), ('',5,'listener','unavailable');
        INSERT INTO calls VALUES (2,1,'a.php',7,'static',0), (6,1,'a.php',8,'static',0);
        INSERT INTO excluded VALUES ('one',2,1,'a.php',7), ('one',6,1,'a.php',8), ('two',6,1,'a.php',8);
        INSERT INTO async VALUES
          ('one',2,3,'a.php',9,'publish','one'), ('one',3,1,'a.php',10,'handle','one'),
          ('two',3,1,'a.php',10,'handle','two'), ('one',4,5,'a.php',11,'hidden','one'),
          ('one',4,7,'a.php',12,'split','one'), ('two',7,1,'a.php',13,'split','two');
        INSERT INTO unavailable VALUES ('one',5), ('two',5);
        """)
        entries = fixture.query("entries", 1, 8)["entries"]
        self.assertEqual([(entry["label"], entry["distance"], entry["apps"]) for entry in entries],
                         [("second label", 1, ["two"]), ("shared", 1, ["one", "two"])])
        result = fixture.query("overview", 1, 8)
        self.assertEqual(result["entries"], entries)
        self.assertIn(6, [method["id"] for method in result["methods"]])
        self.assertNotIn(4, [method["id"] for method in result["methods"]])
        first, second = result["scopes"]
        self.assertEqual([scope["app"] for scope in (first, second)], ["one", "two"])
        self.assertEqual([result["edges"][i]["queue"] for i in first["highlighted"]], ["one", "one"])
        self.assertEqual([result["edges"][i]["queue"] for i in second["highlighted"]], [None])
        self.assertEqual(len(result["highlighted"]), 3)
        short = fixture.query("overview", 1, 1)
        self.assertTrue(short["truncated"])
        self.assertEqual(short["entries"][1]["apps"], ["two"])
        self.assertEqual(fixture.query("overview", 5, 8)["entries"], [])
        self.assertEqual(fixture.query("entries", 5, 8)["entries"], [])

    def test_general_overview_does_not_admit_stranded_app_edges_at_node_limit(self):
        fixture = graph("""
        INSERT INTO apps VALUES ('one'), ('two');
        INSERT INTO methods VALUES
          (1,'Target','a.php',1,0,0), (2,'Caller','a.php',2,0,0), (3,'Relay','a.php',3,0,0),
          (4,'Clipped','a.php',4,0,0), (5,'Other','a.php',5,0,0);
        INSERT INTO async VALUES
          ('one',2,1,'a.php',1,'one','queue'), ('one',3,1,'a.php',2,'one','queue'), ('one',5,1,'a.php',3,'one','queue'),
          ('two',4,1,'a.php',4,'two','queue'), ('two',3,4,'a.php',5,'two','queue'), ('two',2,3,'a.php',6,'two','queue');
        INSERT INTO entries VALUES ('one',2,'queue','one'), ('two',2,'queue','two');
        """)
        with patch("graph.OVERVIEW_LIMIT", (4, 8)), patch("graph.ENTRY_LIMIT", 1):
            overview = fixture.query("overview", 1, 8)
            self.assertTrue(overview["truncated"])
            self.assertEqual([edge["route"] for edge in overview["edges"]], ["one", "one", "one"])
            self.assertEqual(overview["scopes"][1]["edges"], [])
            self.assertEqual([entry["label"] for entry in overview["entries"]], ["one"])
            entries = fixture.query("entries", 1, 8)
            self.assertTrue(entries["truncated"])
            self.assertEqual(len(entries["entries"]), 1)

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
