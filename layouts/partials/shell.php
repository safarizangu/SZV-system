<?php
/**
 * The signed-in shell shared by the admin panel and the agent portal
 * (arrangement copied from Staff Pilot's base layout):
 *
 *   side menu: one link per menu group (opens its first page; badges are
 *     the group's totals; folds to icons)
 *   top bar: menu button · space · bell · account menu
 *   title row: the page's one <h1> · Back · ⋮ (page menu)
 *   section tabs: the other pages of the current menu group
 *   content, then a bottom bar on phones
 *
 * Expects $shell from layouts/admin.php or layouts/agent.php:
 *   cur       basename of the current script
 *   home      URL of the dashboard
 *   search    [[list href, label, query parameter], ...] for Find anything
 *   groups    [label => [[href, label, icon, badge], ...]]  (href may be absolute)
 *   groupIcons [label => icon]  the side menu's icon per group (else its first page's)
 *   bottom    [[href, label, icon, badge], ...]  up to four; Menu is added
 *   account   ['name', 'detail', 'links' => [[href, label, icon]], 'theme' => bool, 'signout' => URL]
 *   notif     HTML of the bell (admin only) or ''
 *   backUrl   URL for Back, or '' for a list page
 * and $pageTitle, $content.
 */
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$is = fn($href) => basename(parse_url($href, PHP_URL_PATH) ?: '') === $shell['cur'];
$icon = fn($name, $size = 16) => \App\Helpers\AdminIcon::render($name, $size);

// Section tabs: the current page's own menu group, when it has more than one page.
$tabs = [];
foreach ($shell['groups'] as $links) {
    foreach ($links as $l) if ($is($l[0])) { $tabs = count($links) > 1 ? $links : []; break 2; }
}
// The side menu's current group: the one holding this page, else the one
// holding the page Back leads to (a package's edit page lights Catalog).
$curGroup = null;
$backBase = basename(parse_url((string)($shell['backUrl'] ?? ''), PHP_URL_PATH) ?: '');
foreach ([$shell['cur'], $backBase] as $want) {
    if ($want === '' || $curGroup !== null) continue;
    foreach ($shell['groups'] as $gl => $links) {
        foreach ($links as $l) if (basename(parse_url($l[0], PHP_URL_PATH) ?: '') === $want) { $curGroup = $gl; break 2; }
    }
}
$theme = ($_SESSION['theme_preference'] ?? 'light') === 'dark' ? 'dark' : 'light';
// "Find anything": the menu's pages (already filtered for this role) and the
// list searches whose pages are in this person's menu.
$findPages = [];
foreach ($shell['groups'] as $gl => $links) {
    foreach ($links as $l) $findPages[] = ['href' => $l[0], 'label' => html_entity_decode(strip_tags($l[1])), 'group' => html_entity_decode(strip_tags($gl))];
}
$inMenu = array_map(fn($x) => basename(parse_url($x['href'], PHP_URL_PATH) ?: ''), $findPages);
$findSearch = array_values(array_filter($shell['search'] ?? [], fn($x) => in_array(basename(parse_url($x[0], PHP_URL_PATH) ?: ''), $inMenu, true)));
?>
<a href="#main-content" class="skip-link">Skip to main content</a>
<div class="sidebar-overlay" id="sidebarOverlay" aria-hidden="true"></div>

<aside class="admin-sidebar" id="adminSidebar" aria-label="Main navigation">
  <div class="sidebar-head">
    <form class="side-search" role="search" action="#" data-find autocomplete="off">
      <label for="global-search" class="sr-only">Find anything</label>
      <?= $icon('search', 15) ?>
      <input id="global-search" type="search" placeholder="Find anything…" title="Find pages and records (Ctrl+K)"
             role="combobox" aria-expanded="false" aria-controls="find-suggest" aria-autocomplete="list" aria-keyshortcuts="Control+K">
      <kbd class="side-search-key" aria-hidden="true">Ctrl K</kbd>
      <div id="find-suggest" class="find-suggest" role="listbox" hidden></div>
    </form>
    <button type="button" class="admin-nav-link side-search-open" data-find-open aria-label="Find anything" title="Find anything"><span class="admin-nav-icon"><?= $icon('search', 16) ?></span></button>
  </div>
  <nav class="admin-nav">
    <?php foreach ($shell['groups'] as $groupLabel => $links):
      if (!$links) continue;
      $active = $groupLabel === $curGroup;
      $plain = html_entity_decode(strip_tags($groupLabel));
      $total = 0;
      foreach ($links as $l) if (is_numeric($l[3] ?? '')) $total += (int)$l[3];
      $gIcon = $shell['groupIcons'][$groupLabel] ?? $links[0][2];
    ?>
    <a href="<?= $e($links[0][0]) ?>" data-group="<?= $e(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($plain)), '-')) ?>" class="admin-nav-link<?= $active ? ' active' : '' ?>"<?= $active ? ' aria-current="true"' : '' ?> title="<?= $e($plain) ?>">
      <span class="admin-nav-icon"><?= $icon($gIcon, 18) ?></span>
      <span class="admin-nav-label"><?= $groupLabel ?></span>
      <?php if ($total > 0): ?><span class="nav-badge" aria-label="<?= $e($total) ?> waiting"><?= $e($total) ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
  </nav>
</aside>

