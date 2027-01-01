<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'avatar_url', 'google_id'])]
#[Hidden(['password', 'remember_token', 'google_id', 'slack_webhook_url'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'weekly_digest' => 'boolean',
            'slack_webhook_url' => 'encrypted',
        ];
    }

    /** @return HasMany<Bookmark, $this> */
    public function bookmarks(): HasMany
    {
        return $this->hasMany(Bookmark::class);
    }

    /** @return HasMany<Tag, $this> */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /** @return HasMany<AiUsage, $this> */
    public function aiUsages(): HasMany
    {
        return $this->hasMany(AiUsage::class);
    }

    /** The incoming webhook the user pasted, or false to skip the Slack channel. */
    public function routeNotificationForSlack(Notification $notification): string|false
    {
        return $this->slack_webhook_url ?? false;
    }

    /**
     * The user as the frontend sees it (SharedProps.auth.user).
     *
     * @return array{id: int, email: string, name: ?string, avatarUrl: ?string, weeklyDigest: bool, slackConnected: bool}
     */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            'avatarUrl' => $this->avatar_url,
            'weeklyDigest' => (bool) ($this->weekly_digest ?? true),
            // Only whether it is set: the URL itself never goes back to the browser.
            'slackConnected' => $this->slack_webhook_url !== null,
        ];
    }
}
