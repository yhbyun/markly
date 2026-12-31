use laravel::broadcast;
use laravel::queue::{Queueable, job};
use serde_json::{Value, json};

use crate::models::User;
use crate::support::answers;

/// Answers a question in a queue worker and sends each step to the owner's private channel as an
/// "AskUpdate" message: `{ask_id, type, ...}` with the same types the server-sent events use. The
/// page picks the ask id, so it can listen before it posts the question and keep only its own.
///
/// It goes on the "asks" queue. Run the worker with `--queue=broadcasts,asks,default`: an answer
/// someone is waiting for goes before screenshots and analyses, and broadcasts still go first.
#[derive(Queueable)]
pub struct AnswerQuestion {
    pub user_id: u64,
    pub question: String,
    pub conversation_id: Option<String>,
    pub ask_id: String,
}

// A second attempt would ask the model again and send the page a second answer.
#[job(queue = "asks", tries = 1, timeout = 90.seconds())]
impl AnswerQuestion {
    async fn handle(self) -> laravel::Result<()> {
        let Some(user) = User::first_where(User::id.eq(self.user_id)).await? else {
            return Ok(());
        };

        answers::stream(&user, self.question.clone(), self.conversation_id.clone(), &mut &self).await
    }

    async fn failed(self, _error: &laravel::Error) -> laravel::Result<()> {
        self.send("error", json!({ "message": answers::FAILED })).await;
        Ok(())
    }
}

impl answers::Steps for &AnswerQuestion {
    async fn step(&mut self, kind: &'static str, mut data: Value) -> laravel::Result<()> {
        if kind == "done"
            && let Some(done) = data.as_object_mut()
        {
            // Reverb refuses a message over 10 KB, and the page already has the text from the deltas.
            done.remove("answer");
        }
        self.send(kind, data).await;
        Ok(())
    }
}

impl AnswerQuestion {
    /// Publishes right away, not through a delivery job: the deltas would wait behind each other on
    /// the queue. A failed send is logged and the answer goes on; the page times out on silence.
    async fn send(&self, kind: &str, data: Value) {
        let mut payload = json!({ "ask_id": self.ask_id, "type": kind });
        if let (Some(payload), Value::Object(data)) = (payload.as_object_mut(), data) {
            payload.extend(data);
        }
        let sent = broadcast::private(format!("users.{}", self.user_id)).send_now("AskUpdate", payload).await;
        if let Err(error) = sent {
            tracing::error!(ask = %self.ask_id, %error, "ask update not sent");
        }
    }
}
