// xe-deploy's page: the project list, a project's page (where it stands, its releases and builds), the release
// dialog, and following a release from the first step to the finished build on GitHub.

const qs = (sel, root = document) => root.querySelector(sel);
const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];
const h = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

async function api(url, body) {
  const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Deploy': '1' }, body: JSON.stringify(body ?? {}) });
  return answer(res);
}
async function get(url) {
  return answer(await fetch(url, { headers: { Accept: 'application/json' } }));
}
async function answer(res) {
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok || data?.error) {
    const err = new Error(data?.error || `${res.status} ${res.statusText}`);
    err.data = data;
    throw err;
  }
  return data;
}

let toastTimer = 0;
function toast(text, bad = false) {
  const el = qs('[data-toast]');
  el.textContent = text;
  el.className = 'toast' + (bad ? ' bad' : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 7000 : 3500);
}

function ago(iso) {
  if (!iso) return '';
  const t = typeof iso === 'number' ? iso * 1000 : Date.parse(iso);
  const s = Math.max(0, (Date.now() - t) / 1000);
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  if (s < 86400 * 30) return `${Math.floor(s / 86400)} days ago`;
  return new Date(t).toLocaleDateString();
}
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
const size = (b) => (b > 1e6 ? (b / 1e6).toFixed(1) + ' MB' : Math.ceil(b / 1e3) + ' kB');

/** A run's state as a dot + words. */
function runState(run) {
  if (!run) return '<span class="dot"></span> <span class="muted">no builds</span>';
  if (run.status !== 'completed') return `<span class="dot run"></span> ${h(run.status === 'queued' ? 'waiting' : 'building')}`;
  const good = run.conclusion === 'success';
  return `<span class="dot ${good ? 'good' : 'bad'}"></span> ${h(good ? 'built' : run.conclusion || 'failed')}`;
}

const state = { projects: [], current: null, token: 0, gh: null, batchBox: '' };

// region the list

async function loadProjects() {
  try {
    const r = await get('/api/projects');
    state.projects = r.projects;
    state.gh = r.gh;
    qs('[data-gh]').innerHTML = r.gh
      ? `GitHub: signed in as <b>${h(r.gh)}</b> (gh)`
      : 'GitHub: <code>gh</code> isn\'t signed in. Public repositories still show; run <code>gh auth login</code> for private ones and secrets.';
  } catch (err) {
    toast(err.message, true);
  }
  renderSide();
}

function badges(p) {
  const out = [];
  if (!p.exists) out.push('<span class="badge bad">missing</span>');
  else if (!p.git) out.push('<span class="badge">no git</span>');
  if (p.pendingVersion) out.push(`<span class="badge accent" title="The files say ${h(p.pendingVersion)}: not released yet">${h(p.pendingVersion)} ready</span>`);
  else if (p.unreleased) out.push(`<span class="badge accent" title="Commits since ${h(p.lastTag || 'the start')}">${p.unreleased} new</span>`);
  if (p.changed) out.push(`<span class="badge warn" title="Uncommitted changes">● ${p.changed}</span>`);
  if (p.ahead) out.push(`<span class="badge" title="Commits not pushed">↑${p.ahead}</span>`);
  if (p.behind) out.push(`<span class="badge warn" title="Commits on GitHub you don't have">↓${p.behind}</span>`);
  return out.join(' ');
}

function renderSide() {
  const filter = qs('[data-filter]').value.trim().toLowerCase();
  const list = qs('[data-projects]');
  const shown = state.projects.filter((p) => !filter || p.name.toLowerCase().includes(filter) || p.path.toLowerCase().includes(filter));
  list.innerHTML = shown.length ? shown.map((p) => `
    <li><button type="button" data-path="${h(p.path)}" class="${p.path === state.current ? 'active' : ''}" title="${h(p.path)}">
      <span class="row"><span class="name">${h(p.name)}</span><span class="small muted">${h(p.version || '')}</span></span>
      <span class="row">${badges(p) || '<span class="small muted">up to date</span>'}</span>
    </button></li>`).join('')
    : `<li class="muted small">${state.projects.length ? 'No project matches.' : 'No projects yet: add a folder, or open apps in xe-developer.'}</li>`;
  qs('[data-overview]').classList.toggle('active', state.current === null);
  qs('[data-keys]').classList.toggle('active', state.current === KEYS);
}

qs('[data-projects]').addEventListener('click', (e) => {
  const b = e.target.closest('[data-path]');
  if (b) show(b.dataset.path);
});
qs('[data-filter]').addEventListener('input', renderSide);
qs('[data-overview]').addEventListener('click', () => show(null));
qs('[data-keys]').addEventListener('click', () => show(KEYS));
qs('[data-add]').addEventListener('click', async () => {
  let path = null;
  if (window.phpxe?.dialog) {
    const picked = await window.phpxe.dialog.open({ directory: true, title: 'A project folder (the top of a git repository)' });
    path = picked?.[0] ?? null;
  } else {
    path = window.prompt('The project\'s folder (the top of a git repository), as a full path:');
  }
  if (!path) return;
  try {
    const r = await api('/api/projects/add', { path: path.trim() });
    await loadProjects();
    show(r.project.path);
  } catch (err) {
    toast(err.message, true);
  }
});

// endregion

// region pages

const KEYS = '#keys';

/** Shows a page: All projects (null), the keys, or a project (with $job, following that release first). */
function show(path, job = null) {
  state.current = path;
  state.token++;
  history.replaceState(null, '', path === KEYS ? '/#keys' : path ? '/#p=' + encodeURIComponent(path) : '/');
  renderSide();
  if (path === KEYS) renderKeys();
  else if (path) renderProject(path, true, job);
  else renderOverview();
}

// region keys

const short = (k) => (k ? `${k.slice(0, 12)}…${k.slice(-6)}` : '');

async function copyText(text, what) {
  try {
    if (window.phpxe?.clipboard?.write) await window.phpxe.clipboard.write(text);
    else await navigator.clipboard.writeText(text);
    toast(`${what} copied.`);
  } catch { window.prompt(`Copy ${what}:`, text); }
}

/** Asks for a passphrase (twice when making something new). Null when cancelled or they differ. */
function passphrase(twice, min) {
  const a = window.prompt(twice ? `A passphrase for the encrypted copy (at least ${min} characters; a few words is good).\n\nWithout it nobody can use the key, and neither can you: keep it somewhere safe too.` : 'The passphrase it was saved with:');
  if (a === null) return null;
  if (twice) {
    const b = window.prompt('The same passphrase again:');
    if (b === null) return null;
    if (a !== b) { toast('The two passphrases differ: nothing was done.', true); return null; }
  }
  return a;
}

async function pickFolder() {
  let path = null;
  if (window.phpxe?.dialog) path = (await window.phpxe.dialog.open({ directory: true, title: 'A drive or folder for the keys' }))?.[0] ?? null;
  else path = window.prompt('A drive or folder, as a full path:');
  if (!path) return null;
  try { return (await api('/api/keys/place', { path: path.trim() })).place; } catch (err) { toast(err.message, true); return null; }
}

