<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A DNS zone template: the records that the panel adds to each new zone. The template with no
 * reseller is the default template of the panel. Refer to App\Services\Dns\Templates.
 *
 * @property list<array{name: string, type: string, ttl: int, value: string, priority: ?int, proxied: ?bool}> $records
 */
#[Fillable(['reseller_id', 'records'])]
class DnsTemplate extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['records' => 'array'];
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'reseller_id');
    }
}
