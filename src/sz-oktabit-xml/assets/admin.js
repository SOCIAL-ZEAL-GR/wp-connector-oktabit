(function () {
    'use strict';
    const output = document.getElementById('sz-result');
    document.querySelectorAll('.sz-action').forEach(function (button) {
        button.addEventListener('click', async function () {
            const actions = Array.from(document.querySelectorAll('.sz-action'));
            actions.forEach(function (element) { element.disabled = true; });
            output.className = 'sz-result';
            output.textContent = button.dataset.task === 'connect' ? 'Επικοινωνία με τη Social-Zeal…' : 'Επικοινωνία με την Oktabit… Η λήψη μπορεί να χρειαστεί έως 90 δευτερόλεπτα.';
            output.scrollIntoView({ behavior: 'smooth', block: 'center' });
            const body = new URLSearchParams({ action: 'sz_oktabit_' + button.dataset.task, nonce: szOktabit.nonce });
            const key = document.getElementById('sz-api-key');
            if (button.dataset.task === 'test' && key) body.set('key', key.value);
            try {
                const response = await fetch(szOktabit.url, { method: 'POST', credentials: 'same-origin', body: body });
                if (!response.ok) throw new Error('http');
                const result = await response.json();
                if (!result || !result.data || typeof result.data.message !== 'string') throw new Error('response');
                output.textContent = result.data.message + (result.success && button.dataset.task === 'run' ? ' Προϊόντα: ' + result.data.total + '. Ανανέωση σελίδας…' : '');
                output.className = 'sz-result ' + (result.success ? 'sz-ok' : 'sz-error');
                if (result.success && button.dataset.task === 'run') {
                    window.setTimeout(function () { window.location.reload(); }, 1200);
                    return;
                }
            } catch (error) {
                output.textContent = 'Δεν ήταν δυνατή η ανάγνωση της απόκρισης του server. Ελέγξτε το ιστορικό πριν επαναλάβετε την εργασία.';
                output.className = 'sz-result sz-error';
            }
            actions.forEach(function (element) { element.disabled = false; });
        });
    });
    document.querySelectorAll('.sz-preset').forEach(function (button) {
        button.addEventListener('click', function () {
            document.getElementById('sz-minutes').value = button.dataset.minutes;
        });
    });
    document.querySelectorAll('[data-confirm]').forEach(function (button) {
        button.addEventListener('click', function (event) {
            if (!window.confirm(button.dataset.confirm)) event.preventDefault();
        });
    });
    const copy = document.getElementById('sz-copy');
    if (copy) copy.addEventListener('click', async function () {
        const input = document.getElementById('sz-feed-url');
        input.focus();
        input.select();
        try {
            await navigator.clipboard.writeText(input.value);
            copy.textContent = 'Αντιγράφηκε';
        } catch (error) {
            copy.textContent = 'Πατήστε Ctrl+C';
        }
        window.setTimeout(function () { copy.textContent = 'Αντιγραφή'; }, 2500);
    });
}());
