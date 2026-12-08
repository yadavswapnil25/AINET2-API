<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Drf extends Model
{
    protected $table ='drves';

    /**
     * The conference new registrations are for (AINET 2027 = the 10th
     * International Conference). Used for saving, for the "already registered?"
     * check and as the admin's default filter. Change it for the next conference.
     */
    public const CURRENT_CONFERENCE = '10th_conference';

    /**
     * Answers to "If yes, what are you presenting?" on the DRF form. Saved in
     * `types` as comma-separated text.
     */
    public const PRESENTATION_TYPES = ['Paper (15 mins)', 'Video (4 mins)', 'Poster'];

    /**
     * Options of the earlier form. Still accepted so a browser that has the old
     * page cached can submit, and still found in older registrations.
     */
    public const LEGACY_PRESENTATION_TYPES = ['Paper', 'Virtual Presentation', 'Workshop'];

    protected $fillable = [
        'member', 'name', 'gender', 'age', 'institution',
        'address', 'city', 'pincode', 'state', 'country_code', 'phone_no', 'email',
        'areas', 'areas_of_interest', 'other', 'experience', 'conference', 'conference_attendance', 'types','you_are_register_as','pre_title', 'membership_id',
        'payment_status', 'payment_id', 'razorpay_order_id', 'user_id', 'sponsor_id'
    ];

    /**
     * Get the user that owns this DRF registration.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the sponsor associated with this DRF registration.
     */
    public function sponsor()
    {
        return $this->belongsTo(Sponsor::class);
    }

    /**
     * Get the feedback for this DRF registration.
     */
    public function feedback()
    {
        return $this->hasOne(Feedback::class);
    }

    /**
     * What they are presenting, readable: "Paper (15 mins), Poster" (empty when not presenting).
     */
    public function getPresentationTypesAttribute(): string
    {
        return implode(', ', array_filter(array_map('trim', explode(',', (string) $this->types))));
    }

    /* Readable values for the admin's Excel export (see AdminController::exportDrf). */

    /**
     * The Membership ID typed on the form, else the one of the member account it was linked to.
     */
    public function getMembershipIdForExportAttribute(): ?string
    {
        return $this->membership_id ?: $this->user?->m_id;
    }

    /**
     * "10th_conference" -> "10th Conference".
     */
    public function getConferenceLabelAttribute(): ?string
    {
        return $this->conference_attendance
            ? ucwords(str_replace('_', ' ', $this->conference_attendance))
            : null;
    }

    public function getSponsorNameAttribute(): ?string
    {
        return $this->sponsor?->name;
    }

    /**
     * As the admin's DRF page shows it: "Pending" until a status is set.
     */
    public function getStatusLabelAttribute(): string
    {
        return $this->status ?: 'Pending';
    }

    public function getPaymentStatusLabelAttribute(): string
    {
        return $this->payment_status ? ucfirst($this->payment_status) : 'Pending';
    }
}
