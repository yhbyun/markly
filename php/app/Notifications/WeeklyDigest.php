<?php

namespace App\Notifications;

use App\Models\Bookmark;
use App\Models\User;
use App\Support\SlackText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\BlockKit\Blocks\ActionsBlock;
use Illuminate\Notifications\Slack\BlockKit\Blocks\ContextBlock;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The bookmarks a user saved since `$since`, by mail, and to Slack when the user connected a
 * channel. Queued: the command that sends the digests only picks the users, and a worker renders
 * and sends each message (one job per channel). The bookmarks are read when a message is built,
 * so the job carries a date, not a list.
 */
class WeeklyDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /** The mail lists this many bookmarks and counts the rest. */
    public const SHOWN = 10;

    public function __construct(public Carbon $since) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return $notifiable->slack_webhook_url ? ['mail', 'slack'] : ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        [$total, $bookmarks] = $this->recent($notifiable);

        $mail = (new MailMessage)
            ->subject("이번 주에 저장한 북마크 {$total}개")
            ->greeting('지난 한 주의 북마크예요');

        // line() joins a line's newlines into spaces, so the summary is a line of its own.
        foreach ($bookmarks as $bookmark) {
            $mail->line("**[{$bookmark->title}]({$bookmark->url})**");
            if ($bookmark->summary) {
                $mail->line(Str::limit($bookmark->summary, 140));
            }
        }
        if ($total > self::SHOWN) {
            $mail->line('외 '.($total - self::SHOWN).'개는 Markly에서 볼 수 있어요.');
        }

        return $mail
            ->action('Markly 열기', url('/'))
            ->salutation('이 메일을 그만 받으려면 [수신 거부]('.self::unsubscribeUrl($notifiable).')를 누르세요.');
    }

    public function toSlack(User $notifiable): SlackMessage
    {
        [$total, $bookmarks] = $this->recent($notifiable);

        $message = (new SlackMessage)
            ->text("이번 주에 저장한 북마크 {$total}개")
            ->headerBlock("이번 주에 저장한 북마크 {$total}개");

        foreach ($bookmarks as $bookmark) {
            $text = '*'.SlackText::link($bookmark->url, Str::limit($bookmark->title, 150)).'*';
            if ($bookmark->summary) {
                $text .= "\n".SlackText::escape(Str::limit($bookmark->summary, 140));
            }
            $message->sectionBlock(fn (SectionBlock $block) => $block->text($text)->markdown());
        }
        if ($total > self::SHOWN) {
            $message->contextBlock(fn (ContextBlock $block) => $block
                ->text('외 '.($total - self::SHOWN).'개는 Markly에서 볼 수 있어요.'));
        }

        return $message->actionsBlock(fn (ActionsBlock $block) => $block
            ->button('Markly 열기')->url(url('/'))->primary());
    }

    /**
     * How many bookmarks the user saved since `$since`, and the newest few.
     *
     * @return array{int, Collection<int, Bookmark>}
     */
    private function recent(User $user): array
    {
        $recent = $user->bookmarks()->where('created_at', '>=', $this->since);

        return [$recent->count(), $recent->latest('id')->limit(self::SHOWN)->get()];
    }

    /** A link that works without signing in, for as long as the app key stays the same. */
    public static function unsubscribeUrl(User $user): string
    {
        return URL::signedRoute('digest.unsubscribe', ['user' => $user->id]);
    }
}
