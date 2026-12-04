<?php
declare(strict_types=1);
interface ContentSource { public function render(array $page, BrainRepository $brain, array $site): string; }
