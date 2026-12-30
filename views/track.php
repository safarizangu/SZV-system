<?php
$_wa = defined('WHATSAPP_NUMBER') ? WHATSAPP_NUMBER : '255663430934';
?>

<div class="page-hero">
  <div class="page-hero-inner container-sz">
    <div>
      <div class="breadcrumb-sz"><a href="<?= BASE_PATH ?>/">Home</a><span>/</span>Track Booking</div>
      <h1 class="display-1">Track<br><em>Your Booking</em></h1>
    </div>
    <div>
      <p style="color:var(--black);font-size:.95rem;line-height:1.8;font-weight:500">
        Enter your Booking ID and Track Booking password to view your full booking
        details, payment status, itinerary and cost breakdown.
      </p>
    </div>
  </div>
</div>

<section class="section">
  <div class="container-sz track-container">

    <!-- Search Form -->
    <div style="border:1.5px solid var(--gray-2);padding:2rem;margin-bottom:2rem;background:var(--off-white)">
      <p style="font-size:.65rem;font-weight:700;letter-spacing:.18em;text-transform:uppercase;margin-bottom:1.25rem;color:var(--black)">Find Your Booking</p>
      <form id="check-booking-form">
        <div class="form-row" style="margin-bottom:1rem">
          <div class="form-group" style="margin-bottom:0">
            <label class="form-label">Booking ID *</label>
            <input type="text" name="ref" class="form-control-sz"
                   placeholder="e.g. SZV2026AB1234"
                   style="text-transform:uppercase;letter-spacing:.08em;font-size:1rem;font-family:monospace"
                   required autocomplete="off">
          </div>
          <div class="form-group" style="margin-bottom:0">
            <label class="form-label">Track Booking Password *</label>
            <input type="text" name="password" id="track-password" class="form-control-sz"
                   placeholder="e.g. H7K4MNPQ"
                   style="text-transform:uppercase;letter-spacing:.08em;font-size:1rem;font-family:monospace"
                   required autocomplete="off">
          </div>
        </div>
        <button type="submit" class="btn-sz-dark w-100 justify-content-center"
                style="padding:.9rem;font-size:.72rem;letter-spacing:.14em" id="track-submit">
          Search My Booking
        </button>
        <p style="font-size:.7rem;color:var(--text-muted, #6b6b63);margin-top:.65rem;text-align:center;line-height:1.6">
          Both were emailed to you when your booking was confirmed · The password is shown only once, so check your inbox
        </p>
      </form>
    </div>

    <!-- Result Container -->
    <div id="booking-result"></div>

    <!-- Help -->
    <div class="mt-5 pt-4" style="border-top:1px solid var(--gray-2)">
      <p class="eyebrow mb-3">Can't Find Your Booking?</p>
      <p style="font-size:.82rem;font-weight:500;color:var(--black);margin-bottom:1.25rem;line-height:1.7">
        Check your email for subject <em>"Request Received — Safari Zangu Ventures"</em>.
        Your Booking ID starts with <strong>SZV</strong>, and your Track Booking password is
        shown right next to it.
      </p>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">
        <a href="https://wa.me/<?= $_wa ?>?text=Hi!%20I%20need%20help%20finding%20my%20booking%20reference."
           target="_blank" class="btn-sz-dark justify-content-center"
           style="font-size:.68rem;padding:.75rem">Chat on WhatsApp</a>
        <a href="contact.php" class="btn-sz-outline justify-content-center"
           style="font-size:.68rem;padding:.75rem">Send Email</a>
      </div>
    </div>

  </div>
</section>

<script>
window.PAYPAL_CLIENT_ID  = "<?= htmlspecialchars(PAYPAL_CLIENT_ID) ?>";
window.PAYPAL_CURRENCY   = "<?= htmlspecialchars(PAYPAL_CURRENCY) ?>";
window.CSRF_TOKEN        = "<?= \App\Middleware\CsrfMiddleware::token() ?>";
window.WHATSAPP_NUMBER   = "<?= htmlspecialchars($_wa) ?>";
window.WHATSAPP_BASE_URL = "https://wa.me/<?= htmlspecialchars($_wa) ?>";
</script>
<script src="<?= BASE_PATH ?>/assets/js/paypal-checkout.js"></script>
<script>
// Rate limiting is enforced server-side in api/track_lookup.php
// (3 failed attempts → 15 min lockout per IP — cannot be bypassed by new tab/session)

