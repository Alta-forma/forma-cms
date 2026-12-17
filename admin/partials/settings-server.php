<?php
require_once __DIR__ . '/_helpers.php';
$htPath = ROOT_DIR . '/.htaccess';
$exists = is_file($htPath);
$content = $exists ? (string)file_get_contents($htPath) : Htaccess::defaultContent();
$hasSeoRoutes = Htaccess::hasSeoPassthrough($content);
$static = Htaccess::staticSeoFiles();
$staticBlocking = !empty($static['sitemap']) || !empty($static['llms']);
$robotsMissing = empty($static['robots']);
$db = Database::get();
$checks = HostingCheck::run($db);
$summary = HostingCheck::summarize($checks);
$hostGlow = ((int)$summary['fail'] > 0)
    ? 'card-glow-fail'
    : (((int)$summary['warn'] > 0) ? 'card-glow-warn' : 'card-glow-pass');
fx_settings_scroll_open();
?>
<?php echo fx_panel_header('server', 'Server', 'Hosting check, environment, and .htaccess'); ?>

<div class="settings-card <?php echo h($hostGlow); ?>">
    <h3><i class="fas fa-cloud"></i> Hosting check</h3>
    <p class="card-sub">Compatibility checklist for shared hosts — fix-actions try safe local repairs.</p>
    <div class="hosting-summary" id="hosting-summary"
         data-fail="<?php echo (int)$summary['fail']; ?>"
         data-warn="<?php echo (int)$summary['warn']; ?>">
        <span class="fail"><i class="fas fa-times-circle"></i> <?php echo (int)$summary['fail']; ?> fail</span>
        <span class="warn"><i class="fas fa-exclamation-triangle"></i> <?php echo (int)$summary['warn']; ?> warn</span>
        <span class="pass"><i class="fas fa-check-circle"></i> <?php echo (int)$summary['pass']; ?> pass</span>
    </div>
    <div class="card-actions" style="margin-top:0;padding-top:.25rem;border-top:none">
        <button type="button" class="standard-btn"
                hx-get="partials/settings-server.php"
                hx-target="#settings-panel"
                hx-swap="innerHTML">
            <i class="fas fa-sync-alt"></i> Run checks again
        </button>
    </div>
    <div id="hosting-check-list" style="display:flex;flex-direction:column;gap:12px;margin-top:1rem">
    <?php foreach ($checks as $c):
        $level = $c['level'] ?? 'pass';
        $icon = $level === 'fail' ? 'times-circle' : ($level === 'warn' ? 'exclamation-triangle' : 'check-circle');
        $color = $level === 'fail' ? '#f87171' : ($level === 'warn' ? '#fbbf24' : '#4ade80');
    ?>
        <div class="hosting-check <?php echo h($level); ?>">
            <h4>
                <i class="fas fa-<?php echo $icon; ?>" style="color:<?php echo $color; ?>"></i>
                <?php echo h($c['title'] ?? ''); ?>
            </h4>
            <div class="detail"><?php echo h($c['detail'] ?? ''); ?></div>
            <?php if (!empty($c['fix_steps'])): ?>
                <ul>
                    <?php foreach ($c['fix_steps'] as $step): ?>
                        <li><?php echo h($step); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($c['fix_action']['id'])): ?>
                <button type="button" class="standard-btn" style="margin-top:.75rem;min-width:auto;padding:6px 12px"
                        hx-post="actions/hosting-fix.php"
                        hx-vals='{"action":"<?php echo h($c['fix_action']['id']); ?>","csrf_token":"<?php echo h(Auth::csrf()); ?>"}'
                        hx-target="#settings-panel"
                        hx-swap="innerHTML">
                    <i class="fas fa-wrench"></i> <?php echo h($c['fix_action']['label'] ?? 'Try fix'); ?>
                </button>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
</div>

