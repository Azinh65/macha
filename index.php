<?php
// ─── Database Configuration ───────────────────────────────────────────────────
$db_host = getenv('DB_HOST') ?: 'localhost';
$db_user = getenv('DB_USER') ?: 'root';
$db_pass = getenv('DB_PASS') ?: '';
$db_name = getenv('DB_NAME') ?: 'poe_system';

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    die("Connection failed: " . htmlspecialchars($conn->connect_error));
}
$conn->set_charset('utf8mb4');

// ─── Auto-create table ────────────────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS evidences (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    adm           VARCHAR(30)  NOT NULL,
    evidence_type ENUM('video','portal','document','photo','audio') NOT NULL,
    title         VARCHAR(200) NOT NULL,
    description   TEXT,
    status        ENUM('pending','reviewed','approved','rejected') DEFAULT 'pending',
    submitted_at  DATETIME DEFAULT CURRENT_TIMESTAMP
)");

// ─── CSRF Token ───────────────────────────────────────────────────────────────
session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ─── Allowed Values ───────────────────────────────────────────────────────────
$allowed_types    = ['video', 'portal', 'document', 'photo', 'audio'];
$allowed_statuses = ['pending', 'reviewed', 'approved', 'rejected'];

$type_icons = [
    'video'    => '🎬',
    'portal'   => '🌐',
    'document' => '📄',
    'photo'    => '🖼️',
    'audio'    => '🎵',
];

$status_classes = [
    'pending'  => 'badge-amber',
    'reviewed' => 'badge-blue',
    'approved' => 'badge-green',
    'rejected' => 'badge-red',
];

// ─── Helpers ──────────────────────────────────────────────────────────────────
function esc(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

$success = '';
$error   = '';

// ─── Handle Upload ────────────────────────────────────────────────────────────
if (isset($_POST['upload'])) {
    if (!hash_equals($csrf_token, $_POST['csrf_token'] ?? '')) {
        $error = "Invalid security token. Please try again.";
    } else {
        $adm         = trim($_POST['adm']         ?? '');
        $type        = trim($_POST['type']        ?? '');
        $title       = trim($_POST['title']       ?? '');
        $description = trim($_POST['description'] ?? '');

        if (empty($adm) || empty($title)) {
            $error = "Admission number and title are required.";
        } elseif (!preg_match('/^[A-Za-z0-9\-\/]+$/', $adm)) {
            $error = "Admission number may only contain letters, numbers, hyphens, and slashes.";
        } elseif (!in_array($type, $allowed_types)) {
            $error = "Please select a valid evidence type.";
        } elseif (strlen($title) > 200) {
            $error = "Title must not exceed 200 characters.";
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO evidences (adm, evidence_type, title, description) VALUES (?, ?, ?, ?)"
            );
            $stmt->bind_param("ssss", $adm, $type, $title, $description);
            if ($stmt->execute()) {
                $success = "Evidence <strong>" . esc($title) . "</strong> uploaded successfully!";
                // clear POST values after success
                $_POST = [];
            } else {
                $error = "Upload failed. Please try again.";
            }
            $stmt->close();
        }
    }
}

// ─── Handle Delete ────────────────────────────────────────────────────────────
if (isset($_POST['delete_evidence'])) {
    if (!hash_equals($csrf_token, $_POST['csrf_token'] ?? '')) {
        $error = "Invalid security token.";
    } else {
        $del_id = (int) ($_POST['delete_id'] ?? 0);
        $stmt   = $conn->prepare("DELETE FROM evidences WHERE id = ?");
        $stmt->bind_param("i", $del_id);
        $stmt->execute();
        $stmt->close();
        $success = $conn->affected_rows > 0
            ? "Evidence record deleted."
            : "Record not found.";
    }
}

