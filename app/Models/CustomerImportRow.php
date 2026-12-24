<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerImportRow extends Model
{
    /** @var array<string, string> */
    public const STATES = [
        'new' => 'New customer',
        'linked' => 'Links to an existing lead',
        'existing' => 'Already a customer',
        'duplicate' => 'Repeated in this file',
        'invalid' => 'Cannot be saved',
    ];

    public $timestamps = false;

    protected $fillable = ['customer_import_id', 'row_number', 'name', 'mobile', 'address', 'lat', 'lng', 'stand_name', 'stand_id', 'state', 'issue'];

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float'];
    }

    public function customerImport(): BelongsTo
    {
        return $this->belongsTo(CustomerImport::class);
    }

    public function stand(): BelongsTo
    {
        return $this->belongsTo(AutoStand::class, 'stand_id');
    }
}
