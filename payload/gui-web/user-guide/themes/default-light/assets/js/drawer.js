(() => {
  const toggle = document.querySelector('.paper-menu-toggle');
  const drawer = document.getElementById('paper-drawer');
  if (!toggle || !drawer) return;

  const mq = window.matchMedia('(min-width: 1200px)');

  function setOpen(open) {
    drawer.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    toggle.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
    document.body.classList.toggle('paper-drawer-open', open && !mq.matches);
  }

  function setSubmenu(item, open) {
    const button = item.querySelector(':scope > .paper-nav-row > .paper-parent-toggle');
    const submenu = item.querySelector(':scope > .paper-submenu');
    if (!button || !submenu) return;
    item.classList.toggle('submenu-open', open);
    button.setAttribute('aria-expanded', open ? 'true' : 'false');
  }

  drawer.querySelectorAll('.paper-parent-toggle').forEach((button) => {
    button.addEventListener('click', () => {
      const item = button.closest('.paper-nav-item.has-children');
      if (!item) return;
      setSubmenu(item, !item.classList.contains('submenu-open'));
    });
  });

  // Keep the path to the current page visible.
  const current = drawer.querySelector('.paper-nav-item.is-current');
  if (current) {
    let parent = current.parentElement?.closest('.paper-nav-item.has-children');
    while (parent) {
      setSubmenu(parent, true);
      parent = parent.parentElement?.closest('.paper-nav-item.has-children');
    }
  }

  function syncDesktop() {
    if (mq.matches) {
      drawer.classList.add('is-open');
      toggle.setAttribute('aria-expanded', 'true');
      document.body.classList.remove('paper-drawer-open');
    } else {
      setOpen(false);
    }
  }

  toggle.addEventListener('click', () => {
    setOpen(!drawer.classList.contains('is-open'));
  });

  drawer.addEventListener('click', (event) => {
    if (!mq.matches && event.target.closest('a')) setOpen(false);
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !mq.matches && drawer.classList.contains('is-open')) {
      setOpen(false);
      toggle.focus();
    }
  });

  mq.addEventListener?.('change', syncDesktop);
  syncDesktop();
})();