<?php
$fxId = SiteIdentity::check(true);
$fxIdGlow = $fxId['status'] === 'mismatch' ? 'card-glow-fail' : ($fxId['status'] === 'warn' ? 'card-glow-warn' : 'card-glow-pass');
$fxAliases = (array)(Database::get()->getSetting('identity')['aliases'] ?? []);
?>
<div class="settings-card <?php echo $fxIdGlow; ?>" id="site-identity">
    <h3><i class="fas fa-fingerprint"></i> Site identity</h3>
    <p class="card-sub">Confirms this address is served by this Forma install, and that the static HTML cache belongs to the same site.</p>
    <div class="kv-row"><span class="k">Status</span><span class="v"><span class="status-badge <?php echo $fxId['status'] === 'ok' ? 'ok' : ($fxId['status'] === 'warn' ? 'warn' : 'fail'); ?>"><?php echo h($fxId['status']); ?></span></span></div>
    <?php foreach (array_merge($fxId['problems'], $fxId['warnings']) as $fxP): ?>
        <div class="kv-row"><span class="k"><?php echo h($fxP['code']); ?></span><span class="v"><?php echo h($fxP['detail']); ?></span></div>
    <?php endforeach; ?>
    <div class="kv-row"><span class="k">Site URL</span><span class="v"><?php echo h($fxId['site_url'] ?: '(not set)'); ?></span></div>
    <div class="kv-row"><span class="k">Requested host</span><span class="v"><?php echo h($fxId['request_host']); ?></span></div>
    <div class="kv-row"><span class="k">Running install</span><span class="v"><code><?php echo h($fxId['running_path']); ?></code></span></div>
    <div class="kv-row"><span class="k">Folder the web server asked for</span><span class="v"><code><?php echo h((string)($fxId['asked_path'] ?? '(unknown)')); ?></code></span></div>
    <div class="kv-row"><span class="k">DOCUMENT_ROOT</span><span class="v"><code><?php echo h((string)$fxId['document_root']); ?></code></span></div>
    <div class="kv-row"><span class="k">PHP doc_root (ini)</span><span class="v"><code><?php echo h($fxId['ini_doc_root'] !== '' ? $fxId['ini_doc_root'] : '(not set)'); ?></code></span></div>
    <div class="kv-row"><span class="k">open_basedir</span><span class="v"><code><?php echo h($fxId['open_basedir'] !== '' ? $fxId['open_basedir'] : '(not set)'); ?></code></span></div>
    <div class="kv-row"><span class="k">PHP version</span><span class="v"><?php echo h($fxId['php'] . ($fxId['last_php'] !== '' && $fxId['last_php'] !== $fxId['php'] ? ' (was ' . $fxId['last_php'] . ')' : '')); ?></span></div>
    <div class="kv-row"><span class="k">Site id</span><span class="v"><code><?php echo h($fxId['uuid'] !== '' ? substr($fxId['uuid'], 0, 12) : '(not pinned yet)'); ?></code></span></div>
    <div class="kv-row"><span class="k">Pinned path</span><span class="v"><code><?php echo h($fxId['pinned_path'] ?: '(not pinned yet)'); ?></code></span></div>
    <div class="kv-row"><span class="k">Static cache identity</span><span class="v"><?php echo h($fxId['cache'] ? (($fxId['cache']['host'] ?: '?') . ' (' . $fxId['cache']['source'] . ')') : '(no cached home page)'); ?></span></div>
    <form hx-post="actions/identity-save.php" hx-target="#fx-toast" hx-swap="outerHTML" style="margin-top:1rem">
        <input type="hidden" name="csrf_token" value="<?php echo h(Auth::csrf()); ?>">
        <div class="form-group">
            <label>Other hostnames that serve this same site (aliases, staging), one per line</label>
            <textarea name="aliases" rows="3" placeholder="staging.example.com"><?php echo h(implode("\n", $fxAliases)); ?></textarea>
        </div>
        <div class="card-actions">
            <button type="submit" class="standard-btn"><i class="fas fa-save"></i> Save aliases</button>
            <?php if (in_array('moved', array_column($fxId['warnings'], 'code'), true)): ?>
            <button type="submit" name="repin" value="1" class="standard-btn"><i class="fas fa-thumbtack"></i> This move was intentional — pin current folder</button>
            <?php endif; ?>
            <?php if (in_array('php_changed', array_column($fxId['warnings'], 'code'), true)): ?>
            <button type="submit" name="ack_php" value="1" class="standard-btn"><i class="fas fa-check"></i> Acknowledge PHP version change</button>
            <?php endif; ?>
        </div>
    </form>
</div>

<div class="settings-card">
    <h3><i class="fas fa-server"></i> Environment</h3>
    <div class="kv-row"><span class="k">PHP</span><span class="v"><?php echo h(PHP_VERSION); ?></span></div>
    <div class="kv-row"><span class="k">Server</span><span class="v"><?php echo h($_SERVER['SERVER_SOFTWARE'] ?? 'unknown'); ?></span></div>
    <div class="kv-row"><span class="k">SQLite</span><span class="v"><?php echo h(class_exists('SQLite3') ? SQLite3::version()['versionString'] : (extension_loaded('pdo_sqlite') ? 'via PDO' : 'missing')); ?></span></div>
    <div class="kv-row"><span class="k">Database file</span><span class="v"><code><?php echo h(str_replace(ROOT_DIR, '', DB_FILE)); ?></code></span></div>
    <div class="kv-row"><span class="k">mod_rewrite</span><span class="v"><?php echo function_exists('apache_get_modules') ? (in_array('mod_rewrite', apache_get_modules(), true) ? 'enabled' : 'not detected') : 'unknown (see Hosting check)'; ?></span></div>
    <div class="kv-row"><span class="k">Document root</span><span class="v"><code><?php echo h(ROOT_DIR); ?></code></span></div>
