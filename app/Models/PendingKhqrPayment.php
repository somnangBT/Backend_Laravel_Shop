<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PendingKhqrPayment extends Model
{
    use HasFactory;

    protected $fillable = [
        'md5',
        'user_id',
        'payload',
        'expected_total',
        'status',
        'order_id',
        'bakong_ref',
        'fail_reason',
        'attempts',
        'last_checked_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'expected_total' => 'decimal:2',
        'attempts' => 'integer',
        'last_checked_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