async function renderKeys() {
  const token = state.token;
  const main = qs('[data-main]');
  main.innerHTML = '<p class="muted">Reading your keys…</p>';
  let k;
  try { k = await get('/api/keys'); } catch (err) { main.innerHTML = `<div class="box"><p class="bad-text">${h(err.message)}</p></div>`; return; }
  state.extraPlaces ??= [];
  // Folders picked by hand: read again, so what they hold is current.
  state.extraPlaces = (await Promise.all(state.extraPlaces.map((p) => api('/api/keys/place', { path: p.path }).then((r) => r.place).catch(() => null)))).filter(Boolean);
  if (token !== state.token) return;
  const places = [...k.drives, ...state.extraPlaces.filter((p) => !k.drives.some((d) => d.path === p.path))];
  const m = k.main;
  const backup = k.backup || places.find((p) => p.backup)?.backup || k.vault.items.find((i) => i.kind === 'backup')?.public || null;
  const v = k.vault;
  const vaultOk = v.running && v.status === 'allowed';
  const vMain = v.items.filter((i) => i.kind === 'main');
  const vBackup = v.items.filter((i) => i.kind === 'backup');
  const mainSaved = m.public && (places.some((p) => p.main === m.public) || vMain.some((i) => i.public === m.public));
  const backupPlaces = [...places.filter((p) => p.backup), ...vBackup.map((i) => ({ name: `${i.drive_name} (vault)` }))];
  const keysJson = JSON.stringify([m.public, backup].filter(Boolean));
  main.innerHTML = `
    <div class="head"><div class="head-text"><h2>🔑 Signing keys</h2>
      <p class="muted">Releases are signed so xe-market can check they're yours. The <b>main key</b> signs them (on GitHub as the
      secret <code>PHPXE_SIGNING_KEY</code>); the <b>backup key</b> lives only on drives and can vouch for a new main key if the main
      one is ever lost or leaked.</p></div>
      <div class="actions"><button type="button" data-k-reload>↻ Refresh</button></div></div>

    <div class="cols">
      <div>
        <div class="box"><h3>Main key</h3>
          ${m.exists && m.public ? `<ul class="list">
              <li><span class="muted">Public key</span><span class="grow mono" title="${h(m.public)}">${h(short(m.public))}</span><button type="button" class="link" data-copy="${h(m.public)}" data-what="The public key">copy</button></li>
              <li><span class="muted">File</span><span class="grow mono small">${h(m.file)}</span></li>
              <li><span class="muted">Backup's word</span><span class="grow">${m.endorsements.length ? 'the backup vouches for it (sent as <code>PHPXE_SIGNING_ENDORSEMENTS</code>)' : '<span class="muted">none needed</span>'}</span></li>
              <li><span class="muted">On a drive</span><span class="grow">${mainSaved ? '<span class="good-text">✓ an encrypted copy</span>' : '<span class="warn-text">not yet: save a copy below</span>'}</span></li>
            </ul>`
          : m.exists ? `<p class="bad-text">${h(m.file)}: ${h(m.problem || 'it can\'t be read')}</p>`
          : `<p>There's no main key on this computer yet.</p>
             <div class="actions"><button type="button" class="primary" data-k-make>Make the main key</button>
             <span class="small muted">or put it back from a drive below.</span></div>`}
        </div>

        <div class="box"><h3>Backup key</h3>
          ${backup ? `<ul class="list"><li><span class="muted">Public key</span><span class="grow mono" title="${h(backup)}">${h(short(backup))}</span><button type="button" class="link" data-copy="${h(backup)}" data-what="The backup's public key">copy</button></li>
              <li><span class="muted">Kept on</span><span class="grow">${backupPlaces.length ? backupPlaces.map((p) => h(p.name)).join(', ') : '<span class="warn-text">no drive plugged in holds it</span>'}</span></li></ul>
              ${backupPlaces.length === 1 ? '<p class="small warn-text">Only one copy: copy it to a second drive and keep that somewhere else.</p>' : ''}`
          : '<p class="muted">None yet. Plug in a USB drive and make it there (in the drive vault, or a phpxe-keys folder): it\'s made straight onto the drive, encrypted, and never kept on this computer.</p>'}
        </div>

        <div class="box"><h3>For your listings</h3>
          <p class="small muted">An xe-market listing names both public keys, so installs trust the backup too.</p>
          <pre class="mono small keys-json">"keys": ${h(keysJson)}</pre>
          <button type="button" data-copy="${h('"keys": ' + keysJson)}" data-what="The keys line" ${m.public ? '' : 'disabled'}>Copy</button>
        </div>
      </div>

      <div>
        <div class="box"><h3>🔐 Drive vault</h3>
          <p class="small muted">The encrypted vault on your drive that all your xe apps share, kept by xe-agent: one password, typed in xe-agent's
          own window (never here). The backup key gets a password of its own too. Opening it needs xe-agent; a <code>phpxe-keys</code> copy
          below opens without it.</p>
          ${!vaultOk ? `<p class="warn-text small">${h(v.message)}</p>` : `
            ${v.items.length ? `<ul class="list">${v.items.map((i) => `<li><span class="grow"><b>${i.kind === 'main' ? 'Main key' : 'Backup key'}</b>${i.locked ? ' 🔒' : ''} on ${h(i.drive_name)}
                <span class="small muted">${h(i.saved.replace('T', ' ').replace(/:\d\dZ$/, ' UTC'))}</span><br>
                <span class="small">${i.kind === 'main' ? (i.public === m.public ? '<span class="good-text">this computer\'s main key ✓</span>' : `<span class="warn-text">another main key (${h(short(i.public))})</span>`) : `<span class="mono">${h(short(i.public))}</span>`}</span></span>
              <span class="actions">
                ${i.kind === 'main' && !m.exists ? `<button type="button" class="primary" data-v-restore="${h(i.drive)}">Put the main key back</button>` : ''}
                ${i.kind === 'backup' && m.exists ? `<button type="button" class="danger" data-v-replace="${h(i.drive)}">Replace the main key…</button>` : ''}
                ${v.drives.length > 1 ? `<button type="button" data-v-copy="${h(i.drive)}" data-kind="${i.kind}">Copy to…</button>` : ''}
              </span></li>`).join('')}</ul>` : `<p class="muted small">${v.drives.length ? 'No keys in the vaults plugged in yet.' : 'No drive is plugged in.'}</p>`}
            <div class="actions">
              ${m.public && v.drives.length ? `<button type="button" data-v-save>${vMain.some((i) => i.public === m.public) ? 'Save the main key again' : 'Save the main key to the vault'}</button>` : ''}
              ${!backup && v.drives.length ? '<button type="button" data-v-backup>Make the backup key in the vault</button>' : ''}
            </div>`}
        </div>

        <div class="box"><h3>Drives</h3>
          ${places.length ? `<ul class="list drives">${places.map((p, i) => `<li>
              <span class="grow"><b>${h(p.name)}</b> <span class="small muted mono">${h(p.path)}</span><br>
                ${Object.keys(p.plain || {}).filter((f) => p.plain[f] !== m.public).map((f) => `<span class="small warn-text">${h(f)} isn't encrypted (${h(short(p.plain[f]))})</span><br>`).join('')}
                <span class="small">${[p.main ? (p.main === m.public ? '<span class="good-text">main key ✓</span>' : `<span class="warn-text">another main key (${h(short(p.main))})</span>`) : '', p.backup ? '<span class="good-text">backup key ✓</span>' : ''].filter(Boolean).join(' · ') || '<span class="muted">no keys</span>'}${p.writable ? '' : ' · <span class="bad-text">read-only</span>'}</span></span>
              <span class="actions">
                ${Object.keys(p.plain || {}).filter((f) => p.plain[f] !== m.public).map((f) => `<button type="button" class="primary" data-k-encrypt="${i}" data-file="${h(f)}">Encrypt ${h(f)}</button>`).join('')}
                ${m.public && p.writable ? `<button type="button" data-k-save="${i}">${p.main === m.public ? 'Save again' : 'Save the main key'}</button>` : ''}
                ${!p.backup && p.writable && !backup ? `<button type="button" data-k-backup="${i}">Make the backup key here</button>` : ''}
                ${(p.main || p.backup) && places.length > 1 ? `<button type="button" data-k-copyto="${i}">Copy to…</button>` : ''}
                ${p.main && !m.exists ? `<button type="button" class="primary" data-k-restore="${i}">Put the main key back</button>` : ''}
                ${p.backup && m.exists ? `<button type="button" class="danger" data-k-replace="${i}">Replace the main key…</button>` : ''}
                ${vaultOk && v.drives.length ? ['main', 'backup'].filter((kd) => p[kd] && !v.items.some((x) => x.kind === kd && x.public === p[kd])).map((kd) => `<button type="button" data-k-into="${i}" data-kind="${kd}">${kd === 'main' ? 'Main' : 'Backup'} key into the vault</button>`).join('') : ''}
              </span></li>`).join('')}</ul>`
          : '<p class="muted">No drive is plugged in. Plug in a USB drive (it shows here), or pick a folder.</p>'}
          <p><button type="button" class="link" data-k-folder>Use another folder…</button></p>
          <p class="small muted">Copies go in a <code>phpxe-keys</code> folder, encrypted with a passphrase you choose (never stored), with a README and
          <code>decrypt-key.php</code> to open them without xe-deploy. Keep two drives in different places.</p>
        </div>

        <div class="box"><h3>GitHub</h3>
          ${k.projects.length ? `<ul class="list">${k.projects.map((p) => `<li>
              <span class="grow"><b>${h(p.name)}</b> <span class="small muted">${h(p.repo)}</span><br><span class="small">${p.secret === true ? '<span class="good-text">PHPXE_SIGNING_KEY is set</span>' : p.secret === false ? '<span class="bad-text">PHPXE_SIGNING_KEY is missing: releases would be unsigned</span>' : '<span class="muted">can\'t see its secrets (sign in with gh)</span>'}${m.endorsements.length && p.readsVariable ? (p.variable === m.endorsements.join('\n') ? ' · <span class="good-text">endorsement set</span>' : ' · <span class="warn-text">endorsement not set</span>') : ''}</span></span>
              <span class="actions">${k.gh && m.public ? `<button type="button" data-k-gh="${h(p.repo)}">${p.secret ? 'Set again' : 'Set the secret'}</button>` : ''}
              <a class="small" href="https://github.com/${h(p.repo)}/settings/secrets/actions" target="_blank" rel="noopener">on GitHub</a></span></li>`).join('')}</ul>
            ${k.gh && m.public && k.projects.some((p) => p.secret !== true) ? '<button type="button" class="primary" data-k-gh-all>Set it everywhere it\'s missing</button>' : ''}`
          : '<p class="muted">None of your projects has a release workflow that reads <code>PHPXE_SIGNING_KEY</code>.</p>'}
          ${k.gh ? '<p class="small muted">Set with <code>gh secret set</code>: the key goes to gh on its input, never on a command line.</p>'
            : '<p class="small muted"><code>gh</code> isn\'t signed in (<code>gh auth login</code>). Meanwhile, copy the key and add it under the repository\'s Settings → Secrets → Actions as <code>PHPXE_SIGNING_KEY</code>.</p>'}
          ${m.public ? '<button type="button" data-k-copy-secret>Copy the main key (secret)</button>' : ''}
        </div>
      </div>
    </div>`;

  const run = async (btn, fn, done) => {
    btn.disabled = true;
    try { const r = await fn(); if (done) toast(typeof done === 'function' ? done(r) : done); renderKeys(); }
    catch (err) { toast(err.message, true); btn.disabled = false; }
  };
  qs('[data-k-reload]', main).onclick = () => renderKeys();
  qsa('[data-copy]', main).forEach((b) => (b.onclick = () => copyText(b.dataset.copy, b.dataset.what)));
  const make = qs('[data-k-make]', main);
  if (make) make.onclick = () => run(make, () => api('/api/keys/main'), 'The main key is made: save an encrypted copy to a drive next.');
  qs('[data-k-folder]', main).onclick = async () => {
    const p = await pickFolder();
    if (p) { state.extraPlaces = [...state.extraPlaces.filter((x) => x.path !== p.path), p]; renderKeys(); }
  };
  qsa('[data-k-save]', main).forEach((b) => (b.onclick = () => {
    const pass = passphrase(true, k.minPassphrase);
    if (pass !== null) run(b, () => api('/api/keys/save', { path: places[b.dataset.kSave].path, passphrase: pass }), 'An encrypted copy of the main key is on the drive.');
  }));
  qsa('[data-k-backup]', main).forEach((b) => (b.onclick = () => {
    const pass = passphrase(true, k.minPassphrase);
    if (pass !== null) run(b, () => api('/api/keys/backup', { path: places[b.dataset.kBackup].path, passphrase: pass }), 'The backup key is on the drive: add its public key to your listings, then copy it to a second drive.');
  }));
  qsa('[data-k-encrypt]', main).forEach((b) => (b.onclick = () => {
    if (!confirm(`Encrypt ${b.dataset.file} as this drive's backup key?\n\nIt's saved in phpxe-keys/ with a passphrase, opened again to check, and then the unencrypted ${b.dataset.file} is deleted from the drive.`)) return;
    const pass = passphrase(true, k.minPassphrase);
    if (pass !== null) run(b, () => api('/api/keys/encrypt', { path: places[b.dataset.kEncrypt].path, file: b.dataset.file, passphrase: pass }), 'It\'s encrypted, and the plain file is gone. Copy it to a second drive too.');
  }));
  qsa('[data-k-copyto]', main).forEach((b) => (b.onclick = () => {
    const from = places[b.dataset.kCopyto];
    const others = places.filter((p) => p.path !== from.path && p.writable);
    const choice = window.prompt(`Copy the keys on ${from.name} (as they are, still encrypted) to which one?\n\n${others.map((p, i) => `${i + 1}. ${p.name} (${p.path})`).join('\n')}`, '1');
    const to = others[parseInt(choice ?? '', 10) - 1];
    if (to) run(b, () => api('/api/keys/copy', { from: from.path, to: to.path }), `Copied to ${to.name}.`);
  }));
  qsa('[data-k-restore]', main).forEach((b) => (b.onclick = () => {
    const pass = passphrase(false);
    if (pass !== null) run(b, () => api('/api/keys/restore', { path: places[b.dataset.kRestore].path, passphrase: pass }), 'The main key is back on this computer.');
  }));
  qsa('[data-k-replace]', main).forEach((b) => (b.onclick = () => {
    if (!confirm('Replace the main key?\n\nOnly do this when it\'s lost or leaked. The backup key (from this drive) vouches for a new main key, so people\'s installs accept it. Afterwards: set the secret on GitHub again (and the endorsement variable), save the new key to your drives, and change your listings\' keys.\n\nThe old key file is moved aside, not deleted.')) return;
    const pass = passphrase(false);
    if (pass !== null) run(b, () => api('/api/keys/replace', { path: places[b.dataset.kReplace].path, passphrase: pass }), 'A new main key, vouched for by the backup. Next: GitHub, your drives and your listings.');
  }));
  // The drive vault: these calls wait while the person types the vault's password in xe-agent's window.
  const inVault = (b, fn, done) => { toast('Type the vault\'s password in xe-agent\'s window…'); run(b, fn, done); };
  const vSave = qs('[data-v-save]', main);
  if (vSave) vSave.onclick = () => inVault(vSave, () => api('/api/keys/vault/save', {}), (r) => `The main key is in the vault on ${r.saved.drive.split(/[\\/]/).filter(Boolean).pop()}.`);
  const vBackupBtn = qs('[data-v-backup]', main);
  if (vBackupBtn) vBackupBtn.onclick = () => {
    if (!confirm('Make the backup key in the drive vault?\n\nIt\'s made in memory and goes straight into the vault, never onto this computer. xe-agent asks for the vault\'s password and a password of the backup\'s own: keep both somewhere safe.')) return;
    inVault(vBackupBtn, () => api('/api/keys/vault/backup', {}), 'The backup key is in the vault: add its public key to your listings, then copy it to a second drive.');
  };
  qsa('[data-v-restore]', main).forEach((b) => (b.onclick = () => inVault(b, () => api('/api/keys/vault/restore', { drive: b.dataset.vRestore }), 'The main key is back on this computer.')));
  qsa('[data-v-replace]', main).forEach((b) => (b.onclick = () => {
    if (!confirm('Replace the main key?\n\nOnly do this when it\'s lost or leaked. The backup key (from the vault) vouches for a new main key, so people\'s installs accept it. Afterwards: set the secret on GitHub again (and the endorsement variable), save the new key to your drives, and change your listings\' keys.\n\nThe old key file is moved aside, not deleted.')) return;
    inVault(b, () => api('/api/keys/vault/replace', { drive: b.dataset.vReplace }), 'A new main key, vouched for by the backup. Next: GitHub, your drives and your listings.');
  }));
  qsa('[data-v-copy]', main).forEach((b) => (b.onclick = () => {
    const others = v.drives.filter((d) => d.path !== b.dataset.vCopy && d.writable);
    const choice = window.prompt(`Copy it to which drive's vault? (xe-agent asks for the password of each)\n\n${others.map((d, i) => `${i + 1}. ${d.name}${d.vault ? '' : ' (no vault yet: one is made)'}`).join('\n')}`, '1');
    const to = others[parseInt(choice ?? '', 10) - 1];
    if (to) inVault(b, () => api('/api/keys/vault/copy', { kind: b.dataset.kind, from: b.dataset.vCopy, to: to.path }), `Copied to the vault on ${to.name}.`);
  }));
  qsa('[data-k-into]', main).forEach((b) => (b.onclick = () => {
    const pass = passphrase(false);
    if (pass !== null) inVault(b, () => api('/api/keys/vault/into', { path: places[b.dataset.kInto].path, kind: b.dataset.kind, passphrase: pass }), 'It\'s in the vault too. The phpxe-keys copy stays as it was.');
  }));
  qsa('[data-k-gh]', main).forEach((b) => (b.onclick = () => run(b, () => api('/api/keys/github', { repo: b.dataset.kGh }), (r) => `Set on ${b.dataset.kGh}${r.variable ? ' (with the endorsement)' : ''}.`)));
  const all = qs('[data-k-gh-all]', main);
  if (all) all.onclick = () => run(all, async () => {
    for (const p of k.projects.filter((x) => x.secret !== true)) await api('/api/keys/github', { repo: p.repo });
  }, 'Set everywhere it was missing.');
  const sec = qs('[data-k-copy-secret]', main);
  if (sec) sec.onclick = async () => {
    if (!confirm('Copy the main key itself? It\'s secret: paste it only into GitHub\'s secret form, then copy something else over it.')) return;
    try { const r = await api('/api/keys/secret'); await copyText(r.key, 'The main key'); } catch (err) { toast(err.message, true); }
  };
}

