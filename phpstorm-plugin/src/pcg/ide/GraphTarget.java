package pcg.ide;

import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;

final class GraphTarget {
    static final int DEFAULT_PORT = 8094;

    private GraphTarget() {}

    static String method(String classFqn, String name) {
        return qualifiedName(classFqn) + "::" + name;
    }

    static String function(String fqn) {
        return qualifiedName(fqn) + "()";
    }

    private static String qualifiedName(String name) {
        int first = 0;
        while (first < name.length() && name.charAt(first) == '\\') {
            first++;
        }
        return name.substring(first);
    }

    static boolean validPort(int port) {
        return port >= 1 && port <= 65535;
    }

    static String url(int port, String target) {
        if (!validPort(port)) {
            throw new IllegalArgumentException("Invalid explorer port");
        }
        String base = "http://127.0.0.1:" + port + "/?app=";
        return target == null ? base : base + "&target=" + URLEncoder.encode(target, StandardCharsets.UTF_8);
    }
}
