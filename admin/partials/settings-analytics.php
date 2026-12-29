<?php
/**
 * Forma Analytics Report — Privacy-friendly visitor analytics dashboard.
 */
require_once __DIR__ . '/_helpers.php';

if (!Analytics::isEnabled()) {
    echo fx_panel_header('chart-line', 'Analytics', 'Privacy-friendly visitor tracking');
    ?>
    <div class="settings-card card-warn">
        <h3><i class="fas fa-toggle-off"></i> Analytics is off</h3>
        <p class="card-sub">Enable it in SEO settings to start tracking visitors.</p>
        <div class="card-actions" style="border-top:none;padding-top:.5rem">
            <a class="standard-btn" href="index.php?section=settings&sub=seo"
               hx-get="partials/settings-seo.php" hx-target="#settings-panel" hx-push-url="index.php?section=settings&sub=seo">
                <i class="small fas fa-cog"></i> Open SEO settings
            </a>
        </div>
    </div>
    <?php
    return;
}

Analytics::ensureTable();

$range = $_GET['range'] ?? '7d';
$filterPage = $_GET['page'] ?? '';

$now = time();
switch ($range) {
    case '24h':
        $startTs = $now - 86400;
        $rangeLabel = 'Last 24 hours';
        break;
    case '30d':
        $startTs = $now - (30 * 86400);
        $rangeLabel = 'Last 30 days';
        break;
    case '90d':
        $startTs = $now - (90 * 86400);
        $rangeLabel = 'Last 90 days';
        break;
    case '7d':
    default:
        $startTs = $now - (7 * 86400);
        $rangeLabel = 'Last 7 days';
        $range = '7d';
        break;
}
$endTs = $now;

$summary = Analytics::getSummary($startTs, $endTs);
$topPages = Analytics::getTopPages($startTs, $endTs, 15);
$topSources = Analytics::getTopSources($startTs, $endTs, 15);
$utmCampaigns = Analytics::getUtmCampaigns($startTs, $endTs, 15);
$deviceBreakdown = Analytics::getDeviceBreakdown($startTs, $endTs);
$dailyBreakdown = Analytics::getDailyBreakdown($startTs, $endTs);

$pageSourceData = null;
if ($filterPage !== '') {
    $pageSourceData = Analytics::getSourcesForPage($filterPage, $startTs, $endTs, 20);
}

$totalViews = $summary['total_pageviews'];
$formViews = $summary['form_page_views'];
$totalDevices = array_sum($deviceBreakdown);

fx_settings_scroll_open();
echo fx_panel_header('chart-line', 'Analytics', 'Privacy-friendly visitor tracking — no cookies, no personal data, first-party only.');
?>

<div class="analytics-controls">
    <div class="analytics-range">
        <?php foreach ([
            '24h' => '24h',
            '7d' => '7 days',
            '30d' => '30 days',
            '90d' => '90 days',
        ] as $key => $label): ?>
        <a href="index.php?section=settings&sub=analytics&range=<?php echo h($key); ?><?php echo $filterPage ? '&page=' . rawurlencode($filterPage) : ''; ?>"
           class="analytics-range-btn <?php echo $range === $key ? 'is-active' : ''; ?>"
           hx-get="partials/settings-analytics.php?range=<?php echo h($key); ?><?php echo $filterPage ? '&page=' . rawurlencode($filterPage) : ''; ?>"
           hx-target="#settings-panel"
           hx-push-url="index.php?section=settings&sub=analytics&range=<?php echo h($key); ?><?php echo $filterPage ? '&page=' . rawurlencode($filterPage) : ''; ?>">
            <?php echo h($label); ?>
        </a>
        <?php endforeach; ?>
    </div>
    <?php if ($filterPage !== ''): ?>
    <div class="analytics-filter-active">
        <span>Filtered to: <code><?php echo h($filterPage); ?></code></span>
        <a href="index.php?section=settings&sub=analytics&range=<?php echo h($range); ?>"
           hx-get="partials/settings-analytics.php?range=<?php echo h($range); ?>"
           hx-target="#settings-panel"
           hx-push-url="index.php?section=settings&sub=analytics&range=<?php echo h($range); ?>"
           class="analytics-clear-filter">
            <i class="fas fa-times"></i> Clear
        </a>
    </div>
    <?php endif; ?>
</div>

<div class="analytics-summary-grid">
    <div class="analytics-stat">
        <span class="analytics-stat-value"><?php echo number_format($totalViews); ?></span>
        <span class="analytics-stat-label">Pageviews</span>
    </div>
    <div class="analytics-stat">
        <span class="analytics-stat-value"><?php echo number_format($formViews); ?></span>
        <span class="analytics-stat-label">Form page views</span>
    </div>
    <div class="analytics-stat">
        <span class="analytics-stat-value"><?php echo count($topPages); ?></span>
        <span class="analytics-stat-label">Unique pages</span>
    </div>
    <div class="analytics-stat">
        <span class="analytics-stat-value"><?php echo count($topSources); ?></span>
        <span class="analytics-stat-label">Sources</span>
    </div>
