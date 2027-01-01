<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage;

/** The test message from the Slack dialog. Sent right away so the dialog can show what Slack said. */
class SlackConnected extends Notification
{
    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['slack'];
    }

    public function toSlack(User $notifiable): SlackMessage
    {
        return (new SlackMessage)
            ->text('Markly가 이 채널에 연결됐어요')
            ->sectionBlock(fn (SectionBlock $block) => $block
                ->text('월요일 아침마다 지난주에 저장한 북마크를 여기로 보내드려요.'));
    }
}
