<?php
declare(strict_types=1);
require_once __DIR__ . '/GraphSource.php';
final class ContentSourceFactory {
 public static function create(array $site): ContentSource {
  return match(strtolower((string)($site['content_mode'] ?? 'note'))) {
   'markdown'=>new MarkdownSource(),'html'=>new HtmlSource(),'graph'=>new GraphSource(),default=>new NoteSource()
  };
 }
}