// endregion

function renderOverview() {
  const main = qs('[data-main]');
  const ps = state.projects.filter((p) => p.git);
  const waiting = ps.filter((p) => p.unreleased || p.pendingVersion).length;
  main.innerHTML = `
    <div class="head"><div class="head-text"><h2>All projects</h2>
      <p class="muted">${plural(ps.length, 'project', 'projects')}${waiting ? `, ${waiting} with changes not released yet` : ''}.
      Pick one to see its releases and builds, or to release it.</p></div>
      <div class="actions"><button type="button" data-reload>↻ Refresh</button>
        ${waiting ? '<button type="button" class="primary" data-batch-open>🚀 Release several…</button>' : ''}</div></div>
    <div data-batch-progress>${state.batchBox || ''}</div>
    ${state.projects.length ? `<div class="box"><table class="all">
      <thead><tr><th>Project</th><th>Version</th><th>Last release</th><th>Since then</th><th>Here</th><th>Last commit</th></tr></thead>
      <tbody>${state.projects.map((p) => `<tr data-path="${h(p.path)}">
        <td><b>${h(p.name)}</b><br><span class="small muted mono">${h(p.path)}</span></td>
        <td class="mono">${h(p.version || '—')}</td>
        <td class="mono">${h(p.lastTag || '—')}</td>
        <td>${p.pendingVersion ? `<span class="badge accent">${h(p.pendingVersion)} ready</span> ` : ''}${p.unreleased ? plural(p.unreleased, 'commit', 'commits') : (p.git ? '<span class="muted">nothing new</span>' : '')}</td>
        <td>${[p.changed ? `<span class="badge warn">● ${p.changed} uncommitted</span>` : '', p.ahead ? `<span class="badge">↑${p.ahead} to push</span>` : '', p.behind ? `<span class="badge warn">↓${p.behind} to pull</span>` : ''].join(' ') || (p.git ? '<span class="muted">clean</span>' : badges(p))}${p.branch && p.git ? ` <span class="small muted">on ${h(p.branch)}</span>` : ''}</td>
        <td class="small">${p.lastCommit ? `${h(p.lastCommit.subject)}<br><span class="muted">${h(ago(p.lastCommit.date))}</span>` : ''}</td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="box"><p>xe-deploy shows every app you've opened in xe-developer, and any folder you add here (＋ Add a project).</p></div>`}`;
  qs('[data-reload]', main).onclick = async () => { await loadProjects(); renderOverview(); };
  qs('[data-batch-open]', main)?.addEventListener('click', openBatch);
  qsa('tr[data-path]', main).forEach((tr) => tr.addEventListener('click', () => show(tr.dataset.path)));
  qsa('[data-batch-show]', main).forEach((b) => b.addEventListener('click', () => show(b.dataset.batchShow, b.dataset.batchJob || null)));
  if (!state.batchBox) resumeBatch();
}

/** A batch that's still running (the page was reloaded, or we came back to All projects): follow it. */
async function resumeBatch() {
  const token = state.token;
  let r;
  try { r = await get('/api/batch'); } catch { return; }
  if (token !== state.token || !r.batch) return;
  if (r.batch.state === 'running' || Date.now() / 1000 - (r.batch.exit?.at || 0) < 3600) followBatch(r.batch.id);
}

async function renderProject(path, followRunning = true, job = null) {
  const token = state.token;
  const main = qs('[data-main]');
  main.innerHTML = '<p class="muted">Reading…</p>';
  let o;
  try {
    o = await get('/api/project?path=' + encodeURIComponent(path));
  } catch (err) {
    main.innerHTML = `<div class="box"><p class="bad-text">${h(err.message)}</p><button type="button" data-remove>Take it off the list</button></div>`;
    qs('[data-remove]', main).onclick = () => removeProject(path);
    return;
  }
  if (token !== state.token) return;
  state.overview = o;
  const g = o.git;
  const repoUrl = g.github ? `https://github.com/${g.github}` : null;
  const last = g.lastTag;
  main.innerHTML = `
    <div class="head">
      <div class="head-text">
        <h2>${h(o.name)} <span class="badge">${h(o.version || 'no version')}</span>
          ${o.pendingVersion ? `<span class="badge accent">${h(o.pendingVersion)} not released yet</span>` : ''}</h2>
        <p class="small muted"><span class="mono path">${h(o.path)}</span>${repoUrl ? ` · <a href="${h(repoUrl)}" target="_blank" rel="noopener">${h(g.github)}</a>` : ''}${g.branch ? ` · on <b>${h(g.branch)}</b>` : ''}${g.fetchedAt ? ` · fetched ${h(ago(g.fetchedAt))}` : ''}</p>
      </div>
      <div class="actions">
        <button type="button" data-fetch title="git fetch: what's new on GitHub">↻ Fetch</button>
        <button type="button" class="primary" data-release-open>🚀 Release…</button>
      </div>
    </div>
    ${o.recipe.problems.length ? `<div class="box"><p class="bad-text">${o.recipe.problems.map(h).join('<br>')}</p></div>` : ''}
    ${o.disagree.length ? `<div class="box"><p class="warn-text">The version files disagree: ${o.disagree.map((f) => `${h(f.file)} says ${h(f.version)}`).join(', ')} (the first, ${h(o.recipe.versionFiles[0].file)}, says ${h(o.version)}). A release sets them all.</p></div>` : ''}
    <div class="stats">
      <div class="stat"><b>${h(last ? last.name : '—')}</b><span>last release${last ? ', ' + h(ago(last.date)) : ''}</span></div>
      <div class="stat"><b>${o.unreleased}</b><span>${o.unreleased === 1 ? 'commit' : 'commits'} since then</span></div>
      <div class="stat"><b class="${g.changedCount ? 'warn-text' : ''}">${g.changedCount}</b><span>uncommitted</span></div>
      <div class="stat"><b>${g.ahead ? '↑' + g.ahead : '0'}${g.behind ? ` <span class="warn-text">↓${g.behind}</span>` : ''}</b><span>${g.upstream ? 'to push / pull' : 'no upstream branch'}</span></div>
      <div class="stat" data-last-build><b>…</b><span>last build</span></div>
    </div>
    <div data-progress></div>
    <div class="cols">
      <div>
        <div class="box"><h3>Since ${h(last ? last.name : 'the start')}</h3>
          ${o.recent.length ? `<ul class="list">${g.since.slice(0, 40).map((c) => `<li><code class="muted">${h(c.short)}</code><span class="grow">${h(c.subject)}</span><span class="small muted">${h(ago(c.date))}</span></li>`).join('') || '<li class="muted">Nothing new: everything is in the last release.</li>'}</ul>` : '<p class="muted">No commits yet.</p>'}
        </div>
        ${g.changedCount ? `<div class="box"><h3>Uncommitted</h3><ul class="list">${g.changed.slice(0, 30).map((c) => `<li><code class="muted">${h(c.xy)}</code><span class="grow mono">${h(c.path)}</span></li>`).join('')}</ul>
          <p class="small muted">Commit them in xe-developer's Git tab (or put them aside) before a release.</p></div>` : ''}
        <div class="box"><h3>How it's released</h3>
          <ul class="list">
            <li><span class="muted">Version in</span><span class="grow mono">${o.tagOnly ? '<span class="muted">only the tag (no file holds a version)</span>' : o.recipe.versionFiles.map((f) => h(f.file)).join(', ')}</span></li>
            <li><span class="muted">Tag</span><span class="grow mono">${h(o.recipe.tagPrefix)}&lt;version&gt;</span></li>
            <li><span class="muted">Checks</span><span class="grow">${o.recipe.checks.map((c) => h(c.label)).join(', ') || 'none'}</span></li>
            <li><span class="muted">Built by</span><span class="grow">${o.recipe.workflow ? `GitHub Actions: ${h(o.recipe.workflow.name)} <span class="small muted mono">.github/workflows/${h(o.recipe.workflow.file)}</span>` : 'no tag workflow (xe-deploy makes the GitHub release, no files)'}</span></li>
          </ul>
          <p class="small muted">Found from the project's files${o.recipe.config ? ' and its xe-deploy.json' : '; an xe-deploy.json changes it (see the README)'}.</p>
        </div>
      </div>
      <div>
        <div class="box" data-releases><h3>Releases</h3><p class="muted">Asking GitHub…</p></div>
        <div class="box" data-runs><h3>Builds</h3><p class="muted">Asking GitHub…</p></div>
        ${o.jobs.length ? `<div class="box"><h3>Releases from here</h3><ul class="list">${o.jobs.map((j) => `<li><span class="grow">${h(j.title)}</span><span class="badge ${j.state === 'ok' ? 'good' : j.state === 'running' || j.state === 'queued' ? 'accent' : 'bad'}">${h({ ok: 'done', running: 'running', queued: 'waiting in a batch', failed: 'failed', stopped: 'stopped', lost: 'lost' }[j.state] || j.state)}</span><span class="small muted">${h(ago(j.started))}</span><button type="button" class="link" data-job="${h(j.id)}">show</button></li>`).join('')}</ul></div>` : ''}
        <p class="small"><button type="button" class="link danger" data-remove>Take it off xe-deploy's list</button></p>
      </div>
    </div>`;
  qs('[data-fetch]', main).onclick = async (e) => {
    e.target.disabled = true;
    try { await api('/api/fetch', { path }); toast('Fetched.'); await loadProjects(); renderProject(path); }
    catch (err) { toast(err.message, true); e.target.disabled = false; }
  };
  qs('[data-release-open]', main).onclick = () => openRelease(o);
  qs('[data-remove]', main).onclick = () => removeProject(path);
  qsa('[data-job]', main).forEach((b) => b.addEventListener('click', () => follow(path, b.dataset.job)));
  loadGitHub(path, token);
  const running = followRunning && o.jobs.find((j) => j.state === 'running');
  if (job && o.jobs.some((j) => j.id === job)) follow(path, job);
  else if (running) follow(path, running.id);
}

async function removeProject(path) {
  if (!confirm('Take this project off xe-deploy\'s list? Nothing in the folder changes (and xe-developer keeps it).')) return;
  try { await api('/api/projects/remove', { path }); await loadProjects(); show(null); }
  catch (err) { toast(err.message, true); }
}

async function loadGitHub(path, token, fresh = false) {
  let gh;
  try { gh = await get(`/api/github?path=${encodeURIComponent(path)}${fresh ? '&fresh=1' : ''}`); }
  catch (err) { gh = { error: err.message }; }
  if (token !== state.token) return;
  const rel = qs('[data-releases]');
  const runs = qs('[data-runs]');
  const lastBuild = qs('[data-last-build]');
  if (!rel) return;
  if (gh.error || !gh.repo) {
    const why = gh.error ? h(gh.error) : 'The repository isn\'t on GitHub (no github.com origin).';
    rel.innerHTML = `<h3>Releases</h3>${tagsList()}<p class="small muted">${why}</p>`;
    runs.innerHTML = `<h3>Builds</h3><p class="muted">${why}</p>`;
    lastBuild.innerHTML = '<b>—</b><span>last build</span>';
    return;
  }
  const refresh = '<button type="button" class="link" data-gh-refresh>refresh</button>';
  const why = gh.problem ? h(gh.problem) : `GitHub didn't answer${gh.signedIn ? '' : ' (a private repository needs <code>gh auth login</code>)'}.`;
  if (gh.releases === null) {
    rel.innerHTML = `<h3>Releases ${refresh}</h3>${tagsList()}<p class="small muted">${why}</p>`;
  } else {
    rel.innerHTML = `<h3>Releases ${refresh}</h3>` + (gh.releases.length ? `<ul class="list">${gh.releases.map((r) => `<li><span class="grow">
        <a href="${h(r.url)}" target="_blank" rel="noopener"><b>${h(r.tag)}</b></a> ${r.draft ? '<span class="badge">draft</span>' : ''}${r.prerelease ? '<span class="badge warn">pre-release</span>' : ''}
        <span class="small muted">${h(ago(r.published))}</span>
        ${r.assets.length ? `<span class="assets small muted">${r.assets.map((a) => `<span title="${a.downloads} downloads">${h(a.name)} · ${size(a.size)} · ⤓${a.downloads}</span>`).join('')}</span>` : ''}
      </span></li>`).join('')}</ul>` : '<p class="muted">No releases on GitHub yet.</p>');
  }
  if (gh.runs === null) {
    runs.innerHTML = `<h3>Builds ${refresh}</h3><p class="muted">${why}</p>`;
    lastBuild.innerHTML = '<b>—</b><span>last build</span>';
  } else {
    runs.innerHTML = `<h3>Builds ${refresh}</h3>` + (gh.runs.length ? `<ul class="list">${gh.runs.map((r) => `<li>${runState(r)}<span class="grow"><a href="${h(r.url)}" target="_blank" rel="noopener">${h(r.workflow)}</a> <span class="small muted">${h(r.ref)} · ${h(r.event)} · ${h(r.commit)}</span></span><span class="small muted">${h(ago(r.started))}</span></li>`).join('')}</ul>` : '<p class="muted">No Actions runs.</p>');
    const r0 = gh.runs[0];
    lastBuild.innerHTML = `<b>${runState(r0)}</b><span>last build${r0 ? ` (${h(r0.workflow)}, ${h(ago(r0.started))})` : ''}</span>`;
  }
  qsa('[data-gh-refresh]').forEach((b) => b.addEventListener('click', () => loadGitHub(path, token, true)));
}

/** The local tags, for a project GitHub can't tell us about. */
function tagsList() {
  const tags = state.overview?.git.tags || [];
  return tags.length ? `<ul class="list">${tags.slice(0, 10).map((t) => `<li><b class="grow mono">${h(t.name)}</b><span class="small muted">${h(ago(t.date))}</span></li>`).join('')}</ul>` : '';
}

// endregion

// region the release dialog

const dlg = qs('[data-release]');
let planTimer = 0;
let planToken = 0;

function openRelease(o) {
  const s = o.suggest;
  qs('[data-r-name]').textContent = o.name;
  const options = [];
  if (o.pendingVersion) options.push(['files', o.pendingVersion, 'as the files say']);
  options.push(['patch', s.next.patch, 'fixes'], ['minor', s.next.minor, 'new features'], ['major', s.next.major, 'big changes']);
  const seen = new Set();
  qs('[data-r-versions]').innerHTML = options.filter(([, v]) => !seen.has(v) && seen.add(v)).map(([k, v, about]) => `
    <label><input type="radio" name="version" value="${h(v)}" ${v === s.default ? 'checked' : ''}> <b class="mono">${h(v)}</b> <span class="small muted">${h(about)}</span></label>`).join('')
    + `<label><input type="radio" name="version" value="" data-r-custom-radio> <input type="text" data-r-custom placeholder="other" aria-label="Another version"></label>`;
  qs('[data-r-from]').textContent = o.git.lastTag ? `The last release is ${o.git.lastTag.name}.` : 'This is the first release.';
  qs('[data-r-notes]').value = o.notes;
  const tests = o.recipe.checks;
  qs('[data-r-tests-box]').hidden = !tests.length;
  qs('[data-r-tests]').innerHTML = `<div class="tests">${tests.map((t) => `<label${t.missing ? ' class="muted"' : ''}><input type="checkbox" value="${h(t.id)}" ${t.missing ? 'disabled' : 'checked'}> ${h(t.label)} <code class="small muted">${h(t.argv.join(' '))}</code>${t.missing ? ` <span class="small">(${h(t.argv[0])} isn't installed here${t.github ? `; GitHub runs it in ${h(t.github)}` : ''})</span>` : ''}</label>`).join('')}</div>`;
  dlg.hidden = false;
  dlg.dataset.path = o.path;
  plan();
  qs('[data-r-go]').focus();
}

function chosenVersion() {
  const r = qs('input[name=version]:checked', dlg);
  if (!r) return '';
  return r.hasAttribute('data-r-custom-radio') ? qs('[data-r-custom]').value.trim().replace(/^v/, '') : r.value;
}

async function plan() {
  const token = ++planToken;
  const version = chosenVersion();
  const list = qs('[data-r-checks]');
  const go = qs('[data-r-go]');
  go.disabled = true;
  go.textContent = 'Release';
  if (!version) { list.innerHTML = '<li class="muted">Pick a version.</li>'; return; }
  list.innerHTML = '<li class="muted">Checking (and fetching from GitHub)…</li>';
  let p;
  try { p = await api('/api/plan', { path: dlg.dataset.path, version }); }
  catch (err) { if (token === planToken) list.innerHTML = `<li class="bad-text">${h(err.message)}</li>`; return; }
  if (token !== planToken) return;
  const mark = { ok: '<span class="good-text">✓</span>', warn: '<span class="warn-text">!</span>', error: '<span class="bad-text">✗</span>' };
  const order = { error: 0, warn: 1, ok: 2 };
  list.innerHTML = [...p.checks].sort((a, b) => order[a.level] - order[b.level]).map((c) => `<li><span class="mark">${mark[c.level]}</span><span>${h(c.label)}</span>${c.detail ? `<span class="detail">${h(c.detail)}</span>` : ''}</li>`).join('');
  const errors = p.checks.filter((c) => c.level === 'error').length;
  const warns = p.checks.filter((c) => c.level === 'warn').length;
  qs('[data-r-summary]').textContent = errors ? `${plural(errors, 'thing', 'things')} to fix first.` : warns ? `Ready, with ${plural(warns, 'warning', 'warnings')}.` : 'Ready.';
  go.disabled = !p.ok;
  go.textContent = `Release ${p.tag}`;
  go.dataset.version = p.version;
}

dlg.addEventListener('change', (e) => {
  if (e.target.name === 'version') plan();
});
dlg.addEventListener('input', (e) => {
  if (e.target.matches('[data-r-custom]')) {
    qs('[data-r-custom-radio]').checked = true;
    clearTimeout(planTimer);
    planTimer = setTimeout(plan, 500);
  }
});
qs('[data-r-recheck]').addEventListener('click', plan);
const closeDialog = () => { dlg.hidden = true; planToken++; };
qs('[data-r-close]').addEventListener('click', closeDialog);
qs('[data-r-cancel]').addEventListener('click', closeDialog);
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !dlg.hidden) closeDialog(); });

