use laravel::prelude::*;

use crate::support::fetch::{FetchError, Fetcher};
use crate::support::page_meta::{self, PageMeta};

#[laravel::input]
#[validate(authenticated)]
pub struct PageUrl {
    #[validate(
        required.message("http(s) URL을 입력해주세요"),
        max_length(2048).message("http(s) URL을 입력해주세요"),
        url.message("http(s) URL을 입력해주세요"),
    )]
    url: String,
}

/// Reads a page for the bookmark form, which calls it when the user pastes a URL...
pub async fn store(fetcher: Inject<Fetcher>, Valid(input): Valid<PageUrl>) -> laravel::Result<Json<PageMeta>> {
    match page_meta::read(&fetcher, &input.url).await {
        Ok(meta) => Ok(Json(meta)),
        Err(FetchError::Blocked(_)) => laravel::abort!(400, "허용되지 않는 URL입니다"),
        Err(FetchError::Failed(_)) => laravel::abort!(400, "페이지 정보를 가져오지 못했습니다"),
    }
}
