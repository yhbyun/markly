<?php

namespace App\Http\Requests\Bookmarks;

class StoreBookmarkRequest extends BookmarkRequest
{
    public function rules(): array
    {
        $rules = $this->fieldRules();
        $rules['title'] = ['nullable', ...$rules['title']];

        return $rules;
    }
}
