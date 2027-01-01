use laravel::notification;
use laravel::slack::Message;

use crate::models::User;

/// The test message from the Slack dialog, sent right away so the dialog can show what Slack said.
pub struct SlackConnected;

#[notification]
impl SlackConnected {
    fn slack(&self, _user: &User) -> laravel::Result<Message> {
        Ok(Message::new("Markly가 이 채널에 연결됐어요").section("월요일 아침마다 지난주에 저장한 북마크를 여기로 보내드려요."))
    }
}
