const API = 'api.php';
const $ = id => document.getElementById(id);
const api = async (params) => {
    const q = new URLSearchParams(params);
    const r = await fetch(`${API}?${q}`);
    return r.json();
};
const post = async (action, body) => {
    const r = await fetch(`${API}?action=${action}`, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)});
    return r.json();
};
const del = async (action, params) => {
    const q = new URLSearchParams({action, ...params});
    return fetch(`${API}?${q}`, {method:'DELETE'}).then(r=>r.json());
};

function toast(msg, type='success') {
    const t = document.createElement('div');
    t.className = `toast ${type}`;
    t.textContent = msg;
    $('toast-container').appendChild(t);
    setTimeout(() => t.remove(), 3500);
}

function catIcon(cat) {
    return {PDFs:'📄', Notes:'📝', Images:'🖼', Slides:'📊'}[cat] || '📁';
}
function fmtDate(d) {
    return d ? new Date(d).toLocaleDateString() : '';
}
function fmtName(name) {
    const parts = name.split('_sf26')[0].split('_');
    return parts.slice(0, -3).join(' ') || name.replace(/\.[^.]+$/,'');
}

// ── NAVIGATION ────────────────────────────────────────────────────────────
let currentView = 'dashboard';
function navigate(view) {
    document.querySelectorAll('.nav-item').forEach(el => {
        el.classList.toggle('active', el.dataset.view === view);
    });
    document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
    const el = $(`view-${view}`);
    if (el) { el.classList.add('active'); currentView = view; }
    if (view === 'dashboard') loadDashboard();
    if (view === 'vault') { loadCourses(); loadVaultFiles('all'); }
    if (view === 'notes') { loadNoteCourses(); loadRecentNotes(); loadMiniGraph(); }
    if (view === 'search') setTimeout(() => $('search-input').focus(), 100);
    if (view === 'calendar') { renderCalendar(); loadUpcoming(); }
    if (view === 'sessions') { loadSessions(); }
    if (view === 'bin') loadBin();
}
document.querySelectorAll('.nav-item').forEach(el => {
    el.addEventListener('click', () => navigate(el.dataset.view));
});
document.querySelectorAll('.action-card').forEach(btn => {
    btn.addEventListener('click', () => navigate(btn.dataset.view));
});

$('header-brand').addEventListener('click', () => navigate('dashboard'));
$('sidebar-brand').addEventListener('click', () => {
    navigate('dashboard');
    if ($('sidebar').classList.contains('open')) toggleDrawer();
});

// ── CLOCK / WEATHER ───────────────────────────────────────────────────────
function updateClock() {
    const now = new Date();
    const t = now.toTimeString().slice(0,5);
    if($('header-clock')) $('header-clock').textContent = t;
    if($('sidebar-clock')) $('sidebar-clock').textContent = t;
    if($('mini-clock')) $('mini-clock').textContent = now.toTimeString().slice(0,8);
}
setInterval(updateClock, 1000); updateClock();

async function loadWeather() {
    try {
        const d = await api({action:'weather'});
        const temp = d.temp || '--°C';
        const icon = (d.desc||'').toLowerCase().includes('sun') ? '☀' : '☁';

        if($('weather-temp')) $('weather-temp').textContent = temp;
        if($('weather-icon')) $('weather-icon').textContent = icon;

        if($('sidebar-weather-temp')) $('sidebar-weather-temp').textContent = temp;
        if($('sidebar-weather-icon')) $('sidebar-weather-icon').textContent = icon;
        if($('sidebar-weather-desc')) $('sidebar-weather-desc').textContent = d.desc || '';

        if ($('mini-temp')) $('mini-temp').textContent = temp;
        if ($('mini-desc')) $('mini-desc').textContent = d.desc || '';
    } catch(e) {}
}
loadWeather();

// ── DASHBOARD ─────────────────────────────────────────────────────────────
async function loadDashboard() {
    const h = new Date().getHours();
    const g = h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening';
    $('greeting').textContent = `${g}, Mphathisi`;
    $('dash-date').textContent = new Date().toLocaleDateString('en-US',{weekday:'long',month:'long',day:'numeric'});
    try {
        const s = await api({action:'stats'});
        $('pill-files').querySelector('.pill-val').textContent = s.total_files ?? '–';
        $('pill-courses').querySelector('.pill-val').textContent = s.course_count ?? '–';
        $('pill-notes').querySelector('.pill-val').textContent = s.notei_count ?? '–';
    } catch(e) {}
    try {
        const files = await api({action:'recent', limit:8});
        renderFileList($('dash-recent'), files, true);
    } catch(e) {}
}

