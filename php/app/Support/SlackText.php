<?php

namespace App\Support;

/**
 * Slack reads &, < and > as markup: `<!channel>` pings a whole channel and `<url|label>` is a
 * link. The Block Kit builder sends strings as they are, so text a user wrote goes through here.
 */
final class SlackText
{
    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /** A link whose label can't close the link early or add a mention. */
    public static function link(string $url, string $label): string
    {
        return '<'.self::escape($url).'|'.str_replace('|', '¦', self::escape($label)).'>';
    }
}
