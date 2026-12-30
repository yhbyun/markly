use laravel::model::model;
use laravel::time::Timestamp;

/// The tokens one model run used, for the per-user budget in `support::ai_budget`.
#[model]
pub struct AiUsage {
    pub id: u64,
    pub user_id: u64,
    pub feature: String,
    pub model: Option<String>,
    pub input_tokens: u64,
    pub output_tokens: u64,
    pub created_at: Timestamp,
}
