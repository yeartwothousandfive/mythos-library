(() => {
    const STORAGE_KEY = 'mythos_theme';
    const THEME_COLORS = { dark: '#161921', light: '#ffffff' };
    const root = document.documentElement;

    function applyTheme(theme) {
        const resolved = theme === 'light' ? 'light' : 'dark';
        root.setAttribute('data-theme', resolved);

        // Keep the browser / status bar color in sync with the active theme (native feel)
        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) {
            meta.setAttribute('content', THEME_COLORS[resolved]);
        }

        document.querySelectorAll('[data-theme-label]').forEach((label) => {
            label.textContent = resolved === 'dark' ? 'Light Theme' : 'Dark Theme';
        });
    }

    function readSaved() {
        try {
            return localStorage.getItem(STORAGE_KEY) || 'dark';
        } catch {
            return 'dark';
        }
    }

    // Default to dark theme as specified
    applyTheme(readSaved());

    document.addEventListener('DOMContentLoaded', () => {
        applyTheme(readSaved());

        document.querySelectorAll('[data-theme-toggle], #theme-toggle').forEach((toggle) => {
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
    });

    // Keep several open tabs / the reader in sync when the theme changes elsewhere
    window.addEventListener('storage', (event) => {
        if (event.key === STORAGE_KEY) {
            applyTheme(event.newValue || 'dark');
        }
    });

    window.mythosTheme = { apply: applyTheme, get: () => (root.getAttribute('data-theme') === 'light' ? 'light' : 'dark') };
})();
