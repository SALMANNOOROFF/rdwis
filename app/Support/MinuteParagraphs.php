<?php

namespace App\Support;

/**
 * Paragraph numbering for minute sheets and remark trails.
 *
 * A minute entry runs on from the previous one — para 1, 2, 3 by one officer, then
 * para 4 by the next — so every screen that offers a remarks box has to know how many
 * paragraphs came before it. Sub-points (a, b, c) and wrapped continuation lines are
 * NOT paragraphs: counting them is what made a trail read 1, 2, 3, a, b and then jump
 * to 6 instead of 4.
 *
 * The editor in these screens writes plain text, a main paragraph as "4. text" at the
 * left margin and a sub-point as "   a. text" indented. Older entries were stored as
 * HTML lists, where the same rule means top-level <li> only.
 */
class MinuteParagraphs
{
    /** A main paragraph line: "1." or "1)" at the start of the line. */
    private const MAIN_PARAGRAPH = '/^\s*\d+[.)]\s/';

    /**
     * How many numbered paragraphs one remark entry holds.
     *
     * Text that carries no numbering at all still counts as a single paragraph, which
     * is how every remark saved before the numbered editor existed is treated.
     */
    public static function count(?string $raw): int
    {
        $raw = (string) $raw;

        if (str_contains($raw, '<li')) {
            return max(1, self::countTopLevelListItems($raw));
        }

        $text = trim(strip_tags($raw));
        if ($text === '') {
            return 0;
        }

        $paragraphs = 0;
        foreach (explode("\n", $text) as $line) {
            if (preg_match(self::MAIN_PARAGRAPH, $line)) {
                $paragraphs++;
            }
        }

        return max(1, $paragraphs);
    }

    /**
     * The number the next paragraph should carry, given every earlier entry.
     *
     * @param  iterable  $entries  the earlier remark entries, oldest first
     * @param  callable  $remarks  pulls the raw remark text out of one entry
     */
    public static function nextNumber(iterable $entries, callable $remarks): int
    {
        $used = 0;
        foreach ($entries as $entry) {
            $used += max(1, self::count($remarks($entry)));
        }

        return $used + 1;
    }

    /**
     * Count <li> at the outermost list level only, so the sub-points of a nested
     * <ol>/<ul> do not each claim a paragraph number of their own.
     */
    private static function countTopLevelListItems(string $html): int
    {
        preg_match_all('/<(\/?)(ol|ul|li)\b/i', $html, $matches, PREG_SET_ORDER);

        $depth = 0;
        $count = 0;

        foreach ($matches as [$full, $closing, $tag]) {
            $tag = strtolower($tag);

            if ($tag === 'li') {
                if ($closing === '' && $depth <= 1) {
                    $count++;
                }
                continue;
            }

            $depth += $closing === '' ? 1 : -1;
            $depth = max(0, $depth);
        }

        return $count;
    }
}