function szvEsc(v) {
  return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
    return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
  });
}
// The stages a request moves through, shown before and after approval.
var SZV_STAGES = [
  ['received', 'Request received'],
  ['in_review', 'Planner review'],
  ['awaiting_approval', 'Quotation checked'],
  ['sent', 'Quotation sent'],
  ['confirmed', 'Confirmed']
];
function szvStages(stage) {
  var order = {received:0, in_review:1, changes_needed:1, awaiting_approval:2, sent:3, confirmed:4};
  var at = order.hasOwnProperty(stage) ? order[stage] : 0;
  return '<ol aria-label="Booking progress" style="list-style:none;padding:0;margin:0 0 1rem;display:grid;grid-template-columns:repeat(5,1fr);gap:.35rem;font-size:.62rem;text-transform:uppercase;letter-spacing:.06em">' +
    SZV_STAGES.map(function (st, i) {
      var done = i <= at;
      return '<li' + (i === at ? ' aria-current="step"' : '') + ' style="border-top:3px solid ' + (done ? '#0a0a0a' : 'var(--gray-3, #c4c4be)') + ';padding-top:.4rem;font-weight:' + (i === at ? '700' : '500') + ';color:' + (done ? '#0a0a0a' : 'var(--text-muted, #6b6b63)') + '">' + szvEsc(st[1]) + '</li>';
    }).join('') + '</ol>';
}