qs('[data-r-go]').addEventListener('click', async (e) => {
  const go = e.target;
  const version = go.dataset.version;
  if (!confirm(`Release ${version}? xe-deploy commits the version, tags it and pushes both to GitHub.`)) return;
  go.disabled = true;
  const path = dlg.dataset.path;
  try {
    const r = await api('/api/release', {
      path, version,
      notes: qs('[data-r-notes]').value,
      tests: qsa('[data-r-tests] input:checked').map((i) => i.value),
    });
    closeDialog();
    follow(path, r.job);
  } catch (err) {
    toast(err.message, true);
    plan();
  }
});

// endregion

// region releasing several projects at once

const bdlg = qs('[data-batch]');
let batchRows = [];      // what /api/batch/plan answered, one per candidate, in order
let batchToken = 0;

const markOf = { ok: '<span class="good-text">✓</span>', warn: '<span class="warn-text">!</span>', error: '<span class="bad-text">✗</span>' };

/** Opens the dialog with every project that has something to release, and plans them all at once. */
async function openBatch() {
  const candidates = state.projects.filter((p) => p.git && (p.unreleased || p.pendingVersion));
  const rest = state.projects.filter((p) => p.git).length - candidates.length;
  qs('[data-b-intro]').textContent = `Every project with something new is ticked${rest ? ` (${plural(rest, 'project has', 'projects have')} nothing new and ${rest === 1 ? 'isn\'t' : 'aren\'t'} listed)` : ''}. `
    + 'Untick the ones to leave out, pick each one\'s version, and open a row to change its notes. They\'re released one after another; one that fails doesn\'t stop the rest.';
  qs('[data-b-rows]').innerHTML = '<p class="muted">Checking every project (and fetching from GitHub)…</p>';
  qs('[data-b-summary]').textContent = '';
  qs('[data-b-go]').disabled = true;
  bdlg.hidden = false;
  batchRows = [];
  await planBatch(candidates.map((p) => ({ path: p.path })));
}

