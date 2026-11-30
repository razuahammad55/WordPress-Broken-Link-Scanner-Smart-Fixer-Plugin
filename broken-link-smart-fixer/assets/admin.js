(() => {
  const notice = document.getElementById('blsf-notice');
  async function request(action, data = {}) {
    const body = new URLSearchParams({action:'blsf_action', nonce:blsfData.nonce, do:action});
    for (const [key, value] of Object.entries(data)) {
      if (Array.isArray(value)) value.forEach(v => body.append(key, v)); else body.append(key, value);
    }
    const response = await fetch(blsfData.ajax, {method:'POST', credentials:'same-origin', body});
    const result = await response.json();
    if (!result.success) throw new Error(result.data?.message || 'Request failed.');
    return result.data || {};
  }
  function message(text, error = false) { notice.className = error ? 'notice notice-error' : 'notice notice-success'; notice.textContent = text; }
  document.addEventListener('click', async e => {
    const button = e.target.closest('[data-action]'); if (!button) return;
    if (button.dataset.confirm && !confirm(button.dataset.confirm)) return;
    button.disabled = true;
    try { const result = await request(button.dataset.action, {id:button.dataset.id || ''}); if (result.message) alert(result.message); location.reload(); }
    catch (err) { message(err.message, true); button.disabled = false; }
  });
  document.addEventListener('submit', async e => {
    if (!e.target.matches('.blsf-replace, #blsf-settings')) return;
    e.preventDefault(); const form = e.target; const fd = new FormData(form); const data = {};
    for (const [key, value] of fd) { if (key.endsWith('[]')) (data[key] ||= []).push(value); else data[key] = value; }
    const replacing = form.matches('.blsf-replace');
    if (replacing && !confirm(`Verify and replace this URL in ${data.source === '0' ? 'all editable locations' : 'the selected location'}?\n\n${data.replacement}`)) return;
    const button = form.querySelector('button'); button.disabled = true;
    try { const result = await request(replacing ? 'replace' : 'settings', data); message(result.message || 'Saved.'); }
    catch (err) { message(err.message, true); } finally { button.disabled = false; }
  });
  if (document.getElementById('blsf-running')) {
    const run = async () => {
      try {
        const data = await request('tick');
        if (data.status !== 'running') { location.reload(); return; }
        document.getElementById('blsf-status').textContent = `${data.status} · ${data.phase}`;
        document.querySelector('[data-count="total"]').textContent = data.total;
        document.querySelector('[data-count="occurrences"]').textContent = data.occurrences;
        for (const [key, value] of Object.entries(data.counts)) {
          const node = document.querySelector(`[data-count="${key}"]`); if (node) node.textContent = value;
        }
        const checked = data.total - data.counts.pending;
        document.getElementById('blsf-progress').textContent = data.phase === 'check'
          ? `${checked} of ${data.total} unique URLs checked · ${data.counts.pending} remaining`
          : `Discovering sources: ${data.phase} · ${data.total} unique URLs found`;
        setTimeout(run, 1500);
      } catch (err) { message(`${err.message} Retrying in 10 seconds.`, true); setTimeout(run, 10000); }
    };
    setTimeout(run, 1500);
  }
})();
