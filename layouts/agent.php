<!DOCTYPE html>
<html lang="en" data-theme="<?= ($_SESSION['theme_preference'] ?? 'light') === 'dark' ? 'dark' : 'light' ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= htmlspecialchars($pageTitle ?? 'Agent Portal') ?> — Safari Zangu Ventures</title>
  <link rel="icon" type="image/jpeg" href="<?= BASE_PATH ?>/assets/images/logo.jpeg">
  <link rel="stylesheet" href="<?= BASE_PATH ?>/admin/css/admin.css?v=<?= @filemtime(__DIR__ . '/../admin/css/admin.css') ?: time() ?>">
  <link rel="stylesheet" href="<?= BASE_PATH ?>/agent-portal/css/agent.css?v=<?= @filemtime(__DIR__ . '/../agent-portal/css/agent.css') ?: time() ?>">
<script>
window.BASE_PATH = "<?= BASE_PATH ?>";
window.CSRF_TOKEN = "<?= \App\Middleware\CsrfMiddleware::token() ?>";
</script>
</head>
<body class="admin-body agent-body">
<?php
// The agent portal uses the admin panel's shell (layouts/partials/shell.php)
// with the agent's own pages. Absolute, BASE_PATH-rooted links: this layout
// is also used by admin/quotation_new.php and admin/quotations.php when the
// signed-in user is an agent, and those live in another folder.
$agentBase = BASE_PATH . '/agent-portal/';
$cur = basename($_SERVER['PHP_SELF']);
$shell = [
  'cur'    => $cur,
  'home'   => $agentBase . 'index.php',
  'sub'    => 'Agent portal',
  'groups' => [
    'Dashboard' => [[$agentBase . 'index.php', 'Dashboard', 'dashboard', '']],
    'My work'   => [
      [$agentBase . 'leads.php',       'Leads',       'leads', ''],
      [$agentBase . 'commissions.php', 'Commissions', 'commissions', ''],
    ],
    'Account'   => [[$agentBase . 'profile.php', 'Profile', 'key', '']],
  ],
  'bottom' => [
    [$agentBase . 'index.php',       'Home',        'dashboard', ''],
    [$agentBase . 'leads.php',       'Leads',       'leads', ''],
    [$agentBase . 'commissions.php', 'Commissions', 'commissions', ''],
    [$agentBase . 'profile.php',     'Profile',     'key', ''],
  ],
  'account' => [
    'name'    => $_SESSION['admin_full_name'] ?? $_SESSION['admin_username'] ?? 'Agent',
    'detail'  => 'Agent',
    'links'   => [[$agentBase . 'profile.php', 'Profile', 'key']],
    'theme'   => '',
    'signout' => $agentBase . 'logout.php',
  ],
  'notif'   => '',
  'backUrl' => $backUrl ?? ($cur === 'quotation_new.php' ? BASE_PATH . '/admin/quotations.php' : ''),
];
include __DIR__ . '/partials/shell.php';
?>
<script src="<?= BASE_PATH ?>/admin/js/admin-validator.js?v=<?= @filemtime(__DIR__ . '/../admin/js/admin-validator.js') ?: time() ?>"></script>
<script src="<?= BASE_PATH ?>/admin/js/admin.js?v=<?= @filemtime(__DIR__ . '/../admin/js/admin.js') ?: time() ?>"></script>
<script src="<?= BASE_PATH ?>/admin/js/shell.js?v=<?= @filemtime(__DIR__ . '/../admin/js/shell.js') ?: time() ?>"></script>
</body>
</html>
