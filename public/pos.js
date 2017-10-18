(() => {
    const form = document.getElementById('counter-checkout');
    if (!form) return;
    const fields = ['branch_id', 'destination_branch_id', 'category', 'service_code', 'actual_weight'];
    const complete = document.getElementById('counter-complete');
    const error = document.getElementById('counter-error');
    const confirm = document.getElementById('counter-confirm');
    const eta = document.getElementById('counter-eta');
    const docs = document.getElementById('counter-documents');
    const amount = form.elements.amount_received;
    let request;
    let quote;
    let timer;
    const display = (value) => quote.currency + ' ' + value;
    const cents = (value) => {
        const [whole, fraction = ''] = String(value || '0').split('.');
        return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
    };
    function balance() {
        const valid = quote && amount.validity.valid;
        const remainder = valid ? cents(quote.total_freight) - cents(amount.value) : 0;
        document.getElementById('counter-balance').textContent = valid
            ? display((Math.max(0, remainder) / 100).toFixed(2)) : '—';
        const hasPayment = valid && cents(amount.value) > 0;
        const method = hasPayment ? quote.method_rules[form.elements.payment_method.value] : null;
        form.elements.payment_method.required = Boolean(hasPayment);
        form.elements.reference_no.required = Boolean(method?.reference);
        error.textContent = remainder < 0 ? 'Amount received exceeds the total.' :
            hasPayment && !method ? 'Choose a payment method.' :
            method?.reference && !form.elements.reference_no.value.trim() ? 'Enter the transaction reference.' : '';
        complete.disabled = !valid || Boolean(error.textContent) || (!confirm.hidden && !confirm.firstElementChild.checked);
    }
    async function refresh() {
        request?.abort();
        quote = null;
        form.elements.quote_token.value = '';
        confirm.hidden = true;
        confirm.firstElementChild.checked = false;
        form.querySelectorAll('[data-charge]').forEach((cell) => { cell.textContent = '—'; });
        docs.replaceChildren();
        balance();
        if (fields.some((name) => !form.elements[name].value || !form.elements[name].validity.valid)) {
            eta.textContent = 'Select destination and enter weight.';
            return;
        }
        request = new AbortController();
        eta.textContent = 'Calculating…';
        try {
            const data = Object.fromEntries(fields.map((name) => [name, form.elements[name].value]));
            const response = await fetch(form.dataset.quote, {
                method: 'POST', signal: request.signal,
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
                body: JSON.stringify(data),
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'No quote available.');
            quote = result;
            form.elements.quote_token.value = quote.fingerprint;
            form.querySelectorAll('[data-charge]').forEach((cell) => { cell.textContent = display(quote[cell.dataset.charge]); });
            eta.textContent = 'Estimated delivery · ' + (quote.eta_days === 0 ? 'same day' : quote.eta_days + ' calendar day(s)');
            for (const label of quote.documents.length ? quote.documents : ['No documents configured for this selection']) {
                const row = document.createElement('li');
                row.textContent = label;
                docs.append(row);
            }
            confirm.hidden = quote.documents.length === 0;
            balance();
        } catch (failure) {
            if (failure.name !== 'AbortError') eta.textContent = failure.message;
        }
    }
    for (const name of fields) {
        form.elements[name].addEventListener('input', () => {
            request?.abort();
            form.elements.quote_token.value = '';
            complete.disabled = true;
            clearTimeout(timer);
            timer = setTimeout(refresh, 220);
        });
    }
    for (const name of ['amount_received', 'payment_method', 'reference_no', 'documents_checked']) {
        form.elements[name].addEventListener('input', balance);
    }
    form.addEventListener('submit', (event) => {
        if (!form.elements.quote_token.value || complete.disabled) event.preventDefault();
        else complete.disabled = true;
    });
    window.addEventListener('pageshow', refresh);
})();
