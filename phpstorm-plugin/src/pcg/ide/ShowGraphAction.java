package pcg.ide;

import com.intellij.openapi.actionSystem.ActionUpdateThread;
import com.intellij.openapi.actionSystem.AnActionEvent;
import com.intellij.openapi.actionSystem.CommonDataKeys;
import com.intellij.openapi.editor.Editor;
import com.intellij.openapi.project.DumbAwareAction;
import com.intellij.openapi.project.Project;
import com.intellij.openapi.wm.ToolWindow;
import com.intellij.openapi.wm.ToolWindowManager;
import com.intellij.psi.PsiDocumentManager;
import com.intellij.psi.PsiElement;
import com.intellij.psi.PsiFile;
import com.jetbrains.php.lang.psi.PhpFile;
import com.jetbrains.php.lang.psi.elements.Function;
import com.jetbrains.php.lang.psi.elements.Method;
import com.jetbrains.php.lang.psi.elements.PhpClass;

public final class ShowGraphAction extends DumbAwareAction {
    @Override
    public ActionUpdateThread getActionUpdateThread() {
        return ActionUpdateThread.BGT;
    }

    @Override
    public void update(AnActionEvent event) {
        Editor editor = event.getData(CommonDataKeys.EDITOR);
        PsiFile file = event.getData(CommonDataKeys.PSI_FILE);
        event.getPresentation().setEnabledAndVisible(editor != null && targetAt(file, editor) != null);
    }

    @Override
    public void actionPerformed(AnActionEvent event) {
        Project project = event.getProject();
        Editor editor = event.getData(CommonDataKeys.EDITOR);
        if (project == null || editor == null) {
            return;
        }

        PsiDocumentManager documents = PsiDocumentManager.getInstance(project);
        documents.commitDocument(editor.getDocument());
        String target = targetAt(documents.getPsiFile(editor.getDocument()), editor);
        ToolWindow window = ToolWindowManager.getInstance(project).getToolWindow(GraphToolWindow.ID);
        if (target != null && window != null) {
            window.show(() -> GraphToolWindow.showTarget(window, target));
        }
    }

    static String targetAt(PsiFile file, Editor editor) {
        if (!(file instanceof PhpFile)) {
            return null;
        }

        PsiElement leaf = file.findElementAt(editor.getCaretModel().getOffset());
        for (PsiElement element = leaf; element != null; element = element.getParent()) {
            if (element instanceof Function function) {
                String target = declarationId(function);
                if (target != null || function instanceof Method) {
                    return target;
                }
            }
        }
        return null;
    }

    static String declarationId(Function function) {
        if (function instanceof Method method) {
            PhpClass owner = method.getContainingClass();
            if (owner == null || owner.isAnonymous() || owner.getFQN() == null || method.getName() == null) {
                return null;
            }
            return GraphTarget.method(owner.getFQN(), method.getName());
        }
        return function.isClosure() || function.getFQN() == null ? null : GraphTarget.function(function.getFQN());
    }
}
