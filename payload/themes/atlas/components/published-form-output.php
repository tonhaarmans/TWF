<?php
declare(strict_types=1);
$entries=is_array($publishedFormEntries ?? null) ? $publishedFormEntries : [];
if(!$entries) return;
?>
<section class="rp-published-form-output" aria-labelledby="rp-published-form-output-title">
  <h2 id="rp-published-form-output-title">Reader Reflections</h2>
  <div class="rp-published-form-output-list">
    <?php foreach($entries as $entry): ?>
      <article class="rp-published-form-entry">
        <p class="rp-published-form-entry-body"><?= nl2br(htmlspecialchars((string)($entry['body'] ?? ''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')) ?></p>
        <?php if(trim((string)($entry['name'] ?? ''))!==''): ?>
          <p class="rp-published-form-entry-meta">— <?= htmlspecialchars((string)$entry['name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
</section>
