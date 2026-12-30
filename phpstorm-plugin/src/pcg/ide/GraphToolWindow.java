package pcg.ide;

import com.intellij.icons.AllIcons;
import com.intellij.ide.BrowserUtil;
import com.intellij.ide.ui.laf.darcula.ui.DarculaButtonUI;
import com.intellij.ide.util.PropertiesComponent;
import com.intellij.openapi.Disposable;
import com.intellij.openapi.editor.Editor;
import com.intellij.openapi.editor.EditorFactory;
import com.intellij.openapi.editor.event.CaretEvent;
import com.intellij.openapi.editor.event.CaretListener;
import com.intellij.openapi.fileEditor.FileEditorManager;
import com.intellij.openapi.fileEditor.FileEditorManagerEvent;
import com.intellij.openapi.fileEditor.FileEditorManagerListener;
import com.intellij.openapi.project.DumbAware;
import com.intellij.openapi.project.Project;
import com.intellij.openapi.ui.Messages;
import com.intellij.openapi.util.Disposer;
import com.intellij.openapi.util.Key;
import com.intellij.openapi.wm.ToolWindow;
import com.intellij.openapi.wm.ToolWindowFactory;
import com.intellij.openapi.wm.ToolWindowManager;
import com.intellij.openapi.wm.ex.ToolWindowManagerListener;
import com.intellij.psi.PsiDocumentManager;
import com.intellij.ui.components.JBLabel;
import com.intellij.ui.content.Content;
import com.intellij.ui.content.ContentFactory;
import com.intellij.ui.jcef.JBCefApp;
import com.intellij.ui.jcef.JBCefBrowser;
import com.intellij.util.ui.JBUI;
import com.intellij.util.ui.WrapLayout;

import javax.swing.JButton;
import javax.swing.JPanel;
import javax.swing.Timer;
import java.awt.BorderLayout;
import java.awt.FlowLayout;

public final class GraphToolWindow implements ToolWindowFactory, DumbAware {
    static final String ID = "PHP Call Graph";
    private static final Key<View> VIEW = Key.create("PHPCallGraph.View");
    private static final String PORT = "PHPCallGraph.Port";

    @Override
    public void createToolWindowContent(Project project, ToolWindow window) {
        View view = new View(project, window);
        Content content = ContentFactory.getInstance().createContent(view.panel, "", false);
        content.putUserData(VIEW, view);
        content.setDisposer(view);
        content.setCloseable(false);
        window.getContentManager().addContent(content);
        view.onVisibilityChanged();
    }

    static void showTarget(ToolWindow window, String target) {
        Content content = window.getContentManager().getSelectedContent();
        View view = content == null ? null : content.getUserData(VIEW);
        if (view != null) {
            view.caretTimer.stop();
            view.show(target, true);
            if (!view.embeddedBrowserSupported) {
                BrowserUtil.browse(view.loadedUrl);
            }
        }
    }

    private static final class View implements Disposable {
        private final Project project;
        private final ToolWindow window;
        private final JPanel panel = new JPanel(new BorderLayout());
        private final boolean embeddedBrowserSupported;
        private final Timer caretTimer = new Timer(350, event -> followSelectedEditor());
        private JBCefBrowser browser;
        private volatile boolean locked;
        private volatile int port;
        private String target;
        private String loadedUrl;
        private String savedUrl;
        private boolean disposed;
        private boolean visible;

        View(Project project, ToolWindow window) {
            this.project = project;
            this.window = window;
            port = PropertiesComponent.getInstance(project).getInt(PORT, GraphTarget.DEFAULT_PORT);
            if (!GraphTarget.validPort(port)) {
                port = GraphTarget.DEFAULT_PORT;
            }

            embeddedBrowserSupported = JBCefApp.isSupported();
            if (!embeddedBrowserSupported) {
                panel.add(new JBLabel("Embedded browser unavailable. Use Open in Browser."), BorderLayout.CENTER);
            }

            JPanel toolbar = new JPanel(new WrapLayout(FlowLayout.LEADING, JBUI.scale(4), JBUI.scale(2)));
            JButton openInBrowser = new JButton("Open in Browser", AllIcons.Ide.External_link_arrow);
            openInBrowser.putClientProperty(DarculaButtonUI.DEFAULT_STYLE_KEY, true);
            openInBrowser.setDefaultCapable(false);
            openInBrowser.setToolTipText("Open the current graph with its settings in your browser");
            openInBrowser.addActionListener(event -> openInBrowser());
            toolbar.add(openInBrowser);
            addButton(toolbar, "Port…", this::changePort);
            if (embeddedBrowserSupported) {
                addButton(toolbar, "Reload Page", this::reload);
            }
            panel.add(toolbar, BorderLayout.NORTH);

            caretTimer.setRepeats(false);
            EditorFactory.getInstance().getEventMulticaster().addCaretListener(new CaretListener() {
                @Override
                public void caretPositionChanged(CaretEvent event) {
                    if (event.getEditor().getProject() == project
                            && event.getCaret() == event.getEditor().getCaretModel().getPrimaryCaret()) {
                        schedule();
                    }
                }
            }, this);

            var connection = project.getMessageBus().connect(this);
            connection.subscribe(FileEditorManagerListener.FILE_EDITOR_MANAGER, new FileEditorManagerListener() {
                @Override
                public void selectionChanged(FileEditorManagerEvent event) {
                    schedule();
                }
            });
            connection.subscribe(ToolWindowManagerListener.TOPIC, new ToolWindowManagerListener() {
                @Override
                public void stateChanged(ToolWindowManager manager) {
                    onVisibilityChanged();
                }
            });
        }

