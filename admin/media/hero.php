<?php
declare(strict_types=1);

/* DT admin access guard */ $__dtg = ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/admin/includes/adminguard.php'; if (is_file($__dtg)) { require_once $__dtg; } elseif (is_file(__DIR__ . '/../includes/adminguard.php')) { require_once __DIR__ . '/../includes/adminguard.php'; }

/**
 * hero.php — upload the video and poster image shown on each home page hero slide.
 */
require_once __DIR__ . '/../../src/HomeHero.php';

use DTBrand\HomeHero;

$page_title = 'Home Hero Videos';
$active_nav = 'media';
$active_subnav = 'hero';
$slides = HomeHero::slides();
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Home Hero Videos - DT Brand's Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/admin/assets/css/admin.css?v=<?php echo time(); ?>">
    <style>
        .hh-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .hh-media { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .hh-box { border: 1px solid #E5E1D7; border-radius: 10px; background: #FAF8F4; overflow: hidden; display: flex; flex-direction: column; }
        .hh-box-head { padding: 10px 12px; font: 800 12px 'Inter', sans-serif; letter-spacing: 0.06em; text-transform: uppercase; color: #8A681F; display: flex; justify-content: space-between; align-items: center; }
        .hh-preview { position: relative; aspect-ratio: 16 / 10; background: #111827; display: grid; place-items: center; }
        .hh-preview img, .hh-preview video { width: 100%; height: 100%; object-fit: cover; display: block; }
        .hh-none { color: #CBD5E1; font: 600 12px 'Inter', sans-serif; text-align: center; padding: 10px; }
        .hh-actions { display: flex; gap: 8px; padding: 10px 12px; flex-wrap: wrap; }
        .hh-actions .dt-btn { flex: 1; justify-content: center; }
        .hh-path { padding: 0 12px 10px; font: 600 11px 'Inter', sans-serif; color: #64748B; word-break: break-all; min-height: 16px; }
        .hh-progress { height: 4px; background: #EDE7DA; display: none; }
        .hh-progress.on { display: block; }
        .hh-progress i { display: block; height: 100%; width: 0; background: #B8860B; transition: width 0.2s ease; }
        .hh-tag { font: 800 10px 'Inter', sans-serif; padding: 2px 8px; border-radius: 999px; background: #FEF3C7; color: #92400E; letter-spacing: 0; text-transform: none; }
        .hh-tag.ok { background: #DCFCE7; color: #15803D; }
        @media (max-width: 1100px) { .hh-grid { grid-template-columns: 1fr; } }
        @media (max-width: 560px) { .hh-media { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="adm-layout">
    <?php include_once __DIR__ . '/../includes/adminsidebar.php'; ?>
    <div class="adm-main">
        <?php include_once __DIR__ . '/../includes/adminheader.php'; ?>
        <main class="adm-content">
            <div class="adm-page-head">
                <div class="adm-page-title-group">
                    <h1 class="adm-page-title"><span>Home Hero Videos</span><span class="adm-badge gold">Live on home page</span></h1>
                    <p class="adm-page-subtitle">Upload the background video (MP4, up to 25 MB) and the poster image (shown while the video loads, and on slow connections) for each home page hero slide. Changes go live straight away.</p>
                </div>
                <div class="adm-page-actions">
                    <a href="/" target="_blank" rel="noopener" class="dt-btn dt-btn-pale" data-testid="hero-view-home">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        <span>View home page</span>
                    </a>
                </div>
            </div>

            <div class="hh-grid">
                <?php foreach ($slides as $n => $s): ?>
                <section class="adm-card" data-slide="<?= (int)$n ?>" data-testid="hero-slide-<?= (int)$n ?>">
                    <div class="adm-card-head"><h3 class="adm-card-title"><?= $e($s['label']) ?></h3></div>
                    <div class="hh-media">
                        <?php foreach (['video' => 'Video', 'poster' => 'Poster image'] as $kind => $title): $url = $s[$kind]; ?>
                        <div class="hh-box" data-kind="<?= $kind ?>">
                            <div class="hh-box-head"><span><?= $title ?></span><span class="hh-tag <?= $url ? 'ok' : '' ?>" data-testid="hero-<?= $n ?>-<?= $kind ?>-state"><?= $url ? 'Set' : 'Not set' ?></span></div>
                            <div class="hh-preview" data-testid="hero-<?= $n ?>-<?= $kind ?>-preview">
                                <?php if ($url && $kind === 'video'): ?>
                                    <video src="<?= $e($url) ?>" muted loop playsinline autoplay></video>
                                <?php elseif ($url): ?>
                                    <img src="<?= $e($url) ?>" alt="">
                                <?php else: ?>
                                    <div class="hh-none"><?= $kind === 'video' ? 'No video — the poster image is shown instead' : 'No poster — a product photo is shown' ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="hh-progress"><i></i></div>
                            <div class="hh-path"><?= $e($url) ?></div>
                            <div class="hh-actions">
                                <button type="button" class="dt-btn dt-btn-gold" data-act="upload" data-testid="hero-<?= $n ?>-<?= $kind ?>-upload"><span><?= $url ? 'Replace' : 'Upload' ?></span></button>
                                <button type="button" class="dt-btn dt-btn-pale" data-act="remove" data-testid="hero-<?= $n ?>-<?= $kind ?>-remove" <?= $url ? '' : 'disabled' ?>><span>Remove</span></button>
                                <input type="file" hidden accept="<?= $kind === 'video' ? 'video/mp4' : 'image/jpeg,image/png,image/webp' ?>" data-testid="hero-<?= $n ?>-<?= $kind ?>-input">
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php endforeach; ?>
            </div>
        </main>
        <?php include_once __DIR__ . '/../includes/adminfooter.php'; ?>
    </div>
</div>
<script>
(function () {
    var LIMITS = { video: 25 * 1024 * 1024, poster: 10 * 1024 * 1024 };
    function toast(msg, err) { if (typeof window.showToast === 'function') window.showToast(msg, err ? 'error' : 'success'); else if (err) alert(msg); }

    function saveSetting(key, value) {
        var settings = {}; settings[key] = value;
        return fetch('/api/settings.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ settings: settings })
        }).then(function (r) { return r.json(); }).then(function (r) {
            if (!r.success) throw new Error(r.message || 'Could not save.');
        });
    }

    function upload(file, box) {
        return new Promise(function (resolve, reject) {
            var bar = box.querySelector('.hh-progress');
            var fill = bar.querySelector('i');
            var fd = new FormData();
            fd.append('file', file);
            var xhr = new XMLHttpRequest();
            xhr.open('POST', '/api/upload.php');
            xhr.withCredentials = true;
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.upload.onprogress = function (ev) { if (ev.lengthComputable) fill.style.width = Math.round(ev.loaded / ev.total * 100) + '%'; };
            xhr.onload = function () {
                bar.classList.remove('on');
                var res = {};
                try { res = JSON.parse(xhr.responseText); } catch (e) {}
                if (xhr.status === 200 && res.success) resolve(res.url);
                else reject(new Error(res.message || ('Upload failed (' + xhr.status + ')')));
            };
            xhr.onerror = function () { bar.classList.remove('on'); reject(new Error('Network error while uploading.')); };
            fill.style.width = '0'; bar.classList.add('on');
            xhr.send(fd);
        });
    }

    document.querySelectorAll('.hh-box').forEach(function (box) {
        var slide = box.closest('[data-slide]').getAttribute('data-slide');
        var kind = box.getAttribute('data-kind');
        var key = 'home_hero_' + slide + '_' + kind;
        var input = box.querySelector('input[type=file]');

        box.querySelector('[data-act=upload]').addEventListener('click', function () { input.click(); });
        input.addEventListener('change', function () {
            var file = input.files[0];
            input.value = '';
            if (!file) return;
            if (file.size > LIMITS[kind]) { toast('File is too large (max ' + (LIMITS[kind] / 1048576) + ' MB).', true); return; }
            upload(file, box).then(function (url) {
                return saveSetting(key, url).then(function () {
                    toast((kind === 'video' ? 'Video' : 'Poster') + ' saved for slide ' + slide + '.');
                    setTimeout(function () { window.location.reload(); }, 500);
                });
            }).catch(function (err) { toast(err.message, true); });
        });
        box.querySelector('[data-act=remove]').addEventListener('click', function () {
            if (!confirm('Remove this ' + (kind === 'video' ? 'video' : 'poster') + ' from slide ' + slide + '?')) return;
            saveSetting(key, '').then(function () {
                toast('Removed.');
                setTimeout(function () { window.location.reload(); }, 400);
            }).catch(function (err) { toast(err.message, true); });
        });
    });
})();
</script>
<script src="/admin/assets/js/admin.js?v=<?php echo time(); ?>"></script>
</body>
</html>
