<?php
declare(strict_types=1);

final class HtmlSourceLayout
{
    // Quoted attribute values may contain greater-than signs.
    private const TAG_END = <<<'REGEX'
(?:"[^"]*"|'[^']*'|[^"'<>]++)*>
REGEX;

    public static function format(string $html): string
    {
        $tagEnd = self::TAG_END;
        $document = '~\A(\s*(?:<!doctype\b[^>]*>\s*)?(?:<!--.*?-->\s*)*)(<html\b'.$tagEnd.')\s*(<head\b'.$tagEnd.')(.*?)(</head\s*>)\s*(<body\b'.$tagEnd.')(.*)(</body\s*>)\s*(</html\s*>)\s*\z~is';
        if (preg_match($document, $html, $parts) !== 1) {
            return $html;
        }

        $head = $parts[4];
        $body = $parts[7];
        $styles = [];
        // Only components that opt in can move their styles out of the body.
        // Opaque content is consumed as one token so examples and scripts are preserved.
        $bodyTokens = '~<!--.*?-->|<(script|style|pre|textarea|xmp|iframe|noembed|noframes|noscript|template|svg|math)\b'.$tagEnd.'.*?</\1\s*>'
            .'|(?<landmark>(?<=>)<(?:header|main|footer)(?=[\s>])'.$tagEnd.')|</?[a-z][a-z0-9:_-]*'.$tagEnd.'~is';
        $body = preg_replace_callback($bodyTokens, static function (array $token) use (&$styles): string {
            $marker = '<style data-twf-head>';
            if (str_starts_with($token[0], $marker)) {
                $styles[] = '<style>'.substr($token[0], strlen($marker));
                return '';
            }
            return empty($token['landmark']) ? $token[0] : "\n".$token[0];
        }, $body) ?? $body;
        $head = self::formatHead($head.implode('', $styles));
        if ($head === null) {
            return $html;
        }

        $prefix = trim($parts[1]);
        return ($prefix === '' ? '' : $prefix."\n").$parts[2]."\n".$parts[3]."\n"
            .$head.$parts[5]."\n".$parts[6]
            .($body !== '' && !str_starts_with($body, "\n") ? "\n" : '').$body
            .($body !== '' && !str_ends_with($body, "\n") ? "\n" : '')
            .$parts[8]."\n".$parts[9]."\n";
    }

    private static function formatHead(string $head): ?string
    {
        $tagEnd = self::TAG_END;
        $element = '~\G\s*(<!--.*?-->|<(title|style|script|noscript|template)\b'.$tagEnd.'.*?</\2\s*>|<(meta|link|base)\b'.$tagEnd.')~is';
        $output = [];
        $groups = ['meta'=>[], 'links'=>[], 'css'=>[], 'data'=>[]];
        $offset = 0;

        while (preg_match($element, $head, $match, 0, $offset) === 1) {
            $offset += strlen($match[0]);
            $tag = $match[1];
            $name = strtolower(($match[2] ?? '') ?: ($match[3] ?? ''));
            preg_match('~\A<'.$name.'\b'.$tagEnd.'~i', $tag, $openingTag);
            $attributes = $openingTag[0] ?? '';

            if ($name === 'meta' && !preg_match('~\shttp-equiv\s*=~i', $attributes)) {
                $groups['meta'][] = $tag;
            } elseif ($name === 'style' || ($name === 'link' && preg_match('~\srel\s*=\s*(?:"stylesheet"|\'stylesheet\'|stylesheet(?=[\s/>]))~i', $attributes))) {
                $groups['css'][] = $tag;
            } elseif ($name === 'link' || $name === 'title') {
                $groups['links'][] = $tag;
            } elseif ($name === 'script' && preg_match('~\stype\s*=\s*(?:"application/ld\+json"|\'application/ld\+json\'|application/ld\+json(?=[\s/>]))~i', $attributes)) {
                $groups['data'][] = $tag;
            } else {
                // Keep scripts, base URLs, directives and opaque blocks in place.
                array_push($output, ...$groups['meta'], ...$groups['links'], ...$groups['css'], ...$groups['data']);
                $groups = ['meta'=>[], 'links'=>[], 'css'=>[], 'data'=>[]];
                $output[] = $tag;
            }
        }

        if (trim(substr($head, $offset)) !== '') {
            return null;
        }
        array_push($output, ...$groups['meta'], ...$groups['links'], ...$groups['css'], ...$groups['data']);
        return $output ? '  '.implode("\n  ", $output)."\n" : '';
    }
}
