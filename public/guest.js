(() => {
    const root = document.getElementById('guest-settlement');
    if (!root) return;

    const token = window.location.hash.slice(1);
    if (!/^[a-f0-9]{64}$/.test(token)) {
        root.textContent = 'Open a valid TripSplit guest link to view the settlement.';
        return;
    }

    window.history.replaceState(null, '', window.location.pathname + window.location.search);
    fetch('/guest/settlement', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
        body: new URLSearchParams({ token }),
        cache: 'no-store',
        credentials: 'omit',
        referrerPolicy: 'no-referrer',
    }).then(async (response) => {
        const body = await response.text();
        if (!response.ok) throw new Error(body);
        root.innerHTML = body;
        root.setAttribute('role', 'region');
    }).catch(() => {
        root.textContent = 'This guest link is invalid, expired, or revoked.';
        root.setAttribute('role', 'alert');
    });
})();
