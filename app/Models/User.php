<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Models\DigitalJudge\JudgeDQSubmission;
use App\Models\Organisation\Organisation;
use App\Models\Organisation\OrganisationUserAccess;
use App\Services\ProfilePhotoService;
use ALajusticia\Logins\Traits\HasLogins;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;
use Spatie\OneTimePasswords\Models\Concerns\HasOneTimePasswords;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasPushSubscriptions, HasOneTimePasswords, HasLogins;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'judge_only',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'judge_only' => 'boolean',
        'entry_reminders' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleted(fn (User $user) => app(ProfilePhotoService::class)->deleteFiles($user->profile_photo));
    }

    /**
     * Public URLs of the official's profile photo, or null if they haven't uploaded one.
     *
     * @return array{webp: string, jpg: string}|null
     */
    public function profilePhotoUrls(): ?array
    {
        if (!$this->profile_photo) {
            return null;
        }

        // asset() follows the request's scheme and host; the public disk's url() is
        // built from APP_URL, which gave http:// links on the https site
        return [
            'webp' => asset('storage/' . $this->profile_photo . '.webp'),
            'jpg' => asset('storage/' . $this->profile_photo . '.jpg'),
        ];
    }

    public function isAdmin()
    {
        return $this->admin;
    }

    /** The Online entries they can see and change */
    public function onlineEntries()
    {
        return $this->belongsToMany(OnlineEntry::class, 'online_entry_accounts', 'user', 'online_entry');
    }

    /**
     * A Basic account: it can enter competitions and use the Digital Judge, but not Management.
     */
    public function isJudgeOnly(): bool
    {
        return (bool) $this->judge_only;
    }

    /**
     * Let a Basic account use Management as well.
     */
    public function makeFullAccount(): void
    {
        if ($this->isJudgeOnly()) {
            $this->judge_only = false;
            $this->save();
        }
    }

    /**
     * A Basic account nobody has claimed yet: made by an Organiser adding an official, or a
     * Digital Judge sign up whose PIN was never entered. Its password is random, so nobody can sign in with it.
     */
    public function isUnclaimed(): bool
    {
        return $this->isJudgeOnly() && !$this->hasVerifiedEmail();
    }

    /**
     * Sign out every other device, leaving the one making this request signed in.
     */
    public function logoutOtherDevices(): void
    {
        $this->revokeLogins(
            $this->logins()->where(fn ($query) => $query
                ->where('session_id', '!=', session()->getId())
                ->orWhereNull('session_id'))
        );
    }

    /**
     * Sign out every device, including this one.
     */
    public function logoutEverywhere(): void
    {
        $this->revokeLogins($this->logins());
    }

    /**
     * Destroy the session behind each login and delete it. Used instead of the package's
     * revoke(), which deletes nothing when none of the logins has a session id, and with
     * withExpired() so a login past its expiry whose session is still live isn't missed.
     */
    private function revokeLogins($query): void
    {
        foreach ($query->withExpired()->get() as $login) {
            $login->revoke() || $login->delete();
        }
    }


    public function getWhatIfEditors()
    {
        return $this->hasMany(Competition::class, 'wi_user', 'id');
    }

    public function getCompetitionsByAccess($access)
    {
        return $this->hasManyThrough(
            Competition::class,
            UserCompetitionAccess::class,
            'user',
            'id',
            'id',
            'competition'
        )->where('access_to', $access)->distinct('competitions.id')->orderBy('when', 'desc');
    }

    public function getCompetitionsWithAccess()
    {
        return $this->hasManyThrough(
            Competition::class,
            UserCompetitionAccess::class,
            'user',
            'id',
            'id',
            'competition'
        )->where('access_to', '!=', 'none')->distinct('competitions.id')->orderBy('when', 'desc');
    }

    public function getOrganisations()
    {
        return $this->hasManyThrough(
            Organisation::class,
            OrganisationUserAccess::class,
            'user',
            'id',
            'id',
            'organisation'
        )->where('access_to', '!=', 'none')->distinct('organisations.id');
    }


    public function officiating()
    {
        return $this->belongsToMany(Competition::class, 'competition_officials', 'user_id', 'competition_id');
    }

    public function violations(?Competition $competition = null)
    {
        $query = $this->hasMany(JudgeDQSubmission::class, 'user_id', 'id');

        if ($competition) {
            $query->where('competition', $competition->id);
        }

        return $query;
    }
}
