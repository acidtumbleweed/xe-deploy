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

const state = { projects: [], current: null, token: 0, gh: null };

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
}

qs('[data-projects]').addEventListener('click', (e) => {
  const b = e.target.closest('[data-path]');
  if (b) show(b.dataset.path);
});
qs('[data-filter]').addEventListener('input', renderSide);
qs('[data-overview]').addEventListener('click', () => show(null));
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

function show(path) {
  state.current = path;
  state.token++;
  history.replaceState(null, '', path ? '/#p=' + encodeURIComponent(path) : '/');
  renderSide();
  if (path) renderProject(path);
  else renderOverview();
}

function renderOverview() {
  const main = qs('[data-main]');
  const ps = state.projects.filter((p) => p.git);
  const waiting = ps.filter((p) => p.unreleased || p.pendingVersion).length;
  main.innerHTML = `
    <div class="head"><div class="head-text"><h2>All projects</h2>
      <p class="muted">${plural(ps.length, 'project', 'projects')}${waiting ? `, ${waiting} with changes not released yet` : ''}.
      Pick one to see its releases and builds, or to release it.</p></div>
      <div class="actions"><button type="button" data-reload>↻ Refresh</button></div></div>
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
  qsa('tr[data-path]', main).forEach((tr) => tr.addEventListener('click', () => show(tr.dataset.path)));
}

async function renderProject(path, followRunning = true) {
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
            <li><span class="muted">Version in</span><span class="grow mono">${o.recipe.versionFiles.map((f) => h(f.file)).join(', ') || '—'}</span></li>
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
        ${o.jobs.length ? `<div class="box"><h3>Releases from here</h3><ul class="list">${o.jobs.map((j) => `<li><span class="grow">${h(j.title)}</span><span class="badge ${j.state === 'ok' ? 'good' : j.state === 'running' ? 'accent' : 'bad'}">${h({ ok: 'done', running: 'running', failed: 'failed', stopped: 'stopped', lost: 'lost' }[j.state] || j.state)}</span><span class="small muted">${h(ago(j.started))}</span><button type="button" class="link" data-job="${h(j.id)}">show</button></li>`).join('')}</ul></div>` : ''}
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
  if (running) follow(path, running.id);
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
  qs('[data-r-tests]').innerHTML = `<div class="tests">${tests.map((t) => `<label><input type="checkbox" value="${h(t.id)}" checked> ${h(t.label)} <code class="small muted">${h(t.argv.join(' '))}</code></label>`).join('')}</div>`;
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
  if (opened && !state.projects.some((p) => p.path === opened.replace(/\/+$/, ''))) {
    try { path = (await api('/api/projects/add', { path: opened })).project.path; await loadProjects(); }
    catch (err) { toast(err.message, true); path = null; }
  }
  show(path && state.projects.some((p) => p.path === path.replace(/\/+$/, '')) ? path.replace(/\/+$/, '') : null);
})();

// endregion
