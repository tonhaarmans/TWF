<?php
declare(strict_types=1);

final class TheBrainMarkdownCompatibility
{
    public static function normalize(string $markdown): string
    {
        $markdown=str_replace(["\r\n","\r"],"\n",$markdown);

        // TheBrain table layout metadata appended to a Markdown table header.
        $markdown=preg_replace('/\|?\s*:\(table="[^"\r\n]*"\):\s*$/m','',$markdown) ?? $markdown;

        // Literal editor/export <br> artefacts immediately around Markdown images.
        $markdown=preg_replace('/(?:<br\s*\/?>\s*)+(!\[[^\]]*\]\([^)]+\))/i',"\n\n$1",$markdown) ?? $markdown;
        $markdown=preg_replace('/(!\[[^\]]*\]\([^)]+\))(?:\s*<br\s*\/?>)+/i',"$1\n\n",$markdown) ?? $markdown;

        // Escaped strikethrough markers observed in TheBrain exports.
        // Current observed form is asymmetric: \~~text~\~
        $markdown=preg_replace('/\\\\~~(.+?)~\\\\~/s','~~$1~~',$markdown) ?? $markdown;

        // Retain tolerance for earlier/alternate escaped forms.
        $markdown=preg_replace('/\\\\~\\\\~(.+?)\\\\~\\\\~/s','~~$1~~',$markdown) ?? $markdown;
        $markdown=preg_replace('/\\\\~~(.+?)\\\\~~/s','~~$1~~',$markdown) ?? $markdown;

        return $markdown;
    }
}