async function planBatch(items) {
  const token = ++batchToken;
  let r;
  try { r = await api('/api/batch/plan', { items }); }
  catch (err) { if (token === batchToken) qs('[data-b-rows]').innerHTML = `<p class="bad-text">${h(err.message)}</p>`; return; }
  if (token !== batchToken) return;
  // Keep what the person already changed (a version picked, notes typed, a tick) when checking again.
  const before = Object.fromEntries(batchRows.map((row) => [row.path, row]));
  batchRows = r.items.map((it) => {
    const b = before[it.path];
    return { ...it, on: b ? b.on : it.plan.ok, notes: b && b.notesTouched ? b.notes : it.plan.notes, notesTouched: !!b?.notesTouched, open: !!b?.open };
  });
  drawBatch();
}

function versionOptions(row) {
  const s = row.suggest;
  const out = [];
  if (row.pendingVersion) out.push([row.pendingVersion, 'as the files say']);
  out.push([s.next.patch, 'fixes'], [s.next.minor, 'new features'], [s.next.major, 'big changes']);
  const seen = new Set();
  const opts = out.filter(([v]) => !seen.has(v) && seen.add(v));
  if (!seen.has(row.version)) opts.unshift([row.version, 'your own']);
  return opts;
}

function drawBatch() {
  const rows = qs('[data-b-rows]');
  if (!batchRows.length) { rows.innerHTML = '<p class="muted">Nothing to release: every project is at its last release.</p>'; summariseBatch(); return; }
  rows.innerHTML = batchRows.map((row, i) => {
    const errors = row.plan.checks.filter((c) => c.level === 'error');
    const warns = row.plan.checks.filter((c) => c.level === 'warn');
    const status = errors.length ? `<span class="bad-text">✗ ${plural(errors.length, 'thing', 'things')} to fix</span>`
      : warns.length ? `<span class="warn-text">! ready, ${plural(warns.length, 'warning', 'warnings')}</span>` : '<span class="good-text">✓ ready</span>';
    const order = { error: 0, warn: 1, ok: 2 };
    const checks = [...row.plan.checks].sort((a, b) => order[a.level] - order[b.level]);
    return `<div class="brow ${row.on ? '' : 'off'}" data-i="${i}">
      <div class="brow-head">
        <input type="checkbox" data-b-on ${row.on ? 'checked' : ''} ${errors.length ? 'disabled title="Fix what the checks found first"' : ''} aria-label="Release ${h(row.name)}">
        <span class="brow-name"><b>${h(row.name)}</b><span class="small muted">${h(row.lastTag || 'no release yet')}${row.unreleased ? ` · ${plural(row.unreleased, 'commit', 'commits')}` : ''}</span></span>
        <span class="brow-version"><span class="muted">→</span>
          <select data-b-version aria-label="Version for ${h(row.name)}">${versionOptions(row).map(([v, about]) => `<option value="${h(v)}" ${v === row.version ? 'selected' : ''}>${h(v)} · ${h(about)}</option>`).join('')}<option value="…">other…</option></select></span>
        <span class="brow-status small">${status}</span>
        <button type="button" class="link small" data-b-toggle>${row.open ? 'less' : 'notes & checks'}</button>
      </div>
      <div class="brow-body" ${row.open ? '' : 'hidden'}>
        <textarea rows="4" data-b-notes placeholder="Release notes (Markdown)" aria-label="Notes for ${h(row.name)}">${h(row.notes)}</textarea>
        <ul class="checks">${checks.map((c) => `<li><span class="mark">${markOf[c.level]}</span><span>${h(c.label)}</span>${c.detail ? `<span class="detail">${h(c.detail)}</span>` : ''}</li>`).join('')}</ul>
      </div>
    </div>`;
  }).join('');
  summariseBatch();
}

