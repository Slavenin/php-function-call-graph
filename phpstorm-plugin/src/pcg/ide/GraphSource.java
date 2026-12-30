package pcg.ide;

import java.io.IOException;
import java.net.URI;
import java.nio.file.Files;
import java.nio.file.InvalidPathException;
import java.nio.file.Path;

final class GraphSource {
    private GraphSource() {}

    static boolean isExplorerPage(String url, int port) {
        if (url == null) {
            return false;
        }
        try {
            URI address = URI.create(url);
            return "http".equals(address.getScheme()) && "127.0.0.1".equals(address.getHost())
                    && address.getPort() == port && address.getUserInfo() == null
                    && ("/".equals(address.getRawPath()) || "/index.php".equals(address.getRawPath()));
        } catch (IllegalArgumentException ignored) {
            return false;
        }
    }

    static String browserUrl(String currentUrl, String savedUrl, int port, String target) {
        if (isExplorerPage(currentUrl, port)) {
            return currentUrl;
        }

        if (isExplorerPage(savedUrl, port)) {
            return savedUrl;
        }
        return GraphTarget.url(port, target);
    }

    static Path localFile(Path projectRoot, String name) {
        try {
            Path relative = Path.of(name);
            if (relative.isAbsolute()) {
                return null;
            }
            for (Path segment : relative) {
                if (segment.toString().equals("..")) {
                    return null;
                }
            }
            Path root = projectRoot.toRealPath();
            Path file = root.resolve(relative).toRealPath();
            return file.startsWith(root) && Files.isRegularFile(file) ? file : null;
        } catch (IOException | InvalidPathException ignored) {
            return null;
        }
    }

    static String declarationId(String nodeId) {
        return nodeId.replaceFirst("@[0-9a-f]{64}$", "");
    }
}
