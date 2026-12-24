{{-- Opens and closes the <dialog class="pg-dialog"> boxes of a page. The browser handles focus, Escape and centering. --}}
<script @cspNonce>
    (() => {
        document.addEventListener('click', (event) => {
            const opener = event.target.closest('[data-open-dialog]');
            if (opener) document.getElementById(opener.dataset.openDialog)?.showModal();
            else if (event.target.closest('[data-close-dialog]') || event.target.matches('dialog.pg-dialog')) event.target.closest('dialog')?.close();
        });
        document.querySelector('dialog[data-open-on-load]')?.showModal();
    })();
</script>
