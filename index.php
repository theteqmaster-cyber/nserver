<?php
require_once('/var/www/html/ci_guard.php');

// NServer — Web version of Notak
// HTML shell only. All data loaded via api.php REST calls from JS.
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NServer — Study Hub</title>
    <meta name="description" content="NServer: web interface for your Notak StudyVault. Access files, notes, calendar and sessions from any device on your local network.">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<!-- ═══════════════════════════════════════════════ TOP HEADER -->
<header id="top-header">
    <div id="header-left">
        <button id="hamburger" aria-label="Open menu" aria-expanded="false">
            <span></span><span></span><span></span>
        </button>
        <div id="header-brand" style="cursor:pointer;" title="Go to Dashboard">
            <span class="brand-icon">⬡</span>
            <span class="brand-name">NServer</span>
        </div>
        <span id="header-view-label">Dashboard</span>
    </div>
    <div id="header-right">
        <a href="/" class="header-icon-link" title="Gateway">🌍</a>
        <div id="header-weather">
            <span id="weather-icon">☁</span>
            <span id="weather-temp">--°C</span>
        </div>
        <div id="header-clock">00:00</div>
    </div>
</header>

<!-- ═══════════════════════════════════════════════ DRAWER BACKDROP -->
<div id="drawer-backdrop"></div>

<!-- ═══════════════════════════════════════════════ DRAWER SIDEBAR -->
<nav id="sidebar">
    <div id="sidebar-top">
        <div id="sidebar-brand" style="cursor:pointer;" title="Go to Dashboard">
            <span class="brand-icon">⬡</span>
            <span class="brand-name">NServer</span>
        </div>
        <button id="drawer-close" aria-label="Close menu">✕</button>
    </div>

    <ul id="nav-list">
        <li class="nav-item active" data-view="dashboard" id="nav-dashboard">
            <span class="nav-icon">⊞</span><span class="nav-label">Dashboard</span>
        </li>
        <li class="nav-item" data-view="vault" id="nav-vault">
            <span class="nav-icon">🗄</span><span class="nav-label">My Vault</span>
        </li>
        <li class="nav-item" data-view="notes" id="nav-notes">
            <span class="nav-icon">✎</span><span class="nav-label">Meditor</span>
        </li>
        <li class="nav-item" data-view="search" id="nav-search">
            <span class="nav-icon">⌕</span><span class="nav-label">Deep Search</span>
        </li>
        <li class="nav-item" data-view="calendar" id="nav-calendar">
            <span class="nav-icon">◫</span><span class="nav-label">Calendar</span>
        </li>
        <li class="nav-item" data-view="sessions" id="nav-sessions">
            <span class="nav-icon">◷</span><span class="nav-label">Sessions</span>
        </li>
        <div class="nav-sep"></div>
        <li class="nav-item" data-view="bin" id="nav-bin">
            <span class="nav-icon">⊘</span><span class="nav-label">Recycle Bin</span>
        </li>
    </ul>

    <div id="sidebar-footer">
        <div id="sidebar-weather">
            <span id="sidebar-weather-icon">☁</span>
            <span id="sidebar-weather-temp">--°C</span>
            <span id="sidebar-weather-desc"></span>
        </div>
        <div id="sidebar-clock">00:00</div>
    </div>
</nav>