</div>

<?php if ($dailyBreakdown): ?>
<div class="settings-card analytics-chart-card">
    <h3><i class="fas fa-chart-area"></i> Daily views</h3>
    <div class="analytics-chart">
        <?php
        $maxViews = max(array_column($dailyBreakdown, 'views') ?: [1]);
        foreach ($dailyBreakdown as $day):
            $pct = $maxViews > 0 ? round(($day['views'] / $maxViews) * 100) : 0;
            $dateFormatted = date('M j', strtotime($day['date']));
        ?>
        <div class="analytics-chart-bar" title="<?php echo h($dateFormatted); ?>: <?php echo number_format($day['views']); ?> views">
            <div class="analytics-chart-fill" style="height:<?php echo max(2, $pct); ?>%"></div>
            <span class="analytics-chart-label"><?php echo h(date('j', strtotime($day['date']))); ?></span>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="analytics-grid">
    <div class="settings-card">
        <h3><i class="fas fa-file-alt"></i> Top pages</h3>
        <?php if ($topPages): ?>
        <table class="analytics-table">
            <thead><tr><th>Page</th><th>Views</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($topPages as $page): ?>
            <tr>
                <td>
                    <code><?php echo h($page['path']); ?></code>
                    <?php if ($page['is_form_page']): ?>
                    <span class="analytics-form-badge" title="Form/donation page"><i class="fas fa-donate"></i></span>
                    <?php endif; ?>
                </td>
                <td class="analytics-num"><?php echo number_format($page['views']); ?></td>
                <td>
                    <a href="index.php?section=settings&sub=analytics&range=<?php echo h($range); ?>&page=<?php echo rawurlencode($page['path']); ?>"
                       hx-get="partials/settings-analytics.php?range=<?php echo h($range); ?>&page=<?php echo rawurlencode($page['path']); ?>"
                       hx-target="#settings-panel"
                       hx-push-url="index.php?section=settings&sub=analytics&range=<?php echo h($range); ?>&page=<?php echo rawurlencode($page['path']); ?>"
                       class="analytics-drill" title="See sources for this page">
                        <i class="fas fa-filter"></i>
                    </a>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <p class="hint">No pageviews recorded yet.</p>
        <?php endif; ?>
    </div>

    <div class="settings-card">
        <h3><i class="fas fa-external-link-alt"></i> Top sources</h3>
        <?php if ($topSources): ?>
        <table class="analytics-table">
            <thead><tr><th>Source</th><th>Views</th></tr></thead>
            <tbody>
            <?php foreach ($topSources as $source): ?>
            <tr>
                <td>
                    <?php if ($source['source'] === 'direct'): ?>
                    <span class="analytics-direct">Direct / none</span>
                    <?php else: ?>
                    <code><?php echo h($source['source']); ?></code>
                    <?php endif; ?>
                </td>
                <td class="analytics-num"><?php echo number_format($source['views']); ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <p class="hint">No referrer data yet.</p>
        <?php endif; ?>
    </div>
</div>

<?php if ($utmCampaigns): ?>
<div class="settings-card">
    <h3><i class="fas fa-bullhorn"></i> UTM campaigns</h3>
    <p class="card-sub">Traffic from links tagged with UTM parameters (QR codes, social posts, ads).</p>
    <table class="analytics-table">
        <thead><tr><th>Source</th><th>Medium</th><th>Campaign</th><th>Views</th></tr></thead>
        <tbody>
        <?php foreach ($utmCampaigns as $utm): ?>
        <tr>
            <td><code><?php echo h($utm['utm_source'] ?: '—'); ?></code></td>
            <td><code><?php echo h($utm['utm_medium'] ?: '—'); ?></code></td>
            <td><code><?php echo h($utm['utm_campaign'] ?: '—'); ?></code></td>
            <td class="analytics-num"><?php echo number_format($utm['views']); ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if ($pageSourceData !== null): ?>
