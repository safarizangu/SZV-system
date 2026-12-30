/* Shell behaviour for the admin panel and the agent portal
 * (layouts/partials/shell.php). Arrangement copied from Staff Pilot:
 *
 *  - menu button: folds the side menu to icons on wide screens, opens it
 *    as a drawer on phones (also from the phone bar's Menu)
 *  - menu groups: accordion, the current page's group always open
 *  - bell and account menu: one open at a time, close on outside click/Escape
 *  - ⋮ page menu: collects the page's secondary buttons ([data-page-action])
 *    and "Search and filter"; hidden when it would be empty
 *  - Search and filter: a list's GET filter form ([data-filter-form]) moves
 *    into a centred dialog; fields marked [data-view] stay on the page as
 *    the view switch; active filters show as removable chips
 *  - Back ([data-smart-back]): returns to the previous page when that page
 *    is the list it points to (keeps its filters), otherwise follows the link
 */
(function () {
  'use strict';
  var body = document.body;
  var sidebar = document.getElementById('adminSidebar');
  var overlay = document.getElementById('sidebarOverlay');
  var hamburger = document.getElementById('adminHamburger');
  var wide = window.matchMedia('(min-width: 1025px)');
  var FOLD_KEY = 'szv_nav_folded';

  function store(k, v) { try { v === null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch (e) {} }
  function read(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }

  // ── Side menu: fold (wide) or drawer (narrow) ──────────────────
  function openDrawer() {
    if (!sidebar) return;
    sidebar.classList.add('open'); overlay && overlay.classList.add('open');
    hamburger && hamburger.setAttribute('aria-expanded', 'true');
    body.style.overflow = 'hidden';
  }
  function closeDrawer() {
    if (!sidebar || !sidebar.classList.contains('open')) return;
    sidebar.classList.remove('open'); overlay && overlay.classList.remove('open');
    hamburger && hamburger.setAttribute('aria-expanded', 'false');
    body.style.overflow = '';
  }
  function setFolded(on) {
    body.classList.toggle('nav-folded', on);
    store(FOLD_KEY, on ? '1' : null);
    hamburger && hamburger.setAttribute('aria-expanded', on ? 'false' : 'true');
  }
  if (wide.matches) setFolded(read(FOLD_KEY) === '1');
  if (hamburger) hamburger.addEventListener('click', function () {
    if (wide.matches) setFolded(!body.classList.contains('nav-folded'));
    else sidebar.classList.contains('open') ? closeDrawer() : openDrawer();
  });
  overlay && overlay.addEventListener('click', closeDrawer);
  document.querySelectorAll('[data-open-menu]').forEach(function (b) { b.addEventListener('click', openDrawer); });
  if (sidebar) sidebar.querySelectorAll('.admin-nav-link').forEach(function (a) {
    a.addEventListener('click', function () { if (!wide.matches) closeDrawer(); });
  });
  // a folded menu unfolds when a group heading is used
  if (sidebar) sidebar.addEventListener('click', function (e) {
    if (body.classList.contains('nav-folded') && e.target.closest('.admin-nav-group')) setFolded(false);
  });

  // ── Find anything (top of the side menu) ───────────────────────
  // Suggestions: the pages in this person's menu (by name, group and common
  // words), then "Search <list> for …" on the lists they can open.
  (function () {
    var form = document.querySelector('[data-find]');
    var input = document.getElementById('global-search');
    var box = document.getElementById('find-suggest');
    var dataEl = document.getElementById('find-data');
    if (!form || !input || !box || !dataEl) return;
    var data; try { data = JSON.parse(dataEl.textContent); } catch (e) { return; }
    var WORDS = {
      'Overview': 'dashboard home', 'Dashboard': 'home overview', 'Review Queue': 'approvals approve deadline planner',
      'Bookings': 'reservations trips safaris', 'Requests': 'custom safari enquiries enquiry quote requests',
      'Leads': 'pipeline prospects', 'Quotations': 'quotes proposals', 'Invoices': 'payments balance deposit',
      'Customers': 'clients guests travellers', 'Messages': 'contact inbox enquiries', 'Incidents': 'problems issues',
      'Email Templates': 'emails', 'Email Queue': 'emails outbox sent failed', 'Reminders': 'emails schedule',
      'Packages': 'safaris tours trips', 'Itineraries': 'days routes', 'Accommodations': 'lodges hotels camps',
      'Activities': 'add-ons extras', 'Fleet': 'vehicles cars land cruiser', 'Park Fees': 'parks fees conservation',
      'Seasons': 'seasonal rates high low', 'Emergency Contacts': 'hospital police', 'Team': 'staff people',
      'Suppliers': 'partners', 'Guides & Drivers': 'staff guides drivers', 'Profitability': 'margin profit costs',
      'Customer Experience': 'reviews nps rating', 'Reviews': 'ratings feedback', 'Sales & Pipeline': 'revenue funnel',
      'Visit Sources': 'utm instagram marketing campaigns traffic', 'Agent Performance': 'agents targets',
      'Commissions': 'agents payouts', 'Poster Maker': 'social posts images', 'Image Gallery': 'photos uploads',
      'General': 'settings theme deposit vat business rules', 'Level Picker': 'accommodation level budget luxury',
      'Currencies': 'exchange rates gbp eur', 'Users': 'accounts roles planner approver passwords',
      'Activity Log': 'audit history changes', 'Profile': 'account password'
    };
    var items = [], active = -1;
    function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
    // Name starts with the words typed, then a word of the name starts like them, then the rest.
    function rank(label) {
      var l = label.toLowerCase(), q = input.value.trim().toLowerCase(), stem = q.slice(0, 4);
      if (l.indexOf(q) === 0) return 0;
      if (l.split(/[\s&]+/).some(function (w) { return w.indexOf(q) === 0 || (stem.length > 2 && w.indexOf(stem) === 0); })) return 1;
      return 2;
    }
    function render() {
      var q = input.value.trim().toLowerCase();
      items = []; active = -1;
      if (!q) { box.hidden = true; input.setAttribute('aria-expanded', 'false'); return; }
      var terms = q.split(/\s+/);
      var pages = data.pages.filter(function (p) {
        var hay = (p.label + ' ' + p.group + ' ' + (WORDS[p.label] || '')).toLowerCase();
        return terms.every(function (t) { return hay.indexOf(t) !== -1; });
      }).sort(function (a, b) { return rank(a.label) - rank(b.label); }).slice(0, 6);
      var html = '';
      if (pages.length) {
        html += '<p class="find-title">Pages</p>';
        pages.forEach(function (p) { items.push(p.href); html += '<a class="find-item" role="option" href="' + esc(p.href) + '"><span class="find-label">' + esc(p.label) + '</span><span class="find-detail">' + esc(p.group) + '</span></a>'; });
      }
      if (data.search.length) {
        html += '<p class="find-title">Search for “' + esc(input.value.trim()) + '”</p>';
        data.search.forEach(function (s) {
          var href = s.href + (s.href.indexOf('?') === -1 ? '?' : '&') + encodeURIComponent(s.param) + '=' + encodeURIComponent(input.value.trim());
          items.push(href); html += '<a class="find-item" role="option" href="' + esc(href) + '"><span class="find-label">' + esc(s.label) + '</span></a>';
        });
      }
      if (!items.length) html = '<p class="find-none">Nothing found.</p>';
      box.innerHTML = html; box.hidden = false; input.setAttribute('aria-expanded', 'true');
    }
    function mark() {
      box.querySelectorAll('.find-item').forEach(function (a, i) { a.classList.toggle('is-active', i === active); a.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
      var cur = box.querySelectorAll('.find-item')[active]; cur && cur.scrollIntoView({ block: 'nearest' });
    }
    input.addEventListener('input', render);
    input.addEventListener('focus', function () { if (input.value.trim()) render(); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (!items.length) return; e.preventDefault();
        active = (active + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length; mark();
      } else if (e.key === 'Escape') { input.value = ''; render(); input.blur(); }
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!items.length) render();
      var to = items[active >= 0 ? active : 0]; if (to) location.href = to;
    });
    document.addEventListener('click', function (e) { if (!form.contains(e.target)) { box.hidden = true; input.setAttribute('aria-expanded', 'false'); } });
    function focusFind() {
      var wait = !wide.matches || body.classList.contains('nav-folded');
      if (!wide.matches) openDrawer(); else if (wait) setFolded(false);
      if (!wait) { input.focus(); input.select(); return; }
      setTimeout(function () { input.focus(); input.select(); }, 60);
    }
    document.querySelectorAll('[data-find-open]').forEach(function (b) { b.addEventListener('click', focusFind); });
    document.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); focusFind(); }
    });
  })();

  // ── Menu groups: accordion; the current page's group stays open ─
  (function () {
    var KEY = 'szv_admin_nav_open_group';
    var openKey = read(KEY), groups = [];
    document.querySelectorAll('.admin-nav-group').forEach(function (btn) {
      var key = btn.getAttribute('data-group');
      var items = document.querySelector('.admin-nav-items[data-group-items="' + key + '"]');
      if (!items) return;
      var hasActive = items.getAttribute('data-has-active') === '1';
      if (!hasActive && key !== openKey) { items.classList.add('collapsed'); btn.setAttribute('aria-expanded', 'false'); }
      groups.push({ btn: btn, items: items, key: key, hasActive: hasActive });
    });
    groups.forEach(function (g) {
      g.btn.addEventListener('click', function () {
        if (g.hasActive) return;
        var opening = g.items.classList.contains('collapsed');
        if (opening) groups.forEach(function (o) {
          if (o === g || o.hasActive) return;
          o.items.classList.add('collapsed'); o.btn.setAttribute('aria-expanded', 'false');
        });
        var shut = g.items.classList.toggle('collapsed');
        g.btn.setAttribute('aria-expanded', shut ? 'false' : 'true');
        openKey = shut ? null : g.key; store(KEY, openKey);
      });
    });
  })();

  // ── Bell, account menu, page menu: one open at a time ──────────
  var notif = document.getElementById('adminNotif');
  var notifBtn = document.getElementById('notifToggle');
  function closeNotif() { if (notif) { notif.classList.remove('open'); notifBtn.setAttribute('aria-expanded', 'false'); } }
  function closeDetails(except) {
    document.querySelectorAll('details.account-menu[open], details.page-menu[open]').forEach(function (d) { if (d !== except) d.open = false; });
  }
  if (notif && notifBtn) notifBtn.addEventListener('click', function (e) {
    e.stopPropagation(); closeDetails(null);
    var on = !notif.classList.contains('open');
    notif.classList.toggle('open', on); notifBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
  });
  document.querySelectorAll('details.account-menu, details.page-menu').forEach(function (d) {
    d.addEventListener('toggle', function () { if (d.open) { closeNotif(); closeDetails(d); } });
  });
  document.addEventListener('click', function (e) {
    if (notif && !notif.contains(e.target)) closeNotif();
    document.querySelectorAll('details.account-menu[open], details.page-menu[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    closeNotif(); closeDetails(null); closeDrawer();
  });

  // ── ⋮ page menu ────────────────────────────────────────────────
  var menu = document.querySelector('[data-page-menu]');
  var list = document.querySelector('[data-page-menu-list]');
  function addToMenu(el) {
    el.classList.add('menu-item');
    el.classList.remove('admin-btn', 'admin-btn--outline', 'admin-btn--primary', 'admin-btn--muted');
    el.removeAttribute('style');
    el.setAttribute('role', 'menuitem');
    list.appendChild(el);
  }
  if (menu && list) {
    var emptied = [];
    document.querySelectorAll('[data-page-action]').forEach(function (el) {
      emptied.push(el.parentNode);
      // a form wrapping one button moves whole, so it still submits
      var form = el.closest('form');
      if (form && form.getAttribute('data-page-action') === null && form.querySelectorAll('button, [type=submit]').length === 1 && el.tagName === 'BUTTON') {
        form.classList.add('menu-form'); form.removeAttribute('style'); list.appendChild(form); addToMenu(el);
      } else addToMenu(el);
    });
    // a row left with nothing in it goes too
    emptied.forEach(function (p) { if (p && p !== list && !p.closest('[data-page-menu]') && !p.children.length && !p.textContent.trim()) p.remove(); });
  }

  // ── Search and filter ──────────────────────────────────────────
  var dialog = document.getElementById('search-dialog');
  var dbody = dialog && dialog.querySelector('[data-search-body]');
  var filter = document.querySelector('form[data-filter-form]');
  function labelFor(el) {
    var l = el.id && document.querySelector('label[for="' + el.id + '"]');
    var t = (l && l.textContent) || el.getAttribute('aria-label') || el.getAttribute('data-label')
      || (/^(text|search)$/.test(el.type) && /^(q|search|s)$/.test(el.name) ? 'Search' : '') || el.getAttribute('placeholder') || el.name;
    return t.replace(/[*…:]+/g, '').replace(/\s+/g, ' ').trim();
  }
  if (filter && dialog && dbody && list) {
    var params = new URLSearchParams(location.search);
    // old "Clear" links: the chips and the dialog's Clear all replace them
    Array.prototype.forEach.call(filter.querySelectorAll('a.admin-btn'), function (a) { a.remove(); });
    var views = Array.prototype.slice.call(filter.querySelectorAll('[data-view]'));
    // the view switch stays on the page, in its own little form
    if (views.length) {
      var vf = document.createElement('form');
      vf.method = 'get'; vf.action = filter.getAttribute('action') || ''; vf.className = 'page-view';
      views.forEach(function (v) {
        var keep = document.createElement('input'); keep.type = 'hidden'; keep.name = v.name; keep.value = v.value;
        filter.appendChild(keep);
        v.removeAttribute('style'); v.classList.add('page-view-select');
        if (!v.getAttribute('aria-label')) v.setAttribute('aria-label', labelFor(v) || 'Show');
        vf.appendChild(v);
        v.addEventListener('change', function () { vf.submit(); });
      });
      Array.prototype.forEach.call(filter.elements, function (f) {
        if (!f.name || f.type === 'submit' || f.type === 'button' || views.some(function (v) { return v.name === f.name; })) return;
        if (f.value === '' || f.type === 'hidden' && f.name === 'page') return;
        var h = document.createElement('input'); h.type = 'hidden'; h.name = f.name; h.value = f.value; vf.appendChild(h);
      });
      var bar = document.querySelector('[data-page-toolbar]');
      if (bar) bar.insertBefore(vf, bar.firstChild); else filter.parentNode.insertBefore(vf, filter);
    }
    var rest = Array.prototype.filter.call(filter.elements, function (f) {
      return f.name && f.type !== 'hidden' && f.type !== 'submit' && f.type !== 'button' && !f.hasAttribute('data-view');
    });
    if (!rest.length) { filter.remove(); filter = null; }
  }
  if (filter && dialog && dbody && list) {
    // chips for the filters in use, each removable
    var chips = [];
    Array.prototype.forEach.call(filter.elements, function (f) {
      if (!f.name || f.type === 'hidden' || f.type === 'submit' || f.type === 'button') return;
      var val = params.get(f.name);
      if (!val) return;
      var shown = f.tagName === 'SELECT' ? ((f.querySelector('option[value="' + CSS.escape(val) + '"]') || {}).textContent || val) : val;
      var p = new URLSearchParams(location.search); p.delete(f.name); p.delete('page');
      chips.push({ href: '?' + p.toString(), text: labelFor(f) + ': ' + shown.trim() });
    });
    // the form itself goes into the dialog
    filter.classList.add('filter-form');
    filter.removeAttribute('style');
    Array.prototype.forEach.call(filter.querySelectorAll('[style]'), function (n) { if (n.matches('input, select, textarea, button, div')) n.removeAttribute('style'); });
    Array.prototype.forEach.call(filter.elements, function (f) {
      if (!f.name || f.type === 'hidden' || f.type === 'submit' || f.type === 'button' || f.closest('.filter-field')) return;
      var wrap = document.createElement('label'); wrap.className = 'filter-field';
      var cap = document.createElement('span'); cap.className = 'admin-label'; cap.textContent = labelFor(f);
      f.parentNode.insertBefore(wrap, f); wrap.appendChild(cap); wrap.appendChild(f);
    });
    var submit = filter.querySelector('[type=submit], button:not([type=button])');
    var foot = document.createElement('div'); foot.className = 'sz-dialog-foot';
    var go = document.createElement('button'); go.type = 'submit'; go.className = 'admin-btn admin-btn--primary'; go.textContent = 'Search';
    var clear = document.createElement('a'); clear.className = 'admin-btn admin-btn--outline'; clear.textContent = 'Clear all';
    var keepView = new URLSearchParams(); views.forEach(function (v) { if (params.get(v.name)) keepView.set(v.name, params.get(v.name)); });
    clear.href = '?' + keepView.toString();
    if (submit) submit.remove();
    foot.appendChild(go); foot.appendChild(clear);
    filter.appendChild(foot);
    dbody.appendChild(filter);

    var open = document.createElement('button');
    open.type = 'button'; open.className = 'menu-item'; open.setAttribute('role', 'menuitem');
    open.innerHTML = '<svg class="admin-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>';
    open.appendChild(document.createTextNode('Search and filter'));
    open.addEventListener('click', function () { menu.open = false; dialog.showModal(); var f = filter.querySelector('input:not([type=hidden]), select'); f && f.focus(); });
    list.insertBefore(open, list.firstChild);

    if (chips.length) {
      var row = document.createElement('div'); row.className = 'filter-chips'; row.setAttribute('aria-label', 'Filters in use');
      chips.forEach(function (c) {
        var a = document.createElement('a'); a.className = 'filter-chip'; a.href = c.href; a.title = 'Remove this filter';
        a.textContent = c.text + ' '; var x = document.createElement('span'); x.setAttribute('aria-hidden', 'true'); x.textContent = '×'; a.appendChild(x);
        row.appendChild(a);
      });
      var all = document.createElement('a'); all.className = 'filter-chip-clear'; all.href = clear.href; all.textContent = 'Clear all';
      row.appendChild(all);
      var dot = document.querySelector('.page-menu-dot'); dot && (dot.hidden = false);
      var anchor = document.querySelector('[data-page-toolbar]') || document.querySelector('.admin-table-wrap, .admin-card');
      if (anchor) { if (anchor.matches('[data-page-toolbar]')) anchor.after(row); else anchor.before(row); }
    }
  }
  if (menu && list && list.children.length) menu.hidden = false;

  // ── Phone tables: each row a short card, labelled from the header ─
  document.querySelectorAll('table.admin-table').forEach(function (t) {
    if (t.hasAttribute('data-no-stack') || !t.tHead || !t.tHead.rows.length) return;
    var heads = [];
    Array.prototype.forEach.call(t.tHead.rows[0].cells, function (c) {
      for (var i = 0; i < (c.colSpan || 1); i++) heads.push(c.textContent.replace(/\s+/g, ' ').trim());
    });
    Array.prototype.forEach.call(t.tBodies, function (tb) {
      Array.prototype.forEach.call(tb.rows, function (r) {
        var i = 0;
        Array.prototype.forEach.call(r.cells, function (c) {
          if (!c.hasAttribute('data-label')) c.setAttribute('data-label', heads[i] || '');
          i += c.colSpan || 1;
        });
      });
    });
    t.classList.add('is-stacked');
  });

  // ── Dialogs: close by ✕, Escape (native) or a click outside ────
  document.querySelectorAll('dialog.sz-dialog').forEach(function (d) {
    d.addEventListener('click', function (e) {
      if (e.target === d || e.target.closest('[data-dialog-close]')) d.close();
    });
  });

  // ── Back: to the previous page when it is the list ─────────────
  document.querySelectorAll('[data-smart-back]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      try {
        var ref = document.referrer && new URL(document.referrer);
        var to = new URL(a.href, location.href);
        if (ref && ref.origin === location.origin && ref.pathname === to.pathname && history.length > 1) { e.preventDefault(); history.back(); }
      } catch (x) {}
    });
  });
})();
