/* Rhizome Publisher — generic navigation Show more / Show less
   Any theme can opt in with data-bwp-nav-collapse.
*/
(function () {
  'use strict';

  function directItems(list) {
    return Array.from(list.children).filter(function (child) {
      return child.matches && child.matches('li:not(.rp-nav-more-item)');
    });
  }

  function containsCurrent(item) {
    return item.classList.contains('is-current')
      || item.classList.contains('current')
      || !!item.querySelector('[aria-current="page"], .is-current, .current, [data-current="true"]');
  }

  function limits(list) {
    var nested = !!list.parentElement.closest('[data-bwp-nav-collapse]');
    var top = parseInt(list.getAttribute('data-bwp-nav-limit') || '8', 10);
    var deep = parseInt(list.getAttribute('data-bwp-nav-nested-limit') || '5', 10);
    if (!Number.isFinite(top) || top < 1) top = 8;
    if (!Number.isFinite(deep) || deep < 1) deep = 5;
    return nested ? Math.min(top, deep) : top;
  }

  function setExpanded(list, expanded) {
    var items = directItems(list);
    var limit = limits(list);
    var extra = items.slice(limit);
    var button = list.querySelector(':scope > .rp-nav-more-item > .rp-nav-more-button');

    extra.forEach(function (item) {
      item.classList.toggle('rp-nav-item-collapsed', !expanded);
      item.setAttribute('aria-hidden', expanded ? 'false' : 'true');
    });

    list.dataset.rpNavExpanded = expanded ? '1' : '0';

    if (button) {
      button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      button.textContent = expanded ? 'Show less' : ('Show ' + extra.length + ' more');
    }
  }

  function setup(list) {
    if (!list) return;

    var items = directItems(list);
    var limit = limits(list);
    var existing = list.querySelector(':scope > .rp-nav-more-item');

    if (items.length <= limit) {
      items.forEach(function (item) {
        item.classList.remove('rp-nav-item-collapsed');
        item.removeAttribute('aria-hidden');
      });
      if (existing) existing.remove();
      list.dataset.rpShowMoreReady = '1';
      return;
    }

    var control = existing;
    if (!control) {
      control = document.createElement('li');
      control.className = 'rp-nav-more-item';
      control.setAttribute('role', 'none');

      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'rp-nav-more-button';
      control.appendChild(button);
      list.appendChild(control);
    }

    var extra = items.slice(limit);
    var keepOpen = list.dataset.rpNavExpanded === '1' || extra.some(containsCurrent);
    setExpanded(list, keepOpen);
    list.dataset.rpShowMoreReady = '1';
  }

  function setupAll(root) {
    (root || document).querySelectorAll('[data-bwp-nav-collapse]').forEach(setup);
  }

  // Delegation makes the control reliable even when a theme's drawer/accordion
  // adds its own click handlers or navigation lists are re-rendered.
  document.addEventListener('click', function (event) {
    var button = event.target.closest('.rp-nav-more-button');
    if (!button) return;

    var list = button.closest('[data-bwp-nav-collapse]');
    if (!list) return;

    event.preventDefault();
    event.stopPropagation();

    var expanded = button.getAttribute('aria-expanded') === 'true';
    setExpanded(list, !expanded);
  }, true);

  // When an accordion branch opens, refresh that branch's own list after the
  // theme has updated its open/closed state.
  document.addEventListener('click', function (event) {
    var toggle = event.target.closest('.paper-parent-toggle,[aria-controls][aria-expanded]');
    if (!toggle) return;
    window.requestAnimationFrame(function () {
      var item = toggle.closest('li');
      if (item) setupAll(item);
    });
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setupAll(document); }, { once:true });
  } else {
    setupAll(document);
  }
})();
