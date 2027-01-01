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

    /**
     * A link that neither part can break: the URL can't close the <...> or start the label, and
     * the label can't add a mention. Slack splits on the first |, so a | in the label is fine.
     */
    public static function link(string $url, string $label): string
    {
        return '<'.str_replace(['|', '<', '>'], ['%7C', '%3C', '%3E'], $url).'|'.self::escape($label).'>';
    }
}
