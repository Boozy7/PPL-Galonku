<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected $guarded = ['id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function depot(): BelongsTo
    {
        return $this->belongsTo(Depot::class);
    }

    public function waterProduct(): BelongsTo
    {
        return $this->belongsTo(WaterProduct::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /**
     * Get human-readable status label
     */
    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'DITERIMA' => 'Pesanan Diterima',
            'SEDANG_DIISI' => 'Sedang Disterilisasi & Diisi',
            'SIAP_DIAMBIL' => 'Siap Diambil di Depot',
            'SELESAI' => 'Selesai',
            'BATAL' => 'Dibatalkan',
            default => $this->status,
        };
    }

    /**
     * Get Google Maps direction URL from user coordinates to depot
     */
    public function getGoogleMapsUrlAttribute(): string
    {
        return "https://www.google.com/maps/dir/?api=1&destination={$this->depot->lat},{$this->depot->lng}&travelmode=driving";
    }
}