function summariseBatch() {
  const on = batchRows.filter((r) => r.on);
  const blocked = batchRows.filter((r) => !r.plan.ok).length;
  qs('[data-b-summary]').textContent = batchRows.length
    ? `${plural(on.length, 'project', 'projects')} ticked${blocked ? `, ${blocked} not ready` : ''}.` : '';
  const go = qs('[data-b-go]');
  go.disabled = !on.length;
  go.textContent = on.length ? `Release ${plural(on.length, 'project', 'projects')}` : 'Release';
}

qs('[data-b-rows]').addEventListener('change', async (e) => {
  const rowEl = e.target.closest('.brow');
  if (!rowEl) return;
  const row = batchRows[+rowEl.dataset.i];
  if (e.target.matches('[data-b-on]')) { row.on = e.target.checked; rowEl.classList.toggle('off', !row.on); summariseBatch(); return; }
  if (e.target.matches('[data-b-version]')) {
    let v = e.target.value;
    if (v === '…') {
      v = (window.prompt(`The version for ${row.name} (like 1.2.3):`, row.version) || '').trim().replace(/^v/, '');
      if (!v) { e.target.value = row.version; return; }
    }
    row.version = v;
    const token = ++batchToken;
    qs('.brow-status', rowEl).innerHTML = '<span class="muted">checking…</span>';
    try {
      const p = await api('/api/plan', { path: row.path, version: v, fetch: false });
      if (token !== batchToken) return;
      row.plan = p;
      if (!row.notesTouched) row.notes = p.notes;
      if (!p.ok) row.on = false;
    } catch (err) {
      if (token !== batchToken) return;
      row.plan = { ...row.plan, ok: false, checks: [{ level: 'error', label: err.message, detail: '' }] };
      row.on = false;
    }
    drawBatch();
  }
});
qs('[data-b-rows]').addEventListener('input', (e) => {
  const rowEl = e.target.closest('.brow');
  if (rowEl && e.target.matches('[data-b-notes]')) { const row = batchRows[+rowEl.dataset.i]; row.notes = e.target.value; row.notesTouched = true; }
});
qs('[data-b-rows]').addEventListener('click', (e) => {
  const t = e.target.closest('[data-b-toggle]');
  if (!t) return;
  const rowEl = t.closest('.brow');
  const row = batchRows[+rowEl.dataset.i];
  row.open = !row.open;
  qs('.brow-body', rowEl).hidden = !row.open;
  t.textContent = row.open ? 'less' : 'notes & checks';
});
qs('[data-b-recheck]').addEventListener('click', () => {
  if (!batchRows.length) return;
  qs('[data-b-summary]').textContent = 'Checking again…';
  planBatch(batchRows.map((r) => ({ path: r.path, version: r.version })));
});
const closeBatch = () => { bdlg.hidden = true; batchToken++; };
qs('[data-b-close]').addEventListener('click', closeBatch);
qs('[data-b-cancel]').addEventListener('click', closeBatch);
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !bdlg.hidden) closeBatch(); });

