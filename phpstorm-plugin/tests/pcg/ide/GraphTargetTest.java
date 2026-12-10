package pcg.ide;

import java.net.URI;

public final class GraphTargetTest {
    public static void main(String[] args) {
        String method = GraphTarget.method("\\Shop\\OrderService", "checkout");
        equal("Shop\\OrderService::checkout", method);
        equal("Shop\\checkout()", GraphTarget.function("\\Shop\\checkout"));
        equal("checkout()", GraphTarget.function("checkout"));

        URI link = URI.create(GraphTarget.url(GraphTarget.DEFAULT_PORT, method));
        equal("http", link.getScheme());
        equal("127.0.0.1", link.getHost());
        equal(8094, link.getPort());
        equal("app=&target=Shop%5COrderService%3A%3Acheckout", link.getRawQuery());
        equal("app=&target=" + method, link.getQuery());
        equal("http://127.0.0.1:19094/?app=", GraphTarget.url(19094, null));
        equal("http://127.0.0.1:8094/?app=&target=Shop%5C%C3%A9mettre%28%29",
                GraphTarget.url(8094, GraphTarget.function("\\Shop\\émettre")));
        equal("app=&target=x%26app%3Dother", URI.create(GraphTarget.url(8094, "x&app=other")).getRawQuery());

        equal(true, GraphTarget.validPort(1));
        equal(true, GraphTarget.validPort(65535));
        equal(false, GraphTarget.validPort(0));
        equal(false, GraphTarget.validPort(65536));
        System.out.println("GraphTargetTest passed");
    }

    private static void equal(Object expected, Object actual) {
        if (!expected.equals(actual)) {
            throw new AssertionError("Expected " + expected + ", got " + actual);
        }
    }
}
