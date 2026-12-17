(() => {
    const STORAGE_KEY = 'mythos_theme';
    const root = document.documentElement;

    function applyTheme(theme) {
        const resolved = theme === 'light' ? 'light' : 'dark';
        root.setAttribute('data-theme', resolved);

        const label = document.querySelector('[data-theme-label]');
        if (label) {
            label.textContent = resolved === 'dark' ? 'Light Theme' : 'Dark Theme';
        }
    }

    // Default to dark theme as specified
    let saved = 'dark';
    try {
        saved = localStorage.getItem(STORAGE_KEY) || 'dark';
    } catch {
        saved = 'dark';
    }
    applyTheme(saved);

    document.addEventListener('DOMContentLoaded', () => {
        applyTheme(saved);

        const toggle = document.getElementById('theme-toggle');
        if (!toggle) return;

        toggle.addEventListener('click', () => {
            const current = root.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
            const next = current === 'dark' ? 'light' : 'dark';
            applyTheme(next);
            try {
                localStorage.setItem(STORAGE_KEY, next);
            } catch {
                // Ignore storage quota errors in restricted browsing modes
            }
        });
    });
})();
