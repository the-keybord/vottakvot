<?php
/**
 * TikTak - Professor Dashboard
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

require_auth();

$user = current_user();
$pdo = get_db_connection();

// Fetch metrics & resources for this logged-in professor only
$stmt = $pdo->prepare("SELECT * FROM resources WHERE user_id = ? ORDER BY created_at DESC");
$stmt->execute([$user['id']]);
$resources = $stmt->fetchAll();

$totalActive = 0;
$totalExpired = 0;
$totalVisits = 0;

foreach ($resources as $res) {
    $totalVisits += (int)$res['visits_count'];
    if (is_resource_expired($res['expires_at'])) {
        $totalExpired++;
    } else {
        $totalActive++;
    }
}

$baseUrl = get_base_url();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <title>Professor Dashboard — <?= APP_NAME ?></title>
    <link rel="stylesheet" href="/assets/css/style.css">
</head>
<body>
    <div class="bg-ambient">
        <div class="ambient-orb orb-1"></div>
        <div class="ambient-orb orb-2"></div>
    </div>

    <!-- Header -->
    <header class="app-header">
        <a href="/" class="brand-link">
            <div class="brand-icon">⚡</div>
            <span><?= APP_NAME ?></span>
            <span class="brand-badge">Professor</span>
        </a>
        <div class="header-actions">
            <button type="button" class="btn btn-ghost btn-sm" onclick="openAgentApiModal()" style="font-size: 0.78rem; font-weight: 600;" title="Manage API Keys for AI Agents & CLI">🤖 Agent API</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="openModal('addTeacherModal')" style="font-size: 0.78rem; opacity: 0.75; font-weight: 500;" title="Create another teacher account">+ Teacher</button>
            <a href="/" target="_blank" class="btn btn-ghost btn-sm">Public Gateway ↗</a>
            <a href="/prof/logout.php" class="btn btn-danger btn-sm">Sign Out</a>
        </div>
    </header>

    <main class="main-wrapper">
        <div class="prof-container">
            <!-- Metrics Bar -->
            <div class="metrics-grid">
                <div class="metric-card">
                    <div class="metric-info">
                        <h3>Active Materials</h3>
                        <div class="metric-value"><?= number_format($totalActive) ?></div>
                    </div>
                    <div class="metric-icon" style="color: var(--accent-emerald);">●</div>
                </div>

                <div class="metric-card">
                    <div class="metric-info">
                        <h3>Total Student Clicks</h3>
                        <div class="metric-value"><?= number_format($totalVisits) ?></div>
                    </div>
                    <div class="metric-icon" style="color: var(--accent-primary);">⚡</div>
                </div>

                <div class="metric-card">
                    <div class="metric-info">
                        <h3>Expired Codes</h3>
                        <div class="metric-value"><?= number_format($totalExpired) ?></div>
                    </div>
                    <div class="metric-icon" style="color: var(--accent-rose);">⏱</div>
                </div>
            </div>

            <!-- Action Bar -->
            <div class="dashboard-header">
                <div>
                    <h1 class="dashboard-title">Your Codes &amp; Materials</h1>
                    <p style="color: var(--text-muted); font-size: 0.95rem;">Manage links, student notes, and live codes</p>
                </div>
                <div style="display: flex; gap: 0.75rem; align-items: center;">
                    <div style="position: relative;">
                        <input type="text" id="filterInput" class="form-control" placeholder="Search code or title..." style="padding-left: 2.2rem; min-width: 240px;">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 0.85rem; top: 50%; transform: translateY(-50%); color: var(--text-dim);"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    </div>
                    <button class="btn btn-primary" onclick="openModal('createModal')">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"></path></svg>
                        Create New Resource
                    </button>
                </div>
            </div>

            <!-- Diagnostic / Database Connection Monitor (Collapsible) -->
            <?php 
                $dbg = ($pdo instanceof PocketBasePDO) ? $pdo->lastQueryDebug : null;
                $typeCounts = [
                    'all' => count($resources),
                    'redirect' => 0,
                    'text' => 0,
                    'hosting' => 0,
                    'links' => 0,
                    'files' => 0,
                    'course' => 0,
                ];
                foreach ($resources as $r) {
                    $t = $r['type'] ?? 'redirect';
                    if (isset($typeCounts[$t])) {
                        $typeCounts[$t]++;
                    } else {
                        $typeCounts['redirect']++;
                    }
                }
            ?>
            <?php if ($pdo instanceof PocketBasePDO): ?>
            <details class="dashboard-db-status" style="margin-bottom: 1.25rem; background: rgba(15, 23, 42, 0.45); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 10px; padding: 0.6rem 1rem;">
                <summary style="font-size: 0.82rem; color: var(--text-dim); cursor: pointer; user-select: none; display: flex; align-items: center; justify-content: space-between;">
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <span style="color: #10b981; font-size: 0.75rem;">●</span>
                        <strong style="color: var(--text-main); font-weight: 600;">PocketBase Live</strong>
                        <span style="color: var(--text-muted); font-size: 0.78rem;">(<?= count($resources) ?> <?= count($resources) === 1 ? 'resource' : 'resources' ?> loaded)</span>
                    </div>
                    <span style="font-size: 0.75rem; color: var(--accent-cyan); display: inline-flex; align-items: center; gap: 0.25rem;">
                        Database Diagnostics ▾
                    </span>
                </summary>
                <div style="margin-top: 0.75rem; padding-top: 0.6rem; border-top: 1px solid rgba(255, 255, 255, 0.06); font-size: 0.8rem;">
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0.6rem; margin-bottom: 0.6rem;">
                        <div style="background: rgba(0, 0, 0, 0.25); padding: 0.5rem 0.75rem; border-radius: 6px;">
                            <div style="color: var(--text-dim); font-size: 0.7rem; text-transform: uppercase;">User ID</div>
                            <code style="color: #38bdf8; font-weight: 600;"><?= htmlspecialchars((string)($user['id'] ?? '')) ?></code>
                        </div>
                        <div style="background: rgba(0, 0, 0, 0.25); padding: 0.5rem 0.75rem; border-radius: 6px;">
                            <div style="color: var(--text-dim); font-size: 0.7rem; text-transform: uppercase;">Logged In As</div>
                            <div style="color: var(--text-main); font-weight: 600;"><?= htmlspecialchars($user['username'] ?? '') ?> (<?= htmlspecialchars($user['name'] ?? '') ?>)</div>
                        </div>
                        <div style="background: rgba(0, 0, 0, 0.25); padding: 0.5rem 0.75rem; border-radius: 6px;">
                            <div style="color: var(--text-dim); font-size: 0.7rem; text-transform: uppercase;">Collection</div>
                            <code style="color: var(--accent-cyan);"><?= htmlspecialchars($dbg['collection'] ?? 'tiktak_resources') ?></code>
                        </div>
                        <div style="background: rgba(0, 0, 0, 0.25); padding: 0.5rem 0.75rem; border-radius: 6px;">
                            <div style="color: var(--text-dim); font-size: 0.7rem; text-transform: uppercase;">Status</div>
                            <span style="color: #10b981; font-weight: 600;">HTTP <?= htmlspecialchars((string)($dbg['last_http_code'] ?? '200')) ?> OK</span>
                        </div>
                    </div>
                    <?php if ($dbg): ?>
                        <pre style="margin: 0; padding: 0.6rem; background: rgba(0,0,0,0.45); border-radius: 6px; font-size: 0.75rem; color: #a5f3fc; overflow-x: auto; max-height: 160px;"><?= htmlspecialchars(json_encode([
                            'session_user_id' => $_SESSION['tiktak_user_id'] ?? null,
                            'query_debug' => $dbg
                        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>

            <!-- Dashboard Filter & Sorting Controls Toolbar -->
            <div class="dashboard-controls-bar">
                <div class="type-filter-group" id="typeFilterContainer">
                    <button type="button" class="filter-chip-btn active" data-type="all">
                        <span>All</span>
                        <span class="chip-count" id="count-all"><?= $typeCounts['all'] ?></span>
                    </button>
                    <button type="button" class="filter-chip-btn" data-type="redirect">
                        <span>🔗 Links</span>
                        <span class="chip-count" id="count-redirect"><?= $typeCounts['redirect'] ?></span>
                    </button>
                    <button type="button" class="filter-chip-btn" data-type="text">
                        <span>📝 Notes</span>
                        <span class="chip-count" id="count-text"><?= $typeCounts['text'] ?></span>
                    </button>
                    <button type="button" class="filter-chip-btn" data-type="hosting">
                        <span>🌐 Micro-host</span>
                        <span class="chip-count" id="count-hosting"><?= $typeCounts['hosting'] ?></span>
                    </button>
                    <button type="button" class="filter-chip-btn" data-type="links">
                        <span>📑 Link Lists</span>
                        <span class="chip-count" id="count-links"><?= $typeCounts['links'] ?></span>
                    </button>
                    <button type="button" class="filter-chip-btn" data-type="files">
                        <span>📁 Files</span>
                        <span class="chip-count" id="count-files"><?= $typeCounts['files'] ?></span>
                    </button>
                </div>

                <div class="sort-controls-group">
                    <span class="sort-label">Sort:</span>
                    <div class="sort-buttons" id="sortButtonsContainer">
                        <button type="button" class="sort-btn active" data-sort="newest" title="Newest created first">
                            🕒 Newest
                        </button>
                        <button type="button" class="sort-btn" data-sort="oldest" title="Oldest created first">
                            ⏳ Oldest
                        </button>
                        <button type="button" class="sort-btn" data-sort="visits" title="Most visited first">
                            🔥 Visits
                        </button>
                        <button type="button" class="sort-btn" data-sort="title" title="Title alphabetically">
                            🔤 Title
                        </button>
                        <button type="button" class="sort-btn" data-sort="code" title="Code alphabetically">
                            🏷️ Code
                        </button>
                    </div>
                    <div class="results-badge" id="resultsCountBadge">
                        Showing <strong id="visibleCount" style="color: var(--accent-cyan);"><?= count($resources) ?></strong> of <?= count($resources) ?>
                    </div>
                </div>
            </div>

            <!-- Resources Table -->
            <div class="resources-table-container">
                <?php if (empty($resources)): ?>
                    <div style="padding: 4rem 2rem; text-align: center; color: var(--text-muted);">
                        <div style="font-size: 3rem; margin-bottom: 1rem;">📦</div>
                        <h3 style="font-size: 1.3rem; margin-bottom: 0.5rem; color: var(--text-main);">No resources created yet</h3>
                        <p style="margin-bottom: 1.5rem;">Click below to generate your first student access code.</p>
                        <button class="btn btn-primary" onclick="openModal('createModal')">Generate First Code</button>
                    </div>
                <?php else: ?>
                    <table class="resources-table">
                        <thead>
                            <tr>
                                <th>Code &amp; Link</th>
                                <th>Type</th>
                                <th>Title / Preview</th>
                                <th>Status / Expiry</th>
                                <th>Visits</th>
                                <th style="text-align: right; white-space: nowrap; width: 1%;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resources as $index => $r): ?>
                                <?php 
                                    $expInfo = format_expiry_status($r['expires_at']);
                                    $fullUrl = $baseUrl . '/code=' . $r['code'];
                                    if ($r['type'] === 'redirect') {
                                        $preview = $r['content_link'];
                                    } elseif ($r['type'] === 'text') {
                                        $preview = mb_strimwidth($r['content_text'] ?? '', 0, 60, '...');
                                    } elseif ($r['type'] === 'hosting') {
                                        $sStats = get_site_summary($r['code']);
                                        $preview = "Web Directory: sites/{$r['code']}/ • {$sStats['total_files']} files ({$sStats['total_size_formatted']})";
                                        $ghInfo = !empty($r['content_link']) ? json_decode($r['content_link'], true) : null;
                                        if (is_array($ghInfo) && !empty($ghInfo['owner']) && !empty($ghInfo['repo'])) {
                                            $preview .= " • GitHub: {$ghInfo['owner']}/{$ghInfo['repo']}@" . ($ghInfo['branch'] ?? 'main');
                                        }
                                    } elseif ($r['type'] === 'links') {
                                        $linksData = json_decode($r['content_text'] ?? '[]', true) ?: [];
                                        $lCount = count($linksData);
                                        $preview = "Link List: {$lCount} " . ($lCount === 1 ? 'button' : 'buttons');
                                        if ($lCount > 0 && !empty($linksData[0]['title'])) {
                                            $preview .= " • " . mb_strimwidth($linksData[0]['title'], 0, 35, '...');
                                        }
                                    } elseif ($r['type'] === 'course') {
                                        $cData = json_decode($r['content_text'] ?? '', true);
                                        $cCards = (is_array($cData) && isset($cData['cards']) && is_array($cData['cards'])) ? count($cData['cards']) : 0;
                                        $fStats = get_resource_files_summary($pdo, $r['id']);
                                        $preview = "Course Hub • {$cCards} link " . ($cCards === 1 ? 'card' : 'cards') . " • {$fStats['total_files']} files ({$fStats['total_size_formatted']})";
                                    } else {
                                        $fStats = get_resource_files_summary($pdo, $r['id']);
                                        $preview = "MinIO folder: {$r['code']}/ • {$fStats['total_files']} files ({$fStats['total_size_formatted']})";
                                    }
                                ?>
                                <tr id="resource-row-<?= $r['id'] ?>" 
                                    class="resource-item-row" 
                                    data-id="<?= htmlspecialchars((string)$r['id']) ?>"
                                    data-code="<?= htmlspecialchars(strtoupper($r['code'])) ?>" 
                                    data-title="<?= htmlspecialchars(mb_strtolower($r['title'] ?: 'untitled')) ?>"
                                    data-type="<?= htmlspecialchars($r['type']) ?>"
                                    data-visits="<?= (int)($r['visits_count'] ?? 0) ?>"
                                    data-created="<?= htmlspecialchars($r['created_at']) ?>"
                                    data-order="<?= $index ?>">
                                    <td>
                                        <div class="resource-code-cell">
                                            <span><?= htmlspecialchars($r['code']) ?></span>
                                            <button class="copy-btn-mini" onclick="copyToClipboard('<?= $fullUrl ?>', 'Access link copied!')" title="Copy full URL">
                                                Copy
                                            </button>
                                        </div>
                                        <div style="font-size: 0.78rem; color: var(--text-dim); margin-top: 0.2rem;">
                                            <a href="/code=<?= $r['code'] ?>" target="_blank" style="color: inherit; text-decoration: none;">
                                                /code=<?= $r['code'] ?> ↗
                                            </a>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($r['type'] === 'redirect'): ?>
                                            <span class="badge badge-redirect">🔗 Link</span>
                                        <?php elseif ($r['type'] === 'text'): ?>
                                            <span class="badge badge-text">📝 Note</span>
                                        <?php elseif ($r['type'] === 'hosting'): ?>
                                            <span class="badge badge-hosting">🌐 Micro-host</span>
                                        <?php elseif ($r['type'] === 'links'): ?>
                                            <span class="badge badge-links">📑 Link List</span>
                                        <?php elseif ($r['type'] === 'course'): ?>
                                            <span class="badge badge-course">🎓 Course</span>
                                        <?php else: ?>
                                            <span class="badge badge-files">📁 File Console</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; color: var(--text-main); margin-bottom: 0.15rem;">
                                            <?= htmlspecialchars($r['title'] ?: 'Untitled') ?>
                                        </div>
                                        <?php 
                                            $cRaw = $r['created_at'] ?? '';
                                            $cTime = !empty($cRaw) ? strtotime($cRaw) : false;
                                            $cDisplay = $cTime ? date('Y-m-d H:i', $cTime) : '2022-01-01 00:00';
                                        ?>
                                        <div style="margin-bottom: 0.35rem;">
                                            <button type="button" 
                                                    id="btn-date-<?= $r['id'] ?>"
                                                    class="btn-date-inline"
                                                    onclick="openEditDateModal('<?= $r['id'] ?>', '<?= htmlspecialchars($r['code']) ?>', '<?= htmlspecialchars($r['created_at']) ?>')" 
                                                    title="Click to change creation date" 
                                                    style="background: rgba(255, 255, 255, 0.05); border: 1px solid var(--border-color); border-radius: 4px; padding: 0.1rem 0.4rem; cursor: pointer; display: inline-flex; align-items: center; gap: 0.3rem; color: var(--text-dim); font-size: 0.74rem; font-family: var(--font-mono); transition: all 0.15s ease;">
                                                <span>📅 <?= $cDisplay ?></span>
                                                <span style="font-size: 0.65rem; opacity: 0.7;">✏️</span>
                                            </button>
                                        </div>
                                        <div style="font-size: 0.82rem; color: var(--text-muted); max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                            <?= htmlspecialchars($preview) ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="display: flex; flex-direction: column; gap: 0.35rem; align-items: flex-start;">
                                            <span class="badge <?= $expInfo['badge_class'] ?>" id="expiry-badge-<?= $r['id'] ?>">
                                                <?= htmlspecialchars($expInfo['label']) ?>
                                            </span>
                                            <?php if ($expInfo['is_expired']): ?>
                                                <button class="btn-extend-expiry" onclick="extendExpiry('<?= $r['id'] ?>', 2)" title="Extend code validity by +2 hours">
                                                    <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                    <span>+2 Hours</span>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <span style="font-family: var(--font-mono); font-weight: 600;"><?= number_format($r['visits_count']) ?></span>
                                    </td>

                                    <td style="text-align: right; white-space: nowrap; width: 1%;">
                                        <div style="display: inline-flex; gap: 0.4rem; align-items: center; justify-content: flex-end; flex-wrap: nowrap; white-space: nowrap;">
                                            <?php if ($r['type'] === 'hosting'): ?>
                                                <button class="btn btn-primary btn-sm" style="white-space: nowrap; flex-shrink: 0;" onclick="openSiteManager('<?= $r['code'] ?>', '<?= htmlspecialchars(addslashes($r['title'])) ?>')" title="Manage Hosted Web Directory & Files" aria-label="Manage Site">
                                                    ⚙️
                                                </button>
                                            <?php endif; ?>
                                            <button class="btn btn-secondary btn-sm" style="white-space: nowrap; flex-shrink: 0;" onclick="showQrCode('<?= $r['code'] ?>', '<?= $fullUrl ?>')" title="Show QR Code for Classroom">
                                                QR
                                            </button>
                                            <button class="btn btn-secondary btn-sm" style="white-space: nowrap; flex-shrink: 0;" onclick='openEditModal(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' title="Edit Material">
                                                Edit
                                            </button>
                                            <button class="btn btn-danger btn-sm" style="white-space: nowrap; flex-shrink: 0;" onclick="deleteResource('<?= $r['id'] ?>', '<?= $r['code'] ?>')" title="Delete Code">
                                                ✕
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <!-- Create Resource Modal -->
    <div id="createModal" class="modal-backdrop">
        <div class="modal-box modal-box-wide">
            <div class="modal-header">
                <h2 class="modal-title">Create New Resource</h2>
                <button class="modal-close" onclick="closeModal('createModal')">&times;</button>
            </div>
            <form id="resourceForm" autocomplete="off">
                <div class="modal-body">
                    <!-- Type Selection Tabs (5 Options) -->
                    <label class="form-label">Resource Type</label>
                    <div class="type-selector-tabs">
                        <div class="type-tab active" data-type="redirect">
                            <span>🔗</span>
                            <span>Redirect Link</span>
                        </div>
                        <div class="type-tab" data-type="text">
                            <span>📝</span>
                            <span>Shared Note</span>
                        </div>
                        <div class="type-tab" data-type="links">
                            <span>📑</span>
                            <span>Link List</span>
                        </div>
                        <div class="type-tab" data-type="files">
                            <span>📁</span>
                            <span>File Console</span>
                        </div>
                        <div class="type-tab" data-type="hosting">
                            <span>🌐</span>
                            <span>Micro-hosting</span>
                        </div>
                        <div class="type-tab" data-type="course">
                            <span>🎓</span>
                            <span>Course Hub</span>
                        </div>
                    </div>

                    <!-- Access Code Generator -->
                    <div class="form-group">
                        <label class="form-label" for="inputCode">Access Code</label>
                        <div style="display: flex; gap: 0.5rem;">
                            <input 
                                type="text" 
                                id="inputCode" 
                                name="code" 
                                class="form-control" 
                                style="font-family: var(--font-mono); font-size: 1.15rem; font-weight: 700; letter-spacing: 0.12em; text-transform: uppercase;"
                                maxlength="<?= CODE_MAX_LENGTH ?>" 
                                placeholder="e.g. CS-101 or click 🎲 Random"
                                autocomplete="off"
                                required
                            >
                            <button type="button" id="btnGenerateCode" class="btn btn-secondary" title="Randomize 6-character code">
                                🎲 Random
                            </button>
                        </div>
                        <span style="font-size: 0.78rem; color: var(--text-dim);">Allowed: <code>A–Z</code>, <code>0–9</code>, and <code>-</code> (<?= CODE_MIN_LENGTH ?>–<?= CODE_MAX_LENGTH ?> chars, default random is <?= CODE_DEFAULT_LENGTH ?>). Access via <code style="color: var(--accent-cyan);">tik.tak.md/code=CODE</code></span>
                    </div>

                    <!-- Title -->
                    <div class="form-group">
                        <label class="form-label" for="inputTitle">Title / Reference Label</label>
                        <input type="text" id="inputTitle" name="title" class="form-control" placeholder="e.g. Week 4 Lecture Slides, Web Quiz, or Submissions" autocomplete="off">
                    </div>

                    <!-- Redirect URL Field -->
                    <div id="fieldRedirectLink" class="form-group">
                        <label class="form-label" for="inputLink">Destination Link (URL)</label>
                        <input type="url" id="inputLink" name="link" class="form-control" placeholder="https://drive.google.com/... or https://classroom.google.com/..." autocomplete="off" required>
                    </div>

                    <!-- Shared Text Field -->
                    <div id="fieldTextContent" class="form-group" style="display: none;">
                        <label class="form-label" for="inputText">Shared Text Content (Dontpad Style)</label>
                        <textarea id="inputText" name="text" class="form-control" placeholder="Type or paste student instructions, code snippets, notes..." autocomplete="off"></textarea>
                    </div>

                    <!-- File Console Info Notice -->
                    <div id="fieldFilesInfo" class="form-group" style="display: none;">
                        <div class="files-setup-notice">
                            <div class="notice-badge">⚡ MinIO Bucket Integration</div>
                            <p>Creates an isolated folder in MinIO for code <strong id="filesNoticeCode" class="view-code-tag">...</strong>. Anyone with this code can upload (anonymously) &amp; download files up to 500 MB. Files are organized by date, and only you (the professor) can delete files.</p>
                        </div>
                    </div>

                    <!-- Micro-hosting Web Directory Field -->
                    <div id="fieldHostingContent" class="form-group" style="display: none;">
                        <div class="hosting-create-box">
                            <div class="hosting-guide-header">
                                <div style="display: flex; align-items: center; justify-content: space-between;">
                                    <div style="font-weight: 700; color: var(--accent-cyan); font-size: 0.95rem;">🌐 Web Directory &amp; Micro-site Hosting</div>
                                    <span class="badge badge-hosting" style="font-size: 0.75rem;">Server Root: sites/<span id="hostingNoticeCode">...</span>/</span>
                                </div>
                                <p style="font-size: 0.84rem; color: var(--text-muted); margin-top: 0.4rem; line-height: 1.5;">
                                    Creates an isolated web directory. You can paste your <code>index.php</code> code below, pick a template, or upload multiple files and .ZIP archives after creation.
                                </p>
                            </div>

                            <div class="template-presets-bar">
                                <span style="font-size: 0.76rem; font-weight: 600; color: var(--text-dim); text-transform: uppercase;">Templates:</span>
                                <button type="button" class="preset-pill" onclick="applySiteTemplate('starter')">⚡ Default Starter</button>
                                <button type="button" class="preset-pill" onclick="applySiteTemplate('quiz')">📝 Interactive Form</button>
                                <button type="button" class="preset-pill" onclick="applySiteTemplate('canvas')">🎨 Canvas Graphics</button>
                                <button type="button" class="preset-pill" onclick="applySiteTemplate('api')">⚙️ JSON API</button>
                                <button type="button" class="preset-pill" onclick="applySiteTemplate('blank')">📄 Blank PHP</button>
                            </div>

                            <div style="margin-top: 0.75rem;">
                                <label class="form-label" style="display: flex; justify-content: space-between; align-items: center;" for="inputHostingCode">
                                    <span>index.php Content</span>
                                    <span style="font-size: 0.75rem; color: var(--text-dim); font-weight: normal;">PHP &amp; HTML supported</span>
                                </label>
                                <textarea 
                                    id="inputHostingCode" 
                                    name="hosting_code" 
                                    class="form-control code-editor-textarea" 
                                    rows="9" 
                                    spellcheck="false" 
                                    placeholder="Type or paste your index.php code here..."
                                    autocomplete="off"
                                ></textarea>
                            </div>

                            <div style="margin-top: 0.85rem; background: rgba(0, 0, 0, 0.2); border: 1px solid var(--border-color); border-radius: 8px; padding: 0.75rem 0.95rem;">
                                <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-size: 0.88rem; font-weight: 600; color: var(--accent-cyan); user-select: none;">
                                    <input type="checkbox" id="inputEnableGithubSync" onchange="document.getElementById('createGithubFieldsContainer').style.display = this.checked ? 'grid' : 'none'">
                                    <span>🐙 Enable GitHub Sync (Optional)</span>
                                </label>
                                <div id="createGithubFieldsContainer" style="display: none; margin-top: 0.85rem; gap: 0.65rem;">
                                    <div>
                                        <label class="form-label" for="inputGithubRepo" style="font-size: 0.8rem;">GitHub Repo URL or <code>owner/repo</code></label>
                                        <input type="text" id="inputGithubRepo" class="form-control" placeholder="e.g. https://github.com/username/my-site or username/my-site" autocomplete="off">
                                    </div>
                                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.65rem;">
                                        <div>
                                            <label class="form-label" for="inputGithubBranch" style="font-size: 0.8rem;">Branch</label>
                                            <input type="text" id="inputGithubBranch" class="form-control" placeholder="main" autocomplete="off">
                                        </div>
                                        <div>
                                            <label class="form-label" for="inputGithubSubdir" style="font-size: 0.8rem;">Subfolder (Optional)</label>
                                            <input type="text" id="inputGithubSubdir" class="form-control" placeholder="e.g. dist or labs/week1" autocomplete="off">
                                        </div>
                                    </div>
                                    <div>
                                        <label class="form-label" for="inputGithubToken" style="font-size: 0.8rem;">GitHub Token (Optional, for private repos)</label>
                                        <input type="password" id="inputGithubToken" class="form-control" placeholder="ghp_... or github_pat_..." autocomplete="new-password">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Link List Builder Field -->
                    <div id="fieldLinksContent" class="form-group" style="display: none;">
                        <div class="link-builder-wrapper">
                            <div class="link-builder-header">
                                <div>
                                    <div style="font-weight: 700; color: var(--accent-cyan); font-size: 0.95rem;">📑 Link List Buttons</div>
                                    <p style="font-size: 0.84rem; color: var(--text-muted); margin-top: 0.2rem;">
                                        Add interactive buttons that redirect students to other links or TikTak access codes.
                                    </p>
                                </div>
                                <button type="button" class="btn btn-secondary btn-sm" id="btnCreateAddLink">
                                    + Add Button
                                </button>
                            </div>
                            <div id="createLinksContainer" class="link-items-list">
                                <!-- Dynamic link items -->
                            </div>
                        </div>
                    </div>

                    <!-- Course Hub Info Notice -->
                    <div id="fieldCourseContent" class="form-group" style="display: none;">
                        <div style="background: rgba(99, 102, 241, 0.05); border: 1.5px solid rgba(99, 102, 241, 0.25); border-radius: var(--radius-md); padding: 1.15rem 1.25rem;">
                            <div style="display: flex; gap: 0.85rem; align-items: flex-start;">
                                <span style="font-size: 1.8rem; line-height: 1;">🎓</span>
                                <div>
                                    <strong style="color: var(--text-main); font-size: 1rem; display: block; margin-bottom: 0.35rem;">Classroom Launchpad &amp; File Manager</strong>
                                    <p style="font-size: 0.88rem; color: var(--text-muted); margin: 0; line-height: 1.5;">
                                        Combines your classroom link cards (Scratch, Google Slides, quizzes, meet links) and downloadable course materials (worksheets, starter zips, templates) under a single code.
                                    </p>
                                    <div style="margin-top: 0.65rem; font-size: 0.82rem; color: var(--accent-primary); font-weight: 600;">
                                        💡 You can add link cards and upload files directly on the live page in <strong>Teacher Edit Mode</strong>!
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Expiration Delay Presets -->
                    <div class="form-group">
                        <label class="form-label">Expiration Delay</label>
                        <div class="chips-grid">
                            <div class="chip active expiry-chip" data-preset="never">Never</div>
                            <div class="chip expiry-chip" data-preset="1h">1 Hour</div>
                            <div class="chip expiry-chip" data-preset="6h">6 Hours</div>
                            <div class="chip expiry-chip" data-preset="24h">24 Hours</div>
                            <div class="chip expiry-chip" data-preset="3d">3 Days</div>
                            <div class="chip expiry-chip" data-preset="7d">7 Days</div>
                            <div class="chip expiry-chip" data-preset="30d">30 Days</div>
                            <div class="chip expiry-chip" data-preset="custom">Custom Date</div>
                        </div>
                    </div>

                    <div id="customExpiryContainer" class="form-group" style="display: none;">
                        <label class="form-label" for="inputCustomExpiry">Select Custom Expiry Date &amp; Time</label>
                        <input type="datetime-local" id="inputCustomExpiry" class="form-control">
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('createModal')">Cancel</button>
                    <button type="submit" id="btnSubmitResource" class="btn btn-primary">Create Resource</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Resource Modal -->
    <div id="editModal" class="modal-backdrop">
        <div class="modal-box">
            <div class="modal-header">
                <h2 class="modal-title">Edit Resource</h2>
                <button class="modal-close" onclick="closeModal('editModal')">&times;</button>
            </div>
            <form onsubmit="handleEditSubmit(event)" autocomplete="off">
                <input type="hidden" id="editId">
                <input type="hidden" id="editType">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label" for="editCode" style="display: flex; justify-content: space-between; align-items: center;">
                            <span>Access Code (<?= CODE_MIN_LENGTH ?>–<?= CODE_MAX_LENGTH ?> chars: A–Z, 0–9, -)</span>
                            <button type="button" class="btn btn-secondary btn-sm" style="padding: 0.15rem 0.5rem; font-size: 0.75rem;" onclick="generateNewEditCode()">🎲 Randomize</button>
                        </label>
                        <input type="text" id="editCode" class="form-control" maxlength="<?= CODE_MAX_LENGTH ?>" style="font-family: var(--font-mono); font-weight: 700; letter-spacing: 0.1em; text-transform: uppercase;" autocomplete="off" required>
                        <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">
                            Changing the code updates the access URL and automatically migrates all files, storage, and site directories.
                        </span>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="editTitle">Title</label>
                        <input type="text" id="editTitle" class="form-control" autocomplete="off" required>
                    </div>
                    <div id="editFieldLink" class="form-group">
                        <label class="form-label" for="editInputLink">Destination URL</label>
                        <input type="url" id="editInputLink" class="form-control" autocomplete="off">
                    </div>
                    <div id="editFieldText" class="form-group">
                        <label class="form-label" for="editInputText">Text Note Content</label>
                        <textarea id="editInputText" class="form-control" autocomplete="off"></textarea>
                    </div>
                    <div id="editFieldFiles" class="form-group" style="display: none;">
                        <p style="font-size: 0.88rem; color: var(--text-muted); background: var(--bg-glass); padding: 0.75rem 1rem; border-radius: var(--radius-sm); border: 1px solid var(--border-color);">
                            📁 <strong>MinIO File Console:</strong> To upload, download, or delete files, visit the <a id="editConsoleLink" href="#" target="_blank" style="color: var(--accent-cyan); font-weight: 600;">File Console Interface ↗</a>.
                        </p>
                    </div>
                    <div id="editFieldHosting" class="form-group" style="display: none;">
                        <div style="font-size: 0.88rem; color: var(--text-muted); background: var(--bg-glass); padding: 0.85rem 1rem; border-radius: var(--radius-sm); border: 1px solid var(--border-color); display: flex; align-items: center; justify-content: space-between; gap: 1rem;">
                            <div>
                                🌐 <strong>Micro-hosting Directory:</strong> Edit code, upload files, or view preview in the Site Manager.
                            </div>
                            <button type="button" class="btn btn-primary btn-sm" id="btnEditOpenManager">
                                Open Manager ⚙️
                            </button>
                        </div>
                    </div>
                    <div id="editFieldLinks" class="form-group" style="display: none;">
                        <div class="link-builder-wrapper">
                            <div class="link-builder-header">
                                <div>
                                    <div style="font-weight: 700; color: var(--accent-cyan); font-size: 0.95rem;">📑 Edit Link Buttons</div>
                                    <p style="font-size: 0.84rem; color: var(--text-muted); margin-top: 0.2rem;">
                                        Add, edit, or remove destination buttons for this link list.
                                    </p>
                                </div>
                                <button type="button" class="btn btn-secondary btn-sm" id="btnEditAddLink">
                                    + Add Button
                                </button>
                            </div>
                            <div id="editLinksContainer" class="link-items-list">
                                <!-- Dynamic link items -->
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('editModal')">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Creation Date Modal -->
    <div id="editDateModal" class="modal-backdrop">
        <div class="modal-box" style="max-width: 420px;">
            <div class="modal-header">
                <h2 class="modal-title" style="font-size: 1.15rem;">Edit Creation Date</h2>
                <button class="modal-close" onclick="closeModal('editDateModal')">&times;</button>
            </div>
            <form onsubmit="handleDateSubmit(event)" autocomplete="off">
                <input type="hidden" id="editDateResourceId">
                <div class="modal-body" style="display: grid; gap: 1rem;">
                    <p style="font-size: 0.84rem; color: var(--text-muted); margin: 0; line-height: 1.45;">
                        Update creation date for <strong id="editDateResourceCode" style="color: var(--accent-cyan); font-family: var(--font-mono);">...</strong>. This controls sorting by newest/oldest on your dashboard.
                    </p>
                    <div class="form-group" style="margin: 0;">
                        <label class="form-label" for="inputResourceDate" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
                            <span>Creation Date &amp; Time</span>
                            <button type="button" class="btn btn-secondary btn-sm" style="padding: 0.15rem 0.5rem; font-size: 0.74rem;" onclick="setEditDateToToday()">
                                📅 Today (Now)
                            </button>
                        </label>
                        <input type="datetime-local" id="inputResourceDate" class="form-control" autocomplete="off" required style="font-family: var(--font-mono);">
                    </div>
                </div>
                <div class="modal-footer" style="display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1rem;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('editDateModal')">Cancel</button>
                    <button type="submit" id="btnSaveResourceDate" class="btn btn-primary btn-sm">Save Date</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Micro-hosting Site Manager Modal -->
    <div id="siteManagerModal" class="modal-backdrop modal-backdrop-full">
        <div class="modal-box modal-box-large">
            <div class="modal-header site-modal-header">
                <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
                    <span class="badge badge-hosting" style="font-size: 0.85rem;">🌐 Micro-host</span>
                    <h2 class="modal-title" id="siteModalTitle" style="font-size: 1.25rem;">Site Manager</h2>
                    <code id="siteModalCode" class="view-code-tag">...</code>
                </div>
                <div class="site-header-actions">
                    <button type="button" id="btnHeaderGithubPull" class="btn btn-primary btn-sm" onclick="syncSiteFromGithub()" style="display: none;" title="Pull latest files from linked GitHub repo">
                        🔄 Pull GitHub
                    </button>
                    <a id="siteModalOpenLink" href="#" target="_blank" class="btn btn-secondary btn-sm" title="Open live site in new tab">
                        <span>Open Live Site ↗</span>
                    </a>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="downloadSiteZip()" title="Download entire site as ZIP archive">
                        📦 Export ZIP
                    </button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="deleteAllSiteFiles()" title="Delete all files in this micro-hosting directory">
                        🗑️ Delete All Files
                    </button>
                    <button class="modal-close" onclick="closeModal('siteManagerModal')">&times;</button>
                </div>
            </div>

            <!-- Site Toolbar & Navigation Tabs -->
            <div class="site-toolbar">
                <div class="site-nav-tabs">
                    <button type="button" class="site-tab-btn active" data-view="editor" onclick="switchSiteView('editor')">
                        📝 Code Editor
                    </button>
                    <button type="button" class="site-tab-btn" data-view="files" onclick="switchSiteView('files')">
                        📂 Files &amp; Upload (<span id="siteFilesCount">0</span>)
                    </button>
                    <button type="button" class="site-tab-btn" data-view="preview" onclick="switchSiteView('preview')">
                        👁️ Live Preview
                    </button>
                    <button type="button" class="site-tab-btn" data-view="github" onclick="switchSiteView('github')">
                        🐙 GitHub Sync <span id="siteGithubStatusDot" style="display: none; color: #10b981;">●</span>
                    </button>
                </div>

                <div class="site-toolbar-meta" id="siteToolbarMeta">
                    <span id="siteTotalSizeFormatted" style="font-size: 0.82rem; color: var(--text-muted);">0 B</span>
                </div>
            </div>

            <div class="modal-body site-modal-body">
                <!-- View 1: Editor & File Tree -->
                <div id="siteViewEditor" class="site-view-panel active">
                    <div class="site-editor-layout">
                        <!-- Files Quick Sidebar -->
                        <div class="site-sidebar">
                            <div class="site-sidebar-header">
                                <span>Site Files</span>
                                <div style="display: flex; gap: 0.3rem;">
                                    <button type="button" class="btn-mini" onclick="promptNewFile()" title="Create New File">+ File</button>
                                    <button type="button" class="btn-mini" onclick="promptNewFolder()" title="Create New Folder">+ Dir</button>
                                </div>
                            </div>
                            <div id="siteFileListSidebar" class="site-file-tree">
                                <!-- Populated dynamically via JS -->
                            </div>
                        </div>

                        <!-- Main Code Editor Area -->
                        <div class="site-editor-main">
                            <div class="site-editor-tabs-bar">
                                <div class="site-active-tab" id="siteActiveFileLabel">
                                    <span id="siteActiveFileIcon">📄</span>
                                    <span id="siteActiveFileName">index.php</span>
                                    <span id="siteUnsavedIndicator" class="unsaved-dot" style="display: none;" title="Unsaved changes">●</span>
                                </div>
                                <div class="site-editor-actions">
                                    <button type="button" id="btnSaveSiteFile" class="btn btn-primary btn-sm" onclick="saveCurrentSiteFile()">
                                        💾 Save File <span class="kbd-shortcut">Ctrl+S</span>
                                    </button>
                                </div>
                            </div>

                            <div class="site-editor-container">
                                <textarea id="siteCodeTextarea" class="code-editor-textarea site-editor-core" spellcheck="false" placeholder="Loading file content..."></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- View 2: File Manager & Uploader -->
                <div id="siteViewFiles" class="site-view-panel" style="display: none;">
                    <div class="site-files-management-layout">
                        <!-- Upload Dropzone -->
                        <div class="site-upload-zone" id="siteDropzone">
                            <div class="upload-zone-content">
                                <div style="font-size: 2.2rem; margin-bottom: 0.35rem;">📤</div>
                                <div style="font-weight: 700; font-size: 1.05rem; color: var(--text-main); margin-bottom: 0.2rem;">
                                    Drag &amp; Drop Files or .ZIP Archive
                                </div>
                                <p style="font-size: 0.83rem; color: var(--text-muted); margin-bottom: 1rem;">
                                    Upload PHP, HTML, CSS, JS, images, audio, video, or a full website as a .ZIP (auto-extracted, up to 500 MB).
                                </p>
                                <label class="btn btn-primary btn-sm" style="cursor: pointer; display: inline-flex; align-items: center; gap: 0.4rem;">
                                    <span>Select Files to Upload</span>
                                    <input type="file" id="siteFileInput" multiple style="display: none;" onchange="handleSiteFilesUpload(this.files)">
                                </label>
                            </div>
                        </div>

                        <!-- Full Table of Files -->
                        <div class="site-files-table-container">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem;">
                                <h3 style="font-size: 0.95rem; color: var(--text-main); font-weight: 600;">All Directory Files</h3>
                                <div style="display: flex; gap: 0.4rem;">
                                    <button type="button" class="btn btn-secondary btn-sm" onclick="promptNewFile()">+ New File</button>
                                    <button type="button" class="btn btn-secondary btn-sm" onclick="promptNewFolder()">+ New Folder</button>
                                    <button type="button" class="btn btn-danger btn-sm" onclick="deleteAllSiteFiles()" title="Delete all files in this site">🗑️ Delete All</button>
                                </div>
                            </div>
                            <table class="resources-table site-table">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Type</th>
                                        <th>Size</th>
                                        <th>Modified</th>
                                        <th style="text-align: right;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="siteFilesTableBody">
                                    <!-- Populated dynamically via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- View 3: Live Interactive Preview -->
                <div id="siteViewPreview" class="site-view-panel" style="display: none;">
                    <div class="site-preview-container">
                        <div class="preview-controls-bar">
                            <div class="preview-device-switch">
                                <button type="button" class="device-btn active" data-device="full" onclick="setPreviewDevice('full')">🖥️ Desktop</button>
                                <button type="button" class="device-btn" data-device="tablet" onclick="setPreviewDevice('tablet')">📱 Tablet</button>
                                <button type="button" class="device-btn" data-device="mobile" onclick="setPreviewDevice('mobile')">📱 Mobile</button>
                            </div>
                            <div style="display: flex; align-items: center; gap: 0.5rem;">
                                <button type="button" class="btn btn-secondary btn-sm" onclick="reloadSitePreview()" title="Reload Frame">
                                    🔄 Refresh
                                </button>
                                <a id="sitePreviewDirectLink" href="#" target="_blank" class="btn btn-secondary btn-sm">
                                    Full Screen ↗
                                </a>
                            </div>
                        </div>
                        <div class="preview-frame-wrapper" id="previewFrameWrapper">
                            <iframe id="sitePreviewIframe" src="about:blank" class="site-preview-frame"></iframe>
                        </div>
                    </div>
                </div>

                <!-- View 4: GitHub Sync & Webhook Settings -->
                <div id="siteViewGithub" class="site-view-panel" style="display: none; padding: 1.5rem; overflow-y: auto;">
                    <div style="max-width: 760px; margin: 0 auto; display: grid; gap: 1.25rem;">
                        <div style="background: rgba(15, 23, 42, 0.45); border: 1px solid var(--border-color); border-radius: 12px; padding: 1.25rem;">
                            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
                                <div>
                                    <h3 style="margin: 0; font-size: 1.05rem; color: var(--text-main);">🐙 Link GitHub Repository</h3>
                                    <p style="margin: 0.25rem 0 0 0; font-size: 0.84rem; color: var(--text-muted);">
                                        Pull files from a GitHub repo (or a specific subfolder) into <code>sites/<span id="ghSiteCodeLabel">...</span>/</code>. Extra local files are preserved.
                                    </p>
                                </div>
                                <span id="ghLastSyncedBadge" class="badge badge-secondary" style="font-size: 0.78rem; display: none;"></span>
                            </div>

                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 0.85rem 1rem; background: rgba(0, 0, 0, 0.3); border: 1px solid var(--border-color); border-radius: 8px; margin-bottom: 1.15rem;">
                                <div>
                                    <div style="font-weight: 700; color: var(--text-main); font-size: 0.95rem; display: flex; align-items: center; gap: 0.5rem;">
                                        <span>Enable GitHub Sync</span>
                                        <span id="siteGhEnabledBadge" class="badge badge-secondary" style="font-size: 0.72rem;">DISABLED</span>
                                    </div>
                                    <div style="font-size: 0.8rem; color: var(--text-muted); margin-top: 0.2rem;">
                                        Explicit isolation toggle. When turned OFF, this micro-host will never pull from GitHub or accept webhooks.
                                    </div>
                                </div>
                                <label style="display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; user-select: none; font-weight: 600;">
                                    <input type="checkbox" id="siteGhEnabledToggle" onchange="toggleSiteGithubActive(this.checked)" style="transform: scale(1.35); cursor: pointer;">
                                </label>
                            </div>

                            <form id="siteGithubForm" onsubmit="saveGithubLinkConfig(event)" autocomplete="off" style="display: grid; gap: 0.9rem;">
                                <div id="siteGhFieldsWrapper" style="display: grid; gap: 0.9rem;">
                                    <div class="form-group" style="margin: 0;">
                                        <label class="form-label" for="siteGhRepo">Repository URL or <code>owner/repo</code></label>
                                        <input type="text" id="siteGhRepo" class="form-control" placeholder="https://github.com/username/repo or username/repo" autocomplete="off" required>
                                    </div>

                                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.85rem;">
                                        <div class="form-group" style="margin: 0;">
                                            <label class="form-label" for="siteGhBranch">Branch</label>
                                            <input type="text" id="siteGhBranch" class="form-control" placeholder="main" autocomplete="off">
                                        </div>
                                        <div class="form-group" style="margin: 0;">
                                            <label class="form-label" for="siteGhSubdir">Subfolder (Optional)</label>
                                            <input type="text" id="siteGhSubdir" class="form-control" placeholder="Leave blank for whole repo, e.g. dist" autocomplete="off">
                                        </div>
                                    </div>

                                    <div class="form-group" style="margin: 0;">
                                        <label class="form-label" for="siteGhToken" style="display: flex; justify-content: space-between; align-items: center;">
                                            <span>GitHub Token (Optional, for private repos)</span>
                                            <span id="siteGhTokenStatus" style="font-size: 0.76rem; color: #10b981; font-weight: 600; display: none;">● Token saved</span>
                                        </label>
                                        <input type="password" id="siteGhToken" class="form-control" placeholder="Leave blank to keep existing token or for public repos" autocomplete="new-password">
                                        <label id="siteGhClearTokenLabel" style="display: none; align-items: center; gap: 0.4rem; margin-top: 0.4rem; font-size: 0.8rem; color: var(--text-muted); cursor: pointer;">
                                            <input type="checkbox" id="siteGhClearToken"> Remove saved token
                                        </label>
                                    </div>
                                </div>

                                <div style="display: flex; flex-wrap: wrap; gap: 0.65rem; align-items: center; margin-top: 0.25rem;">
                                    <button type="submit" id="btnSaveAndSyncGh" class="btn btn-primary btn-sm">
                                        💾 Save Settings
                                    </button>
                                    <button type="button" id="btnPullGhOnly" class="btn btn-secondary btn-sm" onclick="syncSiteFromGithub()" style="display: none;">
                                        🔄 Pull Latest Now
                                    </button>
                                    <button type="button" id="btnUnlinkGh" class="btn btn-danger btn-sm" onclick="unlinkGithubRepo()" style="display: none; margin-left: auto;">
                                        Unlink Repo
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Webhook Auto-Deploy Card -->
                        <div id="siteGhWebhookCard" style="display: none; background: rgba(15, 23, 42, 0.45); border: 1px solid rgba(56, 189, 248, 0.3); border-radius: 12px; padding: 1.25rem;">
                            <h4 style="margin: 0 0 0.4rem 0; font-size: 0.96rem; color: var(--accent-cyan);">⚡ Auto-Deploy Webhook (Optional)</h4>
                            <p style="margin: 0 0 0.9rem 0; font-size: 0.82rem; color: var(--text-muted); line-height: 1.5;">
                                Add this webhook in GitHub under <strong>Repo → Settings → Webhooks → Add webhook</strong> (Content type: <code>application/json</code>, Events: <em>Just the push event</em>) so every push automatically updates this site.
                            </p>
                            <div style="display: grid; gap: 0.75rem;">
                                <div>
                                    <div style="font-size: 0.74rem; color: var(--text-dim); text-transform: uppercase; margin-bottom: 0.25rem;">Payload URL</div>
                                    <div style="display: flex; gap: 0.5rem;">
                                        <input type="text" id="siteGhWebhookUrl" class="form-control" readonly style="font-family: var(--font-mono); font-size: 0.8rem;">
                                        <button type="button" class="btn btn-secondary btn-sm" onclick="copyToClipboard(document.getElementById('siteGhWebhookUrl').value, 'Webhook URL copied!')">Copy</button>
                                    </div>
                                </div>
                                <div>
                                    <div style="font-size: 0.74rem; color: var(--text-dim); text-transform: uppercase; margin-bottom: 0.25rem;">Webhook Secret</div>
                                    <div style="display: flex; gap: 0.5rem;">
                                        <input type="text" id="siteGhWebhookSecret" class="form-control" readonly style="font-family: var(--font-mono); font-size: 0.8rem;">
                                        <button type="button" class="btn btn-secondary btn-sm" onclick="copyToClipboard(document.getElementById('siteGhWebhookSecret').value, 'Webhook secret copied!')">Copy</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>


    <!-- Agent API Keys Modal -->
    <div id="agentApiModal" class="modal-backdrop">
        <div class="modal-box modal-box-wide" style="max-width: 680px;">
            <div class="modal-header">
                <h2 class="modal-title" style="font-size: 1.2rem;">🤖 Agent API &amp; Keys</h2>
                <button class="modal-close" onclick="closeModal('agentApiModal')">&times;</button>
            </div>
            <div class="modal-body" style="display: grid; gap: 1.25rem;">
                <p style="font-size: 0.86rem; color: var(--text-muted); margin: 0; line-height: 1.55;">
                    Connect your AI coding agents (Antigravity, CLI scripts, CI) directly to TikTak. Keys are scoped to your teacher account (<strong><?= htmlspecialchars($user['username']) ?></strong>) and stored hashed on the server.
                </p>

                <!-- Generate New Key Form -->
                <form id="createApiKeyForm" onsubmit="handleCreateApiKey(event)" style="display: flex; gap: 0.6rem; align-items: center; flex-wrap: wrap;">
                    <input
                        type="text"
                        id="inputApiKeyLabel"
                        class="form-control"
                        placeholder="Key label (e.g. Antigravity Laptop, Home PC)"
                        maxlength="80"
                        style="flex: 1; min-width: 220px;"
                        autocomplete="off"
                        required
                    >
                    <button type="submit" id="btnGenerateApiKey" class="btn btn-primary btn-sm" style="white-space: nowrap;">
                        🔑 Generate Key
                    </button>
                </form>

                <!-- One-Time Created Key Banner -->
                <div id="newApiKeyBanner" style="display: none; background: rgba(16, 185, 129, 0.08); border: 1.5px solid rgba(16, 185, 129, 0.45); border-radius: 10px; padding: 1rem; gap: 0.75rem;">
                    <div style="font-weight: 700; color: #059669; font-size: 0.9rem;">
                        ✅ API Key Created — Copy it now! It will not be shown again.
                    </div>
                    <div>
                        <div style="font-size: 0.72rem; color: var(--text-dim); text-transform: uppercase; margin-bottom: 0.25rem;">API Key (Bearer Token)</div>
                        <div style="display: flex; gap: 0.5rem;">
                            <input type="text" id="newApiKeyValue" class="form-control" readonly style="font-family: var(--font-mono); font-size: 0.82rem; font-weight: 600;">
                            <button type="button" class="btn btn-primary btn-sm" onclick="copyToClipboard(document.getElementById('newApiKeyValue').value, 'API key copied!')">Copy Key</button>
                        </div>
                    </div>
                    <div>
                        <div style="font-size: 0.72rem; color: var(--text-dim); text-transform: uppercase; margin-bottom: 0.25rem;">One-Time Antigravity / CLI Login Command</div>
                        <div style="display: flex; gap: 0.5rem;">
                            <input type="text" id="newApiKeyLoginCmd" class="form-control" readonly style="font-family: var(--font-mono); font-size: 0.76rem;">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="copyToClipboard(document.getElementById('newApiKeyLoginCmd').value, 'Login command copied!')">Copy Cmd</button>
                        </div>
                    </div>
                </div>

                <!-- Active Keys List -->
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem;">
                        <h3 style="margin: 0; font-size: 0.92rem; color: var(--text-main);">Active API Keys</h3>
                        <span style="font-size: 0.76rem; color: var(--text-dim);">Endpoint: <code><?= htmlspecialchars($baseUrl) ?>/api/agent.php</code></span>
                    </div>
                    <div id="agentApiKeysList" style="display: grid; gap: 0.55rem;">
                        <div style="font-size: 0.84rem; color: var(--text-muted); padding: 1rem; text-align: center;">Loading keys...</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('agentApiModal')">Close</button>
            </div>
        </div>
    </div>

    <!-- Add Teacher Modal (Discreet) -->
    <div id="addTeacherModal" class="modal-backdrop">
        <div class="modal-box" style="max-width: 400px;">
            <div class="modal-header">
                <h2 class="modal-title" style="font-size: 1.15rem;">Add Teacher Account</h2>
                <button class="modal-close" onclick="closeModal('addTeacherModal')">&times;</button>
            </div>
            <form id="addTeacherForm" onsubmit="handleAddTeacherSubmit(event)">
                <div class="modal-body">
                    <p style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 1.25rem;">
                        Create an additional professor account. They will be able to log in, manage their own codes, and pin/delete materials.
                    </p>
                    <div class="form-group">
                        <label class="form-label" for="newTeacherUsername">Username</label>
                        <input type="text" id="newTeacherUsername" name="username" class="form-control" placeholder="e.g. prof_smith" required autocomplete="off">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="newTeacherName">Display Name (Optional)</label>
                        <input type="text" id="newTeacherName" name="name" class="form-control" placeholder="e.g. Prof. Smith">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="newTeacherPassword">Password</label>
                        <input type="password" id="newTeacherPassword" name="password" class="form-control" placeholder="Minimum 4 characters" required autocomplete="new-password">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('addTeacherModal')">Cancel</button>
                    <button type="submit" id="btnAddTeacherSubmit" class="btn btn-primary">Create Account</button>
                </div>
            </form>
        </div>
    </div>

    <!-- QR Code Modal (Projector View) -->
    <div id="qrModal" class="modal-backdrop">
        <div class="modal-box" style="max-width: 480px; text-align: center;">
            <div class="modal-header" style="justify-content: center; position: relative; border-bottom: none; padding: 1.75rem 1.75rem 0.5rem;">
                <h2 style="font-family: var(--font-heading); font-size: 2.8rem; font-weight: 800; letter-spacing: -0.03em; color: var(--text-main); margin: 0; line-height: 1.1;">tik.tak.md</h2>
                <button class="modal-close" onclick="closeModal('qrModal')" style="position: absolute; right: 1.25rem; top: 1.25rem;" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body" style="padding: 0.5rem 1.75rem 1.75rem;">
                <div style="display: flex; align-items: baseline; justify-content: center; gap: 0.6rem; margin-bottom: 1.25rem; flex-wrap: wrap;">
                    <span style="font-family: var(--font-mono); font-size: 1.6rem; font-weight: 700; color: var(--text-muted); text-transform: lowercase;">code:</span>
                    <span id="qrModalCode" style="font-family: var(--font-mono); font-size: 3rem; font-weight: 800; letter-spacing: 0.2em; color: var(--accent-cyan); line-height: 1.1; word-break: break-all;"></span>
                </div>
                
                <div style="background: #ffffff; padding: 1rem; border-radius: var(--radius-md); display: inline-block; box-shadow: var(--shadow-md);">
                    <img id="qrImage" src="" alt="QR Code" style="width: 230px; height: 230px; display: block;">
                </div>

                <div style="font-size: 0.95rem; color: var(--text-muted); margin-top: 1.25rem; line-height: 1.5; max-width: 340px; margin-left: auto; margin-right: auto;">
                    Scaneaza codul sau intra pe <strong style="color: var(--text-main);">tik.tak.md</strong> si introdu codul de pe ecran
                </div>

                <div id="qrModalUrl" style="display: none;"></div>
            </div>
            <div class="modal-footer" style="justify-content: center; border-top: 1px solid var(--border-color); padding: 1rem 1.5rem 1.5rem;">
                <button class="btn btn-secondary" onclick="copyToClipboard(document.getElementById('qrModalUrl').innerText, 'URL copied!')">Copy Link</button>
                <button class="btn btn-primary" onclick="closeModal('qrModal')">Done</button>
            </div>
        </div>
    </div>

    <footer class="app-footer">
        <div>&copy; <?= date('Y') ?> <?= APP_NAME ?> &bull; Logged in as <strong><?= htmlspecialchars($user['name']) ?></strong></div>
    </footer>

    <script src="/assets/js/main.js"></script>
    <script src="/assets/js/prof.js"></script>
</body>
</html>