<!-- ═══════════════════════════════════════════════════════════ MAIN -->
<main id="main">

    <!-- ── DASHBOARD ─────────────────────────────────────────────────── -->
    <section id="view-dashboard" class="view active">
        <div id="dashboard-hero">
            <div id="dashboard-pills">
                <span class="pill" id="pill-files"><span class="pill-val">–</span> Files</span>
                <span class="pill" id="pill-courses"><span class="pill-val">–</span> Courses</span>
                <span class="pill" id="pill-notes"><span class="pill-val">–</span> Notes</span>
            </div>
            <h1 id="greeting">Good morning, Mphathisi</h1>
            <p id="dash-date"></p>
            <div id="dash-search-wrap">
                <input type="text" id="dash-search" placeholder="Search notes, files, PDFs…" autocomplete="off">
                <button id="dash-search-btn">⌕</button>
            </div>
        </div>

        <div id="dash-actions">
            <p class="section-hint">Quick Actions</p>
            <div id="dash-action-grid">
                <button class="action-card" data-view="notes">
                    <span class="ac-icon">✎</span>
                    <span>Meditor</span>
                </button>
                <button class="action-card" data-view="search">
                    <span class="ac-icon">⌕</span>
                    <span>Deep Search</span>
                </button>
                <button class="action-card" data-view="vault">
                    <span class="ac-icon">🗄</span>
                    <span>My Vault</span>
                </button>
                <button class="action-card" data-view="calendar">
                    <span class="ac-icon">◫</span>
                    <span>Calendar</span>
                </button>
            </div>
        </div>

        <div id="dash-recent-wrap">
            <h3>Recent Files</h3>
            <div id="dash-recent"></div>
        </div>
    </section>

    <!-- ── VAULT ──────────────────────────────────────────────────────── -->
    <section id="view-vault" class="view">
        <div id="vault-layout">
            <!-- Course sidebar -->
            <aside id="vault-sidebar">
                <div class="vs-header">
                    <span class="section-hint" style="padding:0">STUDY HUB</span>
                </div>
                <ul id="course-list"></ul>
                <div id="vault-mini-cards">
                    <div class="mini-card" id="mini-clock-card">
                        <span id="mini-clock">00:00:00</span>
                    </div>
                    <div class="mini-card" id="mini-events-card">
                        <div class="mc-label">TODAY'S TASKS</div>
                        <div id="mini-events-list"></div>
                    </div>
                    <div class="mini-card" id="mini-weather-card">
                        <span class="mc-label">WEATHER</span>
                        <div id="mini-weather-info">
                            <span id="mini-temp">--°C</span>
                            <span id="mini-desc" style="font-size:11px;color:#aaa;"></span>
                        </div>
                    </div>
                </div>
            </aside>

            <!-- File browser -->
            <div id="vault-browser">
                <div id="vault-header">
                    <div style="display:flex;align-items:center;gap:12px;">
                        <button id="btn-toggle-course-list" class="tb-btn" title="Toggle Courses Sidebar">📁 Courses ◀</button>
                        <h2 id="vault-title">My Vault</h2>
                    </div>
                    <div id="vault-controls">
                        <input type="text" id="vault-search" placeholder="Filter files…" autocomplete="off">
                        <div id="vault-filter-tabs">
                            <button class="ftab active" data-cat="all">All</button>
                            <button class="ftab" data-cat="PDFs">PDFs</button>
                            <button class="ftab" data-cat="Notes">Notes</button>
                            <button class="ftab" data-cat="Images">Images</button>
                            <button class="ftab" data-cat="Slides">Slides</button>
                            <button class="ftab" data-cat="Other">Other</button>
                        </div>
                        <div id="vault-action-btns">
                            <button id="btn-upload-file" class="primary-btn" title="Upload files to vault">↑ Upload</button>
                            <button id="btn-new-course" class="tb-btn" title="Create a new course">+ Course</button>
                        </div>
                    </div>
                </div>
                <div id="vault-files"></div>
                <div id="vault-pagination">
                    <button id="vprev" disabled>‹ Prev</button>
                    <span id="vpage-label"></span>
                    <button id="vnext" disabled>Next ›</button>
                    <span id="vcount-label" style="margin-left:auto;color:#555;font-size:12px;"></span>
                </div>
            </div>
        </div>
    </section>

    <!-- ── NOTES (Quick Note) ─────────────────────────────────────────── -->
    <section id="view-notes" class="view">
        <div id="notes-layout">
            <div id="notes-editor-wrap">
                <div id="notes-toolbar">
                    <span id="note-status" class="status-chip pending">PENDING CONFIG</span>
                    <select id="note-course-select" title="Select course"></select>
                    <button id="btn-note-new"  class="tb-btn">+ New</button>
                    <button id="btn-note-open" class="tb-btn">Open ▾</button>
                    <button id="btn-note-save" class="tb-btn primary-btn">Save</button>
                    <button id="btn-note-close" class="tb-btn danger-btn">✕ Close</button>
                    <button id="btn-toggle-sidebar" class="tb-btn" style="margin-left: auto;" title="Toggle Sidebar">📊</button>
                </div>
                <div id="meditor-toolbar" class="hidden">
                    <button class="ed-btn" data-cmd="bold" title="Bold"><b>B</b></button>
                    <button class="ed-btn" data-cmd="italic" title="Italic"><i>I</i></button>
                    <select id="ed-format" class="ed-sel">
                        <option value="P">Paragraph</option>
                        <option value="H1">Heading 1</option>
                        <option value="H2">Heading 2</option>
                        <option value="H3">Heading 3</option>
                    </select>
                    <button class="ed-btn" data-cmd="insertUnorderedList" title="Bullet List">•</button>
                    <button class="ed-btn" data-cmd="insertOrderedList" title="Number List">1.</button>
                    <button class="ed-btn" id="ed-cmd-code" title="Code Block">&lt;/&gt;</button>
                    <button class="ed-btn" id="ed-cmd-math" title="Math Formula">∑</button>
                    <div class="dropdown-wrap">
                        <button class="ed-btn" id="ed-cmd-sym" title="Symbols">Ω ▾</button>
                        <div id="symbols-dropdown" class="hidden">
                            <span class="sym">→</span><span class="sym">←</span><span class="sym">↑</span><span class="sym">↓</span>
                            <span class="sym">✓</span><span class="sym">✗</span><span class="sym">★</span><span class="sym">∞</span>
                            <span class="sym">≈</span><span class="sym">≠</span><span class="sym">≤</span><span class="sym">≥</span>
                        </div>
                    </div>
                    <div class="ed-divider"></div>
                    <button class="ed-btn ed-btn-export" id="ed-cmd-export" title="Export / Print as PDF">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                        Export PDF
                    </button>
                </div>
                <div id="note-editor" contenteditable="false" placeholder="Select a course, then start writing…"></div>
            </div>
            <div id="notes-sidebar">
                <button id="btn-close-sidebar" class="sidebar-close-btn" title="Close Sidebar">✕</button>
                <div class="mini-card">
                    <div class="mc-label">SESSION GRAPH (7 days)</div>
                    <canvas id="session-graph-mini" width="260" height="100"></canvas>
                </div>
                <div class="mini-card" id="recent-notes-card">
                    <div class="mc-label">RECENT NOTES</div>
                    <ul id="recent-notes-list"></ul>
                </div>
            </div>
        </div>
        <!-- Open note dropdown -->
        <div id="open-note-dropdown" class="floating-menu hidden"></div>
    </section>

    <!-- ── SEARCH ─────────────────────────────────────────────────────── -->
    <section id="view-search" class="view">
        <h1 class="view-title">Deep Search</h1>
        <p style="color:#888;margin-bottom:20px;">Search through all your notes and study materials instantly.</p>
        <div id="search-bar-wrap">
            <input type="text" id="search-input" placeholder="Search keywords… (e.g. 'database indexing')" autocomplete="off">
        </div>
        <div id="search-results"></div>
        <div id="search-pagination" class="pagination hidden">
            <button id="sprev" disabled>‹ Prev</button>
            <span id="spage-label"></span>
            <button id="snext" disabled>Next ›</button>
            <span id="sresult-info" style="margin-left:auto;color:#555;font-size:12px;"></span>
        </div>
    </section>

    <!-- ── CALENDAR ───────────────────────────────────────────────────── -->
    <section id="view-calendar" class="view">
        <div id="calendar-header">
            <h1 class="view-title">Study Calendar</h1>
            <button id="btn-add-event" class="primary-btn">+ Add Event</button>
        </div>
        <div id="calendar-layout">
            <div id="calendar-widget">
                <div id="cal-nav">
                    <button id="cal-prev">‹</button>
                    <span id="cal-month-label"></span>
                    <button id="cal-next">›</button>
                </div>
                <div id="cal-grid-header">
                    <span>Su</span><span>Mo</span><span>Tu</span><span>We</span>
                    <span>Th</span><span>Fr</span><span>Sa</span>
                </div>
                <div id="cal-grid"></div>
            </div>
            <div id="cal-events-panel">
                <h3 id="cal-selected-date">Events</h3>
                <div id="cal-events-list"></div>
                <div id="upcoming-wrap">
                    <div class="mc-label" style="margin-top:20px;">UPCOMING</div>
                    <div id="upcoming-list"></div>
                </div>
            </div>
        </div>
        <!-- Add event modal -->
        <div id="event-modal" class="modal hidden">
            <div class="modal-box">
                <h3>Add Event</h3>
                <input type="text" id="event-title-input" placeholder="Event title" autocomplete="off">
                <textarea id="event-desc-input" placeholder="Description (optional)" rows="3"></textarea>
                <div class="modal-actions">
                    <button id="btn-event-cancel" class="tb-btn">Cancel</button>
                    <button id="btn-event-save" class="primary-btn">Save</button>
                </div>
            </div>
        </div>
    </section>

    <!-- ── SESSIONS ───────────────────────────────────────────────────── -->
    <section id="view-sessions" class="view">
        <h1 class="view-title">Focus Sessions</h1>
        <p style="color:rgba(255,255,255,0.6);max-width:600px;margin-bottom:24px;">
            Master your time to master your pressure. Set a timer and stay focused on a single module.
        </p>
        <div id="session-start-card" class="glass-card">
            <div class="session-row">
                <label>Session Intent:</label>
                <input type="text" id="session-intent" placeholder="e.g. Statistics Mean, Math Ch 4">
            </div>
            <div class="session-row">
                <label>Duration (minutes):</label>
                <input type="number" id="session-mins" value="20" min="1" max="240">
            </div>
            <div class="session-row presets">
                <button class="preset-btn" data-m="10">10 min</button>
                <button class="preset-btn" data-m="20">20 min</button>
                <button class="preset-btn" data-m="40">40 min</button>
                <button class="preset-btn" data-m="60">60 min</button>
            </div>
            <div class="session-row">
                <button id="btn-session-start" class="primary-btn">▶ Start Session</button>
                <button id="btn-session-cancel" class="danger-btn" disabled>✕ Cancel</button>
            </div>
        </div>

        <!-- Live timer display -->
        <div id="session-timer-display" class="hidden">
            <div id="timer-ring-wrap">
                <svg id="timer-ring-svg" viewBox="0 0 120 120">
                    <circle class="ring-bg"  cx="60" cy="60" r="54" />
                    <circle class="ring-fill" id="ring-fill" cx="60" cy="60" r="54"
                            stroke-dasharray="339.3" stroke-dashoffset="339.3"/>
                </svg>
                <div id="timer-label">00:00</div>
            </div>
            <div id="timer-intent-label"></div>
        </div>

        <div id="session-history-wrap">
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px;">
                <h3 style="margin:0;">Session History</h3>
                <select id="session-filter">
                    <option value="7">7 Days</option>
                    <option value="14">14 Days</option>
                    <option value="30">1 Month</option>
                    <option value="">All Time</option>
                </select>
            </div>
            <canvas id="session-graph-main" width="700" height="140"></canvas>
            <div id="session-table-wrap">
                <table id="session-table">
                    <thead><tr><th>Date</th><th>Intent</th><th>Duration</th><th>Status</th></tr></thead>
                    <tbody id="session-tbody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ── RECYCLE BIN ────────────────────────────────────────────────── -->
    <section id="view-bin" class="view">
        <div id="bin-header">
            <div>
                <h1 class="view-title">Recycle Bin</h1>
                <p style="color:#aaa;">Items here will be permanently deleted after 30 days.</p>
            </div>
            <button id="btn-empty-bin" class="danger-btn">⊘ Empty Bin</button>
        </div>
        <div id="bin-grid"></div>
    </section>

