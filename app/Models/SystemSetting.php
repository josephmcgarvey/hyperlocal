<?php

namespace App\Models;

use App\Observers\AuditableObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

#[Fillable(['key', 'value', 'is_encrypted'])]
#[ObservedBy(AuditableObserver::class)]
class SystemSetting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
        ];
    }

    /**
     * Read a setting, transparently decrypting values stored as secrets.
     */
    public static function read(string $key, mixed $default = null): mixed
    {
        $setting = static::find($key);

        if ($setting === null) {
            return $default;
        }

        return $setting->is_encrypted
            ? Crypt::decryptString((string) $setting->value)
            : $setting->value;
    }

    /**
     * Write a setting. Secrets are encrypted at rest with the application key.
     */
    public static function write(string $key, mixed $value, bool $encrypted = false): self
    {
        return static::updateOrCreate(
            ['key' => $key],
            [
                'value' => $encrypted ? Crypt::encryptString((string) $value) : $value,
                'is_encrypted' => $encrypted,
            ],
        );
    }
}
