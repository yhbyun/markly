//! Records the tokens each model run uses and caps them per user. Each user may spend
//! `AI_TOKENS_PER_DAY` tokens in any 24 hours. The check runs before a model call, so the run that
//! crosses the line still finishes: the budget can be overshot by one question or one analysis,
//! never more.

use std::time::Duration;

use laravel::ai::Usage;
use laravel::model::create;
use serde::Serialize;

use crate::config::services::Markly;
use crate::models::AiUsage;

/// What the user sees when the budget is used up.
pub const MESSAGE: &str = "최근 24시간 동안 쓸 수 있는 AI 사용량을 다 썼습니다. 나중에 다시 시도해주세요";

/// The usage line under the ask form.
#[derive(Debug, Serialize)]
pub struct Summary {
    pub used: u64,
    pub limit: u64,
}

/// The number of tokens a user may spend in 24 hours.
pub fn limit() -> u64 {
    laravel::config().section::<Markly>().ai_tokens_per_day
}

/// Input plus output tokens of the user's runs in the last 24 hours.
pub async fn used(user_id: u64) -> laravel::Result<u64> {
    let since = laravel::now() - Duration::from_secs(24 * 60 * 60);
    let recent = || AiUsage::query().filter(AiUsage::user_id.eq(user_id) & AiUsage::created_at.gt(since.clone()));
    let input: Option<i64> = recent().sum(AiUsage::input_tokens).await?;
    let output: Option<i64> = recent().sum(AiUsage::output_tokens).await?;
    Ok((input.unwrap_or(0) + output.unwrap_or(0)).max(0) as u64)
}

/// Whether the user has no budget left.
pub async fn exceeded(user_id: u64) -> laravel::Result<bool> {
    Ok(used(user_id).await? >= limit())
}

/// Stores one run's tokens. Usage covers every step of the run: each tool round trip sends the
/// whole history again.
pub async fn record(user_id: u64, feature: &str, usage: &Usage, model: &str) -> laravel::Result<()> {
    create!(AiUsage {
        user_id,
        feature: feature.to_owned(),
        model: Some(model.to_owned()),
        input_tokens: usage.input_tokens,
        output_tokens: usage.output_tokens,
    })
    .await?;
    Ok(())
}

/// The usage summary for the user.
pub async fn of(user_id: u64) -> laravel::Result<Summary> {
    Ok(Summary { used: used(user_id).await?, limit: limit() })
}
