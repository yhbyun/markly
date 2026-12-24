<?php

namespace App\Http\Requests\Bookmarks;

class UpdateBookmarkRequest extends BookmarkRequest
{
    public function rules(): array
    {
        $rules = $this->fieldRules();
        $rules['title'] = ['required', ...$rules['title']];
        $rules['is_public'] = ['boolean'];

        // Present means "change it": every field is optional.
        return array_map(fn (array $rules) => ['sometimes', ...$rules], $rules);
    }
}
