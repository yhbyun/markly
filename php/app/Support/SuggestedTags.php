<?php

namespace App\Support;

use App\Http\Requests\Bookmarks\BookmarkRequest;

final class SuggestedTags
{
    /** At most this many suggestions are kept, whatever the model returns. */
    public const MAX = 3;

    /**
     * The model's tags, cleaned: normalized like the bookmark form input, without tags the
     * bookmark has or the form would reject, and capped.
     *
     * @param  mixed  $tags  the `tags` value of the model's reply
     * @param  list<string>  $current  the tags already on the bookmark
     * @return list<string>
     */
    public static function clean(mixed $tags, array $current): array
    {
        return collect(BookmarkRequest::normalizeTags(is_array($tags) ? $tags : []))
            ->reject(fn (string $name) => in_array($name, $current, true) || mb_strlen($name) > 30)
            ->take(self::MAX)
            ->values()
            ->all();
    }
}