qs('[data-b-go]').addEventListener('click', async (e) => {
  const on = batchRows.filter((r) => r.on);
  if (!on.length) return;
  const withTests = qs('[data-b-tests]').checked;
  if (!confirm(`Release ${plural(on.length, 'project', 'projects')}, one after another?\n\n${on.map((r) => `${r.name} ${r.plan.tag}`).join('\n')}\n\nEach one is committed, tagged and pushed to GitHub.`)) return;
  e.target.disabled = true;
  try {
    const r = await api('/api/batch/release', {
      items: on.map((row) => ({ path: row.path, version: row.version, notes: row.notes, tests: withTests ? row.plan.tests.filter((t) => !t.missing).map((t) => t.id) : [] })),
    });
    closeBatch();
    followBatch(r.batch);
  } catch (err) {
    toast(err.message, true);
    e.target.disabled = false;
  }
});

const batchStateWords = { queued: 'waiting', running: 'releasing', ok: 'released', failed: 'failed', stopped: 'stopped', lost: 'lost', skipped: 'left out' };

/** Follows a batch on the All projects page: each project's state and step, Stop, then the builds on GitHub. */
async function followBatch(id) {
  const token = state.token;
  const holder = qs('[data-batch-progress]');
  if (!holder) return;
  let b = null;
  const draw = () => {
    if (!b) return;
    const done = b.state !== 'running';
    const counts = { ok: 0, failed: 0 };
    b.items.forEach((it) => { if (it.state in counts) counts[it.state]++; else if (['stopped', 'lost'].includes(it.state)) counts.failed++; });
    holder.innerHTML = `<div class="box progress-box"><div class="brow-head"><h3 class="grow">${h(b.title)}</h3>
      ${done ? `<span class="badge ${b.state === 'ok' ? 'good' : b.state === 'stopped' ? 'warn' : 'bad'}">${h(b.state === 'ok' ? 'all released' : b.state === 'stopped' ? 'stopped' : `${counts.ok} released, ${counts.failed} failed`)}</span>`
        : '<button type="button" data-batch-stop>■ Stop</button>'}</div>
      <ul class="list batch-items">${b.items.map((it) => {
        const mark = it.state === 'ok' ? '<span class="good-text">✓</span>' : it.state === 'running' ? '<span class="dot run"></span>' : it.state === 'queued' ? '<span class="dot"></span>'
          : it.state === 'skipped' ? '<span class="muted">–</span>' : '<span class="bad-text">✗</span>';
        return `<li data-batch-item="${h(it.path)}"><span class="mark">${mark}</span><span class="grow"><b>${h(it.name)}</b> <span class="mono small">${h(it.tag)}</span>
          <span class="small muted"> · ${h(batchStateWords[it.state] || it.state)}${it.state === 'running' && it.step ? `: ${h(it.step)}` : ''}</span><span class="small" data-build></span></span>
          <button type="button" class="link small" data-batch-show="${h(it.path)}" ${it.state === 'queued' || it.state === 'skipped' ? '' : `data-batch-job="${h(it.job)}"`}>${it.state === 'ok' || it.state === 'queued' || it.state === 'skipped' ? 'open' : 'see why'}</button></li>`;
      }).join('')}</ul>
      ${done ? `<p class="small muted">${b.state === 'stopped' ? 'The release it was on is marked stopped (its page offers Undo or Push again); the rest were left out.'
        : counts.failed ? 'A failed release changed nothing on GitHub: its page says what\'s left here and offers Undo or Push again.' : 'GitHub is building them now.'}
        <button type="button" class="link" data-batch-dismiss>hide</button></p>` : ''}</div>`;
    qs('[data-batch-stop]', holder)?.addEventListener('click', async (e) => {
      if (!confirm('Stop the batch? The release it\'s on is stopped (you can undo or push it again from its page); the rest stay unreleased.')) return;
      e.target.disabled = true;
      try { await api('/api/batch/stop', { id }); } catch (err) { toast(err.message, true); }
    });
    qs('[data-batch-dismiss]', holder)?.addEventListener('click', () => { state.batchBox = ''; holder.innerHTML = ''; });
    qsa('[data-batch-show]', holder).forEach((btn) => btn.addEventListener('click', () => show(btn.dataset.batchShow, btn.dataset.batchJob || null)));
  };
  while (token === state.token) {
    try { b = (await get('/api/batch?id=' + encodeURIComponent(id))).batch; }
    catch (err) { holder.innerHTML = `<div class="box"><p class="bad-text">${h(err.message)}</p></div>`; return; }
    draw();
    if (b.state !== 'running') break;
    await sleep(1000);
  }
  if (token !== state.token) return;
  await loadProjects();
  if (token !== state.token) return;
  // The list behind the box has the new versions now; the box stays.
  state.batchBox = holder.innerHTML;
  renderOverview();
  const again = qs('[data-batch-progress]');
  again.innerHTML = state.batchBox;
  qs('[data-batch-dismiss]', again)?.addEventListener('click', () => { state.batchBox = ''; again.innerHTML = ''; });
  qsa('[data-batch-show]', again).forEach((btn) => btn.addEventListener('click', () => show(btn.dataset.batchShow, btn.dataset.batchJob || null)));
  watchBatchBuilds(b, again, token);
}

/** After the pushes: each released project's build on GitHub, until its release is there (notes added then). */
async function watchBatchBuilds(b, box, token) {
  const waiting = b.items.filter((it) => it.state === 'ok' && it.repo);
  if (!waiting.length) return;
  const started = Date.now();
  const left = new Set(waiting.map((it) => it.path));
  while (token === state.token && left.size && Date.now() - started < 45 * 60000) {
    for (const it of waiting) {
      if (!left.has(it.path)) continue;
      const cell = qs(`[data-batch-item="${CSS.escape(it.path)}"] [data-build]`, box);
      if (!cell) return;
      let gh;
      try { gh = await get(`/api/github?path=${encodeURIComponent(it.path)}&fresh=1&tag=${encodeURIComponent(it.tag)}`); }
      catch { continue; }
      const runs = (gh.runs || []).filter((r) => r.ref === it.tag);
      const rel = (gh.releases || []).find((r) => r.tag === it.tag);
      const building = runs.some((r) => r.status !== 'completed');
      const failed = runs.find((r) => r.status === 'completed' && r.conclusion !== 'success');
      if (rel) {
        cell.innerHTML = ` · 🎉 <a href="${h(rel.url)}" target="_blank" rel="noopener">released</a>${rel.assets.length ? ` (${plural(rel.assets.length, 'file', 'files')})` : ''}`;
        if (it.job && !rel.notesAdded) api('/api/release/notes', { id: it.job }).catch(() => {});
        if (!building) left.delete(it.path);
      } else if (failed) {
        cell.innerHTML = ` · <a class="bad-text" href="${h(failed.url)}" target="_blank" rel="noopener">the build failed</a>`;
        if (!building) left.delete(it.path);
      } else {
        cell.innerHTML = runs.length ? ' · <span class="dot run"></span> building' : (it.workflow ? ' · <span class="dot run"></span> waiting for GitHub' : '');
        if (!it.workflow && !gh.signedIn) left.delete(it.path);
      }
    }
    if (left.size) await sleep(15000);
  }
}

// endregion

// region following a release

