<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Transaction extends Model
{
    use HasFactory;

    protected $appends = ['currency', 'direction'];

    public function getCurrencyAttribute($value): ?string
    {
        return $value ?: data_get($this->meta, 'currency');
    }

    public function getDirectionAttribute(): ?string
    {
        $direction = data_get($this->meta, 'direction');
        return in_array($direction, ['debit', 'credit'], true) ? $direction : null;
    }

    protected $fillable = [
        'user_id',
        'reference',
        'type',
        'amount',
        'fee',
        'total',
        'status',
        'description',
        'meta',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'fee' => 'decimal:2',
        'total' => 'decimal:2',
        'meta' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
