package pcg.ide;

import com.google.gson.JsonObject;
import com.google.gson.JsonParseException;
import com.google.gson.JsonParser;
import com.google.gson.JsonPrimitive;
import com.intellij.openapi.application.ApplicationManager;
import com.intellij.openapi.application.ModalityState;
import com.intellij.openapi.application.ReadAction;
import com.intellij.openapi.fileEditor.OpenFileDescriptor;
import com.intellij.openapi.fileTypes.FileTypeRegistry;
import com.intellij.openapi.project.Project;
import com.intellij.openapi.ui.MessageType;
import com.intellij.openapi.util.Disposer;
import com.intellij.openapi.vfs.LocalFileSystem;
import com.intellij.openapi.vfs.VirtualFile;
import com.intellij.openapi.wm.ToolWindowManager;
import com.intellij.psi.PsiManager;
import com.intellij.psi.util.PsiTreeUtil;
import com.intellij.ui.jcef.JBCefBrowserBase;
import com.intellij.ui.jcef.JBCefJSQuery;
import com.intellij.util.concurrency.AppExecutorUtil;
import com.jetbrains.php.lang.PhpFileType;
import com.jetbrains.php.lang.psi.PhpFile;
import com.jetbrains.php.lang.psi.elements.Function;
import org.cef.browser.CefBrowser;
import org.cef.browser.CefFrame;
import org.cef.handler.CefLoadHandlerAdapter;
import org.cef.network.CefRequest;

import java.nio.file.Path;
import java.util.UUID;
import java.util.function.BooleanSupplier;
import java.util.function.Consumer;
import java.util.function.IntSupplier;

final class IdeSourceNavigation {
    private final Project project;
    private final JBCefBrowserBase browser;
    private final IntSupplier port;
    private final Consumer<Boolean> setLocked;
    private volatile String pageToken;

    IdeSourceNavigation(Project project, JBCefBrowserBase browser, IntSupplier port,
                        BooleanSupplier locked, Consumer<Boolean> setLocked) {
        this.project = project;
        this.browser = browser;
        this.port = port;
        this.setLocked = setLocked;

        JBCefJSQuery query = JBCefJSQuery.create(browser);
        Disposer.register(browser, query);
        query.addHandler(this::handle);

        var client = browser.getJBCefClient();
        CefBrowser cefBrowser = browser.getCefBrowser();
        var handler = new CefLoadHandlerAdapter() {
            @Override
            public void onLoadStart(CefBrowser cef, CefFrame frame, CefRequest.TransitionType transitionType) {
                if (frame.isMain()) {
                    pageToken = null;
                }
            }

            @Override
            public void onLoadEnd(CefBrowser cef, CefFrame frame, int status) {
                String url = frame.getURL();
                if (!frame.isMain() || status != 200 || !GraphSource.isExplorerPage(url, port.getAsInt())
                        || query.isDisposed()) {
                    return;
                }
                // Only the intended page and its same-origin graph iframe receive this token.
                String token = UUID.randomUUID().toString();
                pageToken = token;
                String sourceRequest = "JSON.stringify({token: '" + token + "', file, id})";
                String lockRequest = "JSON.stringify({token: '" + token + "', locked})";
                frame.executeJavaScript(
                        "window.pcgOpenSource = (file, line, id) => { " + query.inject(sourceRequest) + " };"
                                + "window.pcgInitLock?.(" + locked.getAsBoolean() + ", locked => { "
                                + query.inject(lockRequest) + " });", url, 0);
            }
        };
        client.addLoadHandler(handler, cefBrowser);
        Disposer.register(browser, () -> client.removeLoadHandler(handler, cefBrowser));
    }

    private JBCefJSQuery.Response handle(String request) {
        if (request.length() > 8192) {
            return null;
        }
        JsonObject data;
        try {
            if (!(JsonParser.parseString(request) instanceof JsonObject payload)) {
                return null;
            }
            data = payload;
        } catch (JsonParseException ignored) {
            return null;
        }
        String token = string(data, "token");
        if (token == null || !isCurrentPage(token)) {
            return null;
        }
        if (data.get("locked") instanceof JsonPrimitive locked && locked.isBoolean()) {
            boolean next = locked.getAsBoolean();
            ApplicationManager.getApplication().invokeLater(() -> {
                if (isCurrentPage(token)) {
                    setLocked.accept(next);
                }
            });
            return null;
        }

        String file = string(data, "file");
        String nodeId = string(data, "id");
        if (file == null || nodeId == null) {
            return null;
        }
        String id = GraphSource.declarationId(nodeId);
        ReadAction.nonBlocking(() -> findDeclaration(file, id))
                .withDocumentsCommitted(project)
                .expireWith(browser)
                .expireWhen(() -> !isCurrentPage(token))
                .finishOnUiThread(ModalityState.defaultModalityState(), descriptor -> {
                    if (!isCurrentPage(token)) {
                        return;
                    }
                    if (descriptor != null && descriptor.canNavigate()) {
                        descriptor.navigate(true);
                    } else {
                        ToolWindowManager.getInstance(project).notifyByBalloon(GraphToolWindow.ID,
                                MessageType.WARNING, "PHP declaration not found. Check the indexed project and rebuild its graph.");
                    }
                })
                .submit(AppExecutorUtil.getAppExecutorService());
        return null;
    }

    private static String string(JsonObject payload, String field) {
        return payload.get(field) instanceof JsonPrimitive value && value.isString() ? value.getAsString() : null;
    }

    private boolean isCurrentPage(String token) {
        return !project.isDisposed() && !browser.isDisposed() && token.equals(pageToken)
                && GraphSource.isExplorerPage(browser.getCefBrowser().getURL(), port.getAsInt());
    }

    private OpenFileDescriptor findDeclaration(String name, String id) {
        String basePath = project.getBasePath();
        if (basePath == null) {
            return null;
        }
        Path path = GraphSource.localFile(Path.of(basePath), name);
        VirtualFile file = path == null ? null : LocalFileSystem.getInstance().findFileByNioFile(path);
        if (file == null || FileTypeRegistry.getInstance().getFileTypeByFileName(file.getName()) != PhpFileType.INSTANCE
                || !(PsiManager.getInstance(project).findFile(file) instanceof PhpFile phpFile)) {
            return null;
        }
        for (Function function : PsiTreeUtil.findChildrenOfType(phpFile, Function.class)) {
            if (id.equals(ShowGraphAction.declarationId(function))) {
                return new OpenFileDescriptor(project, file, function.getTextOffset());
            }
        }
        return null;
    }
}