/** Shows a release job as it runs, then (when it worked) its build on GitHub until the release is there. */
async function follow(path, id) {
  const token = state.token;
  const box = qs('[data-progress]');
  if (!box) return;
  box.innerHTML = `<div class="box progress-box"><h3 data-p-title>Release</h3><ul class="steps" data-p-steps></ul>
    <details data-p-details open><summary>What it printed</summary><pre class="log" data-p-log></pre></details>
    <div data-p-after></div></div>`;
  box.scrollIntoView({ behavior: 'smooth', block: 'start' });
  const log = qs('[data-p-log]', box);
  let from = 0;
  let job;
  while (token === state.token) {
    try { job = await get(`/api/jobs/${encodeURIComponent(id)}?from=${from}`); }
    catch (err) { log.textContent += '\n' + err.message; return; }
    qs('[data-p-title]', box).textContent = job.title;
    if (job.log) {
      const atEnd = log.scrollTop + log.clientHeight >= log.scrollHeight - 8;
      log.textContent += job.log;
      if (atEnd) log.scrollTop = log.scrollHeight;
    }
    from = job.next;
    drawSteps(box, log.textContent, job.state);
    if (job.state !== 'running') break;
    await sleep(job.log ? 300 : 700);
  }
  if (token !== state.token) return;
  const after = qs('[data-p-after]', box);
  if (job.state === 'ok') {
    // Redraw the page (the new version and tag), with the finished steps on top.
    const steps = qs('[data-p-steps]', box).innerHTML;
    const printed = log.textContent;
    await loadProjects();
    await renderProject(path, false);
    if (token !== state.token) return;
    const nbox = qs('[data-progress]');
    nbox.innerHTML = `<div class="box progress-box"><h3>${h(job.title)}</h3><ul class="steps">${steps}</ul>
      <details><summary>What it printed</summary><pre class="log"></pre></details><div data-p-after></div></div>`;
    qs('.log', nbox).textContent = printed;
    const done = qs('[data-p-after]', nbox);
    if (!job.repo) {
      done.innerHTML = `<p class="good-text">✓ ${h(job.tag)} is tagged and pushed.</p>`;
      return;
    }
    watchBuild(path, job, done, token);
    return;
  }
  showFailure(path, id, job, after);
}

/** A release that didn't finish: what's left here and on GitHub decides what can be done. */
async function showFailure(path, id, job, after) {
  after.innerHTML = '<p class="muted">Seeing what was done…</p>';
  let st;
  try { st = await get('/api/release/state?id=' + encodeURIComponent(id)); }
  catch (err) { after.innerHTML = `<p class="bad-text">${h(err.message)}</p>`; return; }
  const parts = [`<p class="bad-text">✗ The release stopped ${job.state === 'stopped' ? '(you stopped it)' : 'at the step marked ✗'}.</p>`];
  if (st.tagRemote) parts.push(`<p>${h(st.tag)} is on GitHub already, so its build runs: follow it under Builds.</p>`);
  else if (!st.tagLocal && !st.committed) parts.push('<p>Nothing was changed: fix what it printed and release again.</p>');
  else parts.push(`<p>On this computer: ${[st.committed ? 'the "Release" commit' : '', st.tagLocal ? `the tag ${h(st.tag)}` : ''].filter(Boolean).join(' and ')}. ${st.tagRemote === null
    ? 'GitHub couldn\'t be asked whether the tag reached it, so Undo waits until it can (check again once you\'re online).'
    : 'Nothing reached GitHub.'}</p>`);
  parts.push('<div class="actions">');
  if (st.canPush) parts.push('<button type="button" class="primary" data-p-push>Push again</button>');
  if (st.canUndo) parts.push('<button type="button" data-p-undo>Undo it here</button>');
  if (st.tagRemote === null) parts.push('<button type="button" data-p-check>Check again</button>');
  parts.push('</div>');
  after.innerHTML = parts.join('');
  qs('[data-p-check]', after)?.addEventListener('click', () => showFailure(path, id, job, after));
  qs('[data-p-push]', after)?.addEventListener('click', async () => {
    try { const r = await api('/api/release/push', { id }); follow(path, r.job); }
    catch (err) { toast(err.message, true); }
  });
  qs('[data-p-undo]', after)?.addEventListener('click', async () => {
    if (!confirm('Delete the tag and undo the "Release" commit on this computer? The version files go back to what they said.')) return;
    try {
      const r = await api('/api/release/undo', { id });
      toast(r.done.length ? 'Undone: ' + r.done.join(', ') + '.' : 'There was nothing to undo.');
      await loadProjects();
      renderProject(path);
    } catch (err) { toast(err.message, true); }
  });
}

function drawSteps(box, text, jobState) {
  const labels = [...text.matchAll(/^▶ (.+)$/gm)].map((m) => m[1]);
  const failed = jobState === 'failed' || jobState === 'stopped' || jobState === 'lost';
  qs('[data-p-steps]', box).innerHTML = labels.map((l, i) => {
    const lastOne = i === labels.length - 1;
    const mark = !lastOne || jobState === 'ok' ? '<span class="good-text">✓</span>' : failed ? '<span class="bad-text">✗</span>' : '<span class="dot run"></span>';
    return `<li>${mark} <span>${h(l)}</span></li>`;
  }).join('');
}

/** After the push: GitHub's build for the tag, then the release it makes (and the notes added to it). */
async function watchBuild(path, job, after, token) {
  after.innerHTML = `<p class="good-text">✓ ${h(job.tag)} is on GitHub.</p><div data-b></div>`;
  const b = qs('[data-b]', after);
  const started = Date.now();
  while (token === state.token) {
    let gh;
    try { gh = await get(`/api/github?path=${encodeURIComponent(path)}&fresh=1&tag=${encodeURIComponent(job.tag)}`); }
    catch (err) { b.innerHTML = `<p class="muted">${h(err.message)}</p>`; await sleep(15000); continue; }
    const runs = (gh.runs || []).filter((r) => r.ref === job.tag);
    const rel = (gh.releases || []).find((r) => r.tag === job.tag);
    const building = runs.some((r) => r.status !== 'completed');
    const failed = runs.find((r) => r.status === 'completed' && r.conclusion !== 'success');
    let html = runs.length
      ? `<ul class="list">${runs.map((r) => `<li>${runState(r)}<span class="grow"><a href="${h(r.url)}" target="_blank" rel="noopener">${h(r.workflow)}</a></span><span class="small muted">${h(ago(r.started))}</span></li>`).join('')}</ul>`
      : (job.workflow ? `<p class="muted"><span class="dot run"></span> Waiting for GitHub to start the build…</p>` : '');
    if (failed) html += `<p class="bad-text">The build failed: open it on GitHub to see why. Fix it, then release the next version (a tag that's out stays out).</p>`;
    if (rel) {
      html += `<p class="good-text">🎉 <a href="${h(rel.url)}" target="_blank" rel="noopener">${h(rel.name || rel.tag)}</a> is released${rel.assets.length ? ` with ${plural(rel.assets.length, 'file', 'files')}: ${rel.assets.map((a) => h(a.name)).join(', ')}` : ''}.</p>`;
      if (job.notes && !rel.notesAdded) {
        try {
          const r = await api('/api/release/notes', { id: job.id });
          html += r.added ? '<p class="small muted">Your notes are at the top of it.</p>' : '<p class="small muted">Your notes couldn\'t be added (that needs gh signed in).</p>';
        } catch { /* shown as not added */ }
      }
    } else if (!gh.signedIn && !runs.length && Date.now() - started > 60000) {
      html += '<p class="small muted">GitHub isn\'t showing the build: a private repository needs <code>gh auth login</code>.</p>';
    }
    b.innerHTML = html;
    if (rel && !building) { loadGitHub(path, token, true); return; }
    if (failed && !building) return;
    if (Date.now() - started > 45 * 60000) { b.insertAdjacentHTML('beforeend', '<p class="muted">Stopped watching after 45 minutes.</p>'); return; }
    await sleep(building || !runs.length ? 10000 : 5000);
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// endregion

// region start

(async () => {
  await loadProjects();
  // `xe-deploy <folder>` (xe-developer's Release button) opens /open?path=<folder>.
  const opened = location.pathname === '/open' ? new URLSearchParams(location.search).get('path') : null;
  const fromHash = location.hash.startsWith('#p=') ? decodeURIComponent(location.hash.slice(3)) : null;
  let path = opened || fromHash;
  if (opened && !state.projects.some((p) => p.path === opened.replace(/[\\/]+$/, ''))) {
    try { path = (await api('/api/projects/add', { path: opened })).project.path; await loadProjects(); }
    catch (err) { toast(err.message, true); path = null; }
  }
  if (!opened && location.hash === '#keys') { show(KEYS); return; }
  show(path && state.projects.some((p) => p.path === path.replace(/[\\/]+$/, '')) ? path.replace(/[\\/]+$/, '') : null);
})();

// endregion
