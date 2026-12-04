<?php declare(strict_types=1); if(($themeSettings['site_style']??'lite')==='studio'){require __DIR__.'/reading-tools-studio.php';return;} ?>
<aside class="tlf-mb-reading-tools" data-rp-reading-tools data-tlf-reading-tools-integrated aria-label="Reading help">
  <span id="reading-time" class="tlf-mb-reading-time" hidden></span>
  <button id="reading-mode-btn" type="button" aria-label="Switch reading mode" aria-pressed="false" title="Switch reading mode">◐</button>
  <button id="reading-font-smaller" type="button" aria-label="Make text smaller" title="Smaller text">A−</button>
  <button id="reading-font-larger" type="button" aria-label="Make text larger" title="Larger text">A+</button>
  <button id="reading-spacing-btn" type="button" aria-label="Change line spacing" title="Line spacing">↕</button>
  <button id="reading-reset-btn" type="button" aria-label="Reset reading settings" title="Reset">↺</button>
  
</aside>
