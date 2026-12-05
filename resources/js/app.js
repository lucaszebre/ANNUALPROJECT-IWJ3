import codeEditor from './code-editor';

// Alpine comes with Livewire (@livewireScripts): register the components before it starts.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('codeEditor', codeEditor);
});
