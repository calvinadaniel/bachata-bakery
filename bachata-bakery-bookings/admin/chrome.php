<?php
/**
 * admin/chrome.php — shared head + top bar for brand-matched admin pages.
 */

declare(strict_types=1);

/** Escape for HTML text/attrs. Safe to redefine if a page already has esc(). */
if (!function_exists('esc')) {
    function esc(?string $s): string
    {
        return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function adminHead(string $title): void
{
    $css = adminUrl('admin.css');
    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="en">' . "\n";
    echo '<head>' . "\n";
    echo '  <meta charset="UTF-8">' . "\n";
    echo '  <meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n";
    echo '  <meta name="robots" content="noindex, nofollow">' . "\n";
    echo '  <title>' . esc($title) . ' — Bachata Bakery</title>' . "\n";
    echo '  <link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
    echo '  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
    echo '  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;0,600;1,500&family=EB+Garamond:ital,wght@0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">' . "\n";
    echo '  <link rel="stylesheet" href="' . esc($css) . '">' . "\n";
    echo '</head>' . "\n";
}

/**
 * @param 'preorders'|'classes'|'' $active
 * @param array{export_window?: string} $opts
 */
function adminTopbar(string $active = '', array $opts = []): void
{
    $logo = adminUrl('bachata-bakery-red-logo-landscape.jpeg') . '?v=1';
    echo '<div class="topbar">' . "\n";
    echo '  <a class="topbar-brand" href="' . esc(adminUrl('dashboard.php')) . '">'
       . '<img class="topbar-logo" src="' . esc($logo) . '" alt="Bachata Bakery" width="280" height="128">'
       . '<span class="topbar-tag">Owner desk</span></a>' . "\n";
    echo '  <nav class="topbar-nav" aria-label="Admin">' . "\n";
    $pre = $active === 'preorders' ? ' class="active"' : '';
    $cls = $active === 'classes' ? ' class="active"' : '';
    echo '    <a' . $pre . ' href="' . esc(adminUrl('dashboard.php')) . '">Preorders</a>' . "\n";
    echo '    <a' . $cls . ' href="' . esc(adminUrl('classes.php')) . '">Classes</a>' . "\n";
    if (!empty($opts['export_window'])) {
        $href = adminUrl('actions/export-csv.php') . '?window=' . rawurlencode($opts['export_window']);
        echo '    <a href="' . esc($href) . '">Export CSV</a>' . "\n";
    }
    $signedIn = (string) ($_SESSION['bb_admin_user'] ?? '');
    if ($signedIn !== '') {
        echo '    <span class="topbar-user">' . esc($signedIn) . '</span>' . "\n";
    }
    echo '    <a href="' . esc(adminUrl('logout.php')) . '">Sign out</a>' . "\n";
    echo '  </nav>' . "\n";
    echo '</div>' . "\n";
    echo '<div class="frieze" aria-hidden="true"></div>' . "\n";
}

function adminStatusBadge(string $status): string
{
    $map = [
        'paid'     => ['badge-paid', 'Paid'],
        'pending'  => ['badge-pending', 'Pending'],
        'failed'   => ['badge-failed', 'Failed'],
        'open'     => ['badge-open', 'Open'],
        'sold_out' => ['badge-sold_out', 'Sold out'],
        'draft'    => ['badge-draft', 'Draft'],
        'closed'   => ['badge-closed', 'Closed'],
    ];
    [$class, $label] = $map[$status] ?? ['badge-draft', $status];
    return '<span class="badge ' . $class . '">' . esc($label) . '</span>';
}
