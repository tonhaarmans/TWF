<?php
declare(strict_types=1);
final class NoteSource implements ContentSource {
    public function render(array $page, BrainRepository $brain, array $site): string {
        $base=(string)($site['base_path'] ?? '');
        return Markdown::toHtml(
            TheBrainMarkdownCompatibility::normalize((string)($page['markdown'] ?? '')),
            fn(string $src): string => $brain->mediaUrl($page,$src,$base),
            fn(string $href): string => $brain->contentLinkUrl($page,$href,$base)
        );
    }
}
