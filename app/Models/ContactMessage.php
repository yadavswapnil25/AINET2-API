<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A message sent from the website's Contact Us page.
 */
class ContactMessage extends Model
{
    protected $fillable = [
        'name',
        'email',
        'mobile',
        'message',
        'is_read',
        'ip_address',
    ];

    protected $casts = [
        'is_read' => 'boolean',
    ];

    protected $hidden = [
        'ip_address',
    ];
}
