<?php
// One list of five accommodation levels, defined once in config/app.php.
$levels = ACCOMMODATION_LEVELS;
$pickerOn = false; $pickerPreview = false;
try {
    $db = \App\Models\Database::getInstance();
    // Level picker (Phase 2): off until the team turns it on in
    // admin/level_settings.php; a signed-in admin can preview it with
    // ?level_preview=1 while it is off.
    $pickerPreview = !\App\Services\LevelPicker::enabled($db) && \App\Services\LevelPicker::previewAllowed() && !empty($_GET['level_preview']);
    $pickerOn = \App\Services\LevelPicker::enabled($db) || $pickerPreview;
    $packages = $db->query(
        "SELECT * FROM packages WHERE is_active=1 ORDER BY sort_order ASC, id ASC"
    )->fetchAll();
    $pkgMap = [];
    foreach ($packages as &$p) {
        $p["gallery"]       = json_decode($p["gallery_images"] ?? "[]", true) ?: [];
        $p["includes_arr"]  = json_decode($p["includes"]       ?? "[]", true) ?: [];
        $p["excludes_arr"]  = json_decode($p["excludes"]       ?? "[]", true) ?: [];
        $pkgMap[$p["slug"]] = $p;
    }
    unset($p);
    // Links from package pages use ?package_id=.
    $prePkgId = empty($quoteData) ? (int)($_GET['package_id'] ?? 0) : 0;
} catch (\Exception $e) {
    $prePkgId = 0;
    $packages = []; $pkgMap = [];
    error_log("[view] " . $e->getMessage());
}
?>

<?php if (!empty($quoteData)): ?>
<div style="background:#0a0a0a;color:#fff;padding:.85rem 1.5rem;font-size:.82rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.5rem">
  <span>✓ Pre-filled from Quotation <strong><?= htmlspecialchars($quoteData['quote_ref']) ?></strong>
    — <?= htmlspecialchars($quoteData['client_name']) ?>
    · <?= (int)$quoteData['adults']+(int)$quoteData['children'] ?> traveler(s)
    · USD $<?= number_format($quoteData['grand_total'],0) ?></span>
  <?php if (!empty($_SESSION['admin_authenticated'])): ?>
  <a href="<?= BASE_PATH ?>/admin/quotation_new.php?id=<?= (int)$quoteData['id'] ?>" style="color:#fff;font-size:.72rem;text-decoration:underline">← Back to Quotation</a>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="page-hero">
  <div class="page-hero-inner container-sz">
    <div>
      <div class="breadcrumb-sz"><a href="<?= BASE_PATH ?>/">Home</a><span>/</span>Book</div>
      <h1 class="display-1">Book Your<br><em>Safari</em></h1>
    </div>
    <div>
      <p style="color:var(--black);font-size:.95rem;line-height:1.8;font-weight:500">
        Complete the form below to reserve your dates. We'll confirm availability
        within 24 hours and send a secure payment link — card, PayPal, or bank transfer accepted.
      </p>
      <div class="mt-3" style="border:1.5px solid var(--black);padding:1rem 1.25rem;font-size:.82rem;line-height:1.9;color:var(--black);background:var(--off-white, #f8f8f6)">
        <strong style="font-size:.65rem;letter-spacing:.14em;text-transform:uppercase;font-weight:700;display:block;margin-bottom:.3rem">Booking Policy</strong>
        25–30% deposit secures your dates · Full balance due 45 days before departure<br>
        Confirmation email sent within minutes · 24-hour human response
      </div>
    </div>
  </div>
</div>

