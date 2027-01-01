use std::time::Duration;

use laravel::console::{Console, command};
use laravel::notification;
use laravel::stream::StreamExt;

use crate::models::{Bookmark, User};
use crate::notifications::{DIGEST_SHOWN, WeeklyDigest};

/// Queue the weekly digest mail: for every user who wants one and saved something in the last
/// week. A week with nothing saved sends nothing.
#[command("markly:send-digests")]
async fn send_digests(console: &mut Console) -> laravel::Result<()> {
    let since = laravel::now() - Duration::from_secs(7 * 24 * 60 * 60);
    let mut count = 0;

    let mut users = User::query()
        .filter(User::weekly_digest.eq(true))
        .has_where(User::bookmarks, Bookmark::created_at.ge(since.clone()))
        .lazy_by_id(100);
    while let Some(user) = users.next().await {
        let user = user?;
        let recent = Bookmark::user_id.eq(user.id) & Bookmark::created_at.ge(since.clone());
        let total = Bookmark::query().filter(recent.clone()).count().await?;
        let bookmarks = Bookmark::query().filter(recent).order_by(Bookmark::id.desc()).limit(DIGEST_SHOWN).get().await?;

        notification::to(&user).queue(WeeklyDigest { bookmarks, total }).await?;
        count += 1;
    }
    // success() writes to stderr, like the other markly commands.
    console.success(format!("Queued {count} digest(s)."));

    Ok(())
}
