(() => {
    const PIN_LENGTH = 6;

    document.addEventListener('DOMContentLoaded', () => {
        const form = document.getElementById('pin-form');
        const input = document.getElementById('pin-input');
        const dots = Array.from(document.querySelectorAll('.pin-dot'));
        const dotsContainer = document.getElementById('pin-dots');
        const submitBtn = document.getElementById('pin-submit');
        const lockoutBanner = document.getElementById('lockout-banner');
        const lockoutTimer = document.getElementById('lockout-timer');

        if (!form || !input) return;

        function sanitize(value) {
            return String(value || '').replace(/\D/g, '').slice(0, PIN_LENGTH);
        }

        function updateDots() {
            const len = input.value.length;
            dots.forEach((dot, idx) => {
                dot.classList.toggle('is-filled', idx < len);
            });
            if (submitBtn && !input.disabled) {
                submitBtn.disabled = len !== PIN_LENGTH;
            }
        }

        function maybeAutoSubmit() {
            if (input.value.length === PIN_LENGTH && !input.disabled) {
                form.requestSubmit();
            }
        }

        if (dotsContainer) {
            dotsContainer.addEventListener('click', () => {
                if (!input.disabled) input.focus();
            });
        }

        input.addEventListener('input', () => {
            input.value = sanitize(input.value);
            updateDots();
            maybeAutoSubmit();
        });

        // Support physical keyboard entry anywhere on the lock screen
        document.addEventListener('keydown', (event) => {
            if (input.disabled) return;
            if (document.activeElement === input) return;
            if (event.ctrlKey || event.metaKey || event.altKey) return;

            if (/^[0-9]$/.test(event.key)) {
                event.preventDefault();
                if (input.value.length < PIN_LENGTH) {
                    input.value = sanitize(input.value + event.key);
                    updateDots();
                    maybeAutoSubmit();
                }
            } else if (event.key === 'Backspace') {
                event.preventDefault();
                input.value = input.value.slice(0, -1);
                updateDots();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                input.value = '';
                updateDots();
            } else if (event.key === 'Enter' && input.value.length === PIN_LENGTH) {
                event.preventDefault();
                form.requestSubmit();
            }
        });

        // On-screen keypad buttons
        document.querySelectorAll('.keypad-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                if (input.disabled) return;

                const digit = btn.getAttribute('data-digit');
                const action = btn.getAttribute('data-action');

                if (digit !== null && input.value.length < PIN_LENGTH) {
                    input.value = sanitize(input.value + digit);
                    updateDots();
                    maybeAutoSubmit();
                } else if (action === 'backspace') {
                    input.value = input.value.slice(0, -1);
                    updateDots();
                } else if (action === 'clear') {
                    input.value = '';
                    updateDots();
                }
            });
        });

        form.addEventListener('submit', (event) => {
            input.value = sanitize(input.value);
            if (input.value.length !== PIN_LENGTH) {
                event.preventDefault();
                updateDots();
            }
        });

        // Live countdown when temporarily locked out
        if (lockoutBanner && lockoutTimer) {
            let remaining = parseInt(lockoutBanner.getAttribute('data-lockout-seconds') || '0', 10);
            if (remaining > 0) {
                const interval = window.setInterval(() => {
                    remaining -= 1;
                    if (remaining <= 0) {
                        window.clearInterval(interval);
                        window.location.reload();
                        return;
                    }
                    const mins = Math.floor(remaining / 60);
                    const secs = remaining % 60;
                    lockoutTimer.textContent = mins > 0
                        ? `${mins}m ${String(secs).padStart(2, '0')}s`
                        : `${secs}s`;
                }, 1000);
            }
        }

        updateDots();
    });
})();
