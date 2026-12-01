<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\HasApiTokens;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'ref',
        'm_id',
        'first_name',
        'last_name',
        'email',
        'password',
        'gender',
        'name',
        'mobile',
        'whatsapp_no',
        'dob',
        'address',
        'state',
        'district',
        'teaching_exp',
        'qualification',
        'area_of_work',
        'other_area_of_work',
        'membership_type',
        'membership_plan',
        'pin',
        'image',
        'role_id',
        'payment_id',
        'payment_status',
        'razorpay_order_id',
        'name_association',
        'expectation',
        'has_newsletter',
        'title',
        'has_member_any',
        'address_institution',
        'name_institution',
        'type_institution',
        'other_institution',
        'contact_person',
        'addMonths',
        'member_date',
        'status'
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
            'role_id' => 'integer',
            'payment_status' => 'string',
            'member_date' => 'datetime',
        ];
    }

    // Add this accessor to always return the full image URL
    public function getImageUrlAttribute()
    {
        return $this->image ? asset('storage/' . $this->image) : null;
    }
}
