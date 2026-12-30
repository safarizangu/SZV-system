<?php
/**
 * php/quotation_email.php
 * Send a quotation by email to the client via PHPMailer.
 * Called from admin/quotations.php and admin/quotation_new.php, both via
 * POST + CSRF — sends a real email to the client, so a plain GET link
 * (the previous admin/quotation_new.php behavior) isn't safe here.
 */
ob_start();
require_once __DIR__ . '/../app/bootstrap.php';

use App\Middleware\AuthMiddleware;
AuthMiddleware::requireAdmin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_PATH . '/admin/quotations.php?msg=' . urlencode('Invalid request method.'));
    exit;
}
\App\Middleware\CsrfMiddleware::validateOrDie();
if (\App\Services\OwnershipScope::isScoped()) {
    $__qid = (int)($_POST['id'] ?? 0);
    if (!\App\Services\OwnershipScope::ownsQuotation(\App\Models\Database::getInstance(), $__qid, \App\Services\OwnershipScope::currentAgentId())) {
        \App\Services\AccessGuard::denyPlain('quotation', (string)$__qid, basename($_SERVER['SCRIPT_NAME']));
    }
}

$id = (int)($_POST['id'] ?? 0);
if (!$id) {
    header('Location: ' . BASE_PATH . '/admin/quotations.php?msg=' . urlencode('No quotation ID.'));
    exit;
}

$db = \App\Models\Database::getInstance();
try {
    $s = $db->prepare("SELECT * FROM quotations WHERE id=?");
    $s->execute([$id]);
    $q = $s->fetch();
    if (!$q) {
        header('Location: ' . BASE_PATH . '/admin/quotations.php?msg=' . urlencode('Quotation not found.'));
        exit;
    }
} catch (Exception $e) {
    error_log('[quotation_email] ' . $e->getMessage());
    header('Location: ' . BASE_PATH . '/admin/quotations.php?msg=' . urlencode('Could not load this quotation. Please try again or contact support.'));
    exit;
}

// Approval gate: sending is App\Services\QuoteApproval::send(), which
// refuses unless this quotation is approved at its current version, sends
// each version at most once, archives the versioned PDFs, sets
// valid_until from QUOTATION_VALIDITY_DAYS, links to the quote page (never
// to a URL with the tracking password) and starts the deposit clock.
$back = !empty($_POST['return']) && $_POST['return'] === 'editor'
    ? BASE_PATH . '/admin/quotation_new.php?id=' . $id . '&msg='
    : BASE_PATH . '/admin/quotations.php?msg=';
$res = \App\Services\QuoteApproval::send($db, $id, (int)($_SESSION['admin_user_id'] ?? 0));
ob_end_clean();
header('Location: ' . $back . urlencode(($res['ok'] ? '✓ ' : '✗ ') . $res['message']));
exit;
