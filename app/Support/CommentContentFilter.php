<?php

namespace App\Support;

class CommentContentFilter
{
    /**
     * @param  list<string>  $bannedWords
     */
    public function isFlagged(string $content, array $bannedWords = []): bool
    {
        foreach ($bannedWords as $word) {
            if ($word !== '' && preg_match('/(?<![\pL\pN])'.preg_quote($word, '/').'(?![\pL\pN])/iu', $content) === 1) {
                return true;
            }
        }

        $containsExecutableMarkup = preg_match(
            '~<\s*/?\s*(?:script|iframe|object|embed)\b|<[^>]*\bon[a-z][a-z0-9_-]*\s*=|(?:javascript|vbscript)\s*:|data\s*:\s*text/html~iu',
            $content,
        ) === 1;

        return $containsExecutableMarkup
            || preg_match_all('~(?:https?://|www\.)~iu', $content) > 2;
    }
}
