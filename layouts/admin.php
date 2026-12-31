<!DOCTYPE html>
<html lang="en" data-theme="<?= ($_SESSION['theme_preference'] ?? 'light') === 'dark' ? 'dark' : 'light' ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= $pageTitle ?? 'Admin — Safari Zangu Ventures' ?></title>
  <link rel="icon" type="image/jpeg" href="<?= BASE_PATH ?>/assets/images/logo.jpeg">
  <link rel="stylesheet" href="<?= BASE_PATH ?>/admin/css/admin.css?v=<?= @filemtime(__DIR__ . '/../admin/css/admin.css') ?: time() ?>">
<script>
window.BASE_PATH = "<?= BASE_PATH ?>";
window.CSRF_TOKEN = "<?= \App\Middleware\CsrfMiddleware::token() ?>";
</script>
</head>
<body class="admin-body">
<?php
    $cur = basename($_SERVER['PHP_SELF']);

    // Count unread messages for badge
    $unreadCount  = 0;
    $queuePending = 0;
    $remindersDue = 0;
    $newRequests  = 0;
    $openIncidents = 0;
    $reviewOpen   = 0;
    // Topbar notification bell — same "new/unactioned" counts as the nav
    // badges above, plus new leads and recent bookings, which don't have
    // their own nav badge. Small preview rows (LIMIT 5 each) so the
    // dropdown shows what's new, not just a number.
    $newLeadsCount    = 0;
    $newBookingsCount = 0;
    $notifMessages    = [];
    $notifRequests    = [];
    $notifLeads       = [];
    $notifBookings    = [];
    try {
      $db_nav       = \App\Models\Database::getInstance();
      $unreadCount  = (int)$db_nav->query("SELECT COUNT(*) FROM contact_messages WHERE is_read=0")->fetchColumn();
      $queuePending = (int)$db_nav->query("SELECT COUNT(*) FROM email_queue WHERE status='pending'")->fetchColumn();
      $remindersDue = (int)$db_nav->query("SELECT COUNT(*) FROM booking_reminders WHERE status='pending' AND send_at<=DATE_ADD(NOW(),INTERVAL 24 HOUR)")->fetchColumn();
      $navScoped = \App\Services\OwnershipScope::isScoped();
      $navMe     = \App\Services\OwnershipScope::currentAgentId();
      [$reqScope, $reqP] = $navScoped ? \App\Services\OwnershipScope::customRequestsListSql($navMe) : ['1=1', []];
      [$bkScope,  $bkP]  = $navScoped ? \App\Services\OwnershipScope::bookingsListSql($navMe)       : ['1=1', []];
      $leadScope = $navScoped ? 'agent_id = ?' : '1=1';
      $leadP     = $navScoped ? [$navMe] : [];
      $newRequests  = (int)(function() use ($db_nav, $reqScope, $reqP) { $s = $db_nav->prepare("SELECT COUNT(*) FROM custom_safari_requests WHERE status='new' AND $reqScope"); $s->execute($reqP); return $s->fetchColumn(); })();
      $openIncidents = (int)$db_nav->query("SELECT COUNT(*) FROM incidents WHERE status='open'")->fetchColumn();
      // Review queue badge: requests past their review deadline, not yet sent.
      $reviewOpen = (int)$db_nav->query("SELECT (SELECT COUNT(*) FROM bookings WHERE review_status IN ('received','in_review','awaiting_approval','changes_needed') AND payment_status <> 'cancelled' AND review_due_at <= NOW())
                                              + (SELECT COUNT(*) FROM custom_safari_requests WHERE review_status IN ('received','in_review','awaiting_approval','changes_needed') AND status NOT IN ('closed','converted') AND review_due_at <= NOW())")->fetchColumn();
      $ls = $db_nav->prepare("SELECT COUNT(*) FROM leads WHERE pipeline_stage='lead' AND $leadScope"); $ls->execute($leadP);
      $newLeadsCount = (int)$ls->fetchColumn();
      $bs = $db_nav->prepare("SELECT COUNT(*) FROM bookings WHERE created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR) AND $bkScope"); $bs->execute($bkP);
      $newBookingsCount = (int)$bs->fetchColumn();

      $notifMessages = $db_nav->query("SELECT id, full_name, message, created_at FROM contact_messages WHERE is_read=0 ORDER BY created_at DESC LIMIT 5")->fetchAll();
      $rq = $db_nav->prepare("SELECT id, full_name, created_at FROM custom_safari_requests WHERE status='new' AND $reqScope ORDER BY created_at DESC LIMIT 5"); $rq->execute($reqP);
      $notifRequests = $rq->fetchAll();
      $ll = $db_nav->prepare("SELECT id, full_name, created_at FROM leads WHERE pipeline_stage='lead' AND $leadScope ORDER BY created_at DESC LIMIT 5"); $ll->execute($leadP);
      $notifLeads = $ll->fetchAll();
      $bl = $db_nav->prepare("SELECT booking_ref, full_name, created_at FROM bookings WHERE created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR) AND $bkScope ORDER BY created_at DESC LIMIT 5"); $bl->execute($bkP);
      $notifBookings = $bl->fetchAll();
    } catch(Exception $e) {}
    $notifTotal = $unreadCount + $newRequests + $newLeadsCount + $newBookingsCount;

    // Regrouped per an explicit admin request — Dashboard is now just the
    // one overview page; former Dashboards widgets (Sales & Pipeline,
    // Profitability, Customer Experience, Agent Performance) moved into
    // Analytics/Agent below instead of sharing a group with the overview.
    // analytics.php (Web Analytics), operations_calendar.php (Ops
    // Calendar), dashboard_operations.php (Operations dashboard
    // widget), dashboard_fleet.php (Suppliers & Fleet widget) and
    // room_availability.php (Room Availability, formerly its own "Field
    // Operations" group alongside Incidents/Emergency Contacts — those two
    // moved into Operations/Catalog below, this one dropped) were
    // deliberately left out of the requested structure — the pages still
    // exist and work, they're just not linked from the sidebar anymore.
    // Group membership here is load-bearing for the role filter below —
    // see the comment there before adding/removing anything.
    $groups = [
      'Dashboard' => [
        ['index.php',            'Overview',         'dashboard', ''],
      ],
      'Operations' => [
        ['review_queue.php',     'Review Queue',     'clock', $reviewOpen > 0 ? $reviewOpen : ''],
        ['bookings.php',         'Bookings',         'bookings', ''],
        ['custom_requests.php',  'Requests',         'requests', $newRequests > 0 ? $newRequests : ''],
        ['leads.php',            'Leads',            'leads', $newLeadsCount > 0 ? $newLeadsCount : ''],
        ['quotations.php',       'Quotations',       'quotations', ''],
        ['invoices.php',         'Invoices',         'invoices', ''],
        ['customers.php',        'Customers',        'customers', ''],
        ['contact_messages.php', 'Messages',         'messages', $unreadCount > 0 ? $unreadCount : ''],
        ['incidents.php',         'Incidents',        'incident', $openIncidents > 0 ? $openIncidents : ''],
      ],
      'Communications' => [
        ['email_templates.php', 'Email Templates',   'email-template', ''],
        ['email_queue.php',      'Email Queue',      'email-queue', $queuePending > 0 ? $queuePending : ''],
        ['reminders.php',        'Reminders',        'reminders', $remindersDue > 0 ? $remindersDue : ''],
      ],
      'Catalog' => [
        ['packages.php',         'Packages',         'packages', ''],
        ['itineraries.php',      'Itineraries',      'itineraries', ''],
        ['accommodations.php',   'Accommodations',   'accommodations', ''],
        ['activities.php',       'Activities',       'activities', ''],
        ['vehicles.php',         'Fleet',            'fleet', ''],
        ['park_fees.php',        'Park Fees',        'park-fees', ''],
        ['seasonal_rates.php',   'Seasons',          'seasons', ''],
        ['emergency_contacts.php', 'Emergency Contacts', 'alert', ''],
      ],
      'People &amp; Partners' => [
        ['team_members.php',     'Team',             'team', ''],
        ['suppliers.php',        'Suppliers',        'suppliers', ''],
        ['staff.php',            'Guides &amp; Drivers', 'guide', ''],
      ],
      'Analytics' => [
        ['dashboard_profitability.php','Profitability',  'trending', ''],
        ['dashboard_customer_experience.php', 'Customer Experience', 'star', ''],
        ['reviews.php',          'Reviews',          'star', ''],
        ['dashboard_sales.php',  'Sales &amp; Pipeline', 'analytics', ''],
        ['visit_sources.php',    'Visit Sources',    'analytics', ''],
      ],
      'Agent' => [
        ['dashboard_agents.php', 'Agent Performance','target', ''],
        ['commissions.php',      'Commissions',      'commissions', ''],
      ],
      'Gallery' => [
        ['poster_maker.php',     'Poster Maker',     'poster', ''],
        ['gallery.php',          'Image Gallery',    'gallery', ''],
      ],
      'Settings' => [
        ['settings.php',          'General',          'moon', ''],
        ['level_settings.php',    'Level Picker',     'accommodations', ''],
        ['currency_rates.php',   'Currencies',       'currency', ''],
        ['users.php',             'Users',            'users', ''],
        ['activity_log.php',      'Activity Log',     'clock', ''],
      ],
    ];

    // Role-based sidebar: superadmin/admin see every group unchanged.
    // staff loses Settings (still full access within what's left — the
    // pages themselves aren't restricted for staff, only the nav and the
    // Settings pages' own direct-access guard are). agent is narrowed to
    // Dashboard + Operations + Agent, where several pages additionally
    // scope their data to the signed-in agent's own records (leads.php,
    // quotations.php, commissions.php, invoices.php).
    $myNavRole = $_SESSION['admin_role'] ?? 'agent';
    // Profitability and Agent Performance carry margin/cross-agent data
    // that admin/dashboard_profitability.php and admin/dashboard_agents.php
    // already gate server-side (isAdminRole()) — hidden here too so the
    // nav never shows a link a non-admin/superadmin can't actually open.
    if ($myNavRole !== 'admin' && $myNavRole !== 'superadmin') {
        $groups['Analytics'] = array_values(array_filter($groups['Analytics'], fn($l) => $l[0] !== 'dashboard_profitability.php'));
        $groups['Agent']     = array_values(array_filter($groups['Agent'], fn($l) => $l[0] !== 'dashboard_agents.php'));
    }
    if ($myNavRole === 'agent') {
        // Incidents now lives in Operations (moved from the old Field
        // Operations group) but admin/incidents.php still denies agents
        // server-side — same "no dead link" reasoning as Profitability/
        // Agent Performance above.
        $groups['Operations'] = array_values(array_filter($groups['Operations'], fn($l) => !in_array($l[0], ['incidents.php', 'review_queue.php'], true)));
        $groups = [
            'Dashboard'  => $groups['Dashboard'],
            'Operations' => $groups['Operations'],
            'Agent'      => $groups['Agent'],
        ];
    } elseif ($myNavRole === 'staff') {
        unset($groups['Settings']);
    }


// Topbar notification bell: the same "new/unactioned" counts as the menu
// badges, with up to five preview rows per kind.
$notifGroups = [
  ['label' => 'Unread Messages', 'count' => $unreadCount,     'href' => 'contact_messages.php', 'rows' => $notifMessages, 'nameKey' => 'full_name', 'subKey' => 'message'],
  ['label' => 'New Requests',    'count' => $newRequests,     'href' => 'custom_requests.php',  'rows' => $notifRequests, 'nameKey' => 'full_name', 'subKey' => null],
  ['label' => 'New Leads',       'count' => $newLeadsCount,   'href' => 'leads.php',            'rows' => $notifLeads,    'nameKey' => 'full_name', 'subKey' => null],
  ['label' => 'New Bookings',    'count' => $newBookingsCount,'href' => 'bookings.php',         'rows' => $notifBookings, 'nameKey' => 'full_name', 'subKey' => 'booking_ref'],
];
ob_start(); ?>
<div class="admin-notif" id="adminNotif">
  <button type="button" class="admin-icon-btn admin-notif-toggle" id="notifToggle" aria-label="Notifications" aria-expanded="false" aria-controls="notifPanel">
    <?= \App\Helpers\AdminIcon::render('bell', 19) ?>
    <?php if ($notifTotal > 0): ?><span class="admin-notif-badge"><?= $notifTotal > 99 ? '99+' : $notifTotal ?></span><?php endif; ?>
  </button>
  <div class="admin-notif-panel" id="notifPanel" role="region" aria-label="Notifications">
    <div class="admin-notif-panel-header">Notifications</div>
    <?php if ($notifTotal === 0): ?>
    <div class="admin-notif-empty">You're all caught up.</div>
    <?php else: foreach ($notifGroups as $g): if (empty($g['rows'])) continue; ?>
    <div class="admin-notif-group">
      <a href="<?= $g['href'] ?>" class="admin-notif-group-title"><?= htmlspecialchars($g['label']) ?> (<?= $g['count'] ?>)</a>
      <?php foreach ($g['rows'] as $r): ?>
      <a href="<?= $g['href'] ?>" class="admin-notif-item">
        <strong><?= htmlspecialchars($r[$g['nameKey']] ?? '') ?></strong>
        <?php if ($g['subKey'] && !empty($r[$g['subKey']])): ?>
        <span><?= htmlspecialchars(mb_strlen($r[$g['subKey']]) > 60 ? mb_substr($r[$g['subKey']], 0, 60) . '…' : $r[$g['subKey']]) ?></span>
        <?php endif; ?>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endforeach; endif; ?>
  </div>
</div>
<?php
$notifHtml = ob_get_clean();

// Back: record and form pages return to their list; a list opened from
// the menu has none. A page can set $backUrl itself to override this.
$backMap = [
  'package_edit.php'   => 'packages.php',
  'itinerary_edit.php' => 'itineraries.php',
  'quotation_new.php'  => 'quotations.php',
  'customer_view.php'  => 'customers.php',
  'change_password.php'=> 'profile.php',
  'profile.php'        => 'index.php',
  'analytics.php'      => 'index.php',
  'dashboard_operations.php' => 'index.php',
  'dashboard_fleet.php'      => 'index.php',
  'operations_calendar.php'  => 'index.php',
  'room_availability.php'    => 'index.php',
];

$roleNames = ['superadmin' => 'Superadmin', 'admin' => 'Admin', 'staff' => 'Staff', 'agent' => 'Agent'];
$isAdminNav = in_array($myNavRole, ['admin', 'superadmin'], true);
$shell = [
  'cur'     => $cur,
  'home'    => 'index.php',
  'groups'  => $groups,
  'groupIcons' => ['Dashboard' => 'dashboard', 'Operations' => 'bookings', 'Communications' => 'messages',
    'Catalog' => 'packages', 'People &amp; Partners' => 'team', 'Analytics' => 'analytics',
    'Agent' => 'target', 'Gallery' => 'gallery', 'Settings' => 'settings'],
  'search'  => [['bookings.php', 'Bookings', 'search'], ['customers.php', 'Customers', 'q'], ['quotations.php', 'Quotations', 'q'],
                ['custom_requests.php', 'Requests', 'search'], ['invoices.php', 'Invoices', 'search']],
  'bottom'  => $myNavRole === 'agent'
      ? [['index.php', 'Home', 'dashboard', ''], ['leads.php', 'Leads', 'leads', $newLeadsCount ?: ''], ['quotations.php', 'Quotes', 'quotations', ''], ['commissions.php', 'Commissions', 'commissions', '']]
      : [['index.php', 'Home', 'dashboard', ''], ['review_queue.php', 'Review', 'clock', $reviewOpen ?: ''], ['bookings.php', 'Bookings', 'bookings', ''], ['custom_requests.php', 'Requests', 'requests', $newRequests ?: '']],
  'account' => [
      'name'    => $_SESSION['admin_full_name'] ?? $_SESSION['admin_username'] ?? 'Admin',
      'detail'  => $roleNames[$myNavRole] ?? ucfirst((string)$myNavRole),
      'links'   => [['profile.php', 'Profile', 'key']],
      'theme'   => $isAdminNav ? 'settings.php' : '',
      'signout' => 'logout.php',
  ],
  'notif'   => $notifHtml,
  'backUrl' => $backUrl ?? ($backMap[$cur] ?? ''),
];
include __DIR__ . '/partials/shell.php';
?>
<script src="<?= BASE_PATH ?>/admin/js/admin-validator.js?v=<?= @filemtime(__DIR__ . '/../admin/js/admin-validator.js') ?: time() ?>"></script>
<script src="<?= BASE_PATH ?>/admin/js/admin.js?v=<?= @filemtime(__DIR__ . '/../admin/js/admin.js') ?: time() ?>"></script>
<script src="<?= BASE_PATH ?>/admin/js/shell.js?v=<?= @filemtime(__DIR__ . '/../admin/js/shell.js') ?: time() ?>"></script>
</body>
</html>