/**
 * Alpine component of the exercise editor (resources/views/livewire/exercise-editor.blade.php).
 * Replaces the fallback textarea with CodeMirror 6 and writes every change to `$wire.code`
 * (deferred: sent with the next Livewire request, the submit). CodeMirror is loaded on demand,
 * so pages without an exercise don't download it.
 */
const languages = {
    python: () => import('@codemirror/lang-python').then((module) => module.python()),
    javascript: () => import('@codemirror/lang-javascript').then((module) => module.javascript()),
};

export default ({ language }) => ({
    view: null,

    async init() {
        const [{ EditorView, basicSetup }, languageSupport] = await Promise.all([
            import('codemirror'),
            languages[language]?.() ?? Promise.resolve([]),
        ]);

        const fallback = this.$refs.fallback;

        this.view = new EditorView({
            doc: this.$wire.code ?? fallback.value,
            parent: this.$refs.editor,
            extensions: [
                basicSetup,
                languageSupport,
                EditorView.contentAttributes.of({ 'aria-label': 'Votre code' }),
                // Light editor: CodeMirror's default highlighting is made for a light background.
                EditorView.theme({
                    '&': { minHeight: '16rem', backgroundColor: 'white' },
                    '&.cm-focused': { outline: 'none' },
                    '.cm-scroller': { fontFamily: 'var(--font-mono)' },
                    '.cm-gutters': { backgroundColor: 'var(--color-canvas)', borderRight: '1px solid var(--color-line)' },
                }),
                EditorView.updateListener.of((update) => {
                    if (update.docChanged) {
                        this.$wire.code = update.state.doc.toString();
                    }
                }),
            ],
        });

        fallback.hidden = true;
    },

    setCode(code) {
        if (this.view) {
            this.view.dispatch({ changes: { from: 0, to: this.view.state.doc.length, insert: code } });
        } else {
            this.$refs.fallback.value = code;
        }
    },

    destroy() {
        this.view?.destroy();
    },
});
