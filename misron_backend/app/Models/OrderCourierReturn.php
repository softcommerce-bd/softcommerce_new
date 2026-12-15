<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderCourierReturn extends Model
{
    protected $guarded = [];

    protected $casts = [
        'picked_up_at' => 'datetime',
        'return_scanned_at' => 'datetime',
        'cost_entered_at' => 'datetime',
        'return_cost' => 'decimal:2',
    ];

    public function order() { return $this->belongsTo(Order::class); }
    public function receiver() { return $this->belongsTo(User::class, 'received_by'); }
    public function pickedUpBy() { return $this->belongsTo(User::class, 'picked_up_by'); }
    public function expensePayment() { return $this->belongsTo(ExpensePayment::class, 'expense_payment_id')->withTrashed(); }
    public function paymentAccount() { return $this->belongsTo(ChartOfAccount::class, 'payment_account_id'); }
}