</main>

<!-- ── UPLOAD FILE MODAL ────────────────────────────────────────── -->
<div id="upload-modal" class="modal hidden">
    <div class="modal-box" style="max-width:500px;">
        <h3>Upload to Vault</h3>
        <div class="modal-field">
            <label>Course</label>
            <select id="upload-course-select"></select>
        </div>
        <div class="modal-field">
            <label>Category</label>
            <select id="upload-category-select">
                <option value="auto">Auto-detect</option>
                <option value="PDFs">PDFs</option>
                <option value="Notes">Notes</option>
                <option value="Slides">Slides</option>
                <option value="Images">Images</option>
                <option value="Other">Other</option>
            </select>
        </div>
        <div class="modal-field">
            <label>Files</label>
            <div id="upload-drop-zone" class="upload-drop-zone">
                <span id="upload-drop-label">Click or drag files here</span>
                <input type="file" id="upload-file-input" multiple style="display:none;">
            </div>
            <div id="upload-file-list" class="upload-file-list"></div>
        </div>
        <div id="upload-progress-wrap" class="hidden">
            <div id="upload-vault-bar-track"><div id="upload-vault-bar"></div></div>
            <div id="upload-vault-status"></div>
        </div>
        <div class="modal-actions">
            <button id="btn-upload-cancel" class="tb-btn">Cancel</button>
            <button id="btn-upload-submit" class="primary-btn">Upload All</button>
        </div>
    </div>