document.addEventListener('DOMContentLoaded', function () {
  var trackForm = document.getElementById('check-booking-form');
  if (trackForm) {
    trackForm.addEventListener('submit', async function(e) {
      e.preventDefault();
      var btn = document.getElementById('track-submit');
      var result = document.getElementById('booking-result');
      btn.disabled = true;
      btn.textContent = 'Searching…';
      result.innerHTML = '';

      var fd = new FormData(trackForm);

      try {
        var resp = await fetch('api/track_lookup.php', {
          method: 'POST', body: fd, credentials: 'same-origin'
        });
        var data = await resp.json();

        if (data.locked) {
          result.innerHTML = '<div style="background:var(--err-bg, #fef2f2);border:1.5px solid var(--err-border, #fca5a5);padding:1.25rem;color:var(--err-text, #991b1b);font-size:.85rem;line-height:1.7">' +
            '<strong>Account temporarily locked.</strong><br>' + data.message + '</div>';
        } else if (!data.success) {
          result.innerHTML = '<div style="background:var(--warn-bg, #fffbeb);border:1.5px solid var(--warn-border, #fcd34d);padding:1.25rem;color:var(--warn-text, #92400e);font-size:.85rem;line-height:1.7">' +
            data.message + '</div>';
        } else if (data.released === false) {
          var r = data;
          result.innerHTML =
            '<div style="background:var(--off-white, #f8f8f6);border-left:4px solid #0a0a0a;padding:1.5rem;margin-bottom:1rem">' +
              '<div style="font-size:.6rem;font-weight:700;letter-spacing:.2em;text-transform:uppercase;margin-bottom:.75rem">' + szvEsc(r.stage_label) + '</div>' +
              '<div style="font-family:var(--font-display,Georgia),serif;font-size:1.4rem;margin-bottom:.25rem">' + szvEsc(r.booking_ref) + '</div>' +
              '<div style="font-size:.8rem">Hello, ' + szvEsc(r.client_name) + '!</div>' +
            '</div>' +
            (r.review_stage !== 'cancelled' ? szvStages(r.review_stage) : '') +
            '<table style="width:100%;border-collapse:collapse;font-size:.85rem;margin-bottom:1rem">' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63);width:40%">Package</td><td style="font-weight:600">' + szvEsc(r.package_name) + '</td></tr>' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Accommodation</td><td>' + szvEsc(r.accommodation) + '</td></tr>' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Travel Date</td><td style="font-weight:600">' + szvEsc(r.travel_date) + '</td></tr>' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Travelers</td><td>' + Number(r.travelers) + '</td></tr>' +
              (r.planner_first_name ? '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Your planner</td><td>' + szvEsc(r.planner_first_name) + '</td></tr>' : '') +
              '<tr><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Estimate</td><td>' + (r.estimate_total ? '$' + Number(r.estimate_total).toLocaleString() + ' (estimate)' : 'Price on request') + '</td></tr>' +
            '</table>' +
            (r.payment_note ? '<p style="font-size:.82rem;line-height:1.7;margin-bottom:1rem">' + szvEsc(r.payment_note) + ' Personal review within ' + Number(r.review_hours) + ' hours of your request.</p>' : '') +
            '<a href="https://wa.me/' + window.WHATSAPP_NUMBER + '?text=' + encodeURIComponent('Hi Safari Zangu, I am following up on booking ' + r.booking_ref + '.') + '" target="_blank" rel="noopener" class="btn-sz-dark" style="font-size:.68rem;padding:.75rem;text-align:center;justify-content:center">Continue on WhatsApp</a>';
        } else {
          var d = data;
          var pwd = fd.get('password');

          var html =
            '<div style="background:var(--ok-bg, #f0fdf4);border:1.5px solid var(--ok-border, #86efac);padding:1.75rem;margin-bottom:1rem">' +
              '<div style="font-size:.6rem;font-weight:700;letter-spacing:.2em;text-transform:uppercase;color:var(--ok-text, #166534);margin-bottom:.75rem">Booking Found</div>' +
              '<div style="font-family:var(--font-display,Georgia),serif;font-size:1.4rem;margin-bottom:.25rem">' + szvEsc(d.booking_ref) + '</div>' +
              '<div style="font-size:.8rem;color:var(--ok-text, #166534)">Hello, ' + szvEsc(d.client_name) + '!</div>' +
            '</div>' +
            '<table style="width:100%;border-collapse:collapse;font-size:.85rem;margin-bottom:1rem">' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63);width:40%">Package</td><td style="font-weight:600">' + szvEsc(d.package_name) + '</td></tr>' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Accommodation</td><td>' + szvEsc(d.accommodation) + '</td></tr>' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Travel Date</td><td style="font-weight:600">' + szvEsc(d.travel_date) + '</td></tr>' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Travelers</td><td>' + d.travelers + ' guest' + (d.travelers !== 1 ? 's' : '') + (d.children > 0 ? ' (' + d.adults + ' adults, ' + d.children + ' children)' : '') + '</td></tr>' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Booked On</td><td>' + szvEsc(d.booked_on) + '</td></tr>' +
              '<tr><td style="padding:.65rem 0;color:var(--text-muted, #6b6b63)">Payment Status</td><td><span style="background:' + d.status_color + '20;color:' + d.status_color + ';padding:.15rem .5rem;font-weight:700;font-size:.75rem">' + szvEsc(d.status_label) + '</span></td></tr>' +
            '</table>' +
            szvStages(d.review_stage) +
            '<table style="width:100%;border-collapse:collapse;font-size:.85rem;margin-bottom:1rem;background:var(--off-white, #f8f8f6);border:1px solid var(--gray-2, #e6e6e2)">' +
              '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 1rem;color:var(--text-muted, #6b6b63)">Total Cost</td><td style="padding:.65rem 1rem;font-weight:700;text-align:right">$' + Number(d.total_amount).toLocaleString() + '</td></tr>' +
              (d.payment_status === 'pending'
                ? '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 1rem;color:var(--text-muted, #6b6b63)">Deposit Due</td><td style="padding:.65rem 1rem;text-align:right">$' + Number(d.deposit_amount).toLocaleString() + '</td></tr>'
                : '<tr style="border-bottom:1px solid var(--gray-2, #e6e6e2)"><td style="padding:.65rem 1rem;color:var(--text-muted, #6b6b63)">Amount Paid</td><td style="padding:.65rem 1rem;text-align:right">$' + Number(d.amount_paid).toLocaleString() + '</td></tr>') +
              '<tr><td style="padding:.65rem 1rem;color:var(--text-muted, #6b6b63)">Balance Due</td><td style="padding:.65rem 1rem;text-align:right">$' + Number(d.balance_due).toLocaleString() + '</td></tr>' +
            '</table>' +
            (d.payment_note ? '<div style="background:var(--info-bg, #eff6ff);border:1.5px solid #bfdbfe;padding:1rem;font-size:.82rem;color:var(--info, #1d4ed8);margin-bottom:1rem">' + szvEsc(d.payment_note) + '</div>' : '') +
            (d.special_request ? '<div style="border:1.5px solid var(--gray-2);padding:1rem;margin-bottom:1rem"><p style="font-size:.65rem;font-weight:700;letter-spacing:.1em;text-transform:uppercase;margin-bottom:.5rem;color:var(--text-muted, #6b6b63)">Your Special Requests</p><p style="font-size:.85rem;line-height:1.7">' + szvEsc(d.special_request) + '</p></div>' : '');

          if (d.itinerary && d.itinerary.day_titles && d.itinerary.day_titles.length) {
            html += '<div style="border:1.5px solid var(--gray-2);padding:1.25rem;margin-bottom:1rem">' +
              '<p style="font-size:.65rem;font-weight:700;letter-spacing:.14em;text-transform:uppercase;margin-bottom:.85rem">' + d.itinerary.duration_days + '-Day Itinerary</p>' +
              '<ol style="padding-left:1.1rem;font-size:.82rem;line-height:2;color:var(--gray-5, #48483e)">' +
              d.itinerary.day_titles.map(function(t){ return '<li>' + szvEsc(t) + '</li>'; }).join('') +
              '</ol></div>';
          }

          html +=
            ((d.payment_status === 'pending' || d.payment_status === 'deposit_paid')
              ? '<div style="border:1.5px solid var(--gray-2);padding:1.25rem;margin-bottom:1rem">' +
                  '<p style="font-size:.65rem;font-weight:700;letter-spacing:.14em;text-transform:uppercase;margin-bottom:.75rem">Pay Online</p>' +
                  '<div id="paypal-button-container"></div>' +
                '</div>'
              : '') +
            '<a href="' + 'api/track_booking_pdf.php?ref=' + encodeURIComponent(d.booking_ref) + '&token=' + encodeURIComponent(d.download_token) + '" target="_blank" rel="noopener" class="btn-sz-outline w-100 justify-content-center" style="font-size:.68rem;padding:.75rem;margin-bottom:.75rem">&#8681; Download PDF Confirmation</a>' +
            (d.has_quotation
              ? '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;margin-bottom:.75rem">' +
                  '<a href="' + 'api/track_quotation_pdf.php?ref=' + encodeURIComponent(d.booking_ref) + '&token=' + encodeURIComponent(d.download_token) + '" target="_blank" rel="noopener" class="btn-sz-outline justify-content-center" style="font-size:.68rem;padding:.75rem;text-align:center">' +
                    '&#8681; ' + (d.payment_status === 'pending' ? 'Quotation PDF' : d.payment_status === 'fully_paid' ? 'Invoice PDF (Paid in Full)' : 'Invoice PDF (Deposit Paid)') +
                  '</a>' +
                  '<a href="' + 'api/track_itinerary_pdf.php?ref=' + encodeURIComponent(d.booking_ref) + '&token=' + encodeURIComponent(d.download_token) + '" target="_blank" rel="noopener" class="btn-sz-outline justify-content-center" style="font-size:.68rem;padding:.75rem;text-align:center">&#8681; Itinerary PDF</a>' +
                '</div>'
              : '') +
            '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem">' +
              '<a href="https://wa.me/' + window.WHATSAPP_NUMBER + '?text=' + encodeURIComponent('Hi Safari Zangu, I am following up on booking ' + d.booking_ref + '.') + '" target="_blank" class="btn-sz-dark" style="font-size:.68rem;padding:.75rem;text-align:center;justify-content:center">WhatsApp Us</a>' +
              '<a href="contact.php" class="btn-sz-outline" style="font-size:.68rem;padding:.75rem;text-align:center;justify-content:center">Send Email</a>' +
            '</div>';

          result.innerHTML = html;

          if (d.payment_status === 'pending' || d.payment_status === 'deposit_paid') {
            SZVPayPal.render('paypal-button-container', {
              ref: d.booking_ref,
              password: pwd,
              csrfToken: window.CSRF_TOKEN,
              onSuccess: function () {
                var note = document.createElement('div');
                note.style.cssText = 'background:var(--ok-bg, #f0fdf4);border:1.5px solid var(--ok-border, #86efac);padding:1rem;color:var(--ok-text, #166534);font-size:.82rem;margin-top:.75rem';
                note.textContent = 'Payment received — thank you! Refresh to see your updated status.';
                document.getElementById('paypal-button-container').appendChild(note);
              },
              onError: function (message) {
                var note = document.createElement('div');
                note.style.cssText = 'background:var(--err-bg, #fef2f2);border:1.5px solid var(--err-border, #fca5a5);padding:1rem;color:var(--err-text, #991b1b);font-size:.82rem;margin-top:.75rem';
                note.textContent = message;
                document.getElementById('paypal-button-container').appendChild(note);
              },
            });
          }
        }
      } catch(err) {
        result.innerHTML = '<div style="background:var(--err-bg, #fef2f2);border:1.5px solid var(--err-border, #fca5a5);padding:1.25rem;color:var(--err-text, #991b1b);font-size:.85rem">Network error. Please try again or contact us on WhatsApp.</div>';
      }

      btn.disabled = false;
      btn.textContent = 'Search My Booking';
    });
  }
  // Prefill the Booking ID only, from a track.php?ref=... link (e.g. the
  // confirmation email's "Track My Booking" button) — never the password,
  // which is never put in a URL.
  var params = new URLSearchParams(window.location.search);
  var urlRef  = params.get('ref');
  if (urlRef) {
    var refEl = document.querySelector('[name="ref"]');
    if (refEl) refEl.value = urlRef;
    var pwdEl = document.getElementById('track-password');
    if (pwdEl) pwdEl.focus();
  }
});
</script>
