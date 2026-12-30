<?php
/**
 * The AFCON 2027 page has been retired: old links (posts, ads, QR codes)
 * land on Book Now instead. bootstrap.php runs Attribution::capture()
 * first, so the visit and any UTM tags are still recorded; the query
 * string is passed on unchanged.
 */
require_once __DIR__ . '/../app/bootstrap.php';

$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
// Only plain query characters; anything else is dropped rather than echoed into a header.
if ($qs !== '' && !preg_match('/^[A-Za-z0-9_.~%&=+\-]*$/', $qs)) $qs = '';
header('Location: ' . BASE_PATH . '/book.php' . ($qs !== '' ? '?' . $qs : ''), true, 301);
exit;