<section class="section">
  <div class="container-sz">
    <div class="booking-layout">

      <!-- ── BOOKING FORM ───────────────────────────────── -->
      <div>
        <form id="booking-form" data-action="api/book.php" data-validate-form novalidate>
          <input type="hidden" name="_csrf" value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="travelers" id="travelers-hidden" value="">
          <input type="hidden" name="package_name" id="package-name-hidden">
          <div class="hp-field" aria-hidden="true">
            <label for="bk-website">Website</label>
            <input type="text" id="bk-website" name="website" tabindex="-1" autocomplete="off">
          </div>

          <!-- Step 1: Your Details -->
          <div class="sz-form-section">
            <p class="sz-form-section-title">01 — Your Details</p>

            <div class="form-row">
              <div class="form-group">
                <label class="form-label" for="bk-name">
                  Full Name <span class="sz-required">*</span>
                  <span class="sz-hint">As on passport</span>
                </label>
                <input type="text" id="bk-name" name="full_name"
                       class="form-control-sz"
                       placeholder="e.g. John Kamau"
                       data-validate="required name"
                       data-label="Full name"
                       value="<?= htmlspecialchars($quoteData['client_name'] ?? '') ?>"
                       autocomplete="name" required>
              </div>
              <div class="form-group">
                <label class="form-label" for="bk-email">
                  Email Address <span class="sz-required">*</span>
                </label>
                <input type="email" id="bk-email" name="email"
                       class="form-control-sz"
                       placeholder="your@email.com"
                       data-validate="required email"
                       data-label="Email"
                       value="<?= htmlspecialchars($quoteData['client_email'] ?? '') ?>"
                       autocomplete="email" required>
              </div>
            </div>

            <div class="form-row">
              <div class="form-group">
                <label class="form-label" for="bk-phone">
                  Phone / WhatsApp <span class="sz-required">*</span>
                  <span class="sz-hint">Include country code</span>
                </label>
                <input type="tel" id="bk-phone" name="phone"
                       class="form-control-sz"
                       placeholder="+255 700 000 000"
                       data-validate="required phone"
                       data-label="Phone number"
                       value="<?= htmlspecialchars($quoteData['client_phone'] ?? '') ?>"
                       autocomplete="tel" required>
              </div>
              <div class="form-group">
                <label class="form-label" for="bk-nationality">
                  Nationality / Country
                </label>
                <div class="autocomplete-wrap">
                  <input type="text" id="bk-nationality" name="nationality"
                         class="form-control-sz"
                         placeholder="Start typing — e.g. United Kingdom"
                         value="<?= htmlspecialchars($quoteData['client_country'] ?? '') ?>"
                         autocomplete="off" role="combobox" aria-expanded="false"
                         aria-autocomplete="list" aria-controls="bk-nationality-suggestions">
                  <div id="bk-nationality-suggestions" class="autocomplete-list" role="listbox" hidden></div>
                </div>
              </div>
            </div>
          </div>

          <!-- Step 2: Safari Details -->
          <div class="sz-form-section">
            <p class="sz-form-section-title">02 — Safari Details</p>

            <div class="form-group">
              <label class="form-label" for="package-select">
                Safari Package <span class="sz-required">*</span>
              </label>
              <select name="package_id" id="package-select"
                      class="form-control-sz"
                      data-validate="nonempty"
                      data-label="Safari package" required>
                <option value="">— Choose a safari package —</option>
                <?php foreach ($packages as $pkg): ?>
                <option value="<?= $pkg['id'] ?>"
                  data-name="<?= htmlspecialchars($pkg['name']) ?>"
                  data-days="<?= (int)$pkg['duration_days'] ?>"
                  data-slug="<?= htmlspecialchars($pkg['slug']) ?>"
                  data-acc="<?= htmlspecialchars(strtolower($pkg['accommodation_level'] ?? 'midrange')) ?>"
                  data-acc-label="<?= htmlspecialchars($pkg['accommodation_level'] ?? 'Mid-Range') ?>"
                  <?= ((!empty($quoteData['package_name']) && $pkg['name']===$quoteData['package_name']) || ($prePkgId && (int)$pkg['id'] === $prePkgId)) ? 'selected' : '' ?>>
                  <?= htmlspecialchars($pkg['name']) ?> — <?= (int)$pkg['duration_days'] ?> Days
                </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-row">
              <div class="form-group">
                <label class="form-label" for="adults">
                  Adults <span class="sz-required">*</span>
                  <span class="sz-hint">Age 12+</span>
                </label>
                <input type="number" id="adults" name="adults"
                       class="form-control-sz"
                       min="1" max="30" value="<?= (int)($quoteData['adults'] ?? 2) ?>"
                       data-validate="required min:1 max:30 integer"
                       data-label="Adults" required>
              </div>
              <div class="form-group">
                <label class="form-label" for="children">
                  Children
                  <span class="sz-hint">Age 3–11 · ~50% rate</span>
                </label>
                <input type="number" id="children" name="children"
                       class="form-control-sz"
                       min="0" max="20" value="<?= (int)($quoteData['children'] ?? 0) ?>"
                       data-validate="min:0 max:20 integer"
                       data-label="Children">
              </div>
            </div>

            <div class="form-row">
              <div class="form-group">
                <label class="form-label" for="rooms">
                  Number of Rooms
                  <span class="sz-hint">Optional — leave blank if unsure</span>
                </label>
                <input type="number" id="rooms" name="rooms"
                       class="form-control-sz"
                       min="1" max="20"
                       placeholder="e.g. 2"
                       data-validate="min:1 max:20 integer"
                       data-label="Number of rooms">
              </div>
              <div class="form-group" style="display:flex;align-items:flex-end">
                <label class="form-label" style="display:flex;align-items:center;gap:.5rem;font-weight:500;cursor:pointer;margin-bottom:.1rem">
                  <input type="checkbox" id="airport-pickup" name="airport_pickup" value="1" style="width:auto;margin:0">
                  Airport pickup, with overnight before the tour starts
                  <span class="sz-hint">Adds an extra night (Day 0) ahead of your selected dates</span>
                </label>
              </div>
            </div>

            <div class="form-row">
              <div class="form-group">
                <label class="form-label" for="travel-date">
                  Travel Date <span class="sz-required">*</span>
                  <span class="sz-hint">First day of safari</span>
                </label>
                <input type="date" id="travel-date" name="travel_date"
                       class="form-control-sz"
                       min="<?= date('Y-m-d', strtotime('+2 days')) ?>"
                       data-validate="required future"
                       data-label="Travel date"
                       value="<?= htmlspecialchars($quoteData['start_date'] ?? '') ?>"
                       required>
              </div>
              <div class="form-group">
                <?php if (!$pickerOn): ?>
                <label class="form-label">
                  Accommodation Level
                </label>
                <?php foreach ($levels as $key => $label): ?>
                <input type="radio" name="accommodation_level"
                       id="acc-<?= $key ?>" value="<?= $key ?>"
                       style="display:none"
                       <?= $key === 'midrange' ? 'checked' : '' ?>>
                <?php endforeach; ?>
                <?php endif; ?>
                <div id="acc-display" style="display:none;border:1.5px solid var(--black);padding:.75rem 1rem;background:var(--off-white, #f8f8f6)<?= $pickerOn ? ';visibility:hidden;height:0;padding:0;border:0' : '' ?>">
                  <span style="font-size:.62rem;letter-spacing:.12em;text-transform:uppercase;font-weight:700;color:var(--text-muted, #6b6b63);display:block;margin-bottom:.2rem">Package Includes</span>
                  <span id="acc-label" style="font-size:.9rem;font-weight:700;color:var(--black)"></span>
                </div>
                <p id="acc-placeholder" style="font-size:.8rem;color:var(--text-muted, #6b6b63);font-style:italic;padding:.5rem 0">
                  Select a package above to see accommodation.
                </p>
              </div>
            </div>

            <?php if ($pickerOn): ?>
            <!-- Level picker: the package's level is preselected, not locked. -->
            <fieldset class="form-group lp-fieldset" id="lp-levels">
              <legend class="form-label">Accommodation Level <?php if ($pickerPreview): ?><span class="sz-hint">(admin preview)</span><?php endif; ?></legend>
              <div class="lp-cards">
                <?php foreach ($levels as $key => $label): ?>
                <label class="lp-card">
                  <input type="radio" name="accommodation_level" id="acc-<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars($key) ?>" <?= $key === 'midrange' ? 'checked' : '' ?>>
                  <span class="lp-card-name"><?= htmlspecialchars($label) ?></span>
                </label>
                <?php endforeach; ?>
              </div>
            </fieldset>
            <div class="form-group" id="lp-detail" aria-live="polite" hidden>
              <div id="lp-stops"></div>
              <p id="lp-vehicle" class="lp-note"></p>
              <ul id="lp-extras" class="lp-extras"></ul>
              <p class="lp-note"><?= htmlspecialchars(\App\Services\LevelPicker::FINAL_NOTE) ?></p>
            </div>
            <?php if ($pickerPreview): ?><input type="hidden" name="level_preview" value="1"><?php endif; ?>
            <?php endif; ?>

            <div class="form-group">
              <label class="form-label" for="trip-extension">
                Extend Your Trip?
                <span class="sz-hint">Optional</span>
              </label>
              <select id="trip-extension" name="trip_extension" class="form-control-sz" style="display:none">
                <option value="">No extension — book as shown</option>
              </select>
              <p id="trip-extension-placeholder" style="font-size:.8rem;color:var(--text-muted, #6b6b63);font-style:italic;padding:.5rem 0">
                Select a package above to see extension options.
              </p>
            </div>

            <div class="form-group">
              <label class="form-label" for="bk-special">
                Special Requests
                <span class="sz-hint">Optional</span>
              </label>
              <textarea id="bk-special" name="special_request"
                        class="form-control-sz"
                        style="min-height:90px"
                        placeholder="Dietary requirements, accessibility needs, birthday celebrations, specific wildlife interests…"
                        data-maxchars="500"></textarea>
            </div>
          </div>

          <!-- Step 3: Price Preview -->
          <div class="sz-form-section">
            <p class="sz-form-section-title">03 — Price Preview</p>
            <div class="sz-price-preview" id="price-preview" style="display:none" aria-live="polite">
              <p style="font-size:.62rem;font-weight:700;letter-spacing:.15em;text-transform:uppercase;color:var(--text-muted, #6b6b63);margin-bottom:.35rem">Estimated Total</p>
              <div class="sz-price-preview-total" id="preview-total">—</div>
              <div class="sz-price-breakdown" id="preview-breakdown"></div>
              <p style="font-size:.7rem;color:var(--text-muted, #6b6b63);margin-top:.75rem">An estimate: your planner checks it and sends a confirmed quotation within <?= (int)\App\Services\PlannerAssignment::deadlineHours() ?> hours. Nothing is payable until then. Balance due 45 days before departure.</p>
            </div>
            <p id="price-placeholder" style="font-size:.85rem;color:var(--text-muted, #6b6b63);font-style:italic">
              Select a package and enter travelers to see price estimate.
            </p>
          </div>

          <div class="bk-actions">
            <button type="submit" name="intent" value="quote" class="btn-sz-outline" id="quote-submit"
                    style="width:100%;justify-content:center;padding:1.1rem;font-size:.78rem;letter-spacing:.1em">
              Request Quote &rarr;
            </button>
            <p class="bk-action-note">Get a checked quotation first. Nothing is booked.</p>
            <button type="submit" name="intent" value="booking" class="btn-sz-dark" id="booking-submit"
                    style="width:100%;justify-content:center;padding:1.1rem;font-size:.78rem;letter-spacing:.1em">
              Request Booking &rarr;
            </button>
            <p class="bk-action-note">Hold these dates now. Your planner confirms the booking.</p>
          </div>
          <p style="font-size:.78rem;text-align:center;margin-top:.5rem;line-height:1.6">Both are reviewed personally by a planner within <?= (int)\App\Services\PlannerAssignment::deadlineHours() ?> hours, and you see the approved quotation before paying anything.</p>
          <p style="font-size:.7rem;color:var(--text-muted, #6b6b63);text-align:center;margin-top:.65rem;line-height:1.6">
            By submitting you agree to our
          <a href="<?= BASE_PATH ?>/terms.php" style="color:var(--text-muted, #6b6b63);text-decoration:underline">Booking Terms &amp; Conditions</a>
          and <a href="<?= BASE_PATH ?>/privacy-policy.php" style="color:var(--text-muted, #6b6b63);text-decoration:underline">Privacy Policy</a>
          · No card required to reserve · After confirmation you'll receive a secure payment link (card, PayPal or bank transfer)
          </p>
          <div class="form-message" id="booking-msg"></div>
        </form>
      </div>

      <!-- ── SIDEBAR ────────────────────────────────────── -->
      <div>
        <div class="booking-widget" style="position:sticky;top:100px">
          <p class="eyebrow mb-2">Need Help?</p>
          <a href="https://wa.me/<?= defined('WHATSAPP_NUMBER') ? WHATSAPP_NUMBER : '255663430934' ?>?text=Hi!%20I%20need%20help%20booking%20a%20safari."
             target="_blank" class="btn-sz-dark w-100 justify-content-center"
             style="background:#25D366;border-color:#25D366;margin-bottom:.75rem;font-size:.72rem">
            Chat on WhatsApp
          </a>
          <a href="contact.php" class="btn-sz-outline w-100 justify-content-center"
             style="font-size:.72rem;margin-bottom:1.5rem">
            Send Email
          </a>
          <div style="border-top:1px solid var(--gray-2);padding-top:1.25rem">
            <p style="font-size:.62rem;font-weight:700;letter-spacing:.15em;text-transform:uppercase;color:var(--text-muted, #6b6b63);margin-bottom:.75rem">Why Book Direct</p>
            <?php foreach (['Direct-booking rates','Private vehicle included','24h expert support','Free itinerary changes','Personal review within ' . (int)\App\Services\PlannerAssignment::deadlineHours() . ' hours'] as $benefit): ?>
            <p style="font-size:.78rem;font-weight:500;color:var(--black);margin-bottom:.4rem;display:flex;align-items:center;gap:.4rem">
              <span style="color:var(--ok, #16a34a);font-size:.8rem">✓</span> <?= $benefit ?>
            </p>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

    </div>
  </div>