</div>

<div class="settings-card <?php echo ($robotsMissing || ($staticBlocking && !$hasSeoRoutes)) ? 'card-warn' : 'card-glow-pass'; ?>">
    <h3><i class="fas fa-robot"></i> Static SEO files</h3>
    <p class="card-sub">
        Keep a placeholder <code>robots.txt</code> in the site root so the host cannot inject its own file.
        Apache still rewrites the request to PHP. Leftover <code>sitemap.xml</code> / <code>llms.txt</code> can be deleted.
    </p>
    <div class="kv-row">
        <span class="k">robots.txt on disk</span>
        <span class="v"><?php echo $robotsMissing
            ? '<span class="status-badge warn">missing — host may inject a default</span>'
            : '<span class="status-badge ok">placeholder (expected)</span>'; ?></span>
    </div>
    <div class="kv-row">
        <span class="k">sitemap.xml on disk</span>
        <span class="v"><?php echo !empty($static['sitemap']) ? '<span class="status-badge warn">yes — leftover</span>' : '<span class="status-badge ok">no</span>'; ?></span>
    </div>
    <div class="kv-row">
        <span class="k">.htaccess SEO routes</span>
        <span class="v"><?php echo $hasSeoRoutes ? '<span class="status-badge ok">robots + sitemap → PHP</span>' : '<span class="status-badge warn">missing</span>'; ?></span>
    </div>
    <div class="card-actions">
        <?php if ($robotsMissing): ?>
        <button type="button" class="standard-btn"
                hx-post="actions/server-fix.php"
                hx-vals='{"action":"ensure_robots_placeholder","csrf_token":"<?php echo h(Auth::csrf()); ?>"}'
                hx-target="#settings-panel"
                hx-swap="innerHTML">
            <i class="small fas fa-file-alt"></i> Write robots.txt placeholder
        </button>
        <?php endif; ?>
        <?php if ($staticBlocking): ?>
        <button type="button" class="standard-btn"
                hx-post="actions/server-fix.php"
                hx-vals='{"action":"remove_static_seo","csrf_token":"<?php echo h(Auth::csrf()); ?>"}'
                hx-target="#settings-panel"
                hx-swap="innerHTML">
            <i class="small fas fa-trash-alt"></i> Delete leftover sitemap/llms
        </button>
        <?php endif; ?>
        <?php if (!$hasSeoRoutes): ?>
        <button type="button" class="standard-btn"
                hx-post="actions/server-fix.php"
                hx-vals='{"action":"ensure_seo_routes","csrf_token":"<?php echo h(Auth::csrf()); ?>"}'
                hx-target="#settings-panel"
                hx-swap="innerHTML">
            <i class="small fas fa-route"></i> Add SEO routes to .htaccess
        </button>
        <?php endif; ?>
        <?php if (!$robotsMissing && !$staticBlocking && $hasSeoRoutes): ?>
            <span class="hint" style="margin:0">All clear — placeholder on disk, Forma serving the live files.</span>
        <?php endif; ?>
    </div>
</div>

<div class="settings-card htaccess-card">
    <h3><i class="fas fa-file-alt"></i> .htaccess</h3>
    <p class="card-sub">
        <?php if ($exists): ?>
            Root <code>.htaccess</code> is present. A bad edit can take the site down — use <strong>Reset to default</strong> or re-upload via FTP if needed.
        <?php else: ?>
            No <code>.htaccess</code> found — the default below will be created when you save.
        <?php endif; ?>
    </p>
    <form id="htaccess-form" class="htaccess-form" hx-post="actions/htaccess-save.php" hx-target="#fx-toast" hx-swap="outerHTML">
        <input type="hidden" name="csrf_token" value="<?php echo h(Auth::csrf()); ?>">
        <div class="htaccess-editor-wrap">
            <textarea name="content" class="code-editor htaccess-editor" data-mode="null" data-cm="fill" rows="24"><?php echo h($content); ?></textarea>
        </div>
        <div class="card-actions">
            <button type="button" class="standard-btn"
                    onclick="var f=this.closest('form');var ta=f.querySelector('textarea[name=content]');var v=<?php echo htmlspecialchars(json_encode(Htaccess::defaultContent()), ENT_QUOTES); ?>;if(ta&&ta.codemirror){ta.codemirror.setValue(v);ta.codemirror.save();}else if(ta){ta.value=v;}">
                <i class="small fas fa-undo"></i> Reset to default
            </button>
        </div>
    </form>
</div>
<?php
fx_settings_scroll_close();
echo fx_settings_footer('htaccess-form', 'Write .htaccess');
