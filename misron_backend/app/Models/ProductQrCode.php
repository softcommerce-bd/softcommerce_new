<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A permanent QR identity for a product (or one of its variations). Only `qr_token` is ever printed.
 */
class ProductQrCode extends Model
{
    public const TYPE_PRODUCT = 'product';
    public const TYPE_UNIT = 'individual_unit';
    public const ACTIVE = 'active';
    public const DISABLED = 'disabled';

    protected $guarded = ['id'];

    protected $casts = ['last_printed_at' => 'datetime'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /** The stock row (variation) this QR stands for, when it is tied to one. */
    public function stock()
    {
        return $this->belongsTo(ProductStock::class, 'variant_id');
    }

    public function generator()
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function logs()
    {
        return $this->hasMany(ProductQrLog::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', self::ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
