<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Showroom extends Model
{
    protected $fillable = ['name', 'address', 'lat', 'lng', 'hours_json', 'active'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
            'hours_json' => 'array',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function testDrives(): HasMany
    {
        return $this->hasMany(TestDrive::class, 'showroom_id');
    }
}
