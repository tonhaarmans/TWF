(() => {
  'use strict';

  function placeReadingTime() {
    const time = document.getElementById('reading-time');
    const content = document.querySelector('[data-reading-content]');
    if (!time || !content) return;

    const title = content.querySelector('h1');
    if (title && title.parentNode) {
      title.insertAdjacentElement('afterend', time);
    }
  }

  function init() {
    if (document.body?.dataset.pageType === 'home') return;
    placeReadingTime();
  }

  document.addEventListener('DOMContentLoaded', init);
  document.addEventListener('rp:page-loaded', init);
})();
