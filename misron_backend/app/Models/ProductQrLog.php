<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit and print history of QR codes: generated, printed, enabled, disabled. */
class ProductQrLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    public function qr()
    {
        return $this->belongsTo(ProductQrCode::class, 'product_qr_code_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
