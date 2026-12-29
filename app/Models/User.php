<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
    
    /**
     * Get the operator authorizations for the user.
     */
    public function authorizations()
    {
        return $this->hasMany(OperatorAuthorization::class);
    }

    /**
     * Get the roster shifts for the user.
     */
    public function shifts()
    {
        return $this->hasMany(RosterShift::class);
    }

    public function ownedCorrectiveActions()
    {
        return $this->hasMany(CorrectiveAction::class, 'owner_id');
    }

    public function createdCorrectiveActions()
    {
        return $this->hasMany(CorrectiveAction::class, 'created_by');
    }

    public function reminders()
    {
        return $this->hasMany(InAppReminder::class);
    }
}
