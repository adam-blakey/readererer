const view = document.querySelector('[data-poll-view]');

if (view) {
    const key = `poll-member:${view.dataset.pollView}`;
    const url = new URL(window.location.href);
    const stored = localStorage.getItem(key);

    if (url.searchParams.has('member')) {
        if (view.dataset.pollMember) {
            localStorage.setItem(key, view.dataset.pollMember);
        } else {
            localStorage.removeItem(key);
            url.searchParams.delete('member');
            history.replaceState(history.state, '', url);
        }
    } else if (stored) {
        url.searchParams.set('member', stored);
        window.location.replace(url);
    }
}

const linkedDate = document.querySelector('[data-linked-dates]') && window.location.hash.match(/^#date-(\d+)$/);

if (linkedDate) {
    const cells = document.querySelectorAll(`[data-term-date="${linkedDate[1]}"]`);
    cells.forEach(cell => cell.classList.add('poll-flash'));
    cells[0]?.scrollIntoView({ block: 'center', inline: 'nearest' });
}