</section>

<script>
(function () {
  var TRIP_EXTENSIONS = <?= \App\Helpers\TripExtensions::allOptionsJson() ?>;

  var pkgSelect  = document.getElementById('package-select');
  var extSelect  = document.getElementById('trip-extension');
  var extPlaceholder = document.getElementById('trip-extension-placeholder');
  var accDisplay = document.getElementById('acc-display');
  var accLabel   = document.getElementById('acc-label');
  var accPlaceholder = document.getElementById('acc-placeholder');
  if (!pkgSelect) return;

  pkgSelect.addEventListener('change', function () {
    var opt = pkgSelect.options[pkgSelect.selectedIndex];
    var slug = opt ? opt.getAttribute('data-slug') : '';

    // Accommodation summary — reflects the package's included tier, and
    // actually checks the matching hidden radio (previously hardcoded to
    // "midrange" and never updated, so every booking silently saved
    // midrange regardless of the package actually chosen).
    if (accDisplay && accLabel && accPlaceholder) {
      var accLbl = opt ? opt.getAttribute('data-acc-label') : '';
      var accKey = opt ? opt.getAttribute('data-acc') : '';
      if (slug && accLbl) {
        accLabel.textContent = accLbl;
        accDisplay.style.display = 'block';
        accPlaceholder.style.display = 'none';
        var accRadio = accKey ? document.getElementById('acc-' + accKey) : null;
        if (accRadio) accRadio.checked = true;
      } else {
        accDisplay.style.display = 'none';
        accPlaceholder.style.display = 'block';
      }
    }

    // Trip-extension options — package-specific, so Zanzibar is never
    // offered as an "extension" on the one package that already includes it.
    if (extSelect && extPlaceholder) {
      while (extSelect.options.length > 1) extSelect.remove(1);
      var opts = slug ? (TRIP_EXTENSIONS[slug] || {}) : {};
      var hasOpts = false;
      for (var code in opts) {
        if (!opts.hasOwnProperty(code)) continue;
        hasOpts = true;
        var o = document.createElement('option');
        o.value = code;
        o.textContent = opts[code];
        extSelect.appendChild(o);
      }
      if (hasOpts) {
        extSelect.style.display = 'block';
        extPlaceholder.style.display = 'none';
      } else {
        extSelect.value = '';
        extSelect.style.display = 'none';
        extPlaceholder.style.display = 'block';
      }
    }
  });

  // ── Price preview + level picker ────────────────────────────────
  // Everything is computed by api/level_options.php on the server; this
  // only displays it (DOM methods / textContent, never innerHTML).
  var PICKER_ON = <?= $pickerOn ? 'true' : 'false' ?>;
  var PREVIEW   = <?= $pickerPreview ? 'true' : 'false' ?>;
  var form      = pkgSelect.form;
  var lpDetail  = document.getElementById('lp-detail');
  var lpStops   = document.getElementById('lp-stops');
  var lpVehicle = document.getElementById('lp-vehicle');
  var lpExtras  = document.getElementById('lp-extras');
  var pvBox     = document.getElementById('price-preview');
  var pvTotal   = document.getElementById('preview-total');
  var pvBreak   = document.getElementById('preview-breakdown');
  var pvHolder  = document.getElementById('price-placeholder');
  var lpTimer = null, lpSeq = 0;
  function money(n) { return 'USD ' + Math.round(n).toLocaleString('en-US'); }
  function lpQuery() {
    var p = new URLSearchParams();
    p.set('package_id', pkgSelect.value);
    var lv = form.querySelector('input[name="accommodation_level"]:checked');
    if (lv) p.set('level', lv.value);
    ['adults', 'children', 'travel-date'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el && el.value) p.set(id === 'travel-date' ? 'travel_date' : id, el.value);
    });
    if (lpStops) lpStops.querySelectorAll('select[data-stop]').forEach(function (s) { if (s.value) p.set('lodge[' + s.getAttribute('data-stop') + ']', s.value); });
    if (PREVIEW) p.set('preview', '1');
    return p.toString();
  }
  function renderPrice(d) {
    if (!pvBox) return;
    pvBox.style.display = 'block';
    if (pvHolder) pvHolder.style.display = 'none';
    pvTotal.textContent = d.price.total ? money(d.price.total) : (d.price.label || 'Price on request');
    pvBreak.textContent = '';
    if (d.price.total && d.price.deposit) {
      var dep = document.createElement('div');
      dep.textContent = 'Deposit after approval: ' + money(d.price.deposit);
      pvBreak.appendChild(dep);
    }
    if (d.price.partial) {
      var pa = document.createElement('div');
      pa.textContent = 'Partial estimate: some parts are priced by our team.';
      pvBreak.appendChild(pa);
    }
  }
  function renderPicker(d) {
    if (!lpDetail) return;
    lpDetail.hidden = false;
    lpStops.textContent = '';
    (d.stops || []).forEach(function (st) {
      var wrap = document.createElement('div');
      wrap.className = 'lp-stop';
      var lab = document.createElement('label');
      lab.className = 'form-label';
      lab.setAttribute('for', 'lp-' + st.key);
      lab.textContent = st.label + ' · ' + st.nights + ' night' + (st.nights === 1 ? '' : 's');
      wrap.appendChild(lab);
      if (st.missing) {
        var note = document.createElement('p');
        note.className = 'lp-note';
        note.textContent = st.note;
        wrap.appendChild(note);
      } else {
        var sel = document.createElement('select');
        sel.className = 'form-control-sz';
        sel.id = 'lp-' + st.key;
        sel.name = 'lodge[' + st.key + ']';
        sel.setAttribute('data-stop', st.key);
        st.lodges.forEach(function (l) {
          var o = document.createElement('option');
          o.value = String(l.id);
          o.textContent = l.name + (l.id === st.recommended_id ? ' (Recommended)' : '') + (l.meal_plan ? ' · ' + l.meal_plan : '');
          if (l.id === st.selected_id) o.selected = true;
          sel.appendChild(o);
        });
        sel.addEventListener('change', lpRefresh);
        wrap.appendChild(sel);
      }
      lpStops.appendChild(wrap);
    });
    lpVehicle.textContent = d.vehicle
      ? 'Vehicle: ' + d.vehicle.name + ' (' + d.vehicle.level + ', up to ' + d.vehicle.capacity + ' guests)' +
        (d.vehicle.vehicles_needed > 1 ? '. Your group needs ' + d.vehicle.vehicles_needed + ' vehicles.' : '. One vehicle for your group.')
      : 'Vehicle: our team will confirm the right vehicle for your group.';
    lpExtras.textContent = '';
    (d.extras || []).forEach(function (x) { var li = document.createElement('li'); li.textContent = x; lpExtras.appendChild(li); });
  }
  function lpRefresh() {
    clearTimeout(lpTimer);
    lpTimer = setTimeout(function () {
      if (!pkgSelect.value) { if (lpDetail) lpDetail.hidden = true; return; }
      var seq = ++lpSeq;
      fetch(<?= json_encode(BASE_PATH . '/api/level_options.php?') ?> + lpQuery(), {credentials: 'same-origin'})
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d || !d.success || seq !== lpSeq) return;
          renderPrice(d);
          if (PICKER_ON && !d.price_only) renderPicker(d);
        }).catch(function () {});
    }, 250);
  }
  pkgSelect.addEventListener('change', function () {
    // The package's level is preselected (not locked) when the package changes.
    var opt = pkgSelect.options[pkgSelect.selectedIndex];
    var key = opt ? opt.getAttribute('data-acc') : '';
    var r = key ? document.getElementById('acc-' + key) : null;
    if (r) r.checked = true;
    if (lpStops) lpStops.textContent = '';
    lpRefresh();
  });
  form.querySelectorAll('input[name="accommodation_level"]').forEach(function (r) {
    r.addEventListener('change', function () { if (lpStops) lpStops.textContent = ''; lpRefresh(); });
  });
  ['adults', 'children', 'travel-date'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.addEventListener('change', lpRefresh);
  });

  // Pre-selected package (e.g. arrived via packages.php?package_id=X or a
  // saved quotation) — fire once on load so the form isn't left showing
  // placeholders for a package that's already chosen.
  if (pkgSelect.value) {
    pkgSelect.dispatchEvent(new Event('change'));
  }
})();
</script>