function renderFileList(container, files, compact=false) {
    container.innerHTML = '';
    if (!files || !files.length) {
        container.innerHTML = '<div class="empty-state">No files found.</div>';
        return;
    }
    files.forEach(f => {
        const card = document.createElement('div');
        card.className = 'file-card';
        card.innerHTML = `
            <div class="file-card-icon">${catIcon(f.category)}</div>
            <div class="file-card-info">
                <div class="file-card-name">${fmtName(f.name || '')}</div>
                <div class="file-card-meta">${f.category} &bull; ${fmtDate(f.created_at)}</div>
            </div>
            <span class="file-card-course">${f.course}</span>`;
        card.addEventListener('click', () => openFile(f));
        container.appendChild(card);
    });
}

$('dash-search-btn').addEventListener('click', () => {
    const q = $('dash-search').value.trim();
    if (q) { navigate('search'); setTimeout(() => { $('search-input').value = q; runSearch(q); }, 100); }
});
$('dash-search').addEventListener('keydown', e => { if (e.key === 'Enter') $('dash-search-btn').click(); });

// ── VAULT ─────────────────────────────────────────────────────────────────
let vaultFiles = [], vaultFiltered = [], vaultPage = 0, vaultPageSize = 20, activeCourse = 'all';

async function loadCourses() {
    const courses = await api({action:'courses'});
    const list = $('course-list');
    list.innerHTML = '';
    const all = document.createElement('li');
    all.className = 'course-item active'; all.textContent = '🌍 All Library';
    all.addEventListener('click', () => selectCourse('all', all));
    list.appendChild(all);
    courses.forEach(c => {
        const li = document.createElement('li');
        li.className = 'course-item'; li.textContent = `📚 ${c}`;
        li.addEventListener('click', () => selectCourse(c, li));
        list.appendChild(li);
    });
    await loadMiniEvents();
}

function selectCourse(course, el) {
    document.querySelectorAll('.course-item').forEach(i => i.classList.remove('active'));
    el.classList.add('active');
    activeCourse = course;
    $('vault-title').textContent = course === 'all' ? 'All Library' : course;
    loadVaultFiles(course);
}

async function loadVaultFiles(course) {
    const files = await api({action:'course_files', course});
    vaultFiles = files; vaultPage = 0;
    filterVault();
}

function filterVault() {
    const q = $('vault-search').value.toLowerCase();
    const cat = document.querySelector('.ftab.active').dataset.cat;
    vaultFiltered = vaultFiles.filter(f => {
        const nm = (f.name || '').toLowerCase();
        return nm.includes(q) && (cat === 'all' || f.category === cat);
    });
    vaultPage = 0; renderVaultPage();
}

function renderVaultPage() {
    const start = vaultPage * vaultPageSize, end = Math.min(start + vaultPageSize, vaultFiltered.length);
    const page = vaultFiltered.slice(start, end);
    renderFileList($('vault-files'), page);
    const total = vaultFiltered.length, pages = Math.max(1, Math.ceil(total / vaultPageSize));
    $('vpage-label').textContent = `${vaultPage+1}/${pages}`;
    $('vcount-label').textContent = total ? `${start+1}–${end} of ${total}` : '0 files';
    $('vprev').disabled = vaultPage === 0;
    $('vnext').disabled = vaultPage >= pages - 1;
}

$('vault-search').addEventListener('input', filterVault);
$('vprev').addEventListener('click', () => { vaultPage--; renderVaultPage(); });
$('vnext').addEventListener('click', () => { vaultPage++; renderVaultPage(); });
document.querySelectorAll('.ftab').forEach(t => {
    t.addEventListener('click', () => {
        document.querySelectorAll('.ftab').forEach(x => x.classList.remove('active'));
        t.classList.add('active'); filterVault();
    });
});

