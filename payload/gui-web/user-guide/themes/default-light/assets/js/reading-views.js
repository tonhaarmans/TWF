(function () {
  'use strict';

  const STORAGE_KEY = 'rp-reading-view';

  function getStored() {
    try { return localStorage.getItem(STORAGE_KEY) || ''; } catch (e) { return ''; }
  }

  function store(value) {
    try { localStorage.setItem(STORAGE_KEY, value); } catch (e) {}
  }

  function clearStored() {
    try { localStorage.removeItem(STORAGE_KEY); } catch (e) {}
  }

  function selector() {
    return document.querySelector('[data-rp-reading-view-select]');
  }

  function available(select) {
    return Array.from(select.options).map(function (option) { return option.value; });
  }

  function projectDefault(select) {
    const configured = document.body ? (document.body.getAttribute('data-rp-reading-view-default') || '') : '';
    return available(select).includes(configured) ? configured : (select.options[0] ? select.options[0].value : '');
  }

  function apply(value, remember) {
    const select = selector();
    if (!select) return;
    const choices = available(select);
    if (!choices.includes(value)) value = projectDefault(select);
    if (!value) return;

    document.documentElement.setAttribute('data-rp-reading-view', value);
    if (document.body) document.body.setAttribute('data-rp-reading-view', value);
    select.value = value;
    if (remember) store(value);
  }

  function init() {
    const select = selector();
    if (!select || select.dataset.rpReadingViewBound === '1') return;

    select.dataset.rpReadingViewBound = '1';
    const stored = getStored();
    const initial = available(select).includes(stored) ? stored : projectDefault(select);
    apply(initial, false);

    select.addEventListener('change', function () {
      apply(select.value, true);
    });

    const reset = document.getElementById('reading-reset-btn');
    if (reset) {
      reset.addEventListener('click', function () {
        clearStored();
        apply(projectDefault(select), false);
      });
    }
  }

  document.addEventListener('DOMContentLoaded', init);
  document.addEventListener('rp:page-loaded', init);
  document.addEventListener('wow:page-loaded', init);
  window.RPReadingViews = { init: init, apply: function (value) { apply(value, true); } };
})();
