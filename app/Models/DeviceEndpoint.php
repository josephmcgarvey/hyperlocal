<?php

namespace App\Models;

use App\Enums\EndpointType;
use Database\Factories\DeviceEndpointFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['device_id', 'address', 'port', 'type', 'priority', 'observed_at'])]
class DeviceEndpoint extends Model
{
    /** @use HasFactory<DeviceEndpointFactory> */
    use HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => EndpointType::class,
            'port' => 'integer',
            'priority' => 'integer',
            'observed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function socket(): string
    {
        return str_contains($this->address, ':')
            ? sprintf('[%s]:%d', $this->address, $this->port)
            : sprintf('%s:%d', $this->address, $this->port);
    }
}
