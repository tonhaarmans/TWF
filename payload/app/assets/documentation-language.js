(() => {
  'use strict';
  const element = document.getElementById('tlf-documentation-languages');
  if (!element) return;
  let config;
  try { config = JSON.parse(element.textContent); } catch (_) { return; }
  const available = Object.keys(config.urls || {});
  if (!available.includes('en')) return;
  const preferences = Array.isArray(navigator.languages) && navigator.languages.length
    ? navigator.languages : [navigator.language || ''];
  let selected = 'en';
  for (const preference of preferences) {
    if (typeof preference !== 'string') continue;
    const tag = preference.toLowerCase();
    const base = tag.split('-')[0];
    const match = available.find(code => code.toLowerCase() === tag)
      || available.find(code => code.toLowerCase() === base)
      || available.find(code => code.toLowerCase().split('-')[0] === base);
    if (match) { selected = match; break; }
  }
  // Run only on the language landing page. Direct chapter links and manual
  // language choices remain on their explicitly selected language URL.
  const target = new URL(config.urls[selected], window.location.href);
  if (target.origin !== window.location.origin) return;
  target.search = window.location.search;
  target.hash = window.location.hash;
  window.location.replace(target.href);
})();