</div>

<!-- ── CREATE COURSE MODAL ───────────────────────────────────────── -->
<div id="course-modal" class="modal hidden">
    <div class="modal-box">
        <h3>New Course</h3>
        <p style="color:#888;font-size:13px;margin-bottom:16px;">Creates the course folder with all category sub-folders (Notes, PDFs, Slides, Images, Other).</p>
        <div class="modal-field">
            <label>Course Name</label>
            <input type="text" id="course-name-input" class="form-control" placeholder="e.g. Database Systems" autocomplete="off">
        </div>
        <div class="modal-actions">
            <button id="btn-course-cancel" class="tb-btn">Cancel</button>
            <button id="btn-course-create" class="primary-btn">Create Course</button>
        </div>
    </div>
</div>

<div id="preview-modal" class="modal hidden">
    <div id="preview-box">
        <div id="preview-header">
            <span id="preview-title"></span>
            <div style="display:flex;gap:8px;align-items:center;">
                <button id="preview-edit" class="tb-btn primary-btn hidden">✎ Edit</button>
                <a id="preview-download" class="tb-btn" target="_blank">↓ Download</a>
                <button id="btn-preview-close" class="tb-btn danger-btn">✕</button>
            </div>
        </div>
        <div id="preview-body"></div>
    </div>
</div>

<!-- ── NSERVER PRINT DOCUMENT (populated on export) ─────────────────── -->
<div id="ns-print-doc"></div>

<!-- ── TOAST ─────────────────────────────────────────────────────── -->
<div id="toast-container"></div>

<script src="assets/js/marked.min.js"></script>
<script src="assets/js/turndown.js"></script>
<script src="assets/js/app.js"></script>
</body>
</html>
