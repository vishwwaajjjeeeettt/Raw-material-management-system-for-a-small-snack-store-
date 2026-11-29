<?php
// ==========================================================
// includes/footer.php
// Bottom of every logged-in page. Closes what header.php opened.
// ==========================================================
?>
  </main>
</div>

<?= asset_script() ?>
<script>
(function () {
  // 1. Success messages fade away by themselves. Errors and warnings stay until closed.
  document.querySelectorAll('.alert-success.alert-dismissible').forEach(function (a) {
    setTimeout(function () {
      if (window.bootstrap) { bootstrap.Alert.getOrCreateInstance(a).close(); } else { a.remove(); }
    }, 5000);
  });

  // 2. Number boxes: selecting the box selects its text, so typing replaces the old number.
  document.addEventListener('focusin', function (ev) {
    var t = ev.target;
    if (t && t.tagName === 'INPUT' && t.type === 'number') { setTimeout(function () { t.select(); }, 0); }
  });

  // 5. Light / dark mode switch. The choice is remembered in this browser.
  function currentTheme() {
    return document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
  }
  function paintToggle() {
    var dark = currentTheme() === 'dark';
    document.querySelectorAll('[data-theme-toggle]').forEach(function (b) {
      var icon = b.querySelector('.theme-icon'), label = b.querySelector('.theme-label');
      if (icon)  { icon.className = 'bi theme-icon ' + (dark ? 'bi-sun-fill' : 'bi-moon-stars-fill'); }
      if (label) { label.textContent = dark ? 'Light mode' : 'Dark mode'; }
    });
  }
  document.addEventListener('click', function (ev) {
    if (!ev.target.closest('[data-theme-toggle]')) { return; }
    var next = currentTheme() === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-bs-theme', next);
    try { localStorage.setItem('vada_theme', next); } catch (e) {}
    paintToggle();
  });
  paintToggle();

  // 4. Keyboard shortcuts on the dashboard: Alt + 1 to 4 open the quick actions.
  document.addEventListener('keydown', function (ev) {
    if (!ev.altKey || ev.ctrlKey || ev.metaKey) { return; }
    var tile = document.querySelector('[data-shortcut="' + ev.key + '"]');
    if (tile) { ev.preventDefault(); window.location = tile.href; }
  });

  // 3. Stop double clicks: the Save button is switched off once the form is really sent,
  //    so a purchase or stock count cannot be saved twice by accident.
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (form.hasAttribute('data-no-lock')) { return; }   // downloads (backup) leave the page open
    setTimeout(function () {
      if (ev.defaultPrevented) { return; }
      form.querySelectorAll('button[type="submit"]').forEach(function (b) {
        b.disabled = true;
        if (!b.dataset.label) { b.dataset.label = b.innerHTML; }
        b.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Saving...';
      });
    }, 0);
  });
  // Coming back with the browser's Back button: make the buttons usable again
  window.addEventListener('pageshow', function () {
    document.querySelectorAll('button[type="submit"][data-label]').forEach(function (b) {
      b.disabled = false;
      b.innerHTML = b.dataset.label;
    });
  });
})();
</script>
</body>
</html>
