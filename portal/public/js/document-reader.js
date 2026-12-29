document.addEventListener('DOMContentLoaded', function () {
    function renderAllMath() {
        if (!window.katex) return;
        document.querySelectorAll('.math-inline[data-tex], .math-display[data-tex]').forEach(function (el) {
            var tex = el.getAttribute('data-tex') || '';
            var displayMode = el.classList.contains('math-display');
            try {
                window.katex.render(tex, el, {
                    displayMode: displayMode,
                    throwOnError: false,
                    strict: 'ignore'
                });
            } catch (e) {
                // Keep raw fallback text if rendering fails
            }
        });
    }
    if (window.katex) {
        renderAllMath();
    } else {
        window.addEventListener('load', renderAllMath);
    }
});