<main class="admin-main" id="main-content">
  <header class="admin-topbar">
    <button type="button" class="admin-hamburger" id="adminHamburger" aria-label="Show or hide the menu" aria-controls="adminSidebar" aria-expanded="false">
      <?= $icon('menu', 20) ?>
    </button>
    <div class="admin-topbar-space"></div>
    <div class="admin-topbar-right">
      <button type="button" class="admin-icon-btn top-search-open" data-find-open aria-label="Find anything"><?= $icon('search', 19) ?></button>
      <?= $shell['notif'] ?>
      <details class="account-menu" id="accountMenu">
        <summary class="account-btn" aria-haspopup="menu" title="<?= $e($shell['account']['name']) ?>">
          <span class="admin-profile-avatar" aria-hidden="true"><?php
            $ini = '';
            foreach (preg_split('/\s+/', trim($shell['account']['name'])) as $p) { if ($p !== '') $ini .= mb_strtoupper(mb_substr($p, 0, 1)); if (mb_strlen($ini) >= 2) break; }
            echo $e($ini ?: 'S');
          ?></span>
          <span class="sr-only">Account</span>
        </summary>
        <div class="account-panel" role="menu">
          <div class="account-who">
            <p class="account-who-name"><?= $e($shell['account']['name']) ?></p>
            <?php if (!empty($shell['account']['detail'])): ?><p class="account-who-detail"><?= $e($shell['account']['detail']) ?></p><?php endif; ?>
          </div>
          <?php foreach ($shell['account']['links'] as [$href, $label, $ic]): ?>
          <a href="<?= $e($href) ?>" class="menu-item" role="menuitem"><?= $icon($ic, 15) ?><?= $e($label) ?></a>
          <?php endforeach; ?>
          <?php if (!empty($shell['account']['theme'])): ?>
          <form method="post" action="<?= $e($shell['account']['theme']) ?>" class="menu-form">
            <?= \App\Middleware\CsrfMiddleware::field() ?>
            <input type="hidden" name="update_theme" value="1">
            <input type="hidden" name="theme" value="<?= $theme === 'dark' ? 'light' : 'dark' ?>">
            <input type="hidden" name="return" value="<?= $e($shell['cur'] . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')) ?>">
            <button type="submit" class="menu-item" role="menuitem"><?= $icon('moon', 15) ?><?= $theme === 'dark' ? 'Light theme' : 'Dark theme' ?></button>
          </form>
          <?php endif; ?>
          <a href="<?= $e($shell['account']['signout']) ?>" class="menu-item menu-item--danger" role="menuitem"><?= $icon('logout', 15) ?>Sign out</a>
        </div>
      </details>
    </div>
  </header>

  <div class="admin-content">
    <div class="page-head">
      <h1 class="page-title"><?= $e($pageTitle ?? '') ?></h1>
      <?php if (!empty($shell['backUrl'])): ?>
      <a href="<?= $e($shell['backUrl']) ?>" class="page-back" data-smart-back><?= $icon('chevron-left', 15) ?><span>Back</span></a>
      <?php endif; ?>
      <details class="page-menu" data-page-menu hidden>
        <summary class="page-menu-btn" aria-haspopup="menu" title="More options"><?= $icon('dots-vertical', 16) ?><span class="sr-only">More options</span><span class="page-menu-dot" hidden></span></summary>
        <div class="page-menu-list" role="menu" data-page-menu-list></div>
      </details>
    </div>
    <?php if ($tabs): ?>
    <nav class="section-tabs" aria-label="Pages in this section">
      <?php foreach ($tabs as [$href, $label]): $active = $is($href); ?>
      <a href="<?= $e($href) ?>"<?= $active ? ' class="is-active" aria-current="page"' : '' ?>><?= $label ?></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <?= $content ?? '' ?>
  </div>
</main>

<?php if (!empty($shell['bottom'])): ?>
<nav class="bottom-nav" aria-label="Quick navigation">
  <?php foreach ($shell['bottom'] as [$href, $label, $ic, $badge]): $active = $is($href); ?>
  <a href="<?= $e($href) ?>" class="bottom-nav-item<?= $active ? ' is-active' : '' ?>"<?= $active ? ' aria-current="page"' : '' ?>>
    <?= $icon($ic, 20) ?><span><?= $e($label) ?></span>
    <?php if ($badge !== '' && $badge !== null): ?><span class="bottom-nav-badge"><?= $e($badge) ?></span><?php endif; ?>
  </a>
  <?php endforeach; ?>
  <button type="button" class="bottom-nav-item" data-open-menu><?= $icon('menu', 20) ?><span>Menu</span></button>
</nav>
<?php endif; ?>

<script type="application/json" id="find-data"><?= json_encode(['pages' => $findPages, 'search' => array_map(fn($x) => ['href' => $x[0], 'label' => $x[1], 'param' => $x[2]], $findSearch)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>

<dialog class="sz-dialog" id="search-dialog" aria-labelledby="search-dialog-title">
  <div class="sz-dialog-head">
    <h2 class="sz-dialog-title" id="search-dialog-title">Search and filter</h2>
    <button type="button" class="sz-dialog-close" data-dialog-close aria-label="Close"><?= $icon('close', 18) ?></button>
  </div>
  <div class="sz-dialog-body" data-search-body></div>
</dialog>