async function loadMiniEvents() {
    const today = new Date().toISOString().slice(0,10);
    const evs = await api({action:'events', date:today});
    const el = $('mini-events-list');
    el.innerHTML = evs.length ? evs.map(e => `<div>• ${e.title}</div>`).join('') : '<div style="color:#555">No tasks today</div>';
}

// ── FILE PREVIEW ──────────────────────────────────────────────────────────
function openFile(f) {
    const modal = $('preview-modal');
    const body = $('preview-body');
    const title = $('preview-title');
    const dl = $('preview-download');
    const editBtn = $('preview-edit');
    title.textContent = fmtName(f.name || '');
    dl.href = `api.php?action=serve_file&id=${f.id}`;
    
    editBtn.classList.toggle('hidden', f.category !== 'Notes');
    editBtn.onclick = () => {
        modal.classList.add('hidden');
        navigate('notes');
        openNote(f.id, f.course);
    };

    body.innerHTML = '';
    modal.classList.remove('hidden');
    const url = `api.php?action=serve_file&id=${f.id}`;
    if (f.category === 'Images') {
        body.innerHTML = `<img src="${url}" style="max-width:100%;max-height:100%;object-fit:contain;padding:20px;">`;
    } else if (f.category === 'PDFs') {
        body.innerHTML = `<iframe src="${url}" style="width:100%;height:100%;border:none;"></iframe>`;
    } else if (f.category === 'Notes') {
        api({action:'note_content', id:f.id}).then(d => {
            body.innerHTML = `<pre>${escHtml(d.content||'')}</pre>`;
        });
    } else {
        body.innerHTML = `<div class="empty-state" style="padding-top:60px">Preview not available.<br><a href="${url}" target="_blank" style="color:#a78bfa">Open file ↗</a></div>`;
    }
}
$('btn-preview-close').addEventListener('click', () => $('preview-modal').classList.add('hidden'));
$('preview-modal').addEventListener('click', e => { if (e.target === $('preview-modal')) $('preview-modal').classList.add('hidden'); });

