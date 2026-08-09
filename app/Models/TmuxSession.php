<?php

namespace App\Models;

use Database\Factories\TmuxSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'device_id',
    'name',
    'windows',
    'attached',
    'working_directory',
    'last_activity_at',
    'observed_at',
])]
class TmuxSession extends Model
{
    /** @use HasFactory<TmuxSessionFactory> */
    use HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'windows' => 'integer',
            'attached' => 'boolean',
            'last_activity_at' => 'datetime',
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

    /**
     * The command an operator copies to attach to this session.
     */
    public function attachCommand(): string
    {
        return $this->device->tmuxCommand($this->name);
    }
}
