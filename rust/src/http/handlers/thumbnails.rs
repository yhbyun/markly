use laravel::prelude::*;
use laravel::storage;

/// Serves a screenshot from the private disk. Its name is random and changes with every capture, so a
/// URL can be cached forever. Only names the job makes are served: 22 letters and digits, `.jpg`...
pub async fn show(Params(file): Params<String>) -> laravel::Result<Response> {
    let valid = file
        .strip_suffix(".jpg")
        .is_some_and(|name| name.len() == 22 && name.chars().all(|c| c.is_ascii_alphanumeric()));
    if !valid {
        laravel::abort!(404);
    }

    Ok(storage::response(&format!("thumbnails/{file}"))?
        .into_response()
        .with_header("content-type", "image/jpeg")
        .with_header("cache-control", "public, max-age=31536000, immutable")
        .with_header("x-content-type-options", "nosniff"))
}
