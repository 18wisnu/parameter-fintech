<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Broadcast extends Model
{
    use BelongsToTenant;

    protected $fillable = ['business_id', 'user_id', 'subject', 'message', 'image', 'channels', 'filters', 'recipients', 'queued', 'cancelled_at'];

    protected $casts = ['channels' => 'array', 'filters' => 'array', 'cancelled_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function logs()
    {
        return $this->hasMany(NotificationLog::class);
    }
}