// ─── Handle Status Update ─────────────────────────────────────────────────────
if (isset($_POST['update_status'])) {
    if (!hash_equals($csrf_token, $_POST['csrf_token'] ?? '')) {
        $error = "Invalid security token.";
    } else {
        $upd_id     = (int) ($_POST['upd_id']     ?? 0);
        $new_status = trim($_POST['new_status'] ?? '');
        if (in_array($new_status, $allowed_statuses)) {
            $stmt = $conn->prepare("UPDATE evidences SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $new_status, $upd_id);
            $stmt->execute();
            $stmt->close();
            $success = "Status updated to <strong>" . esc($new_status) . "</strong>.";
        } else {
            $error = "Invalid status value.";
        }
    }
}

// ─── Search / Filter ──────────────────────────────────────────────────────────
$search        = trim($_GET['search']        ?? '');
$filter_type   = trim($_GET['filter_type']   ?? '');
$filter_status = trim($_GET['filter_status'] ?? '');
$sort          = in_array($_GET['sort'] ?? '', ['adm','title','evidence_type','status','submitted_at'])
                 ? $_GET['sort'] : 'submitted_at';
$order         = ($_GET['order'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

$where  = [];
$params = [];
$types  = '';

if ($search !== '') {
    $like     = "%$search%";
    $where[]  = "(adm LIKE ? OR title LIKE ? OR description LIKE ?)";
    $params[] = $like; $params[] = $like; $params[] = $like;
    $types   .= 'sss';
}
if (in_array($filter_type, $allowed_types)) {
    $where[]  = "evidence_type = ?";
    $params[] = $filter_type;
    $types   .= 's';
}
if (in_array($filter_status, $allowed_statuses)) {
    $where[]  = "status = ?";
    $params[] = $filter_status;
    $types   .= 's';
}

$sql = "SELECT * FROM evidences";
if ($where) $sql .= " WHERE " . implode(" AND ", $where);
$sql .= " ORDER BY $sort $order";

$stmt = $conn->prepare($sql);
if ($params) $stmt->bind_param($types, ...$params);
$stmt->execute();
$evidences = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$total = count($evidences);

// ─── Stats ────────────────────────────────────────────────────────────────────
$all_stmt = $conn->query("SELECT evidence_type, status, COUNT(*) cnt FROM evidences GROUP BY evidence_type, status");
$type_counts   = array_fill_keys($allowed_types, 0);
$status_counts = array_fill_keys($allowed_statuses, 0);
while ($row = $all_stmt->fetch_assoc()) {
    $type_counts[$row['evidence_type']] += $row['cnt'];
    $status_counts[$row['status']]      += $row['cnt'];
}
$grand_total = array_sum($type_counts);

// sort helper
$next_order = $order === 'ASC' ? 'DESC' : 'ASC';
$base_qs = http_build_query([
    'search'        => $search,
    'filter_type'   => $filter_type,
    'filter_status' => $filter_status,
]);
function sort_link(string $col, string $label, string $cur, string $nxt, string $qs): string {
    $arrow = $cur === $col ? ($nxt === 'ASC' ? ' ↓' : ' ↑') : '';
    $o = $cur === $col ? $nxt : 'ASC';
    return "<a href='?$qs&sort=$col&order=$o'>$label$arrow</a>";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>CDACC POE Upload System</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
/* ── Reset ── */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

:root {
    --bg:       #07090f;
    --bg2:      #0c0f1a;
    --surface:  #111520;
    --surface2: #181d2e;
    --border:   #1e2540;
    --accent:   #3b82f6;
    --accent2:  #06b6d4;
    --green:    #10b981;
    --amber:    #f59e0b;
    --red:      #ef4444;
    --text:     #e2e8f0;
    --muted:    #4b5680;
    --font:     'Outfit', sans-serif;
    --mono:     'JetBrains Mono', monospace;
    --radius:   12px;
}

body {
    font-family: var(--font);
    background: var(--bg);
    color: var(--text);
    min-height: 100vh;
    padding: 2rem 1.25rem;
}

body::before {
    content: '';
    position: fixed; inset: 0;
    background:
        radial-gradient(ellipse at 15% 10%, rgba(59,130,246,.06) 0%, transparent 45%),
        radial-gradient(ellipse at 85% 85%, rgba(6,182,212,.05) 0%, transparent 45%);
    pointer-events: none;
}

.wrapper { max-width: 1100px; margin: 0 auto; position: relative; }

/* ── Header ── */
.header {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 2.5rem;
    padding-bottom: 1.5rem;
    border-bottom: 1px solid var(--border);
}
.header-brand { display: flex; align-items: center; gap: 1rem; }
.header-logo {
    width: 44px; height: 44px; border-radius: 10px;
    background: linear-gradient(135deg, var(--accent), var(--accent2));
    display: flex; align-items: center; justify-content: center;
    font-size: 1.4rem;
}
.header-title h1 {
    font-size: 1.4rem; font-weight: 800; color: #fff; letter-spacing: -.3px;
}
.header-title p { font-size: .75rem; color: var(--muted); margin-top: .1rem; }
.header-date { font-family: var(--mono); font-size: .75rem; color: var(--muted); }

/* ── Alerts ── */
.alert {
    padding: .9rem 1.1rem; border-radius: var(--radius);
    margin-bottom: 1.5rem; font-size: .85rem; font-weight: 500;
    border-left: 3px solid; animation: slideDown .3s ease;
    display: flex; align-items: center; gap: .6rem;
}
.alert-success { background: rgba(16,185,129,.08); border-color: var(--green); color: #6ee7b7; }
.alert-error   { background: rgba(239,68,68,.08);  border-color: var(--red);   color: #fca5a5; }
@keyframes slideDown { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }

/* ── Two-col layout ── */
.layout { display: grid; grid-template-columns: 360px 1fr; gap: 1.5rem; margin-bottom: 1.5rem; }
@media(max-width: 820px) { .layout { grid-template-columns: 1fr; } }

/* ── Cards ── */
.card {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: var(--radius); padding: 1.5rem;
}
.card-header {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 1.25rem;
}
.card-title {
    font-size: .8rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: 1.5px; color: var(--accent);
    display: flex; align-items: center; gap: .5rem;
}
.card-title::before {
    content: ''; display: inline-block;
    width: 3px; height: 14px;
    background: linear-gradient(to bottom, var(--accent), var(--accent2));
    border-radius: 2px;
}

/* ── Form ── */
.form-group { margin-bottom: 1rem; }
.form-group label {
    display: block; font-size: .7rem; font-weight: 600;
    text-transform: uppercase; letter-spacing: 1px;
    color: var(--muted); margin-bottom: .4rem;
}
.form-control {
    width: 100%; background: var(--surface2); border: 1px solid var(--border);
    border-radius: 8px; color: var(--text); padding: .65rem .9rem;
    font-family: var(--font); font-size: .875rem; outline: none;
    transition: border-color .2s, box-shadow .2s;
}
.form-control:focus {
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(59,130,246,.12);
}
textarea.form-control { resize: vertical; min-height: 90px; }
select.form-control option { background: var(--surface2); }

.btn {
    display: inline-flex; align-items: center; justify-content: center; gap: .4rem;
    padding: .65rem 1.25rem; border: none; border-radius: 8px;
    cursor: pointer; font-family: var(--font); font-weight: 700;
    font-size: .82rem; letter-spacing: .4px; text-transform: uppercase;
    transition: opacity .15s, transform .1s; text-decoration: none;
}
.btn:hover   { opacity: .88; }
.btn:active  { transform: scale(.97); }
.btn-primary { background: linear-gradient(135deg, var(--accent), #2563eb); color: #fff; width: 100%; margin-top: .5rem; }
.btn-danger  { background: rgba(239,68,68,.15); color: var(--red); border: 1px solid rgba(239,68,68,.3); padding: .35rem .7rem; font-size: .72rem; }
.btn-ghost   { background: var(--surface2); color: var(--text); border: 1px solid var(--border); padding: .35rem .7rem; font-size: .72rem; }

/* ── Stats strip ── */
.stats {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
    gap: .75rem; margin-bottom: 1.5rem;
}
.stat {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: var(--radius); padding: 1rem; text-align: center;
    position: relative; overflow: hidden;
}
.stat::after {
    content: ''; position: absolute; top: 0; left: 0; right: 0; height: 2px;
    background: var(--stat-color, var(--accent));
}
.stat-num {
    font-size: 1.8rem; font-weight: 800; color: #fff; line-height: 1;
    font-family: var(--mono);
}
.stat-lbl { font-size: .65rem; color: var(--muted); margin-top: .35rem;
    text-transform: uppercase; letter-spacing: 1px; font-weight: 600; }

/* ── Toolbar ── */
.toolbar {
    display: flex; flex-wrap: wrap; gap: .75rem;
    align-items: flex-end; margin-bottom: 1.25rem;
}
.toolbar .form-group { flex: 1; min-width: 160px; margin-bottom: 0; }
.toolbar .form-control { width: 100%; }

/* ── Table ── */
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: .82rem; }
th, td { padding: .75rem 1rem; text-align: left; border-bottom: 1px solid var(--border); }
th {
    background: var(--surface2); font-size: .68rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: 1.5px; color: var(--muted);
    white-space: nowrap;
}
th a { color: var(--muted); text-decoration: none; }
th a:hover { color: var(--accent); }
tr:hover td { background: rgba(255,255,255,.015); }

.adm-no { font-family: var(--mono); font-size: .78rem; color: var(--accent2); font-weight: 500; }
.ev-title { font-weight: 600; }
.ev-desc { font-size: .75rem; color: var(--muted); margin-top: .15rem;
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

/* ── Badges ── */
.badge {
    display: inline-flex; align-items: center; gap: .3rem;
    padding: .2rem .65rem; border-radius: 20px;
    font-size: .7rem; font-weight: 700; text-transform: capitalize;
}
.badge-green { background: rgba(16,185,129,.12); color: #6ee7b7; }
.badge-blue  { background: rgba(59,130,246,.12);  color: #93c5fd; }
.badge-amber { background: rgba(245,158,11,.12);  color: #fcd34d; }
.badge-red   { background: rgba(239,68,68,.12);   color: #fca5a5; }

/* ── Type chip ── */
.type-chip {
    display: inline-flex; align-items: center; gap: .35rem;
    font-size: .75rem; font-weight: 600; color: var(--muted);
}

/* ── Actions ── */
.actions { display: flex; gap: .4rem; align-items: center; flex-wrap: wrap; }

/* ── Empty ── */
.empty { text-align: center; padding: 3rem 1rem; color: var(--muted); }
.empty .icon { font-size: 2.5rem; margin-bottom: .75rem; display: block; }

/* ── Status select inline ── */
.status-select {
    background: var(--surface2); border: 1px solid var(--border);
    border-radius: 6px; color: var(--text);
    font-family: var(--font); font-size: .75rem; padding: .25rem .5rem;
    outline: none; cursor: pointer;
}
.status-select:focus { border-color: var(--accent); }

/* ── Print ── */
@media print {
    body { background: #fff; color: #000; }
    .no-print { display: none !important; }
    .card { border: 1px solid #ccc; background: #fff; }
    th, td { border: 1px solid #ccc; }
    .badge { border: 1px solid #ccc; }
}
</style>
</head>
<body>
<div class="wrapper">

    <!-- Header -->
    <div class="header no-print">
        <div class="header-brand">
            <div class="header-logo">📋</div>
            <div class="header-title">
                <h1>CDACC POE System</h1>
                <p>Portfolio of Evidence Upload &amp; Management</p>
            </div>
        </div>
        <div class="header-date"><?= date('D, d M Y') ?></div>
    </div>

    <!-- Alerts -->
    <?php if ($success): ?>
        <div class="alert alert-success">✔ <?= $success ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error">✖ <?= esc($error) ?></div>
    <?php endif; ?>

    <!-- Two-col: Form + Stats -->
    <div class="layout">

        <!-- Upload Form -->
        <div class="card no-print">
            <div class="card-header">
                <div class="card-title">Upload Evidence</div>
            </div>
            <form method="POST" novalidate>
                <input type="hidden" name="csrf_token" value="<?= esc($csrf_token) ?>">

                <div class="form-group">
                    <label for="adm">Admission Number</label>
                    <input id="adm" type="text" name="adm" class="form-control"
                           placeholder="e.g. ADM-2024-001"
                           pattern="[A-Za-z0-9\-\/]+" required
                           value="<?= esc($_POST['adm'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label for="type">Evidence Type</label>
                    <select id="type" name="type" class="form-control" required>
                        <?php foreach ($allowed_types as $t): ?>
                        <option value="<?= esc($t) ?>" <?= ($_POST['type'] ?? 'video') === $t ? 'selected' : '' ?>>
                            <?= $type_icons[$t] ?> <?= ucfirst(esc($t)) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="title">Title</label>
                    <input id="title" type="text" name="title" class="form-control"
                           placeholder="Evidence title" required maxlength="200"
                           value="<?= esc($_POST['title'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label for="description">Description <span style="color:var(--muted)">(optional)</span></label>
                    <textarea id="description" name="description" class="form-control"
                              placeholder="Briefly describe this evidence…"><?= esc($_POST['description'] ?? '') ?></textarea>
                </div>
                <button type="submit" name="upload" class="btn btn-primary">
                    ⬆ Upload Evidence
                </button>
            </form>
        </div>

        <!-- Stats -->
        <div>
            <div class="stats">
                <div class="stat" style="--stat-color:#3b82f6">
                    <div class="stat-num" style="color:var(--accent)"><?= $grand_total ?></div>
                    <div class="stat-lbl">Total Submissions</div>
                </div>
                <div class="stat" style="--stat-color:#f59e0b">
                    <div class="stat-num" style="color:var(--amber)"><?= $status_counts['pending'] ?></div>
                    <div class="stat-lbl">Pending</div>
                </div>
                <div class="stat" style="--stat-color:#10b981">
                    <div class="stat-num" style="color:var(--green)"><?= $status_counts['approved'] ?></div>
                    <div class="stat-lbl">Approved</div>
                </div>
                <div class="stat" style="--stat-color:#ef4444">
                    <div class="stat-num" style="color:var(--red)"><?= $status_counts['rejected'] ?></div>
                    <div class="stat-lbl">Rejected</div>
                </div>
            </div>

            <!-- Type breakdown -->
            <div class="card">
                <div class="card-title" style="margin-bottom:1rem">By Evidence Type</div>
                <?php foreach ($allowed_types as $t): ?>
                <?php $pct = $grand_total > 0 ? round($type_counts[$t] / $grand_total * 100) : 0; ?>
                <div style="margin-bottom:.85rem">
                    <div style="display:flex;justify-content:space-between;font-size:.78rem;margin-bottom:.3rem">
                        <span><?= $type_icons[$t] ?> <?= ucfirst($t) ?></span>
                        <span style="font-family:var(--mono);color:var(--muted)"><?= $type_counts[$t] ?></span>
                    </div>
                    <div style="height:5px;background:var(--surface2);border-radius:99px;overflow:hidden">
                        <div style="width:<?= $pct ?>%;height:100%;background:linear-gradient(90deg,var(--accent),var(--accent2));border-radius:99px;transition:width .5s"></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Records Table -->
    <div class="card">
        <div class="card-header">
            <div class="card-title">Evidence Records</div>
            <button onclick="window.print()" class="btn btn-ghost no-print">⎙ Print</button>
        </div>

        <!-- Toolbar -->
        <form method="GET" class="toolbar no-print">
            <div class="form-group" style="flex:2">
                <label>Search</label>
                <input type="text" name="search" class="form-control"
                       placeholder="Adm no, title, description…"
                       value="<?= esc($search) ?>">
            </div>
            <div class="form-group">
                <label>Type</label>
                <select name="filter_type" class="form-control">
                    <option value="">All Types</option>
                    <?php foreach ($allowed_types as $t): ?>
                    <option value="<?= esc($t) ?>" <?= $filter_type === $t ? 'selected' : '' ?>>
                        <?= $type_icons[$t] ?> <?= ucfirst($t) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Status</label>
                <select name="filter_status" class="form-control">
                    <option value="">All Statuses</option>
                    <?php foreach ($allowed_statuses as $s): ?>
                    <option value="<?= esc($s) ?>" <?= $filter_status === $s ? 'selected' : '' ?>>
                        <?= ucfirst($s) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <input type="hidden" name="sort"  value="<?= esc($sort) ?>">
            <input type="hidden" name="order" value="<?= esc($order) ?>">
            <div class="form-group" style="justify-content:flex-end;min-width:auto">
                <label>&nbsp;</label>
                <button type="submit" class="btn btn-primary" style="margin:0;width:auto;padding:.65rem 1.1rem">Filter</button>
            </div>
            <?php if ($search || $filter_type || $filter_status): ?>
            <div class="form-group" style="justify-content:flex-end;min-width:auto">
                <label>&nbsp;</label>
                <a href="?" class="btn btn-ghost" style="padding:.65rem 1rem">Clear</a>
            </div>
            <?php endif; ?>
        </form>

        <!-- Table -->
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th><?= sort_link('adm',           'ADM No',      $sort, $next_order, $base_qs) ?></th>
                        <th><?= sort_link('evidence_type', 'Type',        $sort, $next_order, $base_qs) ?></th>
                        <th><?= sort_link('title',         'Title',       $sort, $next_order, $base_qs) ?></th>
                        <th><?= sort_link('status',        'Status',      $sort, $next_order, $base_qs) ?></th>
                        <th><?= sort_link('submitted_at',  'Submitted',   $sort, $next_order, $base_qs) ?></th>
                        <th class="no-print">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($evidences)): ?>
                    <tr><td colspan="6">
                        <div class="empty">
                            <span class="icon">📂</span>
                            No evidence records found.
                            <?= ($search || $filter_type || $filter_status)
                                ? '<br><a href="?" style="color:var(--accent)">Clear filters</a>' : '' ?>
                        </div>
                    </td></tr>
                <?php else: ?>
                    <?php foreach ($evidences as $row): ?>
                    <tr>
                        <td><span class="adm-no"><?= esc($row['adm']) ?></span></td>
                        <td>
                            <span class="type-chip">
                                <?= $type_icons[$row['evidence_type']] ?? '📎' ?>
                                <?= ucfirst(esc($row['evidence_type'])) ?>
                            </span>
                        </td>
                        <td>
                            <div class="ev-title"><?= esc($row['title']) ?></div>
                            <?php if ($row['description']): ?>
                            <div class="ev-desc"><?= esc($row['description']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge <?= $status_classes[$row['status']] ?? 'badge-blue' ?>">
                                <?= ucfirst(esc($row['status'])) ?>
                            </span>
                        </td>
                        <td style="color:var(--muted);font-size:.75rem;font-family:var(--mono)">
                            <?= date('d M Y', strtotime($row['submitted_at'])) ?>
                        </td>
                        <td class="no-print">
                            <div class="actions">
                                <!-- Quick status update -->
                                <form method="POST" style="display:inline">
                                    <input type="hidden" name="csrf_token" value="<?= esc($csrf_token) ?>">
                                    <input type="hidden" name="upd_id"     value="<?= (int)$row['id'] ?>">
                                    <select name="new_status" class="status-select"
                                            onchange="this.form.submit()" title="Change status">
                                        <?php foreach ($allowed_statuses as $s): ?>
                                        <option value="<?= esc($s) ?>" <?= $row['status'] === $s ? 'selected' : '' ?>>
                                            <?= ucfirst($s) ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="hidden" name="update_status">
                                    <noscript><button type="submit" class="btn btn-ghost">Update</button></noscript>
                                </form>
                                <!-- Delete -->
                                <form method="POST" onsubmit="return confirm('Delete evidence: <?= esc(addslashes($row['title'])) ?>?')">
                                    <input type="hidden" name="csrf_token"  value="<?= esc($csrf_token) ?>">
                                    <input type="hidden" name="delete_id"   value="<?= (int)$row['id'] ?>">
                                    <button type="submit" name="delete_evidence" class="btn btn-danger">✕</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($total > 0): ?>
        <p style="font-size:.73rem;color:var(--muted);margin-top:.75rem;text-align:right">
            Showing <?= $total ?> record<?= $total !== 1 ? 's' : '' ?>
        </p>
        <?php endif; ?>
    </div>

</div><!-- /wrapper -->

<!-- JS: auto-submit status select change -->
<script>
document.querySelectorAll('.status-select').forEach(sel => {
    sel.addEventListener('change', function() {
        // find hidden input and set it, then submit
        const form = this.closest('form');
        const hidden = form.querySelector('input[name="update_status"]');
        hidden.value = '1';
        form.submit();
    });
});
</script>

</body>
</html>