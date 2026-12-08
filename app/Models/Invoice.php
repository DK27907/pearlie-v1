<?php

namespace App\Models;

use App\Traits\BelongsToHospital;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use BelongsToHospital, HasFactory;

    public const STATUS_PAID = 'paid';

    public const STATUS_UNPAID = 'unpaid';

    protected $fillable = [
        'invoice_number',
        'amount',
        'status',
        'due_date',
        'line_items',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'due_date' => 'date',
            'line_items' => 'array',
        ];
    }
}
