<?php
declare(strict_types=1);

$tree = is_array($navigationTree ?? null) ? $navigationTree : [];
$homeNode = is_array($navigationHome ?? null) ? $navigationHome : null;

// The Brain root/home is a normal top-level page in Paper navigation.
// navigationTree() already contains the root's children, so prepending the
// home node keeps all true top-level pages/parents immediately visible.
if ($homeNode !== null && !empty($homeNode['url'])) {
    array_unshift($tree, $homeNode);
}

/*
 * Paper adaptive drawer width.
 * Publisher supplies one metric from the complete published site, so
 * the chosen width remains identical on every page.
 */
$paperLongestNavUnits = isset($navigationLongestTitleUnits)
    ? (float)$navigationLongestTitleUnits
    : 0.0;
$paperDrawerWidth = (int)round(92 + ($paperLongestNavUnits * 8.2));
$paperDrawerWidth = max(280, min(400, $paperDrawerWidth));

$renderPaperTree = function(array $nodes, int $level = 0) use (&$renderPaperTree, $url, $page): void {
    if (!$nodes) return;

    echo '<ul class="paper-nav-level paper-nav-level-' . $level . '" data-bwp-nav-collapse data-bwp-nav-limit="8" data-bwp-nav-nested-limit="5">';

    foreach ($nodes as $node) {
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        $isHome = !empty($node['home']);

        // The homepage is always a leaf link in Paper navigation. Its Brain
        // children are promoted to top level before rendering.
        $hasChildren = !$isHome && !empty($children);
        $nodeUrl = isset($node['url']) && $node['url'] !== null ? (string)$node['url'] : '';
        $isStructuralParent = $hasChildren && trim($nodeUrl) === '';
        $currentUrl = (string)($page['url'] ?? '');
        $isCurrent = $nodeUrl !== '' && rtrim($nodeUrl, '/') === rtrim($currentUrl, '/');
        $title = (string)($node['title'] ?? '');

        echo '<li class="paper-nav-item' .
             ($hasChildren ? ' has-children' : '') .
             ($isStructuralParent ? ' is-structural-parent' : '') .
             ($isCurrent ? ' is-current' : '') .
             (!empty($node['home']) ? ' is-home' : '') .
             '">';

        echo '<div class="paper-nav-row">';

        if ($hasChildren) {
            // Published parent titles navigate; disclosure remains a separate button.
            if ($nodeUrl !== '') {
                echo '<a class="paper-nav-link paper-parent-link" href="' .
                     htmlspecialchars($url($nodeUrl), ENT_QUOTES, 'UTF-8') . '"' .
                     ($isCurrent ? ' aria-current="page"' : '') . '>' .
                     htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</a>';
                echo '<button class="paper-parent-toggle paper-arrow-toggle" type="button" aria-expanded="false" aria-label="' .
                     htmlspecialchars('Toggle subpages: ' . $title, ENT_QUOTES, 'UTF-8') . '">' .
                     '<span class="paper-parent-arrow" aria-hidden="true">▼</span></button>';
            } else {
                echo '<button class="paper-parent-toggle" type="button" aria-expanded="false">' .
                     '<span class="paper-parent-title">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</span>' .
                     '<span class="paper-parent-arrow" aria-hidden="true">▼</span></button>';
            }
        } elseif ($nodeUrl !== '') {
            echo '<a class="paper-nav-link" href="' .
                 htmlspecialchars($url($nodeUrl), ENT_QUOTES, 'UTF-8') . '"' .
                 ($isCurrent ? ' aria-current="page"' : '') .
                 '>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</a>';
        } else {
            echo '<span class="paper-nav-label">' .
                 htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</span>';
        }

        echo '</div>';

        if ($hasChildren) {
            echo '<div class="paper-submenu">';
            $renderPaperTree($children, $level + 1);
            echo '</div>';
        }

        echo '</li>';
    }

    echo '</ul>';
};
?>
<?php $paperNl = strtolower(substr((string)($entityModel['language']['code'] ?? $entityModel['language']['locale'] ?? $site['language'] ?? 'en'),0,2)) === 'nl'; ?>
<header class="paper-header">
  <a class="paper-brand" href="<?= htmlspecialchars($url('/'),ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars((string)($site['name'] ?? ''),ENT_QUOTES,'UTF-8') ?></a>
  <?php if (($paperHeader ?? '') === 'top'): ?>
  <nav class="paper-top-nav" aria-label="<?= $paperNl ? 'Hoofdnavigatie' : 'Main navigation' ?>">
    <?php foreach ($tree as $node): if (empty($node['url']) || !empty($node['home'])) continue; ?>
      <a href="<?= htmlspecialchars($url((string)$node['url']),ENT_QUOTES,'UTF-8') ?>"<?= rtrim((string)$node['url'],'/') === rtrim((string)($page['url'] ?? ''),'/') ? ' aria-current="page"' : '' ?>><?= htmlspecialchars((string)($node['title'] ?? ''),ENT_QUOTES,'UTF-8') ?></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <div class="paper-header-actions">
    <details class="paper-reading" data-rp-reading-tools>
      <summary><?= $paperNl ? 'Leeshulp' : 'Reading tools' ?></summary>
      <div class="paper-reading-controls">
        <span id="reading-time" hidden></span>
        <button id="reading-mode-btn" type="button" aria-label="<?= $paperNl ? 'Leesmodus' : 'Reading mode' ?>">◐</button>
        <button id="reading-font-smaller" type="button" aria-label="<?= $paperNl ? 'Kleinere letters' : 'Smaller text' ?>">A−</button>
        <button id="reading-font-larger" type="button" aria-label="<?= $paperNl ? 'Grotere letters' : 'Larger text' ?>">A+</button>
        <button id="reading-spacing-btn" type="button" aria-label="<?= $paperNl ? 'Regelafstand' : 'Line spacing' ?>">↕</button>
        <button id="reading-reset-btn" type="button" aria-label="<?= $paperNl ? 'Herstellen' : 'Reset' ?>">↺</button>
      </div>
    </details>
    <button class="paper-menu-toggle" type="button" aria-label="<?= $paperNl ? 'Navigatie openen' : 'Open navigation' ?>" aria-controls="paper-drawer" aria-expanded="false"><span></span><span></span><span></span></button>
  </div>