<div class="settings-card card-glow-pass">
    <h3><i class="fas fa-filter"></i> Sources for <?php echo h($filterPage); ?></h3>
    <p class="card-sub">Where visitors came from when they landed on this page.</p>
    <?php if ($pageSourceData): ?>
    <table class="analytics-table">
        <thead><tr><th>Source</th><th>UTM</th><th>Views</th></tr></thead>
        <tbody>
        <?php foreach ($pageSourceData as $src): ?>
        <tr>
            <td>
                <?php if ($src['source'] === 'direct'): ?>
                <span class="analytics-direct">Direct</span>
                <?php else: ?>
                <code><?php echo h($src['source']); ?></code>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($src['utm_source']): ?>
                <code><?php echo h($src['utm_source']); ?><?php if ($src['utm_medium']): ?>/<?php echo h($src['utm_medium']); ?><?php endif; ?><?php if ($src['utm_campaign']): ?>/<?php echo h($src['utm_campaign']); ?><?php endif; ?></code>
                <?php else: ?>
                <span class="hint">—</span>
                <?php endif; ?>
            </td>
            <td class="analytics-num"><?php echo number_format($src['views']); ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
    <p class="hint">No visits to this page in this period.</p>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="analytics-grid">
    <div class="settings-card">
        <h3><i class="fas fa-mobile-alt"></i> Devices</h3>
        <?php if ($totalDevices > 0): ?>
        <div class="analytics-devices">
            <?php foreach ([
                'desktop' => ['Desktop', 'desktop'],
                'mobile' => ['Mobile', 'mobile-alt'],
                'tablet' => ['Tablet', 'tablet-alt'],
            ] as $key => [$label, $icon]): ?>
            <?php
            $count = $deviceBreakdown[$key] ?? 0;
            $pct = $totalDevices > 0 ? round(($count / $totalDevices) * 100) : 0;
            ?>
            <div class="analytics-device">
                <i class="fas fa-<?php echo $icon; ?>"></i>
                <span class="analytics-device-label"><?php echo $label; ?></span>
                <span class="analytics-device-pct"><?php echo $pct; ?>%</span>
                <span class="analytics-device-count"><?php echo number_format($count); ?></span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p class="hint">No device data yet.</p>
        <?php endif; ?>
    </div>

    <div class="settings-card">
        <h3><i class="fas fa-info-circle"></i> About this data</h3>
        <ul class="about-list">
            <li>No cookies — visitors are not tracked across sessions</li>
            <li>No personal data — no IPs, fingerprints, or identifiers stored</li>
            <li>First-party only — no data leaves your server</li>
            <li>Bot traffic is filtered automatically</li>
            <li>Detailed data kept 7 days, then rolled up daily</li>
            <li>Data older than 1 year is pruned</li>
        </ul>
    </div>
</div>

<div class="settings-card">
    <h3><i class="fas fa-tag"></i> UTM tagging guide</h3>
    <p class="card-sub">Add these parameters to links in Facebook posts, QR codes, and email campaigns to track where traffic comes from.</p>
    <div class="analytics-utm-guide">
        <div class="analytics-utm-example">
            <strong>QR code example:</strong>
            <code>https://your-site.com/give/?utm_source=qr&utm_medium=print&utm_campaign=spring-gala</code>
        </div>
        <div class="analytics-utm-example">
            <strong>Facebook post example:</strong>
            <code>https://your-site.com/give/?utm_source=facebook&utm_medium=social&utm_campaign=year-end</code>
        </div>
        <div class="analytics-utm-example">
            <strong>Email newsletter:</strong>
            <code>https://your-site.com/give/?utm_source=mailchimp&utm_medium=email&utm_campaign=march-news</code>
        </div>
    </div>
    <details class="seo-advanced" style="margin-top:1rem">
        <summary>UTM parameter reference</summary>
        <table class="analytics-table" style="margin-top:.75rem">
            <thead><tr><th>Parameter</th><th>Purpose</th><th>Examples</th></tr></thead>
            <tbody>
            <tr><td><code>utm_source</code></td><td>Where the link appears</td><td>facebook, google, newsletter, qr</td></tr>
            <tr><td><code>utm_medium</code></td><td>Type of channel</td><td>social, email, print, cpc</td></tr>
            <tr><td><code>utm_campaign</code></td><td>Campaign name</td><td>spring-gala, year-end-appeal</td></tr>
            </tbody>
        </table>
    </details>
</div>

<div class="settings-card">
    <h3><i class="fas fa-donate"></i> Third-party form detection</h3>
    <p class="card-sub">Forma detects when visitors land on pages with embedded donation forms from Bloomerang, Donorbox, Stripe, and PayPal. These are marked with a <span class="analytics-form-badge" style="display:inline"><i class="fas fa-donate"></i></span> badge above.</p>
    <details class="seo-advanced">
        <summary>About form submission tracking</summary>
        <div style="margin-top:.75rem">
            <p class="hint" style="margin:0 0 .5rem">Forma can detect visits to form pages but <strong>cannot track actual form submissions</strong> for third-party widgets like Bloomerang. These forms run in sandboxed iframes on the provider's domain, and browser security (same-origin policy) prevents any external script from detecting when a form inside them is submitted.</p>
            <p class="hint" style="margin:0">To see donation completions, use Bloomerang's own reporting or set up server-side webhooks from your payment processor. This is a browser security limitation, not a Forma limitation.</p>
        </div>
    </details>
</div>

<?php
fx_settings_scroll_close();
