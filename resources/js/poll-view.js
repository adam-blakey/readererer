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
