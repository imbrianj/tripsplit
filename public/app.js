(() => {
    const status = document.getElementById('network-status');
    if (!status) return;

    const showOffline = () => {
        status.textContent = 'You are offline. Changes need a live connection and have not been saved.';
        status.hidden = false;
    };
    const showOnline = () => {
        status.textContent = 'Connection restored. You can continue in TripSplit.';
        status.hidden = false;
        window.setTimeout(() => { status.hidden = true; }, 5000);
    };

    window.addEventListener('offline', showOffline);
    window.addEventListener('online', showOnline);
    if (!navigator.onLine) showOffline();
    document.addEventListener('submit', (event) => {
        if (navigator.onLine) return;
        event.preventDefault();
        showOffline();
    }, true);

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js', {scope: '/'}).catch(() => {});
    }
})();
