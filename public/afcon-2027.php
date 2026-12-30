<?php
/**
 * AFCON 2027 landing page. Everything on it that is a business fact
 * (packages, prices, fixtures, add-ons, host cities, the reel, any
 * capacity notice) comes from admin/afcon.php; an empty item is hidden.
 * No tournament logos and no implied partnership.
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Services\Afcon;

$db = \App\Models\Database::getInstance();
$e  = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$fixtures = Afcon::fixtures($db);
$match    = Afcon::fixture($db, $_GET['match'] ?? null);
$packages = Afcon::packages($db);
$addons   = Afcon::activities($db);
$cities   = Afcon::hostCities($db);
$reel     = Afcon::reel($db);
$notice   = Afcon::capacityNotice($db);
$mq       = $match ? '&match=' . (int)$match['id'] : '';

$pageTitle       = 'AFCON 2027 and Safari: Football in East Africa, Wildlife in Tanzania | Safari Zangu Ventures';
$pageDescription = 'Travelling to East Africa for AFCON 2027 (19 June to 17 July 2027)? Pair your match days with a private Tanzania safari, planned and reviewed by our Arusha team.';
$pageCanonical   = 'https://safarizanguven.com/' . Afcon::PAGE;
ob_start();
?>
<div class="page-hero" style="padding:clamp(5rem,9vw,7rem) var(--pad) 3rem">
  <div class="page-hero-inner container-sz">
    <div>
      <div class="breadcrumb-sz"><a href="<?= BASE_PATH ?>/">Home</a><span>/</span>AFCON 2027</div>
      <p class="eyebrow">19 June to 17 July 2027 · Kenya, Tanzania, Uganda</p>
      <h1 class="display-1">Football<br><em>&amp; Safari</em></h1>
    </div>
    <div>
      <p style="color:var(--black);font-size:.95rem;font-weight:500;line-height:1.8">
        The Africa Cup of Nations comes to East Africa in 2027. Come for the matches and stay for the wildlife:
        we plan a private safari from Arusha around the days you want to be in the stadium.
      </p>
      <p style="margin-top:1.25rem;display:flex;gap:.75rem;flex-wrap:wrap">
        <a href="#af-plan" class="btn-sz-primary">Plan my trip</a>
        <?php if ($packages): ?><a href="#af-packages" class="btn-sz-outline">See packages</a><?php endif; ?>
      </p>
    </div>
  </div>
</div>

<?php if ($notice !== ''): ?>
<section class="section-sm" aria-label="Availability">
  <div class="container-sz">
    <p class="af-notice" role="note"><?= $e($notice) ?></p>
  </div>
</section>
<?php endif; ?>

<?php if ($reel): ?>
<section class="section-sm">
  <div class="container-sz af-reel">
    <?php if ($reel['type'] === 'video'): ?>
      <video controls playsinline preload="metadata" src="<?= $e(BASE_PATH . $reel['src']) ?>" aria-label="Safari Zangu Ventures AFCON 2027 reel"></video>
    <?php else: ?>
      <a class="btn-sz-outline" href="<?= $e($reel['href']) ?>" target="_blank" rel="noopener noreferrer">Watch our AFCON 2027 reel <span class="visually-hidden">(opens in a new tab)</span></a>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($fixtures): ?>
<section class="section" id="af-matches">
  <div class="container-sz">
    <div class="section-header">
      <p class="section-label">Match days</p>
      <h2 class="display-3">Choose your <em>match</em></h2>
    </div>
    <form method="get" action="<?= $e(BASE_PATH . '/' . Afcon::PAGE) ?>#af-plan" class="af-match-form">
      <label class="form-label" for="af-match">Match you plan to attend</label>
      <select id="af-match" name="match" class="form-control-sz">
        <option value="">No match chosen yet</option>
        <?php foreach ($fixtures as $f): ?>
        <option value="<?= (int)$f['id'] ?>" <?= $match && (int)$match['id'] === (int)$f['id'] ? 'selected' : '' ?>><?= $e(Afcon::fixtureLabel($f)) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn-sz-dark">Use this match</button>
    </form>
    <?php if ($match): ?>
    <p class="af-chosen" role="status">Planning around: <strong><?= $e(Afcon::fixtureLabel($match)) ?></strong><?= trim((string)$match['venue']) !== '' ? ' · ' . $e($match['venue']) : '' ?></p>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<section class="section" id="af-packages">
  <div class="container-sz">
    <div class="section-header">
      <p class="section-label">Safari packages</p>
      <h2 class="display-3">Safari around <em>the football</em></h2>
    </div>
    <?php if ($packages): ?>
    <div class="af-grid">
      <?php foreach ($packages as $p): $from = (float)$p['price_1pax']; ?>
      <article class="af-card">
        <h3><?= $e($p['name']) ?></h3>
        <p class="af-meta"><?= (int)$p['duration_days'] ?> days · <?= $e(ACCOMMODATION_LEVELS[strtolower((string)$p['accommodation_level'])] ?? '') ?></p>
        <?php if (trim((string)$p['short_description']) !== ''): ?><p><?= $e($p['short_description']) ?></p><?php endif; ?>
        <p class="af-price"><?= $from > 0 ? 'From $' . number_format($from) . ' per person' : 'Price on request' ?></p>
        <a class="btn-sz-outline" href="<?= $e(BASE_PATH . '/book.php?package_id=' . (int)$p['id'] . $mq) ?>">Request this safari<span class="visually-hidden">: <?= $e($p['name']) ?></span></a>
      </article>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p style="max-width:640px;font-size:.92rem;line-height:1.8">Our AFCON 2027 packages are being finalised. Tell us your match days and how long you can stay, and a planner will put together a private safari for you.</p>
    <?php endif; ?>
  </div>
</section>

<?php if ($cities): ?>
<section class="section">
  <div class="container-sz">
    <div class="section-header">
      <p class="section-label">Host cities</p>
      <h2 class="display-3">Where the <em>matches</em> are</h2>
    </div>
    <ul class="af-cities">
      <?php foreach ($cities as $c): ?>
      <li><strong><?= $e($c['city']) ?></strong><?= $c['country'] !== '' ? '<span>' . $e($c['country']) . '</span>' : '' ?></li>
      <?php endforeach; ?>
    </ul>
    <p style="font-size:.85rem;max-width:640px;line-height:1.8">From Arusha we reach Tarangire, Ngorongoro and the Serengeti by road or light aircraft, so a safari fits before, between or after your matches.</p>
  </div>
</section>
<?php endif; ?>

<?php if ($addons): ?>
<section class="section">
  <div class="container-sz">
    <div class="section-header">
      <p class="section-label">Add-ons</p>
      <h2 class="display-3">Make it <em>yours</em></h2>
    </div>
    <ul class="af-addons">
      <?php foreach ($addons as $a): ?>
      <li>
        <span class="af-addon-name"><?= $e($a['name']) ?></span>
        <span class="af-addon-price"><?= $e(Afcon::priceLabel($a)) ?></span>
        <?php if (trim((string)$a['description']) !== ''): ?><span class="af-addon-desc"><?= $e($a['description']) ?></span><?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <p style="font-size:.8rem;margin-top:.75rem">Ask your planner to add any of these to your trip.</p>
  </div>
</section>
<?php endif; ?>

<section class="section" id="af-plan">
  <div class="container-sz" style="max-width:780px">
    <div class="section-header">
      <p class="section-label">Plan</p>
      <h2 class="display-3">Tell us your <em>dates</em></h2>
    </div>
    <p style="font-size:.92rem;line-height:1.8">Every request is reviewed personally by a named planner, who replies within <?= (int)\App\Services\PlannerAssignment::deadlineHours() ?> hours. Nothing is booked or charged until you have seen and accepted your quotation.</p>
    <p style="margin-top:1.25rem;display:flex;gap:.75rem;flex-wrap:wrap">
      <a class="btn-sz-primary" href="<?= $e(BASE_PATH . '/?' . ltrim($mq, '&') . '#customize') ?>">Design my AFCON safari</a>
      <a class="btn-sz-outline" href="<?= $e(BASE_PATH . '/contact.php') ?>">Ask a question</a>
    </p>
    <p style="font-size:.75rem;color:var(--gray-500,#6b7280);margin-top:2rem;line-height:1.7">Safari Zangu Ventures is an independent safari operator. We are not affiliated with, endorsed by or a partner of CAF or the tournament organisers.</p>
  </div>
</section>
<?php
$content = ob_get_clean();
include __DIR__ . '/../layouts/app.php';
