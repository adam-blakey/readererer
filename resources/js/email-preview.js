document.addEventListener('show.bs.modal', (event) => {
    event.target.querySelectorAll('iframe[data-email-preview]:not([srcdoc])').forEach(async (iframe) => {
        const response = await fetch(iframe.dataset.emailPreview, { headers: { Accept: 'text/html' } });

        if (response.ok) {
            iframe.srcdoc = await response.text();
        }
    });
});