</header>
<nav id="paper-drawer" class="paper-drawer" aria-label="<?= $paperNl ? 'Hoofdnavigatie' : 'Main navigation' ?>">
  <div class="paper-drawer-inner">
    <div class="paper-drawer-top"><p class="paper-drawer-title"><?= $paperNl ? 'Navigatie' : 'Navigation' ?></p><button class="paper-drawer-close" type="button" aria-label="<?= $paperNl ? 'Sluiten' : 'Close navigation' ?>">×</button></div>
    <?php $renderPaperTree($tree); ?>
  </div>
</nav>
<div class="paper-drawer-backdrop" hidden></div>

<script>
/* RP v0.9q — Paper drawer accordion
 *
 * At each navigation level, only one branch may be open at a time.
 * The branch containing the current page is opened automatically.
 *
 * This handler runs in the capture phase and takes ownership only of
 * .paper-parent-toggle clicks, so the existing drawer.js can continue to
 * handle opening/closing the drawer itself on smaller screens.
 */
(function () {
    'use strict';

    function directChildItems(level) {
        return Array.from(level.children).filter(function (child) {
            return child.classList && child.classList.contains('paper-nav-item');
        });
    }

    function setOpen(item, open) {
        if (!item || !item.classList.contains('has-children')) return;

        item.classList.toggle('submenu-open', open);

        var button = item.querySelector(':scope > .paper-nav-row > .paper-parent-toggle');
        if (button) button.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (!open) {
            item.querySelectorAll('.paper-nav-item.submenu-open').forEach(function (descendant) {
                descendant.classList.remove('submenu-open');
                var descendantButton = descendant.querySelector(':scope > .paper-nav-row > .paper-parent-toggle');
                if (descendantButton) descendantButton.setAttribute('aria-expanded', 'false');
            });
        }
    }

    function closeSiblings(item) {
        var level = item.parentElement;
        if (!level || !level.classList.contains('paper-nav-level')) return;

        directChildItems(level).forEach(function (sibling) {
            if (sibling !== item && sibling.classList.contains('submenu-open')) {
                setOpen(sibling, false);
            }
        });
    }

    function openCurrentPath(drawer) {
        var current = drawer.querySelector('.paper-nav-item.is-current');
        if (!current) return;

        if (current.classList.contains('has-children')) setOpen(current, true);

        var child = current;
        var level = child.parentElement;

        while (level && level.closest('#paper-drawer') === drawer) {
            var parentItem = level.parentElement && level.parentElement.closest('.paper-nav-item.has-children');
            if (!parentItem) break;

            closeSiblings(parentItem);
            setOpen(parentItem, true);

            child = parentItem;
            level = parentItem.parentElement;
        }
    }

    function init() {
        var drawer = document.getElementById('paper-drawer');
        if (!drawer || drawer.dataset.rpAccordionReady === '1') return;

        drawer.dataset.rpAccordionReady = '1';

        // First establish one clean branch at every level, then open the
        // navigation path to the current page.
        drawer.querySelectorAll('.paper-nav-level').forEach(function (level) {
            var openItems = directChildItems(level).filter(function (item) {
                return item.classList.contains('submenu-open');
            });

            openItems.slice(1).forEach(function (item) {
                setOpen(item, false);
            });
        });

        openCurrentPath(drawer);

        drawer.addEventListener('click', function (event) {
            var button = event.target.closest('.paper-parent-toggle');
            if (!button || !drawer.contains(button)) return;

            event.preventDefault();
            event.stopImmediatePropagation();

            var item = button.closest('.paper-nav-item.has-children');
            if (!item) return;

            var willOpen = !item.classList.contains('submenu-open');

            if (willOpen) {
                closeSiblings(item);
            }

            setOpen(item, willOpen);
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
</script>
