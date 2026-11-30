document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-copy-target]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const targetId = btn.getAttribute('data-copy-target');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }

            const originalText = btn.textContent;
            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(input.value);
                } else {
                    input.select();
                    document.execCommand('copy');
                }
                btn.textContent = 'Copiato!';
            } catch {
                input.select();
                btn.textContent = 'Selezionato';
            }

            window.setTimeout(() => {
                btn.textContent = originalText;
            }, 1800);
        });
    });

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const message = form.getAttribute('data-confirm') || 'Confermare l\'operazione?';
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });
});
