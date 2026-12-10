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

        // Code examples and HTML snippets are legitimate lesson content. Blade escapes
        // comment bodies on output, so markup alone is not a reason to hide a comment.
        return preg_match_all('~(?:https?://|www\.)~iu', $content) > 2;
    }
}
