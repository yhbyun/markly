<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The bookmarks a user saved since `$since`, by mail. Queued: the command that sends the digests
 * only picks the users, and a worker renders and sends each mail. The bookmarks are read when the
 * mail is built, so the job carries a date, not a list.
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
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $recent = $notifiable->bookmarks()->where('created_at', '>=', $this->since);
        $total = $recent->count();
        $bookmarks = $recent->latest('id')->limit(self::SHOWN)->get();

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

    /** A link that works without signing in, for as long as the app key stays the same. */
    public static function unsubscribeUrl(User $user): string
    {
        return URL::signedRoute('digest.unsubscribe', ['user' => $user->id]);
    }
}
