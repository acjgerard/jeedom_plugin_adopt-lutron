(function () {
    const page = document.getElementById('lutronIndex');
    if (!page) return;
    const field = id => page.querySelector('#' + id);
    const form = field('lutronSettings');
    const mode = field('lutronMode');
    const feedback = field('lutronFeedback');
    const endpoint = 'plugins/adoptlutron/core/ajax/adoptlutron.ajax.php';
    let busy = false;

    async function call(action, formData) {
        const data = formData || new FormData();
        data.set('action', action);
        const response = await fetch(endpoint, {method: 'POST', credentials: 'same-origin', body: data});
        if (!response.ok) throw new Error('Jeedom a répondu HTTP ' + response.status);
        const reply = await response.json();
        if (reply.state !== 'ok') throw new Error(reply.result || 'Jeedom ne répond pas.');
        return reply.result;
    }
    function fields(changed) {
        page.querySelectorAll('[data-lutron-for]').forEach(el => {
            el.style.display = el.dataset.lutronFor.split(' ').includes(mode.value) ? '' : 'none';
        });
        if (changed) {
            field('lutronPort').value = mode.value === 'leap' ? 8081 : 23;
            form.elements.write.checked = false;
        }
    }
    async function status() {
        const data = await call('status');
        if (data.profile && data.profile !== page.dataset.profile) {
            page.dataset.profile = data.profile;
            showCards();
        }
        field('lutronStatus').textContent = (data.online ? 'En ligne' : 'Hors ligne') + ' · ' + data.message + ' · ' + data.points + ' point(s) depuis la connexion.';
        const report = (data.events || []).map(e => ({time:e.time, line:e.text}));
        (data.samples || []).forEach(e => report.push({time:e.time, line:e.key + ' · ' + e.cmd + ' = ' + e.value}));
        field('lutronEvents').textContent = report.sort((a,b) => a.time - b.time).map(e => new Date(e.time * 1000).toLocaleTimeString() + '  ' + e.line).join('\n');
        return data;
    }
    async function run(action) {
        if (busy) return;
        busy = true;
        feedback.textContent = 'En cours…';
        try {
            let result;
            if (action === 'save') {
                result = await call(action, new FormData(form));
                field('lutronPass').value = '';
                field('lutronPass').placeholder = result.passwordSet ? 'Déjà enregistré' : '';
                result = 'Connexion enregistrée.';
            } else if (action === 'discover') {
                const found = await call(action);
                const choices = field('lutronDiscovered');
                choices.replaceChildren(new Option('Choisir une passerelle…', ''));
                found.forEach(item => choices.add(new Option(item.label, item.host)));
                choices.style.display = '';
                result = 'Choisissez une adresse, puis enregistrez la connexion.';
            } else if (action === 'probe') {
                const addr = new FormData();
                addr.set('host', field('lutronHost').value);
                addr.set('port', field('lutronPort').value);
                result = await call(action, addr);
            } else if (action === 'import') {
                const f = field('lutronFile').files[0];
                if (!f) throw new Error('Choisissez un fichier XML, JSON ou CSV.');
                const data = new FormData();
                data.set('report', f);
                result = await call(action, data);
            } else if (action === 'manual') {
                result = await call(action, new FormData(field('lutronManual')));
            } else if (action === 'export') {
                const data = await status();
                const file = new Blob([JSON.stringify({plugin:'adoptlutron', version:'0.1.0', date:new Date().toISOString(), diagnostic:data}, null, 2)], {type:'application/json'});
                const link = document.createElement('a');
                link.href = URL.createObjectURL(file);
                link.download = 'diagnostic-lutron.json';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 5000);
                result = 'Diagnostic exporté.';
            } else if (action === 'reload') {
                location.reload();
                return;
            } else if (action === 'status') {
                await status();
                result = 'Diagnostic actualisé.';
            } else {
                result = await call(action);
            }
            feedback.textContent = result;
            if (!['export', 'status', 'probe'].includes(action)) await status();
        } catch (e) {
            feedback.textContent = e.message;
        } finally {
            busy = false;
        }
    }
    field('lutronDiscovered').addEventListener('change', event => {
        if (!event.target.value) return;
        field('lutronHost').value = event.target.value;
        form.elements.write.checked = false;
    });
    function showCards() {
        const all = field('lutronAll').checked;
        page.querySelectorAll('[data-lutron-profile]').forEach(card => {
            card.style.display = all || card.dataset.lutronProfile === page.dataset.profile ? '' : 'none';
        });
    }
    field('lutronAll').addEventListener('change', showCards);
    showCards();
    mode.addEventListener('change', () => fields(true));
    field('lutronHost').addEventListener('input', () => { form.elements.write.checked = false; });
    form.addEventListener('submit', event => { event.preventDefault(); run('save'); });
    field('lutronManual').addEventListener('submit', event => { event.preventDefault(); run('manual'); });
    page.addEventListener('click', event => {
        const target = event.target.closest('[data-lutron]');
        if (target) run(target.dataset.lutron);
    });
    fields(false);
    async function poll() {
        if (!page.isConnected) return;
        try {
            if (!busy && !document.hidden && page.offsetParent !== null) await status();
        } catch (e) {
            field('lutronStatus').textContent = e.message;
        }
        setTimeout(poll, 5000);
    }
    poll();
})();
