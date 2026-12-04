(() => {
  'use strict';
  const key = 'twf.desktop.appearance';
  const root = document.documentElement;
  let mode = 'light';
  try { if (localStorage.getItem(key) === 'dark') mode = 'dark'; } catch (_) {}
  root.dataset.twfAppearance = mode;
  document.addEventListener('DOMContentLoaded', () => {
    const button = document.getElementById('twfAppearanceToggle');
    if (!button) return;
    const update = () => {
      root.dataset.twfAppearance = mode;
      button.setAttribute('aria-pressed', String(mode === 'dark'));
      button.querySelector('.appearance-state').textContent = mode === 'dark' ? 'Dark' : 'Light';
      button.title = mode === 'dark' ? 'Switch to light mode' : 'Switch to dark mode';
    };
    button.addEventListener('click', () => {
      mode = mode === 'dark' ? 'light' : 'dark';
      try { localStorage.setItem(key, mode); } catch (_) {}
      update();
    });
    update();
  });
})();
