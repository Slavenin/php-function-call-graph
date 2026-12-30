package pcg.ide;

import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Objects;

public final class GraphSourceTest {
    public static void main(String[] args) throws Exception {
        expect(true, GraphSource.isExplorerPage("http://127.0.0.1:8094/?target=App%5Crun%28%29", 8094));
        expect(true, GraphSource.isExplorerPage("http://127.0.0.1:8094/index.php", 8094));
        expect(false, GraphSource.isExplorerPage("http://127.0.0.1:8095/", 8094));
        expect(false, GraphSource.isExplorerPage("http://127.0.0.1:8094/api.php", 8094));
        expect(false, GraphSource.isExplorerPage("http://127.0.0.1:8094@remote.test:8094/", 8094));
        expect(false, GraphSource.isExplorerPage("http://remote.test@127.0.0.1:8094/", 8094));

        String current = "http://127.0.0.1:8094/?mode=diff&app=&depth=-1&component=2#view=%7B%22v%22%3A1%7D";
        String saved = "http://127.0.0.1:8094/?target=App%5Crun%28%29";
        expect(current, GraphSource.browserUrl(current, saved, 8094, "App\\Task::run"));
        expect(saved, GraphSource.browserUrl("http://remote.test:8094/", saved, 8094, "App\\Task::run"));
        expect(GraphTarget.url(8095, "App\\Task::run"), GraphSource.browserUrl(current, saved, 8095, "App\\Task::run"));
        expect(GraphTarget.url(8094, null), GraphSource.browserUrl(null, null, 8094, null));

        String id = "App\\Task::run";
        expect(id, GraphSource.declarationId(id));
        expect(id, GraphSource.declarationId(id + "@" + "01".repeat(32)));

        Path root = Files.createTempDirectory("pcg-source-test-");
        Path source = root.resolve("Task.php");
        Path outside = Files.createTempFile("pcg-outside-test-", ".php");
        Path link = root.resolve("External.php");
        try {
            Files.createFile(source);
            Files.createSymbolicLink(link, outside);
            expect(source.toRealPath(), GraphSource.localFile(root, "Task.php"));
            expect(null, GraphSource.localFile(root, source.toAbsolutePath().toString()));
            expect(null, GraphSource.localFile(root, "../" + outside.getFileName()));
            expect(null, GraphSource.localFile(root, "External.php"));
            expect(null, GraphSource.localFile(root, "Missing.php"));
        } finally {
            Files.deleteIfExists(link);
            Files.deleteIfExists(source);
            Files.deleteIfExists(outside);
            Files.deleteIfExists(root);
        }
        System.out.println("GraphSourceTest passed");
    }

    private static void expect(Object expected, Object result) {
        if (!Objects.equals(expected, result)) {
            throw new AssertionError("Expected " + expected + ", got " + result);
        }
    }
}
