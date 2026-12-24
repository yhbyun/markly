<?php

namespace App\Http\Requests\Bookmarks;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared by store and update. On update every field is optional ("sometimes"):
 * a field that is missing stays as it is, a field sent as null clears it.
 */
abstract class BookmarkRequest extends FormRequest
{
    public const MAX_TAGS = 10;

    protected function prepareForValidation(): void
    {
        if ($this->has('tags') && is_array($this->input('tags'))) {
            $this->merge(['tags' => self::normalizeTags($this->input('tags'))]);
        }
    }

    /**
     * Trimmed, lowercased, without blanks or duplicates, in the order given.
     *
     * @param  array<mixed>  $tags
     * @return list<string>
     */
    public static function normalizeTags(array $tags): array
    {
        return collect($tags)
            ->filter(fn ($tag) => is_string($tag))
            ->map(fn (string $tag) => mb_strtolower(trim($tag)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<string, array<int, string>> */
    protected function fieldRules(): array
    {
        return [
            'url' => ['required', 'string', 'max:2048', 'url:http,https'],
            'title' => ['string', 'max:500'],
            'description' => ['nullable', 'string', 'max:500'],
            'favicon_url' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'tags' => ['array', 'max:'.self::MAX_TAGS],
            'tags.*' => ['string', 'max:30'],
            'is_favorite' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'url.required' => 'URL을 입력해주세요',
            'url.max' => 'URL이 너무 깁니다',
            'url.url' => 'http(s) URL을 입력해주세요',
            'title.required' => '제목을 입력해주세요',
            'title.max' => '제목은 500자 이하로 입력해주세요',
            'description.max' => '설명은 500자 이하로 입력해주세요',
            'favicon_url.url' => '파비콘 URL이 올바르지 않습니다',
            'favicon_url.max' => '파비콘 URL이 올바르지 않습니다',
            'tags.max' => '태그는 최대 10개까지 추가할 수 있습니다',
            'tags.*.max' => '태그는 30자 이하로 입력해주세요',
        ];
    }

    /** The frontend sends camelCase; the database speaks snake_case. */
    public function validationData(): array
    {
        $data = $this->all();

        foreach (['faviconUrl' => 'favicon_url', 'isFavorite' => 'is_favorite', 'isPublic' => 'is_public'] as $from => $to) {
            if (array_key_exists($from, $data)) {
                $data[$to] = $data[$from];
                unset($data[$from]);
            }
        }

        return $data;
    }
}
