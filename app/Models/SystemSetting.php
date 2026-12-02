<?php

namespace App\Models;

use App\Enums\SettingType;
use Illuminate\Database\Eloquent\Model;
use JsonException;

class SystemSetting extends Model
{
    protected $fillable = ['key', 'value', 'type', 'description'];

    protected function casts(): array
    {
        return ['type' => SettingType::class];
    }

    /**
     * Return a setting in its declared type; decimal values remain strings.
     *
     * @throws JsonException
     */
    public function typedValue(): mixed
    {
        return match ($this->type) {
            SettingType::Integer => (int) $this->value,
            SettingType::Decimal => (string) $this->value,
            SettingType::Boolean => filter_var($this->value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
            SettingType::Json => json_decode((string) $this->value, true, flags: JSON_THROW_ON_ERROR),
            default => $this->value,
        };
    }
}