        private static void addButton(JPanel toolbar, String title, Runnable action) {
            JButton button = new JButton(title);
            button.addActionListener(event -> action.run());
            toolbar.add(button);
        }

        private void onVisibilityChanged() {
            if (disposed || project.isDisposed() || window.isDisposed() || visible == window.isVisible()) {
                return;
            }
            visible = window.isVisible();
            if (!visible) {
                caretTimer.stop();
                closeBrowser();
                return;
            }
            if (embeddedBrowserSupported) {
                openBrowser();
            }
            schedule();
        }

        private void openBrowser() {
            browser = JBCefBrowser.createBuilder().setCreateImmediately(false).build();
            Disposer.register(this, browser);
            new IdeSourceNavigation(project, browser, () -> port, () -> locked, this::setLocked);
            panel.add(browser.getComponent(), BorderLayout.CENTER);
            panel.revalidate();
            panel.repaint();

            loadedUrl = GraphTarget.url(port, target);
            browser.loadURL(GraphSource.isExplorerPage(savedUrl, port) ? savedUrl : loadedUrl);
        }

        private void closeBrowser() {
            JBCefBrowser closing = browser;
            if (closing == null) {
                return;
            }
            browser = null;
            try {
                String url = closing.getCefBrowser().getURL();
                if (GraphSource.isExplorerPage(url, port)) {
                    savedUrl = url;
                }
            } finally {
                panel.remove(closing.getComponent());
                Disposer.dispose(closing);
                panel.revalidate();
                panel.repaint();
            }
        }

        private void reload() {
            if (browser != null && window.isVisible()) {
                browser.getCefBrowser().reloadIgnoreCache();
            }
        }

        private void openInBrowser() {
            String currentUrl = browser == null ? null : browser.getCefBrowser().getURL();
            BrowserUtil.browse(GraphSource.browserUrl(currentUrl, savedUrl, port, target));
        }

        private void schedule() {
            caretTimer.stop();
            if (canFollow()) {
                caretTimer.restart();
            }
        }

        private void setLocked(boolean locked) {
            if (disposed || this.locked == locked) {
                return;
            }
            this.locked = locked;
            caretTimer.stop();
            if (!locked) {
                followSelectedEditor();
            }
        }

        private boolean canFollow() {
            return !disposed && !project.isDisposed() && !window.isDisposed() && visible && window.isVisible() && !locked;
        }

        private void followSelectedEditor() {
            if (!canFollow()) {
                return;
            }
            FileEditorManager editors = FileEditorManager.getInstance(project);
            Editor editor = editors.getSelectedTextEditor();
            if (editor == null) {
                return;
            }
            PsiDocumentManager documents = PsiDocumentManager.getInstance(project);
            JBCefBrowser currentBrowser = browser;
            documents.performForCommittedDocument(editor.getDocument(), () -> {
                if (!canFollow() || currentBrowser != browser || editor.isDisposed() || editors.getSelectedTextEditor() != editor) {
                    return;
                }
                String selection = ShowGraphAction.targetAt(documents.getPsiFile(editor.getDocument()), editor);
                if (selection != null) {
                    show(selection, false);
                }
            });
        }

        private void show(String selection, boolean force) {
            String url = GraphTarget.url(port, selection);
            target = selection;
            if (force || !url.equals(loadedUrl)) {
                savedUrl = url;
                if (browser != null && window.isVisible()) {
                    browser.loadURL(url);
                }
            }
            loadedUrl = url;
        }

        private void changePort() {
            String input = Messages.showInputDialog(project, "Local explorer port", "PHP Call Graph",
                    null, Integer.toString(port), null);
            if (input == null) {
                return;
            }

            int entered;
            try {
                entered = Integer.parseInt(input.trim());
            } catch (NumberFormatException ignored) {
                entered = 0;
            }
            if (!GraphTarget.validPort(entered)) {
                Messages.showErrorDialog(project, "Enter a port between 1 and 65535.", "PHP Call Graph");
                return;
            }
            port = entered;
            PropertiesComponent.getInstance(project).setValue(PORT, port, GraphTarget.DEFAULT_PORT);
            show(target, false);
        }

        @Override
        public void dispose() {
            disposed = true;
            caretTimer.stop();
            browser = null;
        }
    }
}
