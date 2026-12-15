<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderScanLog extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['created_at' => 'datetime'];

    public static function record(array $data): self
    {
        $data['created_at'] = $data['created_at'] ?? now();
        $data['ip'] = $data['ip'] ?? request()->ip();
        if (isset($data['meta']) && !is_string($data['meta'])) {
            $data['meta'] = json_encode($data['meta']);
        }
        try {
            return static::create($data);
        } catch (\Throwable $e) {
            report($e); // an audit-log problem must never break a scan response
            return new static($data);
        }
    }

    public function user() { return $this->belongsTo(User::class); }
}