function escHtml(s) { return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

// ── NOTES ─────────────────────────────────────────────────────────────────
let noteId = null, notePath = null;
let isNoteUnsaved = false;

function markUnsaved() {
    if (!isNoteUnsaved && $('note-editor').getAttribute('contenteditable') === 'true') {
        isNoteUnsaved = true;
        setNoteStatus('unsaved', 'UNSAVED ✎');
    }
}
$('note-editor').addEventListener('input', markUnsaved);

async function loadNoteCourses() {
    const courses = await api({action:'courses'});
    const sel = $('note-course-select');
    sel.innerHTML = '<option value="">— select course —</option>' + courses.map(c => `<option>${c}</option>`).join('');
    sel.addEventListener('change', () => {
        if (sel.value) {
            setNoteStatus('ready', 'READY');
            $('note-editor').readOnly = false;
        }
    });
}

async function loadRecentNotes() {
    const notes = await api({action:'notes'});
    const list = $('recent-notes-list');
    list.innerHTML = notes.slice(0,15).map(n =>
        `<li data-id="${n.id}" data-path="${n.path}" data-course="${n.course}">${fmtName(n.name||'')}</li>`
    ).join('');
    list.querySelectorAll('li').forEach(li => {
        li.addEventListener('click', () => openNote(+li.dataset.id, li.dataset.course));
    });
}

function setNoteStatus(cls, text) {
    const s = $('note-status');
    s.className = `status-chip ${cls}`; s.textContent = text;
}

$('btn-note-new').addEventListener('click', () => {
    const course = $('note-course-select').value;
    if (!course) { toast('Select a course first', 'error'); return; }
    noteId = null; notePath = null; isNoteUnsaved = false;
    $('note-editor').innerHTML = '';
    $('note-editor').setAttribute('contenteditable', 'true');
    $('meditor-toolbar').classList.remove('hidden');
    setNoteStatus('ready', 'NEW NOTE');
});

$('btn-note-save').addEventListener('click', async () => {
    const tdService = new TurndownService({ headingStyle: 'atx', codeBlockStyle: 'fenced' });
    const content = tdService.turndown($('note-editor').innerHTML);
    const course  = $('note-course-select').value;
    if (!noteId && !course) { toast('Select a course first', 'error'); return; }
    if (!content.trim()) { toast('Nothing to save', 'error'); return; }
    if (noteId) {
        const r = await post('save_note', {id: noteId, content});
        if (r.success) { isNoteUnsaved = false; toast('Saved ✓'); setNoteStatus('loaded', 'SAVED ✓'); }
    } else {
        const title = content.split('\n')[0].replace(/^#+\s*/,'').slice(0,40) || 'note';
        const r = await post('create_note', {course, title, content});
        if (r.success) { noteId = r.id; isNoteUnsaved = false; toast('Note created ✓'); setNoteStatus('loaded', 'SAVED ✓'); loadRecentNotes(); }
    }
});

$('btn-note-close').addEventListener('click', () => {
    $('note-editor').innerHTML = ''; 
    $('note-editor').setAttribute('contenteditable', 'false');
    $('meditor-toolbar').classList.add('hidden');
    noteId = null; notePath = null; isNoteUnsaved = false; setNoteStatus('pending', 'PENDING CONFIG');
    $('note-course-select').value = '';
});

$('btn-note-open').addEventListener('click', async () => {
    const dd = $('open-note-dropdown');
    if (!dd.classList.contains('hidden')) { dd.classList.add('hidden'); return; }
    const notes = await api({action:'notes'});
    dd.innerHTML = notes.map(n => `<div class="fm-item" data-id="${n.id}" data-course="${n.course}">${fmtName(n.name)} <span style="color:#555;font-size:11px;">(${n.course})</span></div>`).join('');
    dd.querySelectorAll('.fm-item').forEach(item => {
        item.addEventListener('click', () => { openNote(+item.dataset.id, item.dataset.course); dd.classList.add('hidden'); });
    });
    const rect = $('btn-note-open').getBoundingClientRect();
    dd.style.top = (rect.bottom + 6) + 'px';
    dd.style.left = rect.left + 'px';
    dd.classList.remove('hidden');
});
document.addEventListener('click', e => {
    if (!$('btn-note-open').contains(e.target)) $('open-note-dropdown').classList.add('hidden');
});

async function openNote(id, course = '') {
    const d = await api({action:'note_content', id});
    if (d.error) { toast(d.error, 'error'); return; }
    noteId = id; isNoteUnsaved = false;
    $('note-editor').innerHTML = marked.parse(d.content);
    if (course) $('note-course-select').value = course;
    $('note-editor').setAttribute('contenteditable', 'true');
    $('meditor-toolbar').classList.remove('hidden');
    setNoteStatus('loaded', 'LOADED ✓');
}

// ── MEDITOR WYSIWYG TOOLBAR LOGIC ─────────────────────────────────────────
document.querySelectorAll('.ed-btn[data-cmd]').forEach(btn => {
    btn.addEventListener('click', (e) => {
        e.preventDefault();
        document.execCommand(btn.dataset.cmd, false, null);
        $('note-editor').focus();
        markUnsaved();
    });
});

$('ed-format').addEventListener('change', (e) => {
    document.execCommand('formatBlock', false, e.target.value);
    $('note-editor').focus();
    e.target.value = 'P'; // reset dropdown
    markUnsaved();
});

$('ed-cmd-code').addEventListener('click', (e) => {
    e.preventDefault();
    const sel = window.getSelection();
    if (!sel.isCollapsed) {
        const text = sel.toString();
        document.execCommand('insertHTML', false, `<pre><code>${text}</code></pre><p><br></p>`);
    } else {
        document.execCommand('insertHTML', false, `<pre><code>// code</code></pre><p><br></p>`);
    }
    markUnsaved();
});

$('ed-cmd-math').addEventListener('click', (e) => {
    e.preventDefault();
    document.execCommand('insertText', false, ' ∑ ');
    markUnsaved();
});

$('ed-cmd-sym').addEventListener('click', (e) => {
    e.preventDefault();
    $('symbols-dropdown').classList.toggle('hidden');
});
document.querySelectorAll('.sym').forEach(sym => {
    sym.addEventListener('click', (e) => {
        document.execCommand('insertText', false, e.target.textContent);
        $('symbols-dropdown').classList.add('hidden');
        $('note-editor').focus();
        markUnsaved();
    });
});
document.addEventListener('click', e => {
    if ($('ed-cmd-sym') && $('symbols-dropdown') && !$('ed-cmd-sym').contains(e.target) && !$('symbols-dropdown').contains(e.target)) {
        $('symbols-dropdown').classList.add('hidden');
    }
});

async function loadMiniGraph() {
    const sessions = await api({action:'sessions', days:7});
    drawGraph($('session-graph-mini'), sessions, 260, 100);
}

// ── SEARCH ────────────────────────────────────────────────────────────────
let searchResults = [], searchPage = 0; const SPAGE = 15;

$('search-input').addEventListener('input', () => {
    clearTimeout(window._st);
    window._st = setTimeout(() => runSearch($('search-input').value.trim()), 300);
});

async function runSearch(q) {
    if (!q) { $('search-results').innerHTML = ''; $('search-pagination').classList.add('hidden'); return; }
    const res = await api({action:'search', q});
    searchResults = res; searchPage = 0; renderSearchPage();
}

function renderSearchPage() {
    const container = $('search-results');
    container.innerHTML = '';
    if (!searchResults.length) { container.innerHTML = '<div class="empty-state">No results found.</div>'; $('search-pagination').classList.add('hidden'); return; }
    const start = searchPage * SPAGE, end = Math.min(start + SPAGE, searchResults.length);
    searchResults.slice(start, end).forEach(r => {
        const card = document.createElement('div');
        card.className = 'search-card';
        card.innerHTML = `<div class="search-card-top"><span>${catIcon(r.category)}</span><span class="search-card-name">${fmtName(r.name||'')}</span><span class="search-card-course">${r.course}</span></div>${r.snippet ? `<div class="search-card-snippet">${r.snippet}</div>` : ''}`;
        card.addEventListener('click', () => openFile(r));
        container.appendChild(card);
    });
    const pages = Math.ceil(searchResults.length / SPAGE);
    $('spage-label').textContent = `${searchPage+1}/${pages}`;
    $('sresult-info').textContent = `${start+1}–${end} of ${searchResults.length}`;
    $('search-pagination').classList.toggle('hidden', searchResults.length <= SPAGE);
    $('sprev').disabled = searchPage === 0;
    $('snext').disabled = searchPage >= pages - 1;
}
$('sprev').addEventListener('click', () => { searchPage--; renderSearchPage(); });
$('snext').addEventListener('click', () => { searchPage++; renderSearchPage(); });

// ── CALENDAR ──────────────────────────────────────────────────────────────
let calDate = new Date(), selDate = new Date();

function renderCalendar() {
    const y = calDate.getFullYear(), m = calDate.getMonth();
    $('cal-month-label').textContent = new Date(y, m, 1).toLocaleDateString('en-US', {month:'long', year:'numeric'});
    const grid = $('cal-grid'); grid.innerHTML = '';
    const first = new Date(y, m, 1).getDay(), days = new Date(y, m+1, 0).getDate();
    const prevDays = new Date(y, m, 0).getDate();
    for (let i = 0; i < first; i++) {
        const d = document.createElement('div'); d.className = 'cal-day other-month';
        d.textContent = prevDays - first + i + 1; grid.appendChild(d);
    }
    const today = new Date();
    for (let d = 1; d <= days; d++) {
        const cell = document.createElement('div'); cell.className = 'cal-day';
        cell.textContent = d;
        const thisDate = new Date(y, m, d);
        if (thisDate.toDateString() === today.toDateString()) cell.classList.add('today');
        if (thisDate.toDateString() === selDate.toDateString()) cell.classList.add('selected');
        cell.addEventListener('click', () => { selDate = thisDate; renderCalendar(); loadEventsForDate(thisDate); });
        grid.appendChild(cell);
    }
    let next = 1;
    while (grid.children.length < 42) {
        const d = document.createElement('div'); d.className = 'cal-day other-month';
        d.textContent = next++; grid.appendChild(d);
    }
    loadEventsForDate(selDate);
}

$('cal-prev').addEventListener('click', () => { calDate.setMonth(calDate.getMonth()-1); renderCalendar(); });
$('cal-next').addEventListener('click', () => { calDate.setMonth(calDate.getMonth()+1); renderCalendar(); });

async function loadEventsForDate(date) {
    const ds = date.toISOString().slice(0,10);
    $('cal-selected-date').textContent = `Events on ${date.toLocaleDateString('en-US',{month:'long',day:'numeric',year:'numeric'})}`;
    const evs = await api({action:'events', date:ds});
    const list = $('cal-events-list'); list.innerHTML = '';
    if (!evs.length) { list.innerHTML = '<div style="color:#666;font-style:italic;">No events scheduled.</div>'; return; }
    evs.forEach(ev => {
        const card = document.createElement('div'); card.className = 'event-card';
        card.innerHTML = `<div class="event-card-title">${ev.title}</div>${ev.description ? `<div class="event-card-desc">${ev.description}</div>` : ''}<div class="event-card-actions"><button class="event-del-btn" data-id="${ev.id}">Delete</button></div>`;
        card.querySelector('.event-del-btn').addEventListener('click', async () => {
            await del('delete_event', {id: ev.id});
            loadEventsForDate(date); toast('Event deleted');
        });
        list.appendChild(card);
    });
}

async function loadUpcoming() {
    const evs = await api({action:'upcoming_events', limit:8});
    const list = $('upcoming-list'); list.innerHTML = '';
    evs.forEach(ev => {
        const d = document.createElement('div'); d.className = 'upcoming-item';
        d.innerHTML = `<strong>${ev.event_date}</strong> — ${ev.title}`;
        list.appendChild(d);
    });
    if (!evs.length) list.innerHTML = '<div style="color:#555;font-size:12px;">No upcoming events</div>';
}

$('btn-add-event').addEventListener('click', () => $('event-modal').classList.remove('hidden'));
$('btn-event-cancel').addEventListener('click', () => $('event-modal').classList.add('hidden'));
$('btn-event-save').addEventListener('click', async () => {
    const title = $('event-title-input').value.trim();
    const desc  = $('event-desc-input').value.trim();
    const date  = selDate.toISOString().slice(0,10);
    if (!title) { toast('Title required', 'error'); return; }
    const r = await post('add_event', {date, title, description: desc});
    if (r.success) {
        $('event-modal').classList.add('hidden');
        $('event-title-input').value = ''; $('event-desc-input').value = '';
        loadEventsForDate(selDate); loadUpcoming(); toast('Event added ✓');
    }
});

// ── SESSIONS ──────────────────────────────────────────────────────────────
let sessionActive = false, sessionTimer = null, sessionTotal = 0, sessionRemaining = 0;

document.querySelectorAll('.preset-btn').forEach(btn => {
    btn.addEventListener('click', () => $('session-mins').value = btn.dataset.m);
});

$('btn-session-start').addEventListener('click', async () => {
    const intent = $('session-intent').value.trim();
    const mins   = parseInt($('session-mins').value) || 20;
    if (!intent) { toast('Session intent required', 'error'); return; }
    sessionTotal = mins * 60; sessionRemaining = sessionTotal;
    sessionActive = true;
    $('btn-session-start').disabled = true;
    $('btn-session-cancel').disabled = false;
    $('session-timer-display').classList.add('visible');
    $('timer-intent-label').textContent = intent;
    updateTimerDisplay();
    sessionTimer = setInterval(() => {
        sessionRemaining--;
        updateTimerDisplay();
        if (sessionRemaining <= 0) endSession(intent, mins, 'finished');
    }, 1000);
});

$('btn-session-cancel').addEventListener('click', () => {
    const intent = $('session-intent').value.trim();
    const mins   = parseInt($('session-mins').value) || 20;
    endSession(intent, mins, 'cancelled');
});

function updateTimerDisplay() {
    const m = Math.floor(sessionRemaining / 60), s = sessionRemaining % 60;
    $('timer-label').textContent = `${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
    const circ = 339.3, offset = circ * (1 - sessionRemaining / sessionTotal);
    $('ring-fill').style.strokeDashoffset = circ - offset;
}

async function endSession(intent, mins, status) {
    clearInterval(sessionTimer); sessionActive = false;
    $('btn-session-start').disabled = false;
    $('btn-session-cancel').disabled = true;
    $('session-timer-display').classList.remove('visible');
    if (intent) {
        await post('log_session', {intent, duration_minutes: mins, status});
        toast(status === 'finished' ? `Session complete! ${mins} min` : 'Session cancelled');
        loadSessions();
    }
}

async function loadSessions() {
    const days = $('session-filter').value;
    const params = days ? {action:'sessions', days} : {action:'sessions'};
    const history = await api(params);
    const tbody = $('session-tbody'); tbody.innerHTML = '';
    history.forEach(row => {
        const tr = document.createElement('tr');
        const statusCls = row.status === 'finished' ? 'status-finished' : 'status-cancelled';
        tr.innerHTML = `<td>${(row.created_at||'').slice(0,10)}</td><td>${row.intent}</td><td>${row.duration_minutes} min</td><td class="${statusCls}">${row.status}</td>`;
        tbody.appendChild(tr);
    });
    drawGraph($('session-graph-main'), history.filter(r=>r.status==='finished'), 700, 140);
    drawGraph($('session-graph-mini'), history.filter(r=>r.status==='finished'), 260, 100);
}
$('session-filter').addEventListener('change', loadSessions);

// ── SESSION GRAPH (canvas) ────────────────────────────────────────────────
function drawGraph(canvas, sessions, w, h) {
    if (!canvas) return;
    canvas.width = w; canvas.height = h;
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, w, h);
    const grouped = {};
    sessions.forEach(s => {
        const d = (s.created_at||'').slice(0,10);
        if (d) grouped[d] = (grouped[d]||0) + (s.duration_minutes||0);
    });
    const keys = Object.keys(grouped).sort().slice(-14);
    if (!keys.length) return;
    const vals = keys.map(k => grouped[k]);
    const max = Math.max(...vals, 1);
    const pad = 10, bw = (w - pad*2) / keys.length - 4;
    keys.forEach((k, i) => {
        const bh = ((vals[i] / max) * (h - pad*2));
        const x = pad + i * ((w - pad*2) / keys.length);
        const y = h - pad - bh;
        const grad = ctx.createLinearGradient(0, y, 0, h-pad);
        grad.addColorStop(0, 'rgba(124,58,237,0.8)');
        grad.addColorStop(1, 'rgba(124,58,237,0.1)');
        ctx.fillStyle = grad;
        ctx.beginPath();
        ctx.roundRect(x, y, Math.max(bw, 4), bh, 3);
        ctx.fill();
    });
}

// ── RECYCLE BIN ───────────────────────────────────────────────────────────
async function loadBin() {
    const files = await api({action:'bin'});
    const grid = $('bin-grid'); grid.innerHTML = '';
    if (!files.length) { grid.innerHTML = '<div class="empty-state">Recycle bin is empty.</div>'; return; }
    files.forEach(f => {
        const card = document.createElement('div'); card.className = 'bin-card';
        card.innerHTML = `<div class="bin-card-icon">${catIcon(f.category)}</div><div class="bin-card-name">${fmtName(f.name||'')}</div><div class="bin-card-course">${f.course}</div><div class="bin-card-actions"><button class="restore-btn" data-path="${f.path}">↩ Restore</button></div>`;
        card.querySelector('.restore-btn').addEventListener('click', async () => {
            await post('restore', {path: f.path}); toast('Restored ✓'); loadBin();
        });
        grid.appendChild(card);
    });
}

$('btn-empty-bin').addEventListener('click', async () => {
    if (!confirm('Permanently delete all bin items?')) return;
    const r = await post('empty_bin', {});
    toast(`Deleted ${r.deleted||0} items`); loadBin();
});

// ── INIT ──────────────────────────────────────────────────────────────────
loadDashboard();

// ── DRAWER LOGIC ─────────────────────────────────────────────────────────
const hamburger = $('hamburger');
const sidebar = $('sidebar');
const backdrop = $('drawer-backdrop');
const drawerClose = $('drawer-close');

function toggleDrawer() {
    const isOpen = sidebar.classList.toggle('open');
    backdrop.classList.toggle('active', isOpen);
    hamburger.setAttribute('aria-expanded', isOpen);
}

hamburger.addEventListener('click', toggleDrawer);
drawerClose.addEventListener('click', toggleDrawer);
backdrop.addEventListener('click', toggleDrawer);

// Close drawer when a nav item is clicked (mobile friendly)
document.querySelectorAll('.nav-item').forEach(el => {
    el.addEventListener('click', () => {
        if (sidebar.classList.contains('open')) toggleDrawer();
        $('header-view-label').textContent = el.querySelector('.nav-label').textContent;
    });
});